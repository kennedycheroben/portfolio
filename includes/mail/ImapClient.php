<?php
declare(strict_types=1);

/**
 * Pure-PHP IMAP client (RFC 3501 subset) over a TLS socket.
 *
 * The PHP imap extension is not required. Responses are read line by line with
 * explicit handling for literals ({123}), which means FETCH bodies never get
 * truncated or merged into a single line.
 */
final class ImapClient implements ImapMailbox
{
    private ?MailSocket $socket = null;
    private int $tagCounter = 0;
    private bool $authenticated = false;

    /** @var callable(string,int,string,int):MailSocket */
    private $connector;

    /** @param callable(string,int,string,int):MailSocket|null $connector */
    public function __construct(
        private readonly MailConfig $config,
        ?callable $connector = null,
    ) {
        $this->connector = $connector ?? static fn (string $host, int $port, string $encryption, int $timeout): MailSocket => StreamMailSocket::connect($host, $port, $encryption, $timeout);
    }

    public function connect(): void
    {
        if (!$this->config->imapReady()) {
            throw new MailConfigurationException('IMAP is not configured.');
        }

        $connector = $this->connector;
        $this->socket = $connector($this->config->imapHost, $this->config->imapPort, $this->config->imapEncryption, $this->config->timeout);

        $greeting = $this->socket->readLine();
        if ($greeting === false) {
            throw new MailException('IMAP server did not send a greeting.');
        }
        if (preg_match('/^\* (OK|PREAUTH)\b/i', $greeting) !== 1) {
            throw new MailException('IMAP server rejected the connection.');
        }

        if ($this->config->imapEncryption === 'tls') {
            $startTls = $this->command('STARTTLS');
            $this->assertOk($startTls, 'STARTTLS');
            if (!$this->socket->enableCrypto()) {
                throw new MailException('IMAP TLS negotiation failed.');
            }
        }

        if (preg_match('/^\* PREAUTH\b/i', $greeting) !== 1) {
            $this->authenticate();
        }

        $this->authenticated = true;
    }

    public function listFolders(): array
    {
        $response = $this->command('LIST "" "*"');
        $this->assertOk($response, 'LIST');
        $folders = [];

        foreach ($response['entries'] as $entry) {
            $line = ltrim($entry['line']);
            if (preg_match('/^\*\s+LIST\s+\(([^)]*)\)\s+(?:NIL|"(?:[^"\\\\]|\\\\.)*"|\S+)\s+(.+)$/i', $line, $match) !== 1) {
                continue;
            }

            $name = trim($match[2]);
            if (preg_match('/^\{\d+\}$/', $name) === 1 && $entry['literals'] !== []) {
                $name = $entry['literals'][0];
            } else {
                $name = $this->unquote($name);
            }
            $name = $this->decodeMailboxName($name);

            if ($name === '') {
                continue;
            }

            $attributes = array_values(array_filter(array_map(
                static fn (string $value): string => strtolower(trim($value, " \t\\'\"")),
                explode(' ', trim($match[1]))
            )));

            $folders[$name] = ['name' => $name, 'attributes' => $attributes];
        }

        return $folders;
    }

    public function selectFolder(string $folder): array
    {
        $response = $this->command('SELECT ' . $this->quote($this->encodeMailboxName($folder)));
        $this->assertOk($response, 'SELECT ' . $folder);

        $exists = 0;
        $uidvalidity = 0;
        foreach ($response['entries'] as $entry) {
            if (preg_match('/^\*\s+(\d+)\s+EXISTS\b/i', $entry['line'], $match) === 1) {
                $exists = (int) $match[1];
            }
            if (preg_match('/\[UIDVALIDITY\s+(\d+)\]/i', $entry['line'], $match) === 1) {
                $uidvalidity = (int) $match[1];
            }
        }

        return ['exists' => $exists, 'uidvalidity' => $uidvalidity];
    }

    public function searchUidsSince(int $lastUid): array
    {
        $criteria = $lastUid > 0 ? 'UID ' . $lastUid . ':*' : 'ALL';
        $response = $this->command('UID SEARCH ' . $criteria);
        $this->assertOk($response, 'UID SEARCH');

        $uids = [];
        foreach ($response['entries'] as $entry) {
            if (preg_match('/^\*\s+SEARCH\s+(.*)$/i', $entry['line'], $match) !== 1) {
                continue;
            }
            foreach (preg_split('/\s+/', trim($match[1])) ?: [] as $uid) {
                if ($uid !== '' && ctype_digit($uid)) {
                    $uids[] = (int) $uid;
                }
            }
        }

        $uids = array_values(array_unique($uids));
        sort($uids);

        return array_values(array_filter($uids, static fn (int $uid): bool => $uid > $lastUid));
    }

    public function fetchMessage(int $uid): array
    {
        $response = $this->command('UID FETCH ' . $uid . ' (UID FLAGS BODY.PEEK[])');
        $this->assertOk($response, 'UID FETCH');

        $raw = null;
        $flags = [];
        $fetchedUid = $uid;

        foreach ($response['entries'] as $entry) {
            if (preg_match('/^\*\s+\d+\s+FETCH\s+\((.*)$/i', $entry['line'], $match) === 1) {
                if (preg_match('/\bUID\s+(\d+)/i', $match[1], $uidMatch) === 1) {
                    $fetchedUid = (int) $uidMatch[1];
                }
                if (preg_match('/\bFLAGS\s+\(([^)]*)\)/i', $match[1], $flagMatch) === 1) {
                    $flags = array_values(array_filter(array_map('trim', explode(' ', trim($flagMatch[1])))));
                }
            }
            if ($entry['literals'] !== [] && $raw === null) {
                $raw = $entry['literals'][0];
            }
        }

        if (!is_string($raw) || $raw === '') {
            throw new MailException('IMAP FETCH returned no message body for UID ' . $uid . '.');
        }

        return ['uid' => $fetchedUid, 'flags' => $flags, 'raw' => $raw];
    }

    public function logout(): void
    {
        if ($this->socket === null) {
            return;
        }

        try {
            $this->socket->write($this->nextTag() . " LOGOUT\r\n");
        } catch (Throwable) {
            // Ignore: the connection is closed below anyway.
        }

        $this->close();
    }

    public function close(): void
    {
        if ($this->socket !== null) {
            $this->socket->close();
            $this->socket = null;
        }
        $this->authenticated = false;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function authenticate(): void
    {
        $this->assertCredentialsSafe();
        $login = $this->command('LOGIN ' . $this->quote($this->config->imapUser) . ' ' . $this->quote($this->config->imapPassword));
        if ($login['status'] === 'OK') {
            return;
        }

        $this->authenticatePlain();
    }

    private function authenticatePlain(): void
    {
        $tag = $this->nextTag();
        if (!$this->requireSocket()->write($tag . " AUTHENTICATE PLAIN\r\n")) {
            throw new MailException('IMAP connection lost during authentication.');
        }

        $continuation = false;
        while (true) {
            $line = $this->requireSocket()->readLine();
            if ($line === false) {
                throw new MailException('IMAP connection closed during authentication.');
            }
            if (str_starts_with($line, '+')) {
                $continuation = true;
                break;
            }
            if (preg_match('/^' . preg_quote($tag, '/') . '\s+(NO|BAD)\b/i', $line) === 1) {
                break;
            }
        }

        if (!$continuation) {
            throw new MailException('IMAP authentication failed.');
        }

        $payload = base64_encode("\0" . $this->config->imapUser . "\0" . $this->config->imapPassword);
        if (!$this->requireSocket()->write($payload . "\r\n")) {
            throw new MailException('IMAP connection lost during authentication.');
        }

        $response = $this->readResponse($tag);
        if ($response['status'] !== 'OK') {
            throw new MailException('IMAP authentication failed.');
        }
    }

    /** @return array{status:string, detail:string, entries:list<array{line:string,literals:list<string>}>} */
    private function command(string $command): array
    {
        $tag = $this->nextTag();
        if (!$this->requireSocket()->write($tag . ' ' . $command . "\r\n")) {
            throw new MailException('IMAP connection lost while sending a command.');
        }

        return $this->readResponse($tag);
    }

    /**
     * @return array{status:string, detail:string, entries:list<array{line:string,literals:list<string>}>}
     */
    private function readResponse(string $tag): array
    {
        $entries = [];
        $count = 0;

        while (++$count < 20000) {
            $entry = $this->readWireLine();
            $entries[] = $entry;

            if (preg_match('/^' . preg_quote($tag, '/') . '\s+(OK|NO|BAD)\b(.*)$/i', $entry['line'], $match) === 1) {
                return [
                    'status' => strtoupper($match[1]),
                    'detail' => $this->sanitize($match[2]),
                    'entries' => $entries,
                ];
            }
        }

        throw new MailException('IMAP response exceeded the safety limit.');
    }

    /** @return array{line:string,literals:list<string>} */
    private function readWireLine(): array
    {
        $line = $this->requireSocket()->readLine();
        if ($line === false) {
            throw new MailException($this->requireSocket()->timedOut() ? 'IMAP read timed out.' : 'IMAP connection closed unexpectedly.');
        }

        $literals = [];
        while (preg_match('/\{(\d+)\}$/', $line, $match) === 1) {
            $length = (int) $match[1];
            if ($length > 10 * 1024 * 1024) {
                throw new MailException('IMAP literal exceeds the safety limit.');
            }
            $data = $this->requireSocket()->readBytes($length);
            if ($data === false) {
                throw new MailException('IMAP literal read failed.');
            }
            $literals[] = $data;

            // A literal marker describes exactly one literal. Read the rest of
            // the logical response line, but never re-consume the same marker:
            // when the literal ended the line the remainder is empty.
            $remainder = $this->requireSocket()->readLine();
            if ($remainder === false) {
                throw new MailException('IMAP literal was not terminated.');
            }
            if ($remainder === '') {
                break;
            }
            $line .= $remainder;
        }

        return ['line' => $line, 'literals' => $literals];
    }

    private function assertCredentialsSafe(): void
    {
        if (preg_match('/[\r\n\0]/', $this->config->imapUser . $this->config->imapPassword) === 1) {
            throw new MailException('IMAP credentials contain invalid control characters.');
        }
    }

    /** Encodes a UTF-8 mailbox name using IMAP modified UTF-7 (RFC 3501 5.1.3). */
    private function encodeMailboxName(string $name): string
    {
        if (!function_exists('mb_convert_encoding')) {
            return $name;
        }

        $result = '';
        $pending = '';
        foreach (preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
            $byte = ord($character[0]);
            if ($byte >= 0x20 && $byte <= 0x7E) {
                if ($pending !== '') {
                    $result .= $this->encodeMailboxRun($pending);
                    $pending = '';
                }
                $result .= $character === '&' ? '&-' : $character;
            } else {
                $pending .= $character;
            }
        }
        if ($pending !== '') {
            $result .= $this->encodeMailboxRun($pending);
        }

        return $result;
    }

    private function encodeMailboxRun(string $value): string
    {
        $encoded = base64_encode((string) mb_convert_encoding($value, 'UTF-16BE', 'UTF-8'));

        return '&' . rtrim(str_replace('/', ',', $encoded), '=') . '-';
    }

    /** Decodes an IMAP modified UTF-7 mailbox name into UTF-8. */
    private function decodeMailboxName(string $name): string
    {
        if (!function_exists('mb_convert_encoding') || !str_contains($name, '&')) {
            return $name;
        }

        $decoded = preg_replace_callback('/&([A-Za-z0-9+,]*)-/', function (array $match): string {
            if ($match[1] === '') {
                return '&';
            }
            $base64 = str_replace(',', '/', $match[1]);
            $base64 .= str_repeat('=', (4 - strlen($base64) % 4) % 4);
            $binary = base64_decode($base64, true);
            if ($binary === false) {
                return $match[0];
            }

            return (string) mb_convert_encoding($binary, 'UTF-8', 'UTF-16BE');
        }, $name);

        return is_string($decoded) ? $decoded : $name;
    }

    /** @param array{status:string, detail:string, entries:list<array{line:string,literals:list<string>}>} $response */
    private function assertOk(array $response, string $operation): void
    {
        if ($response['status'] !== 'OK') {
            $detail = $response['detail'] !== '' ? ' (' . $response['detail'] . ')' : '';
            throw new MailException('IMAP ' . $operation . ' failed' . $detail . '.');
        }
    }

    private function requireSocket(): MailSocket
    {
        if ($this->socket === null) {
            throw new MailException('IMAP connection is not open.');
        }

        return $this->socket;
    }

    private function nextTag(): string
    {
        $this->tagCounter++;

        return 'A' . str_pad((string) $this->tagCounter, 4, '0', STR_PAD_LEFT);
    }

    private function quote(string $value): string
    {
        return '"' . addcslashes($value, "\"\\") . '"';
    }

    private function unquote(string $value): string
    {
        $value = trim($value);
        if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
            return stripcslashes(substr($value, 1, -1));
        }

        return $value;
    }

    private function sanitize(string $value): string
    {
        $value = trim((string) preg_replace('/[\r\n\0]+/', ' ', $value));

        return strlen($value) > 200 ? substr($value, 0, 197) . '...' : $value;
    }
}

<?php
declare(strict_types=1);

/**
 * Dependency-free SMTP client with implicit TLS (465), STARTTLS (587),
 * AUTH LOGIN / AUTH PLAIN, dot-stuffing and structured results.
 */
final class SmtpTransport
{
    /** @var callable(string,int,string,int):MailSocket|null */
    private $connector;

    /** @param callable(string,int,string,int):MailSocket|null $connector */
    public function __construct(
        private readonly MailConfig $config,
        ?callable $connector = null,
    ) {
        $this->connector = $connector;
    }

    public function send(MailMessage $message): MailResult
    {
        if (!$this->config->smtpReady()) {
            return MailResult::failure('SMTP is not configured.');
        }

        $socket = null;
        try {
            $connector = $this->connector ?? static fn (string $host, int $port, string $encryption, int $timeout): MailSocket => StreamMailSocket::connect($host, $port, $encryption, $timeout);
            $socket = $connector($this->config->smtpHost, $this->config->smtpPort, $this->config->smtpEncryption, $this->config->timeout);

            $greeting = $this->readResponse($socket, [220]);
            if (!$greeting->ok) {
                return $greeting;
            }

            $helloName = gethostname() ?: 'localhost';
            $ehlo = $this->command($socket, 'EHLO ' . $helloName, [250]);
            if (!$ehlo->ok) {
                return $ehlo;
            }

            if (in_array($this->config->smtpEncryption, ['tls', 'starttls'], true)) {
                $startTls = $this->command($socket, 'STARTTLS', [220]);
                if (!$startTls->ok) {
                    return $startTls;
                }
                if (!$socket->enableCrypto()) {
                    return MailResult::failure('SMTP TLS negotiation failed.');
                }
                $ehlo = $this->command($socket, 'EHLO ' . $helloName, [250]);
                if (!$ehlo->ok) {
                    return $ehlo;
                }
            }

            $auth = $this->authenticate($socket);
            if (!$auth->ok) {
                return $auth;
            }

            $from = $this->command($socket, 'MAIL FROM:<' . $message->fromEmail . '>', [250]);
            if (!$from->ok) {
                return $from;
            }
            $recipient = $this->command($socket, 'RCPT TO:<' . $message->toEmail . '>', [250, 251]);
            if (!$recipient->ok) {
                return $recipient;
            }
            $data = $this->command($socket, 'DATA', [354]);
            if (!$data->ok) {
                return $data;
            }

            if (!$socket->write($this->encodeData($message->render()))) {
                return MailResult::failure('SMTP connection lost while sending the message body.');
            }
            $accepted = $this->readResponse($socket, [250]);
            if (!$accepted->ok) {
                return $accepted;
            }

            // Best-effort polite shutdown; delivery is already acknowledged.
            $socket->write("QUIT\r\n");

            return MailResult::success($accepted->code);
        } catch (Throwable $exception) {
            return MailResult::failure($this->safeMessage($exception));
        } finally {
            if ($socket instanceof MailSocket) {
                $socket->close();
            }
        }
    }

    private function authenticate(MailSocket $socket): MailResult
    {
        $login = $this->command($socket, 'AUTH LOGIN', [334]);
        if (!$login->ok) {
            if (in_array($login->code, [500, 502, 504], true)) {
                return $this->authenticatePlain($socket);
            }

            return $login;
        }

        $username = $this->command($socket, base64_encode($this->config->smtpUser), [334]);
        if (!$username->ok) {
            return $username;
        }

        return $this->command($socket, base64_encode($this->config->smtpPassword), [235]);
    }

    private function authenticatePlain(MailSocket $socket): MailResult
    {
        $payload = base64_encode("\0" . $this->config->smtpUser . "\0" . $this->config->smtpPassword);

        return $this->command($socket, 'AUTH PLAIN ' . $payload, [235]);
    }

    /**
     * @param list<int> $expectedCodes
     */
    private function command(MailSocket $socket, string $command, array $expectedCodes): MailResult
    {
        if (!$socket->write($command . "\r\n")) {
            return MailResult::failure('SMTP connection lost while sending a command.');
        }

        return $this->readResponse($socket, $expectedCodes);
    }

    /**
     * @param list<int> $expectedCodes
     */
    private function readResponse(MailSocket $socket, array $expectedCodes): MailResult
    {
        $lines = [];
        for ($index = 0; $index < 100; $index++) {
            $line = $socket->readLine();
            if ($line === false) {
                return MailResult::failure($socket->timedOut() ? 'SMTP read timed out.' : 'SMTP connection closed unexpectedly.');
            }
            $lines[] = $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }

        if ($lines === []) {
            return MailResult::failure('SMTP server returned an empty response.');
        }

        $last = $lines[count($lines) - 1];
        $code = (int) substr($last, 0, 3);
        if (in_array($code, $expectedCodes, true)) {
            return MailResult::success($code);
        }

        $detail = $this->safeMessage(new RuntimeException(implode(' ', $lines)));

        return MailResult::failure('SMTP server rejected the request: ' . $detail, $code);
    }

    /** Doubles leading dots and appends the SMTP terminator. */
    private function encodeData(string $rendered): string
    {
        $stuffed = (string) preg_replace('/(?<=\n)\./', '..', $rendered);

        return $stuffed . ".\r\n";
    }

    private function safeMessage(Throwable $exception): string
    {
        $message = trim((string) preg_replace('/[\r\n\0]+/', ' ', $exception->getMessage()));
        if ($message === '') {
            $message = (new ReflectionClass($exception))->getShortName();
        }

        return strlen($message) > 200 ? substr($message, 0, 197) . '...' : $message;
    }
}

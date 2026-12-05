<?php
declare(strict_types=1);

/**
 * Scripted IMAP socket. Frames are arrays of ['line' => '...', 'literal' => ?string].
 * A "{TAG}" placeholder is replaced with the tag of the most recent command and
 * a closing ")" is emitted automatically after a literal.
 */
final class ScriptedImapSocket implements MailSocket
{
    /** @var list<string> */
    public array $written = [];

    /** @var list<array{line:string,literal?:?string,remainder?:string}> */
    private array $frames;

    private ?string $pendingLiteral = null;

    private string $pendingRemainder = ')';

    private string $remainder = '';

    private bool $remainderPending = false;

    private string $tag = 'A0001';

    private bool $closed = false;

    /** @param list<array{line:string,literal?:?string,remainder?:string}> $frames */
    public function __construct(array $frames)
    {
        $this->frames = $frames;
    }

    public function readLine(): string|false
    {
        if ($this->remainderPending || $this->remainder !== '') {
            $remainder = $this->remainder;
            $this->remainder = '';
            $this->remainderPending = false;

            return $remainder;
        }

        if ($this->frames === []) {
            return false;
        }

        $frame = array_shift($this->frames);
        $this->pendingLiteral = $frame['literal'] ?? null;
        $this->pendingRemainder = $frame['remainder'] ?? ')';

        return str_replace('{TAG}', $this->tag, (string) $frame['line']);
    }

    public function readBytes(int $length): string|false
    {
        $literal = $this->pendingLiteral;
        $this->pendingLiteral = null;
        if ($literal === null) {
            return false;
        }
        $this->remainder = $this->pendingRemainder;
        $this->remainderPending = true;

        return strlen($literal) >= $length ? substr($literal, 0, $length) : $literal;
    }

    public function write(string $data): bool
    {
        $this->written[] = $data;
        // Only command lines change the current tag; continuation payloads
        // (base64 credentials) must not be mistaken for a tag.
        if (preg_match('/^(A\d{4,})\s/', $data, $match) === 1) {
            $this->tag = $match[1];
        }

        return true;
    }

    public function enableCrypto(): bool
    {
        return true;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function timedOut(): bool
    {
        return false;
    }

    public function lastWritten(): string
    {
        return $this->written === [] ? '' : (string) end($this->written);
    }
}

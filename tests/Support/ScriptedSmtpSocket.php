<?php
declare(strict_types=1);

/** Scripted SMTP socket: replays canned server lines and records client writes. */
final class ScriptedSmtpSocket implements MailSocket
{
    /** @var list<string> */
    public array $written = [];

    /** @var list<string> */
    private array $lines;

    private bool $closed = false;

    /** @param list<string> $lines */
    public function __construct(array $lines)
    {
        $this->lines = $lines;
    }

    public function readLine(): string|false
    {
        return $this->lines === [] ? false : (string) array_shift($this->lines);
    }

    public function readBytes(int $length): string|false
    {
        return str_repeat(' ', max(0, $length));
    }

    public function write(string $data): bool
    {
        $this->written[] = $data;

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

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** Returns the DATA payload (everything written after the DATA command). */
    public function dataPayload(): string
    {
        $payload = '';
        $capturing = false;
        foreach ($this->written as $chunk) {
            if ($capturing) {
                if ($chunk === "QUIT\r\n") {
                    break;
                }
                $payload .= $chunk;
                continue;
            }
            if ($chunk === "DATA\r\n") {
                $capturing = true;
            }
        }

        return $payload;
    }
}

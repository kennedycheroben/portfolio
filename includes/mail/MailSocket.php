<?php
declare(strict_types=1);

/**
 * Minimal socket abstraction shared by the SMTP and IMAP clients. Tests use a
 * scripted implementation so no network connection is required.
 */
interface MailSocket
{
    /** Reads one line without the trailing CRLF; false on EOF or timeout. */
    public function readLine(): string|false;

    /** Reads exactly $length bytes; false on EOF or timeout. */
    public function readBytes(int $length): string|false;

    public function write(string $data): bool;

    /** Upgrades the current plain socket using STARTTLS. */
    public function enableCrypto(): bool;

    public function close(): void;

    public function timedOut(): bool;
}

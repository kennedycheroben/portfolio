<?php
declare(strict_types=1);

final class StreamMailSocket implements MailSocket
{
    /** @var resource */
    private $stream;

    /** @param resource $stream */
    private function __construct($stream)
    {
        $this->stream = $stream;
    }

    /**
     * Opens a TLS or plain TCP connection with peer verification enabled.
     * Certificate verification is never disabled here.
     */
    public static function connect(string $host, int $port, string $encryption, int $timeoutSeconds): self
    {
        $scheme = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
        $host = trim($host, " \t[]");
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'SNI_enabled' => true,
                'peer_name' => $host,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            $scheme . $host . ':' . $port,
            $errno,
            $errstr,
            max(5, $timeoutSeconds),
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (!is_resource($stream)) {
            $reason = trim((string) $errstr) !== '' ? trim((string) $errstr) : 'connection refused or unreachable';
            throw new MailException('Unable to connect to ' . $host . ':' . $port . ' (' . $reason . ').');
        }

        stream_set_timeout($stream, max(5, $timeoutSeconds));

        return new self($stream);
    }

    public function readLine(): string|false
    {
        $line = fgets($this->stream, 8192);
        if ($line === false) {
            return false;
        }

        return rtrim($line, "\r\n");
    }

    public function readBytes(int $length): string|false
    {
        if ($length < 1) {
            return '';
        }

        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($this->stream, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                return false;
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    public function write(string $data): bool
    {
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            $chunk = @fwrite($this->stream, substr($data, $written));
            if ($chunk === false || $chunk === 0) {
                return false;
            }
            $written += $chunk;
        }

        return true;
    }

    public function enableCrypto(): bool
    {
        return @stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) === true;
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            @fclose($this->stream);
        }
    }

    public function timedOut(): bool
    {
        $meta = stream_get_meta_data($this->stream);

        return !empty($meta['timed_out']);
    }
}

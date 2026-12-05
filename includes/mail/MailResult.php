<?php
declare(strict_types=1);

final class MailResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?int $code = null,
        public readonly string $error = '',
    ) {
    }

    public static function success(?int $code = null): self
    {
        return new self(true, $code, '');
    }

    public static function failure(string $error, ?int $code = null): self
    {
        return new self(false, $code, $error);
    }
}

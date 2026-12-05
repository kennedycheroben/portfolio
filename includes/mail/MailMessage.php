<?php
declare(strict_types=1);

/**
 * Plain-text email value object that renders RFC 5322 safe headers.
 *
 * Display names are never HTML encoded (the previous implementation did this),
 * header values reject CRLF injection, subjects are RFC 2047 encoded and all
 * threading headers are supported.
 */
final class MailMessage
{
    public readonly string $fromEmail;
    public readonly string $fromName;
    public readonly string $toEmail;
    public readonly string $subject;
    public readonly string $bodyText;
    public readonly ?string $replyTo;
    public readonly string $messageId;
    public readonly ?string $inReplyTo;
    /** @var list<string> */
    public readonly array $references;
    public readonly DateTimeImmutable $date;

    /**
     * @param list<string> $references
     */
    public function __construct(
        string $fromEmail,
        string $fromName,
        string $toEmail,
        string $subject,
        string $bodyText,
        ?string $replyTo = null,
        ?string $messageId = null,
        ?string $inReplyTo = null,
        array $references = [],
        ?DateTimeImmutable $date = null,
    ) {
        $this->fromEmail = self::assertEmail($fromEmail, 'sender');
        $this->toEmail = self::assertEmail($toEmail, 'recipient');
        $this->replyTo = $replyTo !== null && $replyTo !== '' ? self::assertEmail($replyTo, 'reply-to') : null;
        $this->fromName = self::assertHeaderSafe($fromName, 'display name');
        $this->subject = self::assertHeaderSafe(self::limit(self::assertHeaderSafe($subject, 'subject'), 900), 'subject');
        $this->bodyText = $bodyText;
        $this->messageId = $messageId !== null && $messageId !== '' ? self::normalizeMessageId($messageId) : self::generateMessageId($this->fromEmail);
        $this->inReplyTo = $inReplyTo !== null && $inReplyTo !== '' ? self::normalizeMessageId(self::assertHeaderSafe($inReplyTo, 'in-reply-to')) : null;

        $cleanReferences = [];
        foreach ($references as $reference) {
            $reference = trim(self::assertHeaderSafe((string) $reference, 'references'));
            if ($reference !== '') {
                $cleanReferences[] = self::normalizeMessageId($reference);
            }
        }
        $this->references = array_values(array_unique($cleanReferences));
        $this->date = $date ?? new DateTimeImmutable();
    }

    public static function generateMessageId(string $email): string
    {
        $domain = 'localhost';
        $at = strrpos($email, '@');
        if ($at !== false) {
            $candidate = strtolower(substr($email, $at + 1));
            if (preg_match('/^[a-z0-9.-]+$/', $candidate)) {
                $domain = $candidate;
            }
        }

        return '<' . bin2hex(random_bytes(16)) . '.' . dechex(time()) . '@' . $domain . '>';
    }

    public static function normalizeMessageId(string $value): string
    {
        $value = trim(preg_replace('/\s+/', '', $value) ?? '');
        if ($value === '') {
            return '';
        }
        if (!str_starts_with($value, '<')) {
            $value = '<' . $value;
        }
        if (!str_ends_with($value, '>')) {
            $value .= '>';
        }

        return $value;
    }

    /** Adds a single "Re:" prefix unless the subject is already a reply. */
    public static function replySubject(string $subject): string
    {
        $subject = trim($subject);

        return preg_match('/^\s*(re|aw|sv)\s*:/i', $subject) === 1 ? $subject : 'Re: ' . $subject;
    }

    /** Canonical form used for constrained thread matching (never used alone). */
    public static function normalizeSubject(string $subject): string
    {
        $subject = self::decodeHeader($subject);
        $previous = null;
        while ($previous !== $subject) {
            $previous = $subject;
            $subject = (string) preg_replace('/^\s*(re|fw|fwd|aw|sv|antw)\s*(\[\d+\])?\s*:\s*/i', '', $subject);
        }

        $subject = (string) preg_replace('/\s+/u', ' ', $subject);

        return function_exists('mb_strtolower') ? mb_strtolower(trim($subject), 'UTF-8') : strtolower(trim($subject));
    }

    public function render(): string
    {
        $headers = [
            'From: ' . self::formatAddress($this->fromName, $this->fromEmail),
            'To: ' . $this->toEmail,
            'Subject: ' . self::encodeHeaderText($this->subject),
            'Date: ' . $this->date->format('D, d M Y H:i:s O'),
            'Message-ID: ' . $this->messageId,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
        ];

        if ($this->replyTo !== null) {
            $headers[] = 'Reply-To: ' . $this->replyTo;
        }
        if ($this->inReplyTo !== null) {
            $headers[] = 'In-Reply-To: ' . $this->inReplyTo;
        }
        if ($this->references !== []) {
            $headers[] = self::foldHeader('References', $this->references);
        }

        return implode("\r\n", $headers) . "\r\n\r\n" . quoted_printable_encode(self::normalizeBody($this->bodyText));
    }

    private static function assertEmail(string $value, string $label): string
    {
        $value = trim(self::assertHeaderSafe($value, $label));
        if ($value === '' || preg_match('/[\s,;<>]/', $value) === 1 || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invalid email address for ' . $label . '.');
        }

        return $value;
    }

    private static function assertHeaderSafe(string $value, string $label): string
    {
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw new InvalidArgumentException('Header injection detected in ' . $label . '.');
        }

        return $value;
    }

    private static function formatAddress(string $name, string $email): string
    {
        $name = trim($name);
        if ($name === '') {
            return $email;
        }
        if (preg_match('/[^\x20-\x7E]/', $name) === 1) {
            return self::encodeHeaderText($name) . ' <' . $email . '>';
        }
        if (preg_match('/[()<>\[\]:;@\\\\,."]/', $name) === 1) {
            return '"' . addcslashes($name, '"\\') . '" <' . $email . '>';
        }

        return $name . ' <' . $email . '>';
    }

    private static function encodeHeaderText(string $value): string
    {
        if (preg_match('/[^\x20-\x7E]/', $value) !== 1) {
            return $value;
        }

        // Split on UTF-8 character boundaries so every encoded-word decodes to
        // valid UTF-8. 36 raw bytes become 48 base64 characters, keeping each
        // encoded-word safely below the RFC 2047 75-character limit.
        $words = [];
        for ($offset = 0, $length = strlen($value); $offset < $length;) {
            $chunk = function_exists('mb_strcut')
                ? mb_strcut($value, $offset, 36, 'UTF-8')
                : substr($value, $offset, 36);
            if ($chunk === '') {
                $chunk = substr($value, $offset, 1);
            }
            $offset += strlen($chunk);
            $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
        }

        return $words === [] ? '' : implode("\r\n ", $words);
    }

    /**
     * @param list<string> $values
     */
    private static function foldHeader(string $name, array $values): string
    {
        $lines = [];
        $current = $name . ':';
        foreach ($values as $value) {
            if (strlen($current) + 1 + strlen($value) > 76 && $current !== $name . ':') {
                $lines[] = $current;
                $current = ' ' . $value;
            } else {
                $current .= ' ' . $value;
            }
        }
        $lines[] = $current;

        return implode("\r\n", $lines);
    }

    private static function normalizeBody(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = (string) preg_replace("/\n{4,}/", "\n\n\n", $body);

        return str_replace("\n", "\r\n", rtrim($body)) . "\r\n";
    }

    private static function limit(string $value, int $max): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $max, 'UTF-8');
        }

        return substr($value, 0, $max);
    }

    private static function decodeHeader(string $value): string
    {
        if (!str_contains($value, '=?')) {
            return $value;
        }
        if (function_exists('iconv_mime_decode')) {
            $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if (is_string($decoded) && $decoded !== '') {
                return $decoded;
            }
        }
        if (function_exists('mb_decode_mimeheader')) {
            return mb_decode_mimeheader($value);
        }

        return $value;
    }
}

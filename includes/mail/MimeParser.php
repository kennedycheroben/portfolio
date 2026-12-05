<?php
declare(strict_types=1);

/**
 * Conservative MIME parser for inbound mail.
 *
 * Prefers text/plain, decodes quoted-printable/base64, converts common
 * charsets to UTF-8 and degrades HTML-only messages to safe plain text. The
 * original HTML is never stored or rendered.
 */
final class MimeParser implements MessageParser
{
    public function __construct(
        private readonly int $maxBytes = 262144,
        private readonly int $maxBodyChars = 20000,
    ) {
    }

    /**
     * @return array{
     *   message_id:string, in_reply_to:string, references:list<string>, subject:string,
     *   from_name:string, from_email:string, to_emails:list<string>, cc_emails:list<string>,
     *   delivered_to:string, date:?int, body_text:string, body_truncated:bool, html_converted:bool
     * }
     */
    public function parse(string $raw): array
    {
        $truncated = false;
        if (strlen($raw) > $this->maxBytes) {
            $raw = substr($raw, 0, $this->maxBytes);
            $truncated = true;
        }

        [$headerBlock, $body] = $this->splitHeaderBody($raw);
        $headers = $this->parseHeaderBlock($headerBlock);
        $extracted = $this->extractText($headers, $body);

        $bodyText = $extracted['plain'] ?? '';
        $converted = false;
        if (trim($bodyText) === '' && ($extracted['html'] ?? '') !== '') {
            $bodyText = $this->htmlToText((string) $extracted['html']);
            $converted = true;
        }

        $bodyText = $this->normalizeText($bodyText);
        if (function_exists('mb_strlen') ? mb_strlen($bodyText, 'UTF-8') > $this->maxBodyChars : strlen($bodyText) > $this->maxBodyChars) {
            $bodyText = function_exists('mb_substr')
                ? mb_substr($bodyText, 0, $this->maxBodyChars, 'UTF-8') . "\n…"
                : substr($bodyText, 0, $this->maxBodyChars) . "\n...";
            $truncated = true;
        }

        $from = $this->parseAddressList($this->first($headers, 'from') ?? '');
        $fromEmail = $from[0]['email'] ?? '';
        $fromName = $from[0]['name'] ?? '';
        if ($fromEmail === '') {
            $fromEmail = $this->firstEmail($this->first($headers, 'from') ?? '');
        }

        $toEmails = array_values(array_filter(array_map(
            static fn (array $address): string => $address['email'],
            $this->parseAddressList($this->first($headers, 'to') ?? '')
        )));
        $ccEmails = array_values(array_filter(array_map(
            static fn (array $address): string => $address['email'],
            $this->parseAddressList($this->first($headers, 'cc') ?? '')
        )));
        $deliveredTo = $this->firstEmail($this->first($headers, 'delivered-to') ?? '');

        $references = [];
        foreach (preg_split('/\s+/', $this->first($headers, 'references') ?? '') ?: [] as $reference) {
            $reference = trim($reference);
            if ($reference !== '' && str_contains($reference, '@')) {
                $references[] = MailMessage::normalizeMessageId($reference);
            }
        }

        $dateRaw = $this->first($headers, 'date') ?? '';
        $timestamp = $dateRaw !== '' ? strtotime($dateRaw) : false;

        return [
            'message_id' => $this->firstMessageId($headers),
            'in_reply_to' => $this->firstMessageIdValue($this->first($headers, 'in-reply-to') ?? ''),
            'references' => array_values(array_unique($references)),
            'subject' => $this->truncate($this->decodeHeaderValue($this->first($headers, 'subject') ?? ''), 500),
            'from_name' => $this->truncate($this->decodeHeaderValue($fromName), 200),
            'from_email' => $this->truncate(strtolower($fromEmail), 254),
            'to_emails' => array_values(array_unique(array_map(static fn (string $email): string => strtolower($email), $toEmails))),
            'cc_emails' => array_values(array_unique(array_map(static fn (string $email): string => strtolower($email), $ccEmails))),
            'delivered_to' => strtolower($deliveredTo),
            'date' => is_int($timestamp) ? $timestamp : null,
            'body_text' => $bodyText,
            'body_truncated' => $truncated,
            'html_converted' => $converted,
        ];
    }

    /** @return array{0:string,1:string} */
    private function splitHeaderBody(string $raw): array
    {
        $position = strpos($raw, "\r\n\r\n");
        if ($position !== false) {
            return [substr($raw, 0, $position), substr($raw, $position + 4)];
        }
        $position = strpos($raw, "\n\n");
        if ($position !== false) {
            return [substr($raw, 0, $position), substr($raw, $position + 2)];
        }

        return [$raw, ''];
    }

    /** @return array<string, list<string>> */
    private function parseHeaderBlock(string $block): array
    {
        $headers = [];
        $current = null;
        foreach (preg_split('/\r?\n/', $block) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            if (preg_match('/^[ \t]/', $line) === 1 && $current !== null && $headers[$current] !== []) {
                $index = count($headers[$current]) - 1;
                $headers[$current][$index] .= ' ' . trim($line);
                continue;
            }
            if (!str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower(trim($name));
            if (preg_match('/^[a-z0-9-]+$/', $name) !== 1) {
                continue;
            }
            $headers[$name][] = trim($value);
            $current = $name;
        }

        return $headers;
    }

    /**
     * @param array<string, list<string>> $headers
     * @return array{plain:?string, html:?string}
     */
    private function extractText(array $headers, string $body, int $depth = 0): array
    {
        $contentType = $this->first($headers, 'content-type') ?? 'text/plain; charset=us-ascii';
        [$type, $params] = $this->parseContentType($contentType);

        // Attachments are never body text, even when their media type is
        // text/plain. The admin UI only displays the conversation body.
        $disposition = strtolower(trim($this->first($headers, 'content-disposition') ?? ''));
        if (preg_match('/^attachment\b/i', $disposition) === 1 || $type === 'message/rfc822') {
            return ['plain' => null, 'html' => null];
        }

        if (str_starts_with($type, 'multipart/')) {
            $boundary = $params['boundary'] ?? '';
            if ($boundary === '' || $depth > 5) {
                return ['plain' => '', 'html' => ''];
            }

            $plain = null;
            $html = null;
            foreach ($this->splitParts($body, $boundary) as $part) {
                [$partHeaders, $partBody] = $this->splitHeaderBody($part);
                $parsed = $this->extractText($this->parseHeaderBlock($partHeaders), $partBody, $depth + 1);
                if ($plain === null && trim((string) $parsed['plain']) !== '') {
                    $plain = $parsed['plain'];
                }
                if ($html === null && trim((string) $parsed['html']) !== '') {
                    $html = $parsed['html'];
                }
                if (str_starts_with($type, 'multipart/alternative') && $plain !== null) {
                    // Keep scanning only for an HTML fallback.
                }
            }

            return ['plain' => $plain, 'html' => $html];
        }

        $decoded = $this->decodeBody($body, $this->first($headers, 'content-transfer-encoding') ?? '7bit');
        $decoded = $this->toUtf8($decoded, $params['charset'] ?? 'utf-8');
        if ($type === 'text/html') {
            return ['plain' => null, 'html' => $decoded];
        }

        return ['plain' => $decoded, 'html' => null];
    }

    /** @return list<string> */
    private function splitParts(string $body, string $boundary): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $body);
        $chunks = explode("\n--" . $boundary, "\n" . $normalized);
        array_shift($chunks);

        $parts = [];
        foreach ($chunks as $chunk) {
            if (str_starts_with($chunk, '--')) {
                break;
            }
            $chunk = (string) preg_replace('/^[ \t]*\n/', '', $chunk, 1);
            if (trim($chunk) === '') {
                continue;
            }
            $parts[] = $chunk;
        }

        return $parts;
    }

    /** @return array{0:string,1:array<string,string>} */
    private function parseContentType(string $value): array
    {
        $segments = explode(';', $value);
        $type = strtolower(trim(array_shift($segments) ?? 'text/plain'));
        $params = [];
        foreach ($segments as $segment) {
            if (!str_contains($segment, '=')) {
                continue;
            }
            [$name, $paramValue] = explode('=', $segment, 2);
            $name = strtolower(trim($name));
            $paramValue = trim($paramValue);
            if (strlen($paramValue) >= 2 && $paramValue[0] === '"' && str_ends_with($paramValue, '"')) {
                $paramValue = substr($paramValue, 1, -1);
            }
            $params[$name] = $paramValue;
        }

        return [$type, $params];
    }

    private function decodeBody(string $body, string $encoding): string
    {
        return match (strtolower(trim($encoding))) {
            'base64' => (string) (base64_decode((string) preg_replace('/\s+/', '', $body), true) ?: ''),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }

    private function toUtf8(string $text, string $charset): string
    {
        $charset = strtolower(trim($charset));
        if ($charset === '' || in_array($charset, ['utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
            return $text;
        }

        if (function_exists('mb_convert_encoding') && function_exists('mb_list_encodings')) {
            $known = array_map('strtolower', mb_list_encodings());
            if (in_array($charset, $known, true)) {
                return mb_convert_encoding($text, 'UTF-8', $charset);
            }
        }

        $converted = @iconv($charset, 'UTF-8//IGNORE', $text);

        return is_string($converted) ? $converted : $text;
    }

    private function htmlToText(string $html): string
    {
        $text = (string) preg_replace('/<(script|style|head)\b[^>]*>.*?<\/\1>/is', '', $html);
        $text = (string) preg_replace('/<br\s*\/?>/i', "\n", $text);
        $text = (string) preg_replace('/<\/(p|div|tr|li|h[1-6]|blockquote)>/i', "\n", $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);

        return $text;
    }

    private function normalizeText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    /** @param array<string, list<string>> $headers */
    private function firstMessageId(array $headers): string
    {
        return $this->firstMessageIdValue($this->first($headers, 'message-id') ?? '');
    }

    private function firstMessageIdValue(string $value): string
    {
        if (preg_match('/<[^<>]+>/', $value, $match) === 1) {
            return MailMessage::normalizeMessageId($match[0]);
        }

        return '';
    }

    /**
     * @param array<string, list<string>> $headers
     */
    private function first(array $headers, string $name): ?string
    {
        return $headers[$name][0] ?? null;
    }

    /**
     * @return list<array{name:string,email:string}>
     */
    private function parseAddressList(string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            return [];
        }

        $addresses = [];
        foreach ($this->splitAddressList($value) as $candidate) {
            $candidate = trim($candidate, " \t");
            if ($candidate === '') {
                continue;
            }

            $name = '';
            $email = $candidate;
            if (preg_match('/^(.*?)<([^<>]+)>/s', $candidate, $match) === 1) {
                $name = trim($match[1], " \t\"'");
                $email = trim($match[2]);
            }
            $email = strtolower(trim($email, " \t<>\"'"));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $addresses[] = ['name' => $this->truncate($this->decodeHeaderValue($name), 200), 'email' => $email];
            }
        }

        return $addresses;
    }

    /** @return list<string> */
    private function splitAddressList(string $value): array
    {
        $parts = [];
        $current = '';
        $quote = false;
        $angle = 0;
        $length = strlen($value);
        for ($index = 0; $index < $length; $index++) {
            $character = $value[$index];
            if ($character === '"' && ($index === 0 || $value[$index - 1] !== '\\')) {
                $quote = !$quote;
            } elseif (!$quote && $character === '<') {
                $angle++;
            } elseif (!$quote && $character === '>' && $angle > 0) {
                $angle--;
            } elseif (!$quote && $angle === 0 && $character === ',') {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $character;
        }
        $parts[] = $current;

        return $parts;
    }

    private function firstEmail(string $value): string
    {
        $addresses = $this->parseAddressList($value);
        if ($addresses !== []) {
            return $addresses[0]['email'];
        }
        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $value, $match) === 1) {
            return strtolower($match[0]);
        }

        return '';
    }

    private function decodeHeaderValue(string $value): string
    {
        $value = trim($value);
        if ($value === '' || !str_contains($value, '=?')) {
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

    private function truncate(string $value, int $limit): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $limit, 'UTF-8');
        }

        return substr($value, 0, $limit);
    }
}

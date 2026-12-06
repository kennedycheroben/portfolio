<?php
declare(strict_types=1);

/**
 * Safe rendering helpers for imported and composed email. Message bodies are
 * always treated as untrusted plain text; HTML is never rendered.
 */
final class MailView
{
    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Escaped, newline-preserving body for the admin dashboard. */
    public static function body(string $body): string
    {
        return self::fullBody(self::normalize($body));
    }

    /** Escaped, newline-preserving original enquiry without the preview safety cap. */
    public static function fullBody(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);

        return nl2br(self::escape($body), false);
    }

    /** Short single-line preview, escaped and length limited. */
    public static function preview(string $body, int $limit = 160): string
    {
        $text = (string) preg_replace('/\s+/u', ' ', self::normalize($body));
        if (function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') > $limit : strlen($text) > $limit) {
            $text = function_exists('mb_substr') ? mb_substr($text, 0, max(0, $limit - 1), 'UTF-8') . '…' : substr($text, 0, max(0, $limit - 3)) . '...';
        }

        return self::escape($text);
    }

    private static function normalize(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);

        // Cap pathological bodies before rendering; lengths are already
        // bounded at import time, this is defence in depth.
        if (strlen($body) > 40000) {
            $body = substr($body, 0, 40000) . "\n…";
        }

        return $body;
    }
}

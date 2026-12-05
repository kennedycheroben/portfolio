<?php
declare(strict_types=1);

/** Parses one raw RFC 822 message into the normalized sync fields. */
interface MessageParser
{
    /**
     * @return array{
     *   message_id:string, in_reply_to:string, references:list<string>, subject:string,
     *   from_name:string, from_email:string, to_emails:list<string>, cc_emails:list<string>,
     *   delivered_to:string, date:?int, body_text:string, body_truncated:bool, html_converted:bool
     * }
     */
    public function parse(string $raw): array;
}

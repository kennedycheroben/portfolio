<?php
declare(strict_types=1);

namespace Portfolio\Tests;

use MimeParser;
use PHPUnit\Framework\TestCase;

final class MimeParserTest extends TestCase
{
    public function testPlainTextMessageIsParsed(): void
    {
        $parsed = (new MimeParser())->parse(\portfolio_test_message(['body' => "Thanks, Tuesday works.\n"]));

        $this->assertSame('<reply-1@example.com>', $parsed['message_id']);
        $this->assertSame('client@example.com', $parsed['from_email']);
        $this->assertSame('Ada Client', $parsed['from_name']);
        $this->assertSame('Re: Portfolio enquiry: Responsive website', $parsed['subject']);
        $this->assertSame('contact@kennedycheroben.co.ke', $parsed['to_emails'][0]);
        $this->assertStringContainsString('Tuesday works.', $parsed['body_text']);
        $this->assertFalse($parsed['html_converted']);
    }

    public function testQuotedPrintableWithLatin1CharsetIsConvertedToUtf8(): void
    {
        $raw = \portfolio_test_message([
            'headers' => [
                'Content-Type' => 'text/plain; charset=ISO-8859-1',
                'Content-Transfer-Encoding' => 'quoted-printable',
            ],
            'body' => "Caf=E9 au lait\n",
        ]);

        $parsed = (new MimeParser())->parse($raw);

        $this->assertStringContainsString('Café au lait', $parsed['body_text']);
    }

    public function testBase64HtmlOnlyMessageIsReducedToSafePlainText(): void
    {
        $html = '<html><head><style>p{color:red}</style></head><body><p>Hello <b>world</b></p><script>alert(1)</script></body></html>';
        $raw = \portfolio_test_message([
            'headers' => [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Content-Transfer-Encoding' => 'base64',
            ],
            'body' => chunk_split(base64_encode($html)),
        ]);

        $parsed = (new MimeParser())->parse($raw);

        $this->assertStringContainsString('Hello world', $parsed['body_text']);
        $this->assertStringNotContainsString('alert(1)', $parsed['body_text']);
        $this->assertStringNotContainsString('<script', $parsed['body_text']);
        $this->assertTrue($parsed['html_converted']);
    }

    public function testMultipartAlternativePrefersPlainText(): void
    {
        $boundary = 'boundary-123';
        $raw = \portfolio_test_message([
            'headers' => ['Content-Type' => 'multipart/alternative; boundary="' . $boundary . '"'],
            'body' => "--{$boundary}\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
                . "Plain version\r\n"
                . "--{$boundary}\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n\r\n"
                . "<p>HTML version</p>\r\n"
                . "--{$boundary}--\r\n",
        ]);

        $parsed = (new MimeParser())->parse($raw);

        $this->assertStringContainsString('Plain version', $parsed['body_text']);
        $this->assertStringNotContainsString('HTML version', $parsed['body_text']);
    }

    public function testTextAttachmentIsNotUsedAsTheMessageBody(): void
    {
        $boundary = 'mixed-boundary';
        $raw = \portfolio_test_message([
            'headers' => ['Content-Type' => 'multipart/mixed; boundary="' . $boundary . '"'],
            'body' => "--{$boundary}\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
                . "Actual message body\r\n"
                . "--{$boundary}\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Disposition: attachment; filename=\"notes.txt\"\r\n\r\n"
                . "ATTACHMENT-MARKER\r\n"
                . "--{$boundary}--\r\n",
        ]);

        $parsed = (new MimeParser())->parse($raw);

        $this->assertStringContainsString('Actual message body', $parsed['body_text']);
        $this->assertStringNotContainsString('ATTACHMENT-MARKER', $parsed['body_text']);
    }

    public function testTextAttachmentOnlyMessageHasNoBody(): void
    {
        $raw = \portfolio_test_message([
            'headers' => [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="notes.txt"',
            ],
            'body' => "ATTACHMENT-MARKER\r\n",
        ]);

        $parsed = (new MimeParser())->parse($raw);

        $this->assertSame('', $parsed['body_text']);
    }

    public function testReferencesAndInReplyToAreExtracted(): void
    {
        $raw = \portfolio_test_message([
            'headers' => [
                'References' => '<root@kennedycheroben.co.ke> <parent@kennedycheroben.co.ke>',
                'In-Reply-To' => '<parent@kennedycheroben.co.ke>',
            ],
        ]);

        $parsed = (new MimeParser())->parse($raw);

        $this->assertSame('<parent@kennedycheroben.co.ke>', $parsed['in_reply_to']);
        $this->assertSame([
            '<root@kennedycheroben.co.ke>',
            '<parent@kennedycheroben.co.ke>',
        ], $parsed['references']);
    }

    public function testEncodedSubjectIsDecoded(): void
    {
        $raw = \portfolio_test_message([
            'headers' => ['Subject' => '=?UTF-8?B?UsOpcG9uc2Ugw6Agdm90cmUgZGVtYW5kZQ==?='],
        ]);

        $parsed = (new MimeParser())->parse($raw);

        $this->assertSame('Réponse à votre demande', $parsed['subject']);
    }

    public function testFoldedHeadersAreUnfolded(): void
    {
        $raw = \portfolio_test_message([
            'headers' => ['Subject' => "A long subject that\r\n continues on the next line"],
        ]);

        $parsed = (new MimeParser())->parse($raw);

        $this->assertStringContainsString('continues on the next line', $parsed['subject']);
    }

    public function testOversizedBodyIsTruncated(): void
    {
        $parser = new MimeParser(262144, 50);
        $parsed = $parser->parse(\portfolio_test_message(['body' => str_repeat('x', 500) . "\n"]));

        $this->assertLessThanOrEqual(60, strlen($parsed['body_text']));
        $this->assertTrue($parsed['body_truncated']);
    }
}

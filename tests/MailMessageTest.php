<?php
declare(strict_types=1);

namespace Portfolio\Tests;

use InvalidArgumentException;
use MailMessage;
use PHPUnit\Framework\TestCase;

final class MailMessageTest extends TestCase
{
    public function testNotificationUsesAuthenticatedSenderAndVisitorReplyTo(): void
    {
        $message = new MailMessage(
            'contact@kennedycheroben.co.ke',
            'Kennedy Cheroben Portfolio',
            'contact@kennedycheroben.co.ke',
            'Portfolio enquiry: Responsive website',
            "New enquiry\n\nHello",
            'visitor@example.com',
        );

        $rendered = $message->render();

        $this->assertStringContainsString('From: Kennedy Cheroben Portfolio <contact@kennedycheroben.co.ke>', $rendered);
        $this->assertStringContainsString('Reply-To: visitor@example.com', $rendered);
        $this->assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $rendered);
        $this->assertMatchesRegularExpression('/Message-ID: <[a-f0-9]{32}\.[0-9a-f]+@kennedycheroben\.co\.ke>/', $rendered);
    }

    public function testDisplayNameIsNotHtmlEncoded(): void
    {
        $message = new MailMessage(
            'contact@kennedycheroben.co.ke',
            "O'Brien & Sons",
            'client@example.com',
            'Hello',
            'Body',
        );

        $rendered = $message->render();

        $this->assertStringContainsString("From: O'Brien & Sons <contact@kennedycheroben.co.ke>", $rendered);
        $this->assertStringNotContainsString('&#039;', $rendered);
        $this->assertStringNotContainsString('&amp;', $rendered);
    }

    public function testNonAsciiSubjectAndNameUseRfc2047(): void
    {
        $message = new MailMessage(
            'contact@kennedycheroben.co.ke',
            'Kényà Cheroben',
            'client@example.com',
            'Réponse à votre demande',
            'Body',
        );

        $rendered = $message->render();

        $this->assertStringContainsString('=?UTF-8?B?', $rendered);
        $this->assertStringNotContainsString('Réponse', $rendered);
    }

    public function testHeaderInjectionIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MailMessage(
            'contact@kennedycheroben.co.ke',
            'Portfolio',
            'client@example.com',
            "Hello\r\nBcc: attacker@example.com",
            'Body',
        );
    }

    public function testThreadingHeadersAreRendered(): void
    {
        $message = new MailMessage(
            'contact@kennedycheroben.co.ke',
            'Portfolio',
            'client@example.com',
            'Re: Portfolio enquiry',
            'Reply body',
            'contact@kennedycheroben.co.ke',
            '<new@kennedycheroben.co.ke>',
            '<parent@kennedycheroben.co.ke>',
            ['<root@kennedycheroben.co.ke>', '<parent@kennedycheroben.co.ke>'],
        );

        $rendered = $message->render();

        $this->assertStringContainsString('Message-ID: <new@kennedycheroben.co.ke>', $rendered);
        $this->assertStringContainsString('In-Reply-To: <parent@kennedycheroben.co.ke>', $rendered);
        $this->assertStringContainsString('<root@kennedycheroben.co.ke>', $rendered);
        $this->assertStringContainsString('<parent@kennedycheroben.co.ke>', $rendered);
    }

    public function testInvalidRecipientIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MailMessage('contact@kennedycheroben.co.ke', 'Portfolio', 'not-an-email', 'Hello', 'Body');
    }

    /**
     * @return list<string>
     */
    private function encodedWords(string $rendered): array
    {
        preg_match('/^Subject: ((?:[^\r\n]|\r\n[ \t])*)/m', $rendered, $match);
        $value = str_replace("\r\n ", ' ', $match[1] ?? '');
        $words = [];
        foreach (explode(' ', $value) as $word) {
            if (preg_match('/^=\?UTF-8\?B\?(.*)\?=$/', $word, $encoded) === 1) {
                $words[] = (string) base64_decode($encoded[1], true);
            }
        }

        return $words;
    }

    public function testAsciiSubjectIsNotEncoded(): void
    {
        $message = new MailMessage('contact@example.com', 'Portfolio', 'client@example.com', 'Plain ASCII subject', 'Body');

        $this->assertStringContainsString('Subject: Plain ASCII subject', $message->render());
    }

    public function testAccentedAndMultibyteSubjectChunksStayValidUtf8(): void
    {
        foreach ([
            str_repeat('a', 35) . 'é',
            str_repeat('é', 80),
            'Réponse à votre demande — 日本語の件名',
        ] as $subject) {
            $rendered = (new MailMessage('contact@example.com', 'Portfolio', 'client@example.com', $subject, 'Body'))->render();
            $chunks = $this->encodedWords($rendered);

            $this->assertNotSame([], $chunks);
            foreach ($chunks as $chunk) {
                $this->assertTrue(mb_check_encoding($chunk, 'UTF-8'));
                $this->assertLessThanOrEqual(75, strlen('=?UTF-8?B?' . base64_encode($chunk) . '?='));
            }
            $this->assertSame($subject, implode('', $chunks));
        }
    }

    public function testNonAsciiBodyUsesQuotedPrintableAndRoundTrips(): void
    {
        $body = "Bonjour à tous,\nÇa va très bien.\n";
        $rendered = (new MailMessage('contact@example.com', 'Portfolio', 'client@example.com', 'Body', $body))->render();

        $this->assertStringContainsString('Content-Transfer-Encoding: quoted-printable', $rendered);
        [, $encoded] = explode("\r\n\r\n", $rendered, 2);
        $this->assertSame(str_replace("\n", "\r\n", rtrim($body)) . "\r\n", quoted_printable_decode($encoded));
    }

    public function testReplySubjectIsNotDoubled(): void
    {
        $this->assertSame('Re: Hello', MailMessage::replySubject('Hello'));
        $this->assertSame('Re: Hello', MailMessage::replySubject('Re: Hello'));
        $this->assertSame('re: Hello', MailMessage::replySubject('re: Hello'));
    }

    public function testSubjectNormalizationStripsReplyPrefixes(): void
    {
        $this->assertSame('portfolio enquiry: web', MailMessage::normalizeSubject('Re: Fwd: Portfolio   Enquiry: Web'));
    }
}

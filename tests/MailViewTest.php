<?php
declare(strict_types=1);

namespace Portfolio\Tests;

use MailView;
use PHPUnit\Framework\TestCase;

final class MailViewTest extends TestCase
{
    public function testHtmlInBodiesIsEscapedNotExecuted(): void
    {
        $rendered = MailView::body("<script>alert('x')</script>\n<img src=x onerror=alert(1)>");

        $this->assertStringNotContainsString('<script>', $rendered);
        $this->assertStringNotContainsString('<img', $rendered);
        $this->assertStringContainsString('&lt;script&gt;', $rendered);
        $this->assertStringContainsString('&lt;img', $rendered);
        $this->assertMatchesRegularExpression('/&lt;script&gt;.*<br\s*\/?>/s', $rendered);
    }

    public function testPreviewCollapsesWhitespaceAndEscapes(): void
    {
        $preview = MailView::preview("Hello   <b>there</b>\n\nfriend", 60);

        $this->assertStringContainsString('Hello', $preview);
        $this->assertStringContainsString('&lt;b&gt;there&lt;/b&gt;', $preview);
        $this->assertStringNotContainsString('<b>', $preview);
        $this->assertStringNotContainsString("\n", $preview);
    }

    public function testLongPreviewIsTruncated(): void
    {
        $preview = MailView::preview(str_repeat('a', 500), 20);

        $this->assertLessThanOrEqual(20, mb_strlen($preview, 'UTF-8'));
        $this->assertStringEndsWith('…', $preview);
    }

    public function testOriginalEnquiryBodyIsNotTruncatedAtThePreviewSafetyLimit(): void
    {
        $body = str_repeat('a', 40001) . '<script>tail marker</script>';
        $rendered = MailView::fullBody($body);

        $this->assertStringContainsString('tail marker', $rendered);
        $this->assertStringNotContainsString('<script>', $rendered);
        $this->assertStringContainsString('&lt;script&gt;', $rendered);
    }
}

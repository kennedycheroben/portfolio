<?php
declare(strict_types=1);

namespace Portfolio\Tests;

use MailConfig;
use MailMessage;
use PHPUnit\Framework\TestCase;
use ScriptedSmtpSocket;
use SmtpTransport;

final class SmtpTransportTest extends TestCase
{
    /** @param list<string> $lines */
    private function transport(?ScriptedSmtpSocket $socket, ?MailConfig $config = null): SmtpTransport
    {
        $socket ??= new ScriptedSmtpSocket([]);
        $config ??= \portfolio_test_config();

        return new SmtpTransport($config, static fn (string $host, int $port, string $encryption, int $timeout): ScriptedSmtpSocket => $socket);
    }

    private function message(): MailMessage
    {
        return new MailMessage(
            'contact@kennedycheroben.co.ke',
            'Kennedy Cheroben Portfolio',
            'client@example.com',
            'Re: Portfolio enquiry',
            "Thanks for reaching out.\n.\nlast line",
            'contact@kennedycheroben.co.ke',
            '<reply-id@kennedycheroben.co.ke>',
            '<root-id@kennedycheroben.co.ke>',
            ['<root-id@kennedycheroben.co.ke>'],
        );
    }

    /** @return list<string> */
    private function successfulConversation(): array
    {
        return [
            '220 mail.example.test ESMTP ready',
            '250-mail.example.test',
            '250-AUTH LOGIN PLAIN',
            '250 OK',
            '334 VXNlcm5hbWU6',
            '334 UGFzc3dvcmQ6',
            '235 2.7.0 Authentication successful',
            '250 2.1.0 Ok',
            '250 2.1.5 Ok',
            '354 End data with <CR><LF>.<CR><LF>',
            '250 2.0.0 Ok: queued as ABC123',
        ];
    }

    public function testSuccessfulDeliveryUsesEnvelopeSenderAndThreadingHeaders(): void
    {
        $socket = new ScriptedSmtpSocket($this->successfulConversation());
        $result = $this->transport($socket)->send($this->message());

        $this->assertTrue($result->ok);
        $this->assertSame(250, $result->code);
        $this->assertContains("MAIL FROM:<contact@kennedycheroben.co.ke>\r\n", $socket->written);
        $this->assertContains("RCPT TO:<client@example.com>\r\n", $socket->written);

        $payload = $socket->dataPayload();
        $this->assertStringContainsString('Reply-To: contact@kennedycheroben.co.ke', $payload);
        $this->assertStringContainsString('In-Reply-To: <root-id@kennedycheroben.co.ke>', $payload);
        $this->assertStringContainsString('References: <root-id@kennedycheroben.co.ke>', $payload);
        $this->assertStringContainsString("\r\n..\r\n", $payload, 'Lines starting with a dot must be stuffed.');
        $this->assertStringEndsWith(".\r\n", $payload);
        $this->assertTrue($socket->isClosed());
    }

    public function testAuthenticationFailureIsReportedNotSwallowed(): void
    {
        $lines = $this->successfulConversation();
        $lines[6] = '535 5.7.8 Authentication credentials invalid';

        $result = $this->transport(new ScriptedSmtpSocket($lines))->send($this->message());

        $this->assertFalse($result->ok);
        $this->assertSame(535, $result->code);
        $this->assertStringContainsString('535', $result->error);
    }

    public function testStartTlsIsNegotiatedOnPort587(): void
    {
        $lines = [
            '220 mail.example.test ESMTP ready',
            '250-mail.example.test',
            '250 OK',
            '220 Ready to start TLS',
            '250-mail.example.test',
            '250 OK',
            '334 VXNlcm5hbWU6',
            '334 UGFzc3dvcmQ6',
            '235 2.7.0 Authentication successful',
            '250 2.1.0 Ok',
            '250 2.1.5 Ok',
            '354 End data',
            '250 2.0.0 Ok: queued',
        ];
        $socket = new ScriptedSmtpSocket($lines);
        $config = \portfolio_test_config(['smtpPort' => 587, 'smtpEncryption' => 'tls']);

        $result = $this->transport($socket, $config)->send($this->message());

        $this->assertTrue($result->ok);
        $this->assertContains("STARTTLS\r\n", $socket->written);
    }

    public function testMissingCredentialsFailBeforeConnecting(): void
    {
        $config = \portfolio_test_config(['smtpPassword' => '']);
        $socket = new ScriptedSmtpSocket([]);

        $result = $this->transport($socket, $config)->send($this->message());

        $this->assertFalse($result->ok);
        $this->assertSame([], $socket->written);
    }

    public function testConnectionFailureReturnsError(): void
    {
        $config = \portfolio_test_config();
        $transport = new SmtpTransport($config, static function (): ScriptedSmtpSocket {
            throw new \MailException('Unable to connect to mail.example.test:465 (simulated).');
        });

        $result = $transport->send($this->message());

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('simulated', $result->error);
    }
}

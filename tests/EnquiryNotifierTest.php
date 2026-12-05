<?php
declare(strict_types=1);

namespace Portfolio\Tests;

use EnquiryNotifier;
use MailStore;
use PHPUnit\Framework\TestCase;
use ScriptedSmtpSocket;
use SmtpTransport;

final class EnquiryNotifierTest extends TestCase
{
    public function testNotificationIsSentWithVisitorReplyToAndRootMessageIdStored(): void
    {
        $pdo = \portfolio_test_pdo();
        $contactId = \portfolio_test_contact($pdo);
        $store = new MailStore($pdo);

        $socket = new ScriptedSmtpSocket([
            '220 mail.example.test ESMTP ready',
            '250 mail.example.test',
            '334 VXNlcm5hbWU6',
            '334 UGFzc3dvcmQ6',
            '235 Authenticated',
            '250 Ok',
            '250 Ok',
            '354 End data',
            '250 Queued',
        ]);

        $config = \portfolio_test_config();
        $notifier = new EnquiryNotifier($config, $store, new SmtpTransport(
            $config,
            static fn (): ScriptedSmtpSocket => $socket,
        ));

        $outcome = $notifier->notify(
            $contactId,
            'Ada Client',
            'client@example.com',
            'Responsive website',
            "Hello, I need a portfolio site.\nThanks.",
        );

        $this->assertTrue($outcome['sent']);
        $row = $store->contact($contactId);
        $this->assertSame($outcome['message_id'], $row['root_message_id']);

        $payload = $socket->dataPayload();
        $this->assertStringContainsString('Reply-To: client@example.com', $payload);
        $this->assertStringContainsString('To: contact@kennedycheroben.co.ke', $payload);
        $this->assertStringContainsString('Subject: Portfolio enquiry: Responsive website', $payload);
        $this->assertStringContainsString('Reply email: client@example.com', $payload);
        $this->assertStringContainsString('Hello, I need a portfolio site.', $payload);
        $this->assertStringNotContainsString('test-only-password', $payload);
    }

    public function testDeliveredNotificationIsNotReportedAsFailedWhenRootMessageIdCannotBeStored(): void
    {
        // Simulates a database where migration 007 has not added root_message_id.
        $pdo = new \PDO('sqlite::memory:', null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('CREATE TABLE contacts (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT, subject TEXT, message TEXT)');
        $pdo->exec("INSERT INTO contacts (name, email, subject, message) VALUES ('Ada', 'client@example.com', 'Web', 'Message')");
        $contactId = (int) $pdo->lastInsertId();
        $store = new MailStore($pdo);

        $socket = new ScriptedSmtpSocket([
            '220 mail.example.test ESMTP ready',
            '250 mail.example.test',
            '334 VXNlcm5hbWU6',
            '334 UGFzc3dvcmQ6',
            '235 Authenticated',
            '250 Ok',
            '250 Ok',
            '354 End data',
            '250 Queued',
        ]);
        $config = \portfolio_test_config();
        $previousLog = ini_set('error_log', sys_get_temp_dir() . '/portfolio-enquiry-test.log');

        try {
            $outcome = (new EnquiryNotifier($config, $store, new SmtpTransport(
                $config,
                static fn (): ScriptedSmtpSocket => $socket,
            )))->notify($contactId, 'Ada', 'client@example.com', 'Web', 'Message');
        } finally {
            $previousLog === false ? ini_restore('error_log') : ini_set('error_log', $previousLog);
        }

        $this->assertTrue($outcome['sent']);
        $this->assertFalse($outcome['root_message_id_stored']);
        $this->assertStringContainsString('New portfolio enquiry', $socket->dataPayload());
    }

    public function testNotificationIsNotAttemptedWhenSmtpIsUnconfigured(): void
    {
        $pdo = \portfolio_test_pdo();
        $contactId = \portfolio_test_contact($pdo);
        $store = new MailStore($pdo);
        $socket = new ScriptedSmtpSocket([]);
        $config = \portfolio_test_config(['smtpPassword' => '']);

        $outcome = (new EnquiryNotifier($config, $store, new SmtpTransport(
            $config,
            static fn (): ScriptedSmtpSocket => $socket,
        )))->notify($contactId, 'Ada', 'client@example.com', 'Web', 'Message');

        $this->assertFalse($outcome['sent']);
        $this->assertSame([], $socket->written);
        $this->assertNull($store->contact($contactId)['root_message_id']);
    }

    public function testBodyIsPlainTextAndNeverHtmlEncoded(): void
    {
        $body = EnquiryNotifier::buildBody(
            "O'Brien & Sons",
            'client@example.com',
            'Website <design>',
            "<script>alert(1)</script>\nLine two",
            new \DateTimeImmutable('2026-12-01 10:00:00 UTC'),
        );

        $this->assertStringContainsString("O'Brien & Sons", $body);
        $this->assertStringContainsString('Website <design>', $body);
        $this->assertStringContainsString('<script>alert(1)</script>', $body);
        $this->assertStringNotContainsString('&amp;', $body);
        $this->assertStringNotContainsString('&lt;', $body);
    }
}

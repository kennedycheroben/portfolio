<?php
declare(strict_types=1);

/**
 * Test bootstrap: loads the mail subsystem and provides small SQLite fixtures.
 * No network access and no real email delivery is used anywhere in this suite.
 */
require_once dirname(__DIR__) . '/includes/mail.php';
require_once __DIR__ . '/Support/ScriptedSmtpSocket.php';
require_once __DIR__ . '/Support/ScriptedImapSocket.php';
require_once __DIR__ . '/Support/FakeImapMailbox.php';

function portfolio_test_pdo(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    portfolio_test_schema($pdo);

    return $pdo;
}

function portfolio_test_schema(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE contacts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL,
            subject TEXT NOT NULL,
            message TEXT NOT NULL,
            is_read INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL,
            thread_token TEXT NULL,
            root_message_id TEXT NULL
        )"
    );
    $pdo->exec('CREATE UNIQUE INDEX uq_contacts_thread_token ON contacts (thread_token)');
    $pdo->exec('CREATE INDEX idx_contacts_email ON contacts (email)');
    $pdo->exec(
        "CREATE TABLE contact_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            contact_id INTEGER NULL REFERENCES contacts (id) ON DELETE CASCADE,
            direction TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'received',
            from_email TEXT NOT NULL DEFAULT '',
            from_name TEXT NULL,
            to_emails TEXT NOT NULL DEFAULT '',
            subject TEXT NULL,
            body_text TEXT NOT NULL,
            message_id TEXT NULL,
            content_hash TEXT NULL,
            in_reply_to TEXT NULL,
            references_header TEXT NULL,
            sent_at TEXT NULL,
            received_at TEXT NULL,
            error_message TEXT NULL,
            mailbox TEXT NULL,
            mailbox_uid INTEGER NULL,
            uidvalidity INTEGER NULL,
            is_read INTEGER NOT NULL DEFAULT 0,
            created_by INTEGER NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )"
    );
    $pdo->exec('CREATE UNIQUE INDEX uq_contact_messages_message_id ON contact_messages (message_id)');
    $pdo->exec('CREATE UNIQUE INDEX uq_contact_messages_content_hash ON contact_messages (content_hash)');
    $pdo->exec('CREATE UNIQUE INDEX uq_contact_messages_mailbox_uid ON contact_messages (mailbox, uidvalidity, mailbox_uid)');
    $pdo->exec('CREATE INDEX idx_contact_messages_contact ON contact_messages (contact_id, created_at)');
    $pdo->exec('CREATE INDEX idx_contact_messages_in_reply_to ON contact_messages (in_reply_to)');
    $pdo->exec(
        "CREATE TABLE mail_sync_state (
            mailbox TEXT PRIMARY KEY,
            uidvalidity INTEGER NOT NULL DEFAULT 0,
            last_uid INTEGER NOT NULL DEFAULT 0,
            last_run_at TEXT NULL,
            last_success_at TEXT NULL,
            last_error TEXT NULL,
            consecutive_failures INTEGER NOT NULL DEFAULT 0
        )"
    );
    $pdo->exec(
        "CREATE TABLE mail_sync_failures (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            mailbox TEXT NOT NULL,
            uidvalidity INTEGER NOT NULL,
            mailbox_uid INTEGER NOT NULL,
            direction TEXT NOT NULL,
            error_message TEXT NULL,
            attempts INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            last_attempt_at TEXT NULL
        )"
    );
    $pdo->exec('CREATE UNIQUE INDEX uq_mail_sync_failures_uid ON mail_sync_failures (mailbox, uidvalidity, mailbox_uid)');
}

/** @param array<string,mixed> $overrides */
function portfolio_test_config(array $overrides = []): MailConfig
{
    $defaults = [
        'smtpHost' => 'mail.example.test',
        'smtpPort' => 465,
        'smtpEncryption' => 'ssl',
        'smtpUser' => 'contact@kennedycheroben.co.ke',
        'smtpPassword' => 'test-only-password',
        'fromEmail' => 'contact@kennedycheroben.co.ke',
        'fromName' => 'Kennedy Cheroben Portfolio',
        'notifyEmail' => 'contact@kennedycheroben.co.ke',
        'imapHost' => 'mail.example.test',
        'imapPort' => 993,
        'imapEncryption' => 'ssl',
        'imapUser' => 'contact@kennedycheroben.co.ke',
        'imapPassword' => 'test-only-password',
        'inboxFolder' => 'INBOX',
        'sentFolder' => 'Sent',
        'logFile' => sys_get_temp_dir() . '/portfolio-mail-test.log',
        'timeout' => 5,
        'usePlusToken' => false,
    ];

    return new MailConfig(...array_merge($defaults, $overrides));
}

/** @param array<string,mixed> $overrides */
function portfolio_test_contact(PDO $pdo, array $overrides = []): int
{
    $data = array_merge([
        'name' => 'Ada Client',
        'email' => 'client@example.com',
        'subject' => 'Responsive website',
        'message' => 'I need a small portfolio website for my studio.',
        'is_read' => 0,
        'created_at' => '2026-12-01 09:00:00',
    ], $overrides);

    $statement = $pdo->prepare('INSERT INTO contacts (name, email, subject, message, is_read, created_at) VALUES (?, ?, ?, ?, ?, ?)');
    $statement->execute([$data['name'], $data['email'], $data['subject'], $data['message'], $data['is_read'], $data['created_at']]);

    return (int) $pdo->lastInsertId();
}

/**
 * Builds a raw RFC 822 message for parser/sync fixtures.
 *
 * @param array{headers?:array<string,string>, body?:string} $overrides
 */
function portfolio_test_message(array $overrides = []): string
{
    $headers = array_merge([
        'From' => 'Ada Client <client@example.com>',
        'To' => 'contact@kennedycheroben.co.ke',
        'Subject' => 'Re: Portfolio enquiry: Responsive website',
        'Date' => 'Tue, 01 Dec 2026 10:00:00 +0300',
        'Message-ID' => '<reply-1@example.com>',
        'In-Reply-To' => '',
        'References' => '',
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => '8bit',
    ], $overrides['headers'] ?? []);

    $raw = '';
    foreach ($headers as $name => $value) {
        if ($value !== '') {
            $raw .= $name . ': ' . $value . "\r\n";
        }
    }

    return $raw . "\r\n" . ($overrides['body'] ?? "Thanks, that sounds good.\n");
}

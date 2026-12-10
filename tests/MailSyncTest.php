<?php
declare(strict_types=1);

namespace Portfolio\Tests;

use MailConfig;
use MailException;
use MailStore;
use MailSync;
use MessageParser;
use MimeParser;
use PDO;
use PHPUnit\Framework\TestCase;
use FakeImapMailbox;

final class MailSyncTest extends TestCase
{
    private PDO $pdo;
    private MailStore $store;
    private FakeImapMailbox $mailbox;
    private array $log = [];

    protected function setUp(): void
    {
        $this->pdo = \portfolio_test_pdo();
        $this->store = new MailStore($this->pdo);
        $this->mailbox = new FakeImapMailbox();
        $this->log = [];
    }

    private function sync(?MailConfig $config = null, ?MessageParser $parser = null): array
    {
        $logger = function (string $line): void {
            $this->log[] = $line;
        };

        return (new MailSync(
            $config ?? \portfolio_test_config(),
            $this->store,
            $this->mailbox,
            $parser ?? new MimeParser(),
            $logger,
        ))->run();
    }

    public function testInboundReplyIsImportedAndMatchedByHeaders(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');

        $this->mailbox->messages['INBOX'][10] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '<reply-10@example.com>',
                'In-Reply-To' => '<root@kennedycheroben.co.ke>',
                'References' => '<root@kennedycheroben.co.ke>',
            ],
        ]);

        $summary = $this->sync();

        $this->assertTrue($summary['ok']);
        $this->assertSame(1, $summary['folders']['INBOX']['imported']);
        $messages = $this->store->messages($contactId);
        $this->assertCount(1, $messages);
        $this->assertSame('in', $messages[0]['direction']);
        $this->assertSame('<reply-10@example.com>', $messages[0]['message_id']);
        $this->assertSame('INBOX', $messages[0]['mailbox']);
        $this->assertSame(10, (int) $messages[0]['mailbox_uid']);
        $this->assertSame(0, (int) $messages[0]['is_read']);
    }

    public function testReplyToStoredAdminMessageImportsFromMultipartMime(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $rootMessageId = '<root@kennedycheroben.co.ke>';
        $this->store->setRootMessageId($contactId, $rootMessageId);

        $adminReply = new \MailMessage(
            'contact@kennedycheroben.co.ke',
            'Kennedy Cheroben Portfolio',
            'client@example.com',
            'Re: Portfolio enquiry: Responsive website',
            'Thanks for getting back to me.',
            null,
            null,
            $rootMessageId,
            [$rootMessageId],
        );
        $this->store->insertMessage([
            'contact_id' => $contactId,
            'direction' => 'out',
            'status' => 'sent',
            'from_email' => $adminReply->fromEmail,
            'to_emails' => $adminReply->toEmail,
            'subject' => $adminReply->subject,
            'body_text' => $adminReply->bodyText,
            'message_id' => $adminReply->messageId,
            'in_reply_to' => $adminReply->inReplyTo,
            'references_header' => implode(' ', $adminReply->references),
            'is_read' => 1,
        ]);

        $boundary = 'reply-alternative-boundary';
        $this->mailbox->messages['INBOX'][16] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '<client-reply-16@example.com>',
                'In-Reply-To' => $adminReply->messageId,
                'References' => $rootMessageId . ' ' . $adminReply->messageId,
                'Content-Type' => 'multipart/alternative; boundary="' . $boundary . '"',
            ],
            'body' => "--{$boundary}\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
                . "That works for me: =E2=9C=93\r\n"
                . "--{$boundary}\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n\r\n"
                . "<p>HTML fallback</p>\r\n"
                . "--{$boundary}--\r\n",
        ]);

        $summary = $this->sync();

        $this->assertTrue($summary['ok']);
        $this->assertSame(1, $summary['folders']['INBOX']['imported']);
        $messages = $this->store->messages($contactId);
        $this->assertCount(2, $messages);
        $inbound = array_values(array_filter($messages, static fn (array $message): bool => $message['direction'] === 'in'))[0];
        $this->assertSame('<client-reply-16@example.com>', $inbound['message_id']);
        $this->assertSame($adminReply->messageId, $inbound['in_reply_to']);
        $this->assertStringContainsString('That works for me: ✓', $inbound['body_text']);
        $this->assertStringNotContainsString('HTML fallback', $inbound['body_text']);
    }

    public function testSecondRunIsIncrementalAndDoesNotDuplicate(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');

        $this->mailbox->messages['INBOX'][3] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '<reply-3@example.com>',
                'In-Reply-To' => '<root@kennedycheroben.co.ke>',
            ],
        ]);

        $this->sync();
        $this->mailbox->messages['INBOX'][4] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '<reply-4@example.com>',
                'In-Reply-To' => '<root@kennedycheroben.co.ke>',
            ],
        ]);

        $summary = $this->sync();

        $this->assertSame(1, $summary['folders']['INBOX']['imported']);
        $this->assertCount(2, $this->store->messages($contactId));
        $this->assertSame(4, $this->store->syncState('INBOX')['last_uid']);
    }

    public function testUidvalidityChangeTriggersRescanWithoutDuplicates(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');
        $this->mailbox->messages['INBOX'][7] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '<reply-7@example.com>',
                'In-Reply-To' => '<root@kennedycheroben.co.ke>',
            ],
        ]);

        $this->sync();
        $this->mailbox->uidvalidity['INBOX'] = 5000;

        $summary = $this->sync();

        $this->assertTrue($summary['ok']);
        $this->assertSame(0, $summary['folders']['INBOX']['imported']);
        $this->assertCount(1, $this->store->messages($contactId));
        $this->assertSame(5000, $this->store->syncState('INBOX')['uidvalidity']);
        $this->assertStringContainsString('UIDVALIDITY changed', implode("\n", $this->log));
    }

    public function testSentCopyLinksBackToTheRecordedReply(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $messageRow = $this->store->insertMessage([
            'contact_id' => $contactId,
            'direction' => 'out',
            'status' => 'sent',
            'from_email' => 'contact@kennedycheroben.co.ke',
            'to_emails' => 'client@example.com',
            'subject' => 'Re: Portfolio enquiry: Responsive website',
            'body_text' => 'Reply body',
            'message_id' => '<outgoing-1@kennedycheroben.co.ke>',
            'sent_at' => '2026-12-01 11:00:00',
            'is_read' => 1,
        ]);

        $this->mailbox->messages['Sent'][2] = \portfolio_test_message([
            'headers' => [
                'From' => 'contact@kennedycheroben.co.ke',
                'To' => 'Ada Client <client@example.com>',
                'Subject' => 'Re: Portfolio enquiry: Responsive website',
                'Message-ID' => '<outgoing-1@kennedycheroben.co.ke>',
            ],
        ]);

        $summary = $this->sync();

        $this->assertSame(1, $summary['folders']['Sent']['skipped']);
        $row = $this->store->message($messageRow);
        $this->assertSame('Sent', $row['mailbox']);
        $this->assertSame(2, (int) $row['mailbox_uid']);
        $this->assertCount(1, $this->store->messages($contactId));
    }

    public function testSentCopyThatWasSentFromWebmailIsImported(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');

        $this->mailbox->messages['Sent'][2] = \portfolio_test_message([
            'headers' => [
                'From' => 'contact@kennedycheroben.co.ke',
                'To' => 'Ada Client <client@example.com>',
                'Subject' => 'Re: Portfolio enquiry: Responsive website',
                'Message-ID' => '<webmail-2@kennedycheroben.co.ke>',
                'In-Reply-To' => '<root@kennedycheroben.co.ke>',
            ],
        ]);

        $this->sync();

        $messages = $this->store->messages($contactId);
        $this->assertCount(1, $messages);
        $this->assertSame('out', $messages[0]['direction']);
        $this->assertSame('sent', $messages[0]['status']);
    }

    public function testUnmatchedInboundMailIsPreservedForManualAssignment(): void
    {
        $this->mailbox->messages['INBOX'][5] = \portfolio_test_message([
            'headers' => [
                'From' => 'stranger@example.com',
                'Message-ID' => '<stranger-5@example.com>',
                'Subject' => 'Hello there',
            ],
        ]);

        $this->sync();

        $this->assertSame(1, $this->store->unmatchedCount());
        $unmatched = $this->store->unmatchedMessages();
        $this->assertSame('<stranger-5@example.com>', $unmatched[0]['message_id']);
        $this->assertNull($unmatched[0]['contact_id']);
    }

    public function testFolderFailureDoesNotStopTheOtherFolder(): void
    {
        \portfolio_test_contact($this->pdo);
        $this->mailbox->failFolder = 'INBOX';
        $this->mailbox->messages['Sent'][1] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '<sent-1@kennedycheroben.co.ke>',
                'Subject' => 'Unrelated outgoing message',
            ],
        ]);

        $summary = $this->sync();

        $this->assertFalse($summary['ok']);
        $this->assertSame(1, $summary['folders']['Sent']['imported']);
        $this->assertSame('Simulated SELECT failure.', $summary['folders']['INBOX']['error']);
        $this->assertSame(1, $this->store->syncState('INBOX')['consecutive_failures']);
    }

    public function testFetchFailureKeepsTheCursorSoNothingIsLost(): void
    {
        \portfolio_test_contact($this->pdo);
        $this->mailbox->messages['INBOX'][8] = \portfolio_test_message([
            'headers' => ['Message-ID' => '<reply-8@example.com>'],
        ]);
        $this->mailbox->failFetchUid = 8;

        $summary = $this->sync();

        $this->assertFalse($summary['folders']['INBOX']['ok']);
        $this->assertSame(0, $this->store->syncState('INBOX')['last_uid']);
        $this->assertSame(0, $this->store->unmatchedCount() + (int) $this->pdo->query('SELECT COUNT(*) FROM contact_messages')->fetchColumn());
        $this->assertStringContainsString('INBOX uid=8 fetching', implode("\n", $this->log));
        $this->assertStringContainsString('INBOX: fetch failed at uid=8', implode("\n", $this->log));
    }

    public function testSyncLogsNeverContainMessageBodiesOrSecrets(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');
        $this->mailbox->messages['INBOX'][11] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '<reply-11@example.com>',
                'In-Reply-To' => '<root@kennedycheroben.co.ke>',
            ],
            'body' => "CONFIDENTIAL-BODY-MARKER\n",
        ]);

        $this->sync();

        $log = implode("\n", $this->log);
        $this->assertStringNotContainsString('CONFIDENTIAL-BODY-MARKER', $log);
        $this->assertStringNotContainsString('test-only-password', $log);
        $this->assertStringContainsString('contact=' . $contactId, $log);
        $this->assertStringContainsString('match=in-reply-to', $log);
        $this->assertStringContainsString('INBOX: detected 1 new UID(s)', $log);
        $this->assertStringContainsString('INBOX uid=11 fetched', $log);
        $this->assertStringContainsString('INBOX uid=11 parsed', $log);
    }

    public function testConnectionFailureIsReportedWithoutThrowing(): void
    {
        $mailbox = new class implements \ImapMailbox {
            public function connect(): void
            {
                throw new \MailException('Simulated connection refused.');
            }

            public function listFolders(): array
            {
                return [];
            }

            public function selectFolder(string $folder): array
            {
                return [];
            }

            public function searchUidsSince(int $lastUid): array
            {
                return [];
            }

            public function fetchMessage(int $uid): array
            {
                return [];
            }

            public function logout(): void
            {
            }
        };

        $sync = new MailSync(\portfolio_test_config(), $this->store, $mailbox, new MimeParser(), function (): void {
        });
        $summary = $sync->run();

        $this->assertFalse($summary['ok']);
        $this->assertStringContainsString('connection', implode(' ', $summary['errors']));
    }

    public function testOversizedReferencesHeaderIsBoundedBeforeInsertion(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');
        $references = [];
        for ($index = 1; $index <= 4500; $index++) {
            $references[] = '<r' . $index . '@example.com>';
        }
        $this->mailbox->messages['INBOX'][12] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '<huge-references@example.com>',
                'References' => implode(' ', $references),
            ],
        ]);

        $summary = $this->sync();

        $this->assertTrue($summary['ok']);
        $this->assertSame(1, $summary['folders']['INBOX']['imported']);
        $stored = (string) $this->pdo->query("SELECT references_header FROM contact_messages WHERE message_id = '<huge-references@example.com>'")->fetchColumn();
        $this->assertLessThanOrEqual(60000, strlen($stored));
        $this->assertStringContainsString('<r4500@example.com>', $stored);
        $this->assertStringNotContainsString('<r1@example.com>', $stored);
    }

    public function testInvalidUtf8IsSanitizedInsteadOfWedgingSynchronization(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');
        $this->mailbox->messages['INBOX'][13] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '<invalid-utf8@example.com>',
                'In-Reply-To' => '<root@kennedycheroben.co.ke>',
            ],
            'body' => "Broken byte: \xC3\x28 and more text\n",
        ]);

        $summary = $this->sync();

        $this->assertTrue($summary['ok']);
        $this->assertSame(1, $summary['folders']['INBOX']['imported']);
        $body = (string) $this->pdo->query("SELECT body_text FROM contact_messages WHERE message_id = '<invalid-utf8@example.com>'")->fetchColumn();
        $this->assertTrue(mb_check_encoding($body, 'UTF-8'));
    }

    public function testSeenFlagIsPreservedOnImportedMail(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');
        $this->mailbox->messages['INBOX'][14] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '<seen@example.com>',
                'In-Reply-To' => '<root@kennedycheroben.co.ke>',
            ],
        ]);
        $this->mailbox->flags['INBOX'][14] = ['\\Seen'];

        $this->sync();

        $messages = $this->store->messages($contactId);
        $this->assertSame(1, (int) $messages[0]['is_read']);
    }

    public function testMessageWithoutMessageIdIsDeduplicatedAfterUidvalidityChange(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');
        $this->mailbox->messages['INBOX'][15] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '',
                'In-Reply-To' => '<root@kennedycheroben.co.ke>',
                'Subject' => 'Re: Responsive website',
            ],
        ]);

        $this->sync();
        $this->mailbox->uidvalidity['INBOX'] = 5000;
        $summary = $this->sync();

        $this->assertTrue($summary['ok']);
        $this->assertSame(0, $summary['folders']['INBOX']['imported']);
        $this->assertCount(1, $this->store->messages($contactId));
    }

    public function testMalformedMessageIsQuarantinedAndLaterUidsStillImport(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');
        $this->mailbox->messages['INBOX'][20] = \portfolio_test_message([
            'headers' => ['Message-ID' => '', 'In-Reply-To' => '<root@kennedycheroben.co.ke>'],
            'body' => "POISON-MARKER\r\n",
        ]);
        $this->mailbox->messages['INBOX'][21] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '<good-21@example.com>',
                'In-Reply-To' => '<root@kennedycheroben.co.ke>',
            ],
        ]);

        $parser = new class implements MessageParser {
            public bool $poison = true;
            private MimeParser $delegate;

            public function __construct()
            {
                $this->delegate = new MimeParser();
            }

            public function parse(string $raw): array
            {
                if ($this->poison && str_contains($raw, 'POISON-MARKER')) {
                    throw new MailException('Malformed MIME message.');
                }

                return $this->delegate->parse($raw);
            }
        };

        $summary = $this->sync(null, $parser);

        $this->assertTrue($summary['ok']);
        $this->assertSame(1, $summary['folders']['INBOX']['imported']);
        $this->assertSame(21, $this->store->syncState('INBOX')['last_uid']);
        $this->assertNotNull($this->store->syncFailure('INBOX', 1000, 20));
        $this->assertCount(1, $this->store->messages($contactId));
        $this->assertSame('<good-21@example.com>', $this->store->messages($contactId)[0]['message_id']);
    }

    public function testQuarantineErrorTextStaysValidUtf8(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');
        $this->mailbox->messages['INBOX'][60] = \portfolio_test_message([
            'headers' => [
                'Message-ID' => '<utf8-error@example.com>',
                'In-Reply-To' => '<root@kennedycheroben.co.ke>',
            ],
        ]);

        $parser = new class implements MessageParser {
            public function parse(string $raw): array
            {
                throw new MailException(str_repeat('é', 400));
            }
        };

        $summary = $this->sync(null, $parser);

        $this->assertTrue($summary['ok']);
        $failure = $this->store->syncFailure('INBOX', 1000, 60);
        $this->assertNotNull($failure);
        $this->assertTrue(mb_check_encoding((string) $failure['error_message'], 'UTF-8'));
        $this->assertLessThanOrEqual(500, strlen((string) $failure['error_message']));
    }

    public function testRetryingAQuarantinedUidDoesNotCreateDuplicates(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');
        $this->mailbox->messages['INBOX'][30] = \portfolio_test_message([
            'headers' => ['Message-ID' => '', 'In-Reply-To' => '<root@kennedycheroben.co.ke>'],
            'body' => "RETRY-POISON\r\n",
        ]);

        $parser = new class implements MessageParser {
            public bool $poison = true;
            private MimeParser $delegate;

            public function __construct()
            {
                $this->delegate = new MimeParser();
            }

            public function parse(string $raw): array
            {
                if ($this->poison && str_contains($raw, 'RETRY-POISON')) {
                    throw new MailException('Malformed MIME message.');
                }

                return $this->delegate->parse($raw);
            }
        };

        $this->sync(null, $parser);
        $this->assertNotNull($this->store->syncFailure('INBOX', 1000, 30));

        $parser->poison = false;
        $this->store->clearSyncFailure('INBOX', 1000, 30);
        $this->sync(null, $parser);
        $this->assertCount(1, $this->store->messages($contactId));

        $this->store->clearSyncFailure('INBOX', 1000, 30);
        $this->sync(null, $parser);
        $this->assertCount(1, $this->store->messages($contactId));
    }

    public function testDatabaseFailureDoesNotAdvanceTheCursor(): void
    {
        \portfolio_test_contact($this->pdo);
        $this->mailbox->messages['INBOX'][40] = \portfolio_test_message([
            'headers' => ['Message-ID' => '<db-failure@example.com>'],
        ]);
        $this->pdo->exec('DROP TABLE contact_messages');

        $summary = $this->sync();

        $this->assertFalse($summary['folders']['INBOX']['ok']);
        $this->assertSame(0, $this->store->syncState('INBOX')['last_uid']);
        $this->assertSame(1, $this->store->syncState('INBOX')['consecutive_failures']);
    }

    public function testOutboundSentCopyWithNoThreadingHeadersIsMatchedByRecipient(): void
    {
        $contactId = \portfolio_test_contact($this->pdo);
        $this->store->setRootMessageId($contactId, '<root@kennedycheroben.co.ke>');
        $this->mailbox->messages['Sent'][50] = \portfolio_test_message([
            'headers' => [
                'From' => 'contact@kennedycheroben.co.ke',
                'To' => 'Ada Client <client@example.com>',
                'Subject' => 'Re: Portfolio enquiry: Responsive website',
                'Message-ID' => '<webmail-no-headers@example.com>',
                'In-Reply-To' => '',
                'References' => '',
            ],
        ]);

        $summary = $this->sync();

        $this->assertSame(1, $summary['folders']['Sent']['imported']);
        $messages = $this->store->messages($contactId);
        $this->assertCount(1, $messages);
        $this->assertSame('out', $messages[0]['direction']);
    }

    public function testBatchLimitBoundsFirstSyncWithoutLosingTheCursor(): void
    {
        \portfolio_test_contact($this->pdo);
        $this->mailbox->messages['INBOX'][1] = \portfolio_test_message([
            'headers' => ['Message-ID' => '<batch-1@example.com>'],
        ]);
        $this->mailbox->messages['INBOX'][2] = \portfolio_test_message([
            'headers' => ['Message-ID' => '<batch-2@example.com>'],
        ]);
        $config = \portfolio_test_config(['maxMessagesPerRun' => 1]);

        $first = $this->sync($config);
        $this->assertSame(1, $first['folders']['INBOX']['imported']);
        $this->assertSame(1, $this->store->syncState('INBOX')['last_uid']);

        $second = $this->sync($config);
        $this->assertSame(1, $second['folders']['INBOX']['imported']);
        $this->assertSame(2, $this->store->syncState('INBOX')['last_uid']);
    }
}

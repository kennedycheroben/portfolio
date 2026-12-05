<?php
declare(strict_types=1);

namespace Portfolio\Tests;

use MailStore;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class MailStoreTest extends TestCase
{
    private PDO $pdo;
    private MailStore $store;
    private int $contactId;

    protected function setUp(): void
    {
        $this->pdo = \portfolio_test_pdo();
        $this->store = new MailStore($this->pdo);
        $this->contactId = \portfolio_test_contact($this->pdo);
    }

    /** @param array<string,mixed> $overrides */
    private function inbound(array $overrides = []): int
    {
        return $this->store->insertMessage(array_merge([
            'contact_id' => $this->contactId,
            'direction' => 'in',
            'status' => 'received',
            'from_email' => 'client@example.com',
            'from_name' => 'Ada Client',
            'to_emails' => 'contact@kennedycheroben.co.ke',
            'subject' => 'Re: Portfolio enquiry: Responsive website',
            'body_text' => 'Reply body',
            'message_id' => '<inbound-' . bin2hex(random_bytes(4)) . '@example.com>',
            'received_at' => '2026-12-01 10:00:00',
            'is_read' => 0,
        ], $overrides));
    }

    public function testThreadTokenIsStableAndRootMessageIdIsStored(): void
    {
        $contact = $this->store->contact($this->contactId);
        $this->assertIsArray($contact);

        $token = $this->store->ensureThreadToken($contact);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token);
        $this->assertSame($token, $this->store->ensureThreadToken($contact));

        $this->store->setRootMessageId($this->contactId, '<root@kennedycheroben.co.ke>');
        $fresh = $this->store->contact($this->contactId);
        $this->assertSame('<root@kennedycheroben.co.ke>', $fresh['root_message_id']);
        $this->assertSame($this->contactId, $this->store->contactForMessageId('<root@kennedycheroben.co.ke>'));
    }

    public function testMatchesByInReplyToAndReferences(): void
    {
        $this->inbound(['message_id' => '<anchor@example.com>']);

        $byReply = $this->store->matchContact([
            'in_reply_to' => '<anchor@example.com>',
            'references' => [],
            'from_email' => 'client@example.com',
            'subject' => 'Re: anything',
            'to_emails' => [],
            'cc_emails' => [],
            'delivered_to' => '',
        ]);
        $this->assertSame($this->contactId, $byReply['contact_id']);
        $this->assertSame('in-reply-to', $byReply['method']);

        $byReferences = $this->store->matchContact([
            'in_reply_to' => '',
            'references' => ['<unrelated@example.com>', '<anchor@example.com>'],
            'from_email' => 'someone@example.com',
            'subject' => 'Different subject',
            'to_emails' => [],
            'cc_emails' => [],
            'delivered_to' => '',
        ]);
        $this->assertSame($this->contactId, $byReferences['contact_id']);
        $this->assertSame('references', $byReferences['method']);
    }

    public function testMatchesBySecureThreadToken(): void
    {
        $contact = $this->store->contact($this->contactId);
        $token = $this->store->ensureThreadToken($contact);

        $match = $this->store->matchContact([
            'in_reply_to' => '',
            'references' => [],
            'from_email' => 'client@example.com',
            'subject' => 'Anything',
            'to_emails' => ['contact+enq' . $this->contactId . '.' . $token . '@kennedycheroben.co.ke'],
            'cc_emails' => [],
            'delivered_to' => '',
        ]);

        $this->assertSame($this->contactId, $match['contact_id']);
        $this->assertSame('thread-token', $match['method']);
    }

    public function testSenderFallbackRequiresUniqueContactAndSameSubject(): void
    {
        $this->store->setRootMessageId($this->contactId, '<root@kennedycheroben.co.ke>');

        $match = $this->store->matchContact([
            'in_reply_to' => '',
            'references' => [],
            'from_email' => 'client@example.com',
            'subject' => 'Re: Responsive website',
            'to_emails' => [],
            'cc_emails' => [],
            'delivered_to' => '',
        ]);
        $this->assertSame($this->contactId, $match['contact_id']);
        $this->assertSame('sender-subject', $match['method']);

        $notificationReply = $this->store->matchContact([
            'in_reply_to' => '',
            'references' => [],
            'from_email' => 'client@example.com',
            'subject' => 'Re: Portfolio enquiry: Responsive website',
            'to_emails' => [],
            'cc_emails' => [],
            'delivered_to' => '',
        ]);
        $this->assertSame($this->contactId, $notificationReply['contact_id']);

        $mismatch = $this->store->matchContact([
            'in_reply_to' => '',
            'references' => [],
            'from_email' => 'client@example.com',
            'subject' => 'A brand new project',
            'to_emails' => [],
            'cc_emails' => [],
            'delivered_to' => '',
        ]);
        $this->assertNull($mismatch['contact_id']);
        $this->assertSame('unmatched', $mismatch['method']);
    }

    public function testAmbiguousSenderIsNotMatched(): void
    {
        \portfolio_test_contact($this->pdo, ['created_at' => '2026-12-02 09:00:00']);
        $this->store->setRootMessageId($this->contactId, '<root@kennedycheroben.co.ke>');

        $match = $this->store->matchContact([
            'in_reply_to' => '',
            'references' => [],
            'from_email' => 'client@example.com',
            'subject' => 'Re: Responsive website',
            'to_emails' => [],
            'cc_emails' => [],
            'delivered_to' => '',
        ]);

        $this->assertNull($match['contact_id']);
    }

    public function testUnmatchedMessagesAreStoredAndCanBeAssigned(): void
    {
        $messageId = $this->inbound([
            'contact_id' => null,
            'from_email' => 'stranger@example.com',
            'subject' => 'Unrelated',
        ]);

        $this->assertSame(1, $this->store->unmatchedCount());
        $this->assertCount(1, $this->store->unmatchedMessages());

        $this->assertTrue($this->store->assignUnmatched($messageId, $this->contactId));
        $this->assertSame(0, $this->store->unmatchedCount());
        $this->assertCount(1, $this->store->messages($this->contactId));
        $this->assertFalse($this->store->assignUnmatched($messageId, $this->contactId));
    }

    public function testUnreadCountsAndMarkRead(): void
    {
        $this->inbound();
        $this->assertSame(1, $this->store->unreadReplyCount());

        $this->store->markRead($this->contactId);
        $this->assertSame(0, $this->store->unreadReplyCount());

        $contact = $this->store->contact($this->contactId);
        $this->assertSame(1, (int) $contact['is_read']);
    }

    public function testDuplicateMessageIdsAreRejectedByTheDatabase(): void
    {
        $this->inbound(['message_id' => '<duplicate@example.com>']);

        $this->expectException(PDOException::class);
        $this->inbound(['message_id' => '<duplicate@example.com>']);
    }

    public function testMailboxUidDuplicatesAreRejected(): void
    {
        $this->inbound(['mailbox' => 'INBOX', 'uidvalidity' => 10, 'mailbox_uid' => 4]);

        $this->expectException(PDOException::class);
        $this->inbound([
            'message_id' => '<other@example.com>',
            'mailbox' => 'INBOX',
            'uidvalidity' => 10,
            'mailbox_uid' => 4,
        ]);
    }

    public function testOutboundSentCopyWithoutThreadingHeadersMatchesByRecipientAndSubject(): void
    {
        $this->store->setRootMessageId($this->contactId, '<root@kennedycheroben.co.ke>');

        $match = $this->store->matchContact([
            'in_reply_to' => '',
            'references' => [],
            'from_email' => 'contact@kennedycheroben.co.ke',
            'subject' => 'Re: Portfolio enquiry: Responsive website',
            'to_emails' => ['client@example.com'],
            'cc_emails' => [],
            'delivered_to' => '',
        ], 'out');

        $this->assertSame($this->contactId, $match['contact_id']);
        $this->assertSame('recipient-subject', $match['method']);
    }

    public function testRetryableMessageRequiresFailedStatus(): void
    {
        $rowId = $this->store->insertMessage([
            'contact_id' => $this->contactId,
            'direction' => 'out',
            'status' => 'sent',
            'from_email' => 'contact@kennedycheroben.co.ke',
            'to_emails' => 'client@example.com',
            'subject' => 'Re: Portfolio enquiry: Responsive website',
            'body_text' => 'Reply body',
            'message_id' => '<sent-retry@example.com>',
            'is_read' => 1,
        ]);

        $this->assertNull($this->store->retryableMessage($rowId, $this->contactId));

        $this->store->updateOutbound($rowId, 'failed', 'SMTP timeout');
        $this->assertSame($rowId, (int) $this->store->retryableMessage($rowId, $this->contactId)['id']);
        $this->assertNull($this->store->retryableMessage($rowId, $this->contactId + 1));
    }

    public function testUnmatchedMessagesIncludeOutboundAndSupportPagination(): void
    {
        $this->inbound(['contact_id' => null, 'message_id' => '<u1@example.com>', 'received_at' => '2026-12-03 11:00:00']);
        $this->inbound(['contact_id' => null, 'message_id' => '<u2@example.com>', 'received_at' => '2026-12-02 11:00:00']);
        $this->store->insertMessage([
            'contact_id' => null,
            'direction' => 'out',
            'status' => 'sent',
            'from_email' => 'contact@kennedycheroben.co.ke',
            'to_emails' => 'stranger@example.com',
            'subject' => 'Unmatched sent copy',
            'body_text' => 'Sent body',
            'message_id' => '<u3@example.com>',
            'sent_at' => '2026-12-01 11:00:00',
            'is_read' => 1,
        ]);

        $this->assertSame(3, $this->store->unmatchedCount());
        $page = $this->store->unmatchedMessages(1, 1);

        $this->assertCount(1, $page);
        $this->assertSame('in', $page[0]['direction']);
        $this->assertSame('<u2@example.com>', $page[0]['message_id']);
    }

    public function testQuarantineErrorTruncationKeepsValidUtf8(): void
    {
        $this->store->recordSyncFailure('INBOX', 1000, 77, 'in', str_repeat('é', 400));

        $failure = $this->store->syncFailure('INBOX', 1000, 77);

        $this->assertNotNull($failure);
        $this->assertTrue(mb_check_encoding((string) $failure['error_message'], 'UTF-8'));
        $this->assertLessThanOrEqual(500, strlen((string) $failure['error_message']));
    }

    public function testClearingQuarantinedFailuresRewindsTheCursorForRetry(): void
    {
        $this->store->saveSyncState('INBOX', 1000, 50, null, true);
        $this->store->recordSyncFailure('INBOX', 1000, 20, 'in', 'Malformed MIME message.');

        $this->assertSame(1, $this->store->clearSyncFailures());
        $this->assertSame(19, $this->store->syncState('INBOX')['last_uid']);
        $this->assertNull($this->store->syncFailure('INBOX', 1000, 20));
    }

    public function testConversationListReportsActivityAndPagination(): void
    {
        $this->inbound(['created_at' => '2026-12-03 11:00:00']);
        \portfolio_test_contact($this->pdo, ['created_at' => '2026-12-04 09:00:00']);

        $listing = $this->store->conversationList(1, 1);

        $this->assertSame(2, $listing['total']);
        $this->assertSame(2, $listing['page_count']);
        $this->assertCount(1, $listing['rows']);
        $this->assertSame(1, (int) $listing['rows'][0]['message_count']);
        $this->assertSame(1, (int) $listing['rows'][0]['unread_replies']);
        $this->assertSame('in', $listing['rows'][0]['last_direction']);
    }

    public function testExistingContactHistoryRemainsAccessible(): void
    {
        $conversation = $this->store->conversation($this->contactId);

        $this->assertIsArray($conversation);
        $this->assertSame('I need a small portfolio website for my studio.', $conversation['message']);
        $this->assertSame('Responsive website', $conversation['subject']);
        $this->assertSame([], $this->store->messages($this->contactId));
    }

    public function testOutboundLifecycleTracksFailureAndRetry(): void
    {
        $rowId = $this->store->insertMessage([
            'contact_id' => $this->contactId,
            'direction' => 'out',
            'status' => 'queued',
            'from_email' => 'contact@kennedycheroben.co.ke',
            'to_emails' => 'client@example.com',
            'subject' => 'Re: Portfolio enquiry: Responsive website',
            'body_text' => 'Reply body',
            'message_id' => '<queued-1@kennedycheroben.co.ke>',
            'is_read' => 1,
        ]);

        $queued = $this->store->message($rowId);
        $this->assertSame('queued', $queued['status']);
        $this->assertNull($queued['sent_at']);

        $this->store->updateOutbound($rowId, 'failed', 'SMTP timeout');
        $failed = $this->store->message($rowId);
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('SMTP timeout', $failed['error_message']);
        $this->assertNull($failed['sent_at']);

        $this->store->updateOutbound($rowId, 'sent');
        $sent = $this->store->message($rowId);
        $this->assertSame('sent', $sent['status']);
        $this->assertNull($sent['error_message']);
        $this->assertNotNull($sent['sent_at']);
    }

    public function testThreadReferencesIncludeRootAndParents(): void
    {
        $this->store->setRootMessageId($this->contactId, '<root@kennedycheroben.co.ke>');
        $this->inbound([
            'message_id' => '<first@example.com>',
            'references_header' => '<root@kennedycheroben.co.ke>',
            'sent_at' => null,
            'received_at' => '2026-12-01 10:00:00',
        ]);
        $this->store->insertMessage([
            'contact_id' => $this->contactId,
            'direction' => 'out',
            'status' => 'sent',
            'from_email' => 'contact@kennedycheroben.co.ke',
            'to_emails' => 'client@example.com',
            'subject' => 'Re: Portfolio enquiry: Responsive website',
            'body_text' => 'Reply',
            'message_id' => '<second@example.com>',
            'in_reply_to' => '<first@example.com>',
            'references_header' => '<root@kennedycheroben.co.ke> <first@example.com>',
            'sent_at' => '2026-12-01 11:00:00',
            'is_read' => 1,
        ]);

        $references = $this->store->threadReferences($this->contactId, '<root@kennedycheroben.co.ke>');

        $this->assertSame([
            '<root@kennedycheroben.co.ke>',
            '<first@example.com>',
            '<second@example.com>',
        ], $references);
    }
}

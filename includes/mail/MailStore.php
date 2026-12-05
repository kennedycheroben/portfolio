<?php
declare(strict_types=1);

/**
 * Database persistence and thread matching for contact conversations.
 *
 * All access is prepared-statement based. The store works with MySQL/MariaDB
 * and SQLite so the test suite can run offline.
 */
final class MailStore
{
    private const MESSAGE_COLUMNS = [
        'contact_id', 'direction', 'status', 'from_email', 'from_name', 'to_emails',
        'subject', 'body_text', 'message_id', 'content_hash', 'in_reply_to', 'references_header',
        'sent_at', 'received_at', 'error_message', 'mailbox', 'mailbox_uid',
        'uidvalidity', 'is_read', 'created_by',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function contact(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM contacts WHERE id = ? LIMIT 1');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public function recentContacts(int $limit = 200): array
    {
        $statement = $this->pdo->prepare('SELECT id, name, email, subject, created_at FROM contacts ORDER BY created_at DESC LIMIT ' . max(1, min(500, $limit)));

        return $statement->execute() ? ($statement->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    }

    /** Generates and persists an unpredictable per-conversation token. */
    public function ensureThreadToken(array $contact): string
    {
        if (!empty($contact['thread_token']) && is_string($contact['thread_token'])) {
            return $contact['thread_token'];
        }

        $contactId = (int) ($contact['id'] ?? 0);
        if ($contactId < 1) {
            throw new InvalidArgumentException('A stored contact is required for a thread token.');
        }

        $token = bin2hex(random_bytes(16));
        $statement = $this->pdo->prepare('UPDATE contacts SET thread_token = ? WHERE id = ? AND thread_token IS NULL');
        $statement->execute([$token, $contactId]);

        $fresh = $this->contact($contactId);
        if ($fresh === null || empty($fresh['thread_token'])) {
            throw new MailException('Unable to store the conversation token.');
        }

        return (string) $fresh['thread_token'];
    }

    public function setRootMessageId(int $contactId, string $messageId): void
    {
        $messageId = MailMessage::normalizeMessageId($messageId);
        if ($messageId === '') {
            return;
        }
        $statement = $this->pdo->prepare('UPDATE contacts SET root_message_id = ? WHERE id = ?');
        $statement->execute([$messageId, $contactId]);
    }

    public function messageByMessageId(string $messageId): ?array
    {
        $messageId = MailMessage::normalizeMessageId($messageId);
        if ($messageId === '') {
            return null;
        }
        $statement = $this->pdo->prepare('SELECT * FROM contact_messages WHERE message_id = ? LIMIT 1');
        $statement->execute([$messageId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** Contact associated with a stored Message-ID or an enquiry notification. */
    public function contactForMessageId(string $messageId): ?int
    {
        $messageId = MailMessage::normalizeMessageId($messageId);
        if ($messageId === '') {
            return null;
        }

        $statement = $this->pdo->prepare('SELECT contact_id FROM contact_messages WHERE message_id = ? AND contact_id IS NOT NULL LIMIT 1');
        $statement->execute([$messageId]);
        $contactId = $statement->fetchColumn();
        if ($contactId !== false && $contactId !== null) {
            return (int) $contactId;
        }

        $statement = $this->pdo->prepare('SELECT id FROM contacts WHERE root_message_id = ? LIMIT 1');
        $statement->execute([$messageId]);
        $contactId = $statement->fetchColumn();

        return $contactId !== false && $contactId !== null ? (int) $contactId : null;
    }

    public function isKnownMessageId(string $messageId): bool
    {
        return $this->contactForMessageId($messageId) !== null || $this->messageByMessageId($messageId) !== null;
    }

    /** Stable content fingerprint for messages that have no Message-ID. */
    public function messageByContentHash(string $contentHash): ?array
    {
        if ($contentHash === '') {
            return null;
        }
        $statement = $this->pdo->prepare('SELECT * FROM contact_messages WHERE content_hash = ? LIMIT 1');
        $statement->execute([$contentHash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Resolves the conversation for an inbound message.
     * Order: In-Reply-To, References, routing token, constrained sender+subject.
     *
     * @return array{contact_id:?int, method:string}
     */
    public function matchContact(array $parsed, string $direction = 'in'): array
    {
        $inReplyTo = (string) ($parsed['in_reply_to'] ?? '');
        if ($inReplyTo !== '' && ($contactId = $this->contactForMessageId($inReplyTo)) !== null) {
            return ['contact_id' => $contactId, 'method' => 'in-reply-to'];
        }

        $references = array_reverse(array_values($parsed['references'] ?? []));
        foreach ($references as $reference) {
            $contactId = $this->contactForMessageId((string) $reference);
            if ($contactId !== null) {
                return ['contact_id' => $contactId, 'method' => 'references'];
            }
        }

        $recipients = array_merge(
            $parsed['to_emails'] ?? [],
            $parsed['cc_emails'] ?? [],
            [(string) ($parsed['delivered_to'] ?? '')]
        );
        foreach ($recipients as $recipient) {
            if (preg_match('/\+enq(\d+)\.([a-f0-9]{32})@/i', (string) $recipient, $match) === 1) {
                $statement = $this->pdo->prepare('SELECT id FROM contacts WHERE id = ? AND thread_token = ? LIMIT 1');
                $statement->execute([(int) $match[1], strtolower($match[2])]);
                $contactId = $statement->fetchColumn();
                if ($contactId !== false && $contactId !== null) {
                    return ['contact_id' => (int) $contactId, 'method' => 'thread-token'];
                }
            }
        }

        if ($direction === 'out') {
            return $this->matchByRecipient($parsed);
        }

        return $this->matchBySender($parsed);
    }

    /**
     * Outbound Sent copies normally match through threading headers. When a
     * webmail copy has no In-Reply-To/References, fall back to a unique
     * recipient plus the same canonical subject so it does not disappear.
     *
     * @return array{contact_id:?int, method:string}
     */
    private function matchByRecipient(array $parsed): array
    {
        $subject = MailMessage::normalizeSubject((string) ($parsed['subject'] ?? ''));
        if ($subject === '') {
            return ['contact_id' => null, 'method' => 'unmatched'];
        }

        $emails = array_values(array_unique(array_filter(array_map(
            static fn (string $email): string => strtolower(trim($email)),
            array_merge($parsed['to_emails'] ?? [], $parsed['cc_emails'] ?? [])
        ), static fn (string $email): bool => $email !== '')));
        if ($emails === []) {
            return ['contact_id' => null, 'method' => 'unmatched'];
        }

        $candidates = [];
        foreach ($emails as $email) {
            $statement = $this->pdo->prepare('SELECT id, subject, root_message_id FROM contacts WHERE LOWER(email) = ? LIMIT 2');
            $statement->execute([$email]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if (count($rows) > 1) {
                return ['contact_id' => null, 'method' => 'unmatched'];
            }
            foreach ($rows as $row) {
                $candidates[(int) $row['id']] = $row;
            }
        }

        if (count($candidates) !== 1) {
            return ['contact_id' => null, 'method' => 'unmatched'];
        }

        $contact = array_values($candidates)[0];
        $contactSubject = MailMessage::normalizeSubject((string) $contact['subject']);
        $notificationSubject = MailMessage::normalizeSubject('Portfolio enquiry: ' . (string) $contact['subject']);
        if ($subject !== $contactSubject && $subject !== $notificationSubject) {
            return ['contact_id' => null, 'method' => 'unmatched'];
        }

        return ['contact_id' => (int) $contact['id'], 'method' => 'recipient-subject'];
    }

    /**
     * Last-resort fallback: exactly one stored contact with the sender address,
     * an established thread and the same canonical subject. Subject alone never
     * matches a conversation.
     *
     * @return array{contact_id:?int, method:string}
     */
    private function matchBySender(array $parsed): array
    {
        $email = strtolower(trim((string) ($parsed['from_email'] ?? '')));
        $subject = MailMessage::normalizeSubject((string) ($parsed['subject'] ?? ''));
        if ($email === '' || $subject === '') {
            return ['contact_id' => null, 'method' => 'unmatched'];
        }

        $statement = $this->pdo->prepare('SELECT id, subject, root_message_id FROM contacts WHERE LOWER(email) = ? LIMIT 2');
        $statement->execute([$email]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (count($rows) !== 1) {
            return ['contact_id' => null, 'method' => 'unmatched'];
        }

        $contact = $rows[0];
        $contactSubject = MailMessage::normalizeSubject((string) $contact['subject']);
        $notificationSubject = MailMessage::normalizeSubject('Portfolio enquiry: ' . (string) $contact['subject']);
        if ($subject !== $contactSubject && $subject !== $notificationSubject) {
            return ['contact_id' => null, 'method' => 'unmatched'];
        }
        if (empty($contact['root_message_id']) && !$this->hasOutboundMessage((int) $contact['id'])) {
            return ['contact_id' => null, 'method' => 'unmatched'];
        }

        return ['contact_id' => (int) $contact['id'], 'method' => 'sender-subject'];
    }

    private function hasOutboundMessage(int $contactId): bool
    {
        $statement = $this->pdo->prepare("SELECT 1 FROM contact_messages WHERE contact_id = ? AND direction = 'out' LIMIT 1");
        $statement->execute([$contactId]);

        return $statement->fetchColumn() !== false;
    }

    /** @param array<string,mixed> $data */
    public function insertMessage(array $data): int
    {
        $columns = [];
        $placeholders = [];
        $values = [];
        foreach (self::MESSAGE_COLUMNS as $column) {
            if (!array_key_exists($column, $data)) {
                continue;
            }
            $columns[] = '`' . $column . '`';
            $placeholders[] = '?';
            $values[] = $data[$column];
        }

        if ($columns === []) {
            throw new InvalidArgumentException('No message fields supplied.');
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO contact_messages (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')'
        );
        $statement->execute($values);

        return (int) $this->pdo->lastInsertId();
    }

    public function updateOutbound(int $messageId, string $status, ?string $error = null): void
    {
        if ($status === 'sent') {
            $statement = $this->pdo->prepare('UPDATE contact_messages SET status = ?, error_message = ?, sent_at = COALESCE(sent_at, ?) WHERE id = ?');
            $statement->execute([$status, $error, date('Y-m-d H:i:s'), $messageId]);

            return;
        }

        $statement = $this->pdo->prepare('UPDATE contact_messages SET status = ?, error_message = ? WHERE id = ?');
        $statement->execute([$status, $error, $messageId]);
    }

    public function linkMailbox(int $messageRowId, string $mailbox, int $uidvalidity, int $uid, ?string $sentAt = null): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE contact_messages SET mailbox = ?, uidvalidity = ?, mailbox_uid = ?, sent_at = COALESCE(sent_at, ?) WHERE id = ?'
        );
        $statement->execute([$mailbox, $uidvalidity, $uid, $sentAt ?? date('Y-m-d H:i:s'), $messageRowId]);
    }

    public function hasMailboxUid(string $mailbox, int $uidvalidity, int $uid): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM contact_messages WHERE mailbox = ? AND uidvalidity = ? AND mailbox_uid = ? LIMIT 1');
        $statement->execute([$mailbox, $uidvalidity, $uid]);

        return $statement->fetchColumn() !== false;
    }

    /** @return array{rows:list<array<string,mixed>>, total:int} */
    public function conversationList(int $page, int $perPage): array
    {
        $total = (int) $this->pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn();
        $pageCount = max(1, (int) ceil($total / max(1, $perPage)));
        $page = max(1, min($page, $pageCount));

        $statement = $this->pdo->prepare(
            'SELECT c.id, c.name, c.email, c.subject, c.message, c.is_read, c.created_at, c.thread_token, c.root_message_id,
                    COALESCE((SELECT MAX(m.created_at) FROM contact_messages m WHERE m.contact_id = c.id), c.created_at) AS last_activity_at,
                    (SELECT COUNT(*) FROM contact_messages m WHERE m.contact_id = c.id) AS message_count,
                    (SELECT COUNT(*) FROM contact_messages m WHERE m.contact_id = c.id AND m.direction = \'in\' AND m.is_read = 0) AS unread_replies,
                    (SELECT COUNT(*) FROM contact_messages m WHERE m.contact_id = c.id AND m.status = \'failed\') AS failed_count,
                    (SELECT m.direction FROM contact_messages m WHERE m.contact_id = c.id
                        ORDER BY COALESCE(m.sent_at, m.received_at, m.created_at) DESC, m.id DESC LIMIT 1) AS last_direction
             FROM contacts c
             ORDER BY last_activity_at DESC
             LIMIT :limit OFFSET :offset'
        );
        $statement->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $statement->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $statement->execute();

        return [
            'rows' => $statement->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'total' => $total,
            'page' => $page,
            'page_count' => $pageCount,
        ];
    }

    public function conversation(int $contactId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT c.*, 
                    (SELECT COUNT(*) FROM contact_messages m WHERE m.contact_id = c.id) AS message_count,
                    (SELECT COUNT(*) FROM contact_messages m WHERE m.contact_id = c.id AND m.direction = \'in\' AND m.is_read = 0) AS unread_replies
             FROM contacts c WHERE c.id = ? LIMIT 1'
        );
        $statement->execute([$contactId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public function messages(int $contactId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM contact_messages WHERE contact_id = ? ORDER BY COALESCE(sent_at, received_at, created_at) ASC, id ASC'
        );
        $statement->execute([$contactId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function latestMessageWithId(int $contactId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM contact_messages WHERE contact_id = ? AND message_id IS NOT NULL
             ORDER BY COALESCE(sent_at, received_at, created_at) DESC, id DESC LIMIT 1'
        );
        $statement->execute([$contactId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function message(int $messageId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM contact_messages WHERE id = ? LIMIT 1');
        $statement->execute([$messageId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<string> */
    public function threadReferences(int $contactId, ?string $rootMessageId): array
    {
        $references = [];
        if ($rootMessageId !== null && $rootMessageId !== '') {
            $references[] = MailMessage::normalizeMessageId($rootMessageId);
        }

        $statement = $this->pdo->prepare(
            'SELECT message_id, references_header FROM contact_messages
             WHERE contact_id = ? AND message_id IS NOT NULL
             ORDER BY COALESCE(sent_at, received_at, created_at) ASC, id ASC'
        );
        $statement->execute([$contactId]);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (preg_match_all('/<[^<>]+>/', (string) ($row['references_header'] ?? ''), $matches) > 0) {
                foreach ($matches[0] as $reference) {
                    $references[] = MailMessage::normalizeMessageId($reference);
                }
            }
            $references[] = MailMessage::normalizeMessageId((string) $row['message_id']);
        }

        $references = array_values(array_unique(array_filter($references, static fn (string $value): bool => $value !== '')));

        // Keep the References header bounded on long threads while preserving
        // the root and the most recent parents, which drive matching.
        if (count($references) > 20) {
            $root = $references[0];
            $tail = array_slice($references, -19);
            if (!in_array($root, $tail, true)) {
                array_unshift($tail, $root);
            }
            $references = $tail;
        }

        return $references;
    }

    public function markRead(int $contactId): void
    {
        $this->pdo->prepare("UPDATE contact_messages SET is_read = 1 WHERE contact_id = ? AND direction = 'in'")->execute([$contactId]);
        $this->pdo->prepare('UPDATE contacts SET is_read = 1 WHERE id = ?')->execute([$contactId]);
    }

    public function unreadReplyCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM contact_messages WHERE direction = 'in' AND is_read = 0")->fetchColumn();
    }

    /**
     * Both inbound and outbound unmatched messages stay visible so Sent copies
     * without usable threading headers can be reconciled manually.
     *
     * @return list<array<string,mixed>>
     */
    public function unmatchedMessages(int $limit = 50, int $offset = 0): array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM contact_messages WHERE contact_id IS NULL
             ORDER BY COALESCE(received_at, sent_at, created_at) DESC, id DESC LIMIT :limit OFFSET :offset'
        );
        $statement->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $statement->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function unmatchedCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM contact_messages WHERE contact_id IS NULL')->fetchColumn();
    }

    /** Returns an outbound row only when it is genuinely retryable. */
    public function retryableMessage(int $messageId, int $contactId): ?array
    {
        $row = $this->message($messageId);
        if ($row === null
            || (int) ($row['contact_id'] ?? 0) !== $contactId
            || (string) ($row['direction'] ?? '') !== 'out'
            || (string) ($row['status'] ?? '') !== 'failed') {
            return null;
        }

        return $row;
    }

    /** @return array<string,mixed>|null */
    public function syncFailure(string $mailbox, int $uidvalidity, int $uid): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM mail_sync_failures WHERE mailbox = ? AND uidvalidity = ? AND mailbox_uid = ? LIMIT 1'
        );
        $statement->execute([$mailbox, $uidvalidity, $uid]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** Durable quarantine entry; the sync cursor may advance only after this. */
    public function recordSyncFailure(string $mailbox, int $uidvalidity, int $uid, string $direction, string $error): void
    {
        // utf8mb4 rejects invalid UTF-8 under strict mode, so never truncate a
        // multibyte character in half: the quarantine write must succeed.
        $error = $this->validUtf8($error);
        if (strlen($error) > 500) {
            $error = (function_exists('mb_strcut') ? mb_strcut($error, 0, 497, 'UTF-8') : substr($error, 0, 497)) . '...';
        }
        $attempts = (int) ($this->syncFailure($mailbox, $uidvalidity, $uid)['attempts'] ?? 0) + 1;
        $now = date('Y-m-d H:i:s');

        if ($attempts > 1) {
            $statement = $this->pdo->prepare(
                'UPDATE mail_sync_failures SET direction = ?, error_message = ?, attempts = ?, last_attempt_at = ?
                 WHERE mailbox = ? AND uidvalidity = ? AND mailbox_uid = ?'
            );
            $statement->execute([$direction, $error, $attempts, $now, $mailbox, $uidvalidity, $uid]);

            return;
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO mail_sync_failures (mailbox, uidvalidity, mailbox_uid, direction, error_message, attempts, created_at, last_attempt_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([$mailbox, $uidvalidity, $uid, $direction, $error, 1, $now, $now]);
    }

    public function clearSyncFailure(string $mailbox, int $uidvalidity, int $uid): void
    {
        $this->pdo->prepare(
            'DELETE FROM mail_sync_failures WHERE mailbox = ? AND uidvalidity = ? AND mailbox_uid = ?'
        )->execute([$mailbox, $uidvalidity, $uid]);
        $this->rewindCursor($mailbox, $uid);
    }

    public function clearSyncFailures(): int
    {
        $statement = $this->pdo->query('SELECT mailbox, MIN(mailbox_uid) AS first_uid FROM mail_sync_failures GROUP BY mailbox');
        $folders = $statement !== false ? ($statement->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        $cleared = (int) $this->pdo->exec('DELETE FROM mail_sync_failures');
        foreach ($folders as $folder) {
            $this->rewindCursor((string) $folder['mailbox'], (int) $folder['first_uid']);
        }

        return $cleared;
    }

    private function rewindCursor(string $mailbox, int $firstUid): void
    {
        if ($firstUid < 1) {
            return;
        }
        $this->pdo->prepare(
            'UPDATE mail_sync_state SET last_uid = ? WHERE mailbox = ? AND last_uid >= ?'
        )->execute([$firstUid - 1, $mailbox, $firstUid]);
    }

    public function assignUnmatched(int $messageId, int $contactId): bool
    {
        if ($this->contact($contactId) === null) {
            return false;
        }
        $statement = $this->pdo->prepare('UPDATE contact_messages SET contact_id = ? WHERE id = ? AND contact_id IS NULL');
        $statement->execute([$contactId, $messageId]);

        return $statement->rowCount() > 0;
    }

    /** @return array{uidvalidity:int, last_uid:int, last_error:?string, consecutive_failures:int} */
    public function syncState(string $mailbox): array
    {
        $statement = $this->pdo->prepare('SELECT uidvalidity, last_uid, last_error, consecutive_failures FROM mail_sync_state WHERE mailbox = ? LIMIT 1');
        $statement->execute([$mailbox]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['uidvalidity' => 0, 'last_uid' => 0, 'last_error' => null, 'consecutive_failures' => 0];
        }

        return [
            'uidvalidity' => (int) $row['uidvalidity'],
            'last_uid' => (int) $row['last_uid'],
            'last_error' => $row['last_error'] !== null ? (string) $row['last_error'] : null,
            'consecutive_failures' => (int) $row['consecutive_failures'],
        ];
    }

    public function saveSyncState(string $mailbox, int $uidvalidity, int $lastUid, ?string $error, bool $success): void
    {
        $now = date('Y-m-d H:i:s');
        $failures = $success ? 0 : $this->syncState($mailbox)['consecutive_failures'] + 1;

        $exists = $this->pdo->prepare('SELECT 1 FROM mail_sync_state WHERE mailbox = ? LIMIT 1');
        $exists->execute([$mailbox]);

        if ($exists->fetchColumn() === false) {
            try {
                $insert = $this->pdo->prepare(
                    'INSERT INTO mail_sync_state (mailbox, uidvalidity, last_uid, last_run_at, last_success_at, last_error, consecutive_failures)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $insert->execute([$mailbox, $uidvalidity, $lastUid, $now, $success ? $now : null, $error, $failures]);

                return;
            } catch (PDOException $exception) {
                if (!$this->isDuplicateError($exception)) {
                    throw $exception;
                }
                // Another process inserted the row first; fall through to UPDATE.
            }
        }

        $update = $this->pdo->prepare(
            'UPDATE mail_sync_state SET uidvalidity = ?, last_uid = ?, last_run_at = ?,
             last_success_at = CASE WHEN ? = 1 THEN ? ELSE last_success_at END,
             last_error = ?, consecutive_failures = ? WHERE mailbox = ?'
        );
        $update->execute([$uidvalidity, $lastUid, $now, $success ? 1 : 0, $now, $error, $failures, $mailbox]);
    }

    private function isDuplicateError(PDOException $exception): bool
    {
        $code = (string) $exception->getCode();

        return $code === '23000' || $code === '19';
    }

    private function validUtf8(string $value): string
    {
        if ($value === '') {
            return $value;
        }
        if (function_exists('mb_check_encoding') && mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }
        if (function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($value, 'UTF-8', 'UTF-8');
            if (is_string($converted)) {
                return $converted;
            }
        }
        $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $value);

        return is_string($converted) ? $converted : '';
    }
}

<?php
declare(strict_types=1);

/**
 * Idempotent IMAP → database synchronization for the Inbox and Sent folders.
 *
 * Uses UIDVALIDITY + UID + Message-ID for idempotency, keeps per-folder cursors
 * in mail_sync_state and never logs message bodies or credentials.
 */
final class MailSync
{
    private readonly MessageParser $parser;

    /** @var callable(string):void */
    private $logger;

    public function __construct(
        private readonly MailConfig $config,
        private readonly MailStore $store,
        private readonly ImapMailbox $mailbox,
        ?MessageParser $parser = null,
        ?callable $logger = null,
    ) {
        $this->parser = $parser ?? new MimeParser();
        $this->logger = $logger ?? static function (string $line): void {
            error_log('mail-sync: ' . $line);
        };
    }

    /**
     * @return array{ok:bool, folders:array<string,array<string,mixed>>, errors:list<string>}
     */
    public function run(): array
    {
        $summary = ['ok' => true, 'folders' => [], 'errors' => []];

        try {
            $this->mailbox->connect();
        } catch (Throwable $exception) {
            $message = $this->shorten($exception->getMessage());
            $this->log('connection failed: ' . $message);

            return ['ok' => false, 'folders' => [], 'errors' => ['connection: ' . $message]];
        }

        try {
            $folders = $this->mailbox->listFolders();
        } catch (Throwable $exception) {
            $this->log('LIST failed, falling back to configured folder names: ' . $this->shorten($exception->getMessage()));
            $folders = [];
        }

        $inbox = $this->resolveInbox($folders);
        $sent = $this->resolveSent($folders);
        $this->log('folders resolved: inbox=' . $inbox . ', sent=' . $sent);

        foreach ([['folder' => $inbox, 'direction' => 'in'], ['folder' => $sent, 'direction' => 'out']] as $target) {
            $result = $this->syncFolder($target['folder'], $target['direction']);
            $summary['folders'][$target['folder']] = $result;
            if (!$result['ok']) {
                $summary['ok'] = false;
                $summary['errors'][] = $target['folder'] . ': ' . $result['error'];
            }
        }

        try {
            $this->mailbox->logout();
        } catch (Throwable) {
            // Closing errors are not actionable for the caller.
        }

        return $summary;
    }

    /** @return array{ok:bool, imported:int, skipped:int, last_uid:int, uidvalidity:int, error:?string} */
    private function syncFolder(string $folder, string $direction): array
    {
        $state = $this->store->syncState($folder);
        $persistedUid = $state['last_uid'];
        $persistedUidvalidity = $state['uidvalidity'];
        $stage = 'select';
        $activeUid = null;

        try {
            $selected = $this->mailbox->selectFolder($folder);
            $uidvalidity = $selected['uidvalidity'] > 0 ? $selected['uidvalidity'] : $state['uidvalidity'];
            $reset = $state['uidvalidity'] !== 0 && $uidvalidity !== $state['uidvalidity'];
            $lastUid = $reset ? 0 : $state['last_uid'];
            $persistedUid = $lastUid;
            $persistedUidvalidity = $uidvalidity;
            if ($reset) {
                $this->log($folder . ': UIDVALIDITY changed, rescanning folder');
            }

            $imported = 0;
            $skipped = 0;
            $processed = 0;
            $stage = 'search';
            $uids = $this->mailbox->searchUidsSince($lastUid);
            $this->log(sprintf('%s: detected %d new UID(s) after %d', $folder, count($uids), $lastUid));
            foreach ($uids as $uid) {
                if ($uid <= $lastUid) {
                    continue;
                }
                if ($processed >= $this->config->maxMessagesPerRun) {
                    $this->log($folder . ': batch limit reached, continuing next run');
                    break;
                }
                $activeUid = $uid;
                $stage = 'deduplicate';
                if ($this->store->hasMailboxUid($folder, $uidvalidity, $uid)) {
                    $this->log(sprintf('%s uid=%d skipped=already-imported', $folder, $uid));
                    $lastUid = $uid;
                    $skipped++;
                    $activeUid = null;
                    continue;
                }
                if ($this->store->syncFailure($folder, $uidvalidity, $uid) !== null) {
                    $this->log(sprintf('%s uid=%d skipped=quarantined', $folder, $uid));
                    $lastUid = $uid;
                    $skipped++;
                    $stage = 'cursor';
                    $this->store->saveSyncState($folder, $uidvalidity, $lastUid, null, true);
                    $persistedUid = $lastUid;
                    $persistedUidvalidity = $uidvalidity;
                    $activeUid = null;
                    continue;
                }

                // Fetch/network failures are transient: rethrow so the folder
                // cursor stays at the last safely persisted UID.
                $activeUid = $uid;
                $stage = 'fetch';
                $this->log(sprintf('%s uid=%d fetching', $folder, $uid));
                $fetched = $this->mailbox->fetchMessage($uid);
                $this->log(sprintf('%s uid=%d fetched', $folder, $uid));

                $stage = 'parse';
                try {
                    $parsed = $this->parser->parse($fetched['raw']);
                    $this->log(sprintf('%s uid=%d parsed', $folder, $uid));
                } catch (Throwable $exception) {
                    $this->quarantine($folder, $direction, $uidvalidity, $uid, $exception);

                    $lastUid = $uid;
                    $skipped++;
                    $processed++;
                    $stage = 'cursor';
                    $this->store->saveSyncState($folder, $uidvalidity, $lastUid, null, true);
                    $persistedUid = $lastUid;
                    $persistedUidvalidity = $uidvalidity;
                    $activeUid = null;
                    continue;
                }

                $stage = 'import';
                try {
                    $outcome = $this->importParsed($folder, $direction, $uidvalidity, $uid, $parsed, $fetched['flags'] ?? []);
                } catch (PDOException $exception) {
                    if (!$this->isDeterministicDatabaseFailure($exception)) {
                        throw $exception;
                    }
                    $this->log(sprintf('%s uid=%d import failed: %s', $folder, $uid, $this->shorten($exception->getMessage())));
                    $this->quarantine($folder, $direction, $uidvalidity, $uid, $exception);

                    $lastUid = $uid;
                    $skipped++;
                    $processed++;
                    $stage = 'cursor';
                    $this->store->saveSyncState($folder, $uidvalidity, $lastUid, null, true);
                    $persistedUid = $lastUid;
                    $persistedUidvalidity = $uidvalidity;
                    $activeUid = null;
                    continue;
                }

                $outcome === 'imported' ? $imported++ : $skipped++;
                if ($outcome === 'duplicate') {
                    $this->log(sprintf('%s uid=%d skipped=duplicate', $folder, $uid));
                }
                $lastUid = $uid;
                $processed++;
                $stage = 'cursor';
                $this->store->saveSyncState($folder, $uidvalidity, $lastUid, null, true);
                $persistedUid = $lastUid;
                $persistedUidvalidity = $uidvalidity;
                $activeUid = null;
            }

            $stage = 'cursor';
            $this->store->saveSyncState($folder, $uidvalidity, $lastUid, null, true);
            $persistedUid = $lastUid;
            $persistedUidvalidity = $uidvalidity;

            return [
                'ok' => true,
                'imported' => $imported,
                'skipped' => $skipped,
                'last_uid' => $lastUid,
                'uidvalidity' => $uidvalidity,
                'error' => null,
            ];
        } catch (Throwable $exception) {
            $message = $this->shorten($exception->getMessage());
            $this->log(sprintf(
                '%s: %s failed%s',
                $folder,
                $stage,
                $activeUid === null ? '' : ' at uid=' . $activeUid
            ));
            $this->store->saveSyncState($folder, $persistedUidvalidity, $persistedUid, $message, false);
            $this->log($folder . ': synchronization failed: ' . $message);

            return [
                'ok' => false,
                'imported' => 0,
                'skipped' => 0,
                'last_uid' => $persistedUid,
                'uidvalidity' => $persistedUidvalidity,
                'error' => $message,
            ];
        }
    }

    private function importParsed(
        string $folder,
        string $direction,
        int $uidvalidity,
        int $uid,
        array $parsed,
        array $flags = [],
    ): string {
        $messageId = $this->toValidUtf8((string) ($parsed['message_id'] ?? ''));
        $date = isset($parsed['date']) && is_int($parsed['date']) ? date('Y-m-d H:i:s', $parsed['date']) : null;
        $bodyText = $this->toValidUtf8((string) ($parsed['body_text'] ?? ''));
        $subject = $this->toValidUtf8((string) ($parsed['subject'] ?? ''));
        $fromEmail = strtolower($this->toValidUtf8((string) ($parsed['from_email'] ?? '')));
        $fromName = $this->toValidUtf8((string) ($parsed['from_name'] ?? ''));
        $toEmails = implode(', ', array_merge($parsed['to_emails'] ?? [], $parsed['cc_emails'] ?? []));

        $contentHash = null;
        if ($messageId === '') {
            $contentHash = hash('sha256', implode("\0", [
                $folder,
                $direction,
                $fromEmail,
                strtolower($toEmails),
                MailMessage::normalizeSubject($subject),
                (string) $date,
                $bodyText,
            ]));
            if ($this->store->messageByContentHash($contentHash) !== null) {
                $this->log(sprintf('%s uid=%d skipped=duplicate-content', $folder, $uid));

                return 'duplicate';
            }
        }

        if ($direction === 'out' && $messageId !== '') {
            $existing = $this->store->messageByMessageId($messageId);
            if ($existing !== null) {
                if (empty($existing['mailbox'])) {
                    $this->store->linkMailbox((int) $existing['id'], $folder, $uidvalidity, $uid, $date);
                }

                $this->log(sprintf('%s uid=%d skipped=duplicate-message-id', $folder, $uid));

                return 'duplicate';
            }
            if ($this->store->contactForMessageId($messageId) !== null) {
                // Mailbox copy of the enquiry notification; the conversation already
                // references this Message-ID through contacts.root_message_id.
                $this->log(sprintf('%s uid=%d skipped=known-root-message', $folder, $uid));

                return 'duplicate';
            }
        }

        if ($direction === 'in' && $messageId !== '' && $this->store->isKnownMessageId($messageId)) {
            $this->log(sprintf('%s uid=%d skipped=duplicate-message-id', $folder, $uid));

            return 'duplicate';
        }

        $match = $this->store->matchContact($parsed, $direction);
        $contactId = $match['contact_id'];

        $data = [
            'contact_id' => $contactId,
            'direction' => $direction,
            'status' => $direction === 'out' ? 'sent' : 'received',
            'from_email' => $this->clip($fromEmail, 254, ''),
            'from_name' => $this->clip($fromName, 200, ''),
            'to_emails' => $this->clip($this->toValidUtf8($toEmails), 1000, ''),
            'subject' => $this->clip($subject, 500, ''),
            'body_text' => $bodyText,
            'message_id' => $messageId !== '' ? $this->clip($messageId, 255, '') : null,
            'content_hash' => $contentHash,
            'in_reply_to' => ($parsed['in_reply_to'] ?? '') !== ''
                ? $this->clip($this->toValidUtf8((string) $parsed['in_reply_to']), 255, '')
                : null,
            'references_header' => $this->referencesHeader($parsed['references'] ?? []),
            'sent_at' => $direction === 'out' ? ($date ?? date('Y-m-d H:i:s')) : null,
            'received_at' => $direction === 'in' ? ($date ?? date('Y-m-d H:i:s')) : null,
            'mailbox' => $folder,
            'mailbox_uid' => $uid,
            'uidvalidity' => $uidvalidity,
            'is_read' => $direction === 'out' || $this->hasFlag($flags, '\\Seen') ? 1 : 0,
        ];

        try {
            $this->store->insertMessage($data);
        } catch (PDOException $exception) {
            if ($this->isDuplicateError($exception)) {
                return 'duplicate';
            }
            throw $exception;
        }

        $this->log(sprintf(
            '%s uid=%d contact=%s match=%s direction=%s',
            $folder,
            $uid,
            $contactId === null ? 'unmatched' : (string) $contactId,
            $match['method'],
            $direction
        ));

        return 'imported';
    }

    /** @param array<string, array{name:string,attributes:list<string>}> $folders */
    private function resolveInbox(array $folders): string
    {
        $configured = $this->config->inboxFolder;
        if (isset($folders[$configured])) {
            return $configured;
        }
        if (isset($folders['INBOX'])) {
            return 'INBOX';
        }

        return $configured;
    }

    /** @param array<string, array{name:string,attributes:list<string>}> $folders */
    private function resolveSent(array $folders): string
    {
        $configured = $this->config->sentFolder;
        if (isset($folders[$configured])) {
            return $configured;
        }
        foreach ($folders as $name => $info) {
            if (in_array('sent', $info['attributes'], true)) {
                return $name;
            }
        }
        foreach (array_keys($folders) as $name) {
            if (preg_match('/(^|[.\/])sent( items| messages)?$/i', $name) === 1) {
                return $name;
            }
        }
        $this->log('Sent folder not discovered; using configured value "' . $configured . '".');

        return $configured;
    }

    private function quarantine(string $folder, string $direction, int $uidvalidity, int $uid, Throwable $exception): void
    {
        $message = $this->shorten($exception->getMessage());
        // If this write fails the exception escapes and the cursor is not
        // advanced, so a later run will retry the same UID.
        $this->store->recordSyncFailure($folder, $uidvalidity, $uid, $direction, $message);
        $this->log(sprintf('%s uid=%d quarantined: %s', $folder, $uid, $message));
    }

    /** @param list<string> $flags */
    private function hasFlag(array $flags, string $flag): bool
    {
        foreach ($flags as $candidate) {
            if (strcasecmp((string) $candidate, $flag) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Data exceptions (bad/oversized values) are deterministic for a given
     * message. Connection, transaction and unknown failures must abort the
     * folder instead of skipping mail.
     */
    private function isDeterministicDatabaseFailure(PDOException $exception): bool
    {
        $sqlState = (string) $exception->getCode();
        if (str_starts_with($sqlState, '22')) {
            return true;
        }
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return in_array($driverCode, [1264, 1265, 1366, 1406], true);
    }

    /** @param list<string> $references */
    private function referencesHeader(array $references): ?string
    {
        $references = array_values(array_filter(
            array_map(static fn (mixed $reference): string => trim((string) $reference), $references),
            static fn (string $reference): bool => $reference !== ''
        ));
        if ($references === []) {
            return null;
        }

        // Long threads can exceed the TEXT column. Matching only needs the
        // most recent parents, so keep the tail within 20 IDs and 60 KB.
        $references = array_slice($references, -20);
        $header = $this->toValidUtf8(implode(' ', $references));

        return $this->clip($header, 60000, '');
    }

    private function toValidUtf8(string $value): string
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

    private function isDuplicateError(PDOException $exception): bool
    {
        $code = (string) $exception->getCode();

        return $code === '23000' || $code === '19';
    }

    private function log(string $line): void
    {
        ($this->logger)($line);
    }

    private function shorten(string $message): string
    {
        $message = trim((string) preg_replace('/[\r\n\0]+/', ' ', $message));

        // Error text reaches utf8mb4 columns; truncating on a byte boundary
        // would make the row unwritable and wedge the folder cursor.
        return $this->clip($this->toValidUtf8($message), 200);
    }

    /** Keeps stored values within the column widths used by migration 007. */
    private function clip(string $value, int $limit, string $suffix = '...'): string
    {
        if (strlen($value) <= $limit) {
            return $value;
        }

        $suffixLength = strlen($suffix);
        $cut = max(0, $limit - $suffixLength);
        $value = function_exists('mb_strcut') ? mb_strcut($value, 0, $cut, 'UTF-8') : substr($value, 0, $cut);

        return $value . $suffix;
    }
}

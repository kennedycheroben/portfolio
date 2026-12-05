<?php
declare(strict_types=1);

final class FakeImapMailbox implements ImapMailbox
{
    /** @var array<string, array{name:string, attributes:list<string>}> */
    public array $folders = [
        'INBOX' => ['name' => 'INBOX', 'attributes' => ['hasnochildren']],
        'Sent' => ['name' => 'Sent', 'attributes' => ['sent', 'hasnochildren']],
    ];

    /** @var array<string, array<int, string>> folder => uid => raw message */
    public array $messages = ['INBOX' => [], 'Sent' => []];

    /** @var array<string, int> */
    public array $uidvalidity = ['INBOX' => 1000, 'Sent' => 2000];

    /** @var array<string, array<int, list<string>>> folder => uid => flags */
    public array $flags = ['INBOX' => [], 'Sent' => []];

    public ?string $failFolder = null;

    public ?int $failFetchUid = null;

    public bool $connected = false;

    public bool $loggedOut = false;

    private string $selected = 'INBOX';

    public function connect(): void
    {
        $this->connected = true;
    }

    public function listFolders(): array
    {
        return $this->folders;
    }

    public function selectFolder(string $folder): array
    {
        if ($this->failFolder === $folder) {
            $this->failFolder = null;
            throw new MailException('Simulated SELECT failure.');
        }
        if (!isset($this->messages[$folder])) {
            throw new MailException('No such folder: ' . $folder);
        }
        $this->selected = $folder;

        return ['exists' => count($this->messages[$folder]), 'uidvalidity' => $this->uidvalidity[$folder] ?? 0];
    }

    public function searchUidsSince(int $lastUid): array
    {
        $uids = [];
        foreach (array_keys($this->messages[$this->selected] ?? []) as $uid) {
            if ((int) $uid > $lastUid) {
                $uids[] = (int) $uid;
            }
        }
        sort($uids);

        return $uids;
    }

    public function fetchMessage(int $uid): array
    {
        if ($this->failFetchUid === $uid) {
            $this->failFetchUid = null;
            throw new MailException('Simulated FETCH failure.');
        }
        $raw = $this->messages[$this->selected][$uid] ?? null;
        if (!is_string($raw)) {
            throw new MailException('Message not found: ' . $uid);
        }

        return ['uid' => $uid, 'flags' => $this->flags[$this->selected][$uid] ?? [], 'raw' => $raw];
    }

    public function logout(): void
    {
        $this->loggedOut = true;
    }
}

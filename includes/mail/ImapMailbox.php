<?php
declare(strict_types=1);

interface ImapMailbox
{
    public function connect(): void;

    /** @return array<string, array{name:string,attributes:list<string>}> */
    public function listFolders(): array;

    /** @return array{exists:int, uidvalidity:int} */
    public function selectFolder(string $folder): array;

    /** @return list<int> */
    public function searchUidsSince(int $lastUid): array;

    /** @return array{uid:int, flags:list<string>, raw:string} */
    public function fetchMessage(int $uid): array;

    public function logout(): void;
}

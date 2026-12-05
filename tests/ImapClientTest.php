<?php
declare(strict_types=1);

namespace Portfolio\Tests;

use ImapClient;
use MailConfig;
use MailException;
use PHPUnit\Framework\TestCase;
use ScriptedImapSocket;

final class ImapClientTest extends TestCase
{
    private function client(ScriptedImapSocket $socket, ?MailConfig $config = null): ImapClient
    {
        $config ??= \portfolio_test_config();

        return new ImapClient($config, static fn (string $host, int $port, string $encryption, int $timeout): ScriptedImapSocket => $socket);
    }

    public function testLoginListSelectSearchAndFetch(): void
    {
        $raw = \portfolio_test_message(['headers' => ['Message-ID' => '<imap-9@example.com>']]);
        $socket = new ScriptedImapSocket([
            ['line' => '* OK Dovecot ready'],
            ['line' => '{TAG} OK Logged in'],
            ['line' => '* LIST (\HasNoChildren) "/" "INBOX"'],
            ['line' => '* LIST (\Sent \HasNoChildren) "/" "Sent"'],
            ['line' => '{TAG} OK List completed'],
            ['line' => '* 2 EXISTS'],
            ['line' => '* OK [UIDVALIDITY 4242] UIDs valid'],
            ['line' => '{TAG} OK [READ-WRITE] Select completed'],
            ['line' => '* SEARCH 7 9'],
            ['line' => '{TAG} OK Search completed'],
            ['line' => '* 1 FETCH (UID 9 FLAGS (\Seen) BODY[] {' . strlen($raw) . '}', 'literal' => $raw],
            ['line' => '{TAG} OK Fetch completed'],
        ]);

        $client = $this->client($socket);
        $client->connect();

        $folders = $client->listFolders();
        $this->assertArrayHasKey('INBOX', $folders);
        $this->assertArrayHasKey('Sent', $folders);
        $this->assertContains('sent', $folders['Sent']['attributes']);

        $selected = $client->selectFolder('INBOX');
        $this->assertSame(2, $selected['exists']);
        $this->assertSame(4242, $selected['uidvalidity']);

        $this->assertSame([9], $client->searchUidsSince(7));
        $this->assertStringContainsString('UID SEARCH UID 7:*', implode('', $socket->written));

        $fetched = $client->fetchMessage(9);
        $this->assertSame(9, $fetched['uid']);
        $this->assertContains('\Seen', $fetched['flags']);
        $this->assertStringContainsString('<imap-9@example.com>', $fetched['raw']);
        $this->assertStringContainsString("Thanks, that sounds good.", $fetched['raw']);
        $this->assertStringContainsString('UID FETCH 9 (UID FLAGS BODY.PEEK[])', implode('', $socket->written));
    }

    public function testAuthenticationFallsBackToPlainWithContinuation(): void
    {
        $socket = new ScriptedImapSocket([
            ['line' => '* OK ready'],
            ['line' => '{TAG} NO [AUTHENTICATIONFAILED] Invalid credentials'],
            ['line' => '+ '],
            ['line' => '{TAG} OK Logged in'],
        ]);

        $this->client($socket)->connect();

        $payload = base64_decode(rtrim($socket->lastWritten(), "\r\n"), true);
        $this->assertIsString($payload);
        $this->assertStringContainsString('contact@kennedycheroben.co.ke', $payload);
        $this->assertStringContainsString('test-only-password', $payload);
    }

    public function testRejectedGreetingThrows(): void
    {
        $socket = new ScriptedImapSocket([['line' => '* BYE Too many connections']]);

        $this->expectException(MailException::class);
        $this->client($socket)->connect();
    }

    public function testMissingMessageBodyThrows(): void
    {
        $socket = new ScriptedImapSocket([
            ['line' => '* OK ready'],
            ['line' => '{TAG} OK Logged in'],
            ['line' => '* 0 EXISTS'],
            ['line' => '{TAG} OK Select completed'],
            ['line' => '* SEARCH 5'],
            ['line' => '{TAG} OK Search completed'],
            ['line' => '* 1 FETCH (UID 5 FLAGS ())'],
            ['line' => '{TAG} OK Fetch completed'],
        ]);

        $client = $this->client($socket);
        $client->connect();
        $client->selectFolder('INBOX');

        $this->expectException(MailException::class);
        $client->fetchMessage(5);
    }

    public function testFolderNameReturnedAsALiteralIsPreserved(): void
    {
        $socket = new ScriptedImapSocket([
            ['line' => '* OK ready'],
            ['line' => '{TAG} OK Logged in'],
            ['line' => '* LIST (\Sent) "/" {10}', 'literal' => 'Sent Items', 'remainder' => ''],
            ['line' => '{TAG} OK List completed'],
        ]);

        $client = $this->client($socket);
        $client->connect();
        $folders = $client->listFolders();

        $this->assertArrayHasKey('Sent Items', $folders);
        $this->assertContains('sent', $folders['Sent Items']['attributes']);
    }

    public function testModifiedUtf7FolderNamesAreDecodedAndEncoded(): void
    {
        $socket = new ScriptedImapSocket([
            ['line' => '* OK ready'],
            ['line' => '{TAG} OK Logged in'],
            ['line' => '* LIST (\HasNoChildren) "/" "Entw&APw-rfe"'],
            ['line' => '{TAG} OK List completed'],
            ['line' => '* 0 EXISTS'],
            ['line' => '{TAG} OK Select completed'],
        ]);

        $client = $this->client($socket);
        $client->connect();
        $folders = $client->listFolders();

        $this->assertArrayHasKey('Entwürfe', $folders);
        $client->selectFolder('Entwürfe');
        $this->assertStringContainsString('SELECT "Entw&APw-rfe"', implode('', $socket->written));
    }

    public function testCredentialsWithControlCharactersAreRejected(): void
    {
        $socket = new ScriptedImapSocket([
            ['line' => '* OK ready'],
        ]);
        $config = \portfolio_test_config(['imapPassword' => "secret\r\nA0002 LOGOUT"]);

        $this->expectException(MailException::class);
        $this->client($socket, $config)->connect();
    }

    public function testFolderNamesWithSpacesAreUnquoted(): void
    {
        $socket = new ScriptedImapSocket([
            ['line' => '* OK ready'],
            ['line' => '{TAG} OK Logged in'],
            ['line' => '* LIST (\Sent) "/" "Sent Items"'],
            ['line' => '{TAG} OK List completed'],
        ]);

        $client = $this->client($socket);
        $client->connect();

        $folders = $client->listFolders();
        $this->assertArrayHasKey('Sent Items', $folders);
    }
}

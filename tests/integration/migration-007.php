<?php
declare(strict_types=1);

/**
 * Disposable MySQL 8 validation for migration 007_contact_threads.sql.
 *
 * Safety guard: this script refuses to run unless CI=true (or
 * APP_ENV=testing), the database host is local, and the database name carries
 * a ci/test marker. Never point it at production.
 *
 * It verifies: clean application, idempotent second application, tables,
 * columns, indexes, existing contact preservation, foreign-key cascade and
 * rejection, unique constraints, and idempotent rollback without touching the
 * pre-existing contacts row.
 */

$ci = getenv('CI') === 'true' || getenv('APP_ENV') === 'testing';
$host = (string) (getenv('DB_HOST') ?: '127.0.0.1');
$port = (string) (getenv('DB_PORT') ?: '3306');
$name = (string) (getenv('DB_NAME') ?: '');
$user = (string) (getenv('DB_USER') ?: 'root');
$pass = (string) (getenv('DB_PASS') ?: '');

function fail(string $message): never
{
    fwrite(STDERR, 'migration-007: FAIL: ' . $message . "\n");
    exit(1);
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fail($message);
    }
    fwrite(STDOUT, 'migration-007: ok: ' . $message . "\n");
}

if (!$ci) {
    fail('refusing to run without CI=true or APP_ENV=testing');
}
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    fail('refusing non-local DB_HOST: ' . $host);
}
if (preg_match('/(?:^|_)(?:ci|test)(?:_|$)/i', $name) !== 1) {
    fail('refusing DB_NAME without a ci/test marker');
}

$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name);
try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (PDOException $exception) {
    fail('database connection failed: ' . $exception->getMessage());
}

function runSqlFile(PDO $pdo, string $path): void
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        fail('cannot read ' . $path);
    }

    $clean = [];
    foreach (preg_split('/\R/', $sql) ?: [] as $line) {
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--')) {
            continue;
        }
        $inlineComment = strpos($line, ' --');
        if ($inlineComment !== false) {
            $line = substr($line, 0, $inlineComment);
        }
        $clean[] = $line;
    }

    foreach (preg_split('/;\s*(?:\R|$)/', implode("\n", $clean)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement === '') {
            continue;
        }
        try {
            $result = $pdo->query($statement);
            if ($result !== false) {
                $result->closeCursor();
            }
        } catch (PDOException $exception) {
            fail('SQL failed: ' . $exception->getMessage());
        }
    }
}

function tableExists(PDO $pdo, string $table): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $statement->execute([$table]);

    return (int) $statement->fetchColumn() === 1;
}

function columnExists(PDO $pdo, string $table, string $column): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
    );
    $statement->execute([$table, $column]);

    return (int) $statement->fetchColumn() > 0;
}

function indexExists(PDO $pdo, string $table, string $index): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?'
    );
    $statement->execute([$table, $index]);

    return (int) $statement->fetchColumn() > 0;
}

function expectFailure(PDO $pdo, callable $operation, string $label): void
{
    try {
        $operation();
    } catch (PDOException) {
        fwrite(STDOUT, 'migration-007: ok: ' . $label . " rejected\n");

        return;
    }

    fail($label . ' was accepted');
}

function insertContact(PDO $pdo, string $name, string $email, string $message): int
{
    $statement = $pdo->prepare(
        'INSERT INTO contacts (name, email, subject, message, is_read, created_at) VALUES (?, ?, ?, ?, 0, ?)'
    );
    $statement->execute([$name, $email, 'CI migration validation', $message, '2026-01-01 00:00:00']);

    return (int) $pdo->lastInsertId();
}

function insertMessage(
    PDO $pdo,
    ?int $contactId,
    ?string $messageId,
    ?string $contentHash,
    ?string $mailbox,
    ?int $uid,
    ?int $uidvalidity
): void {
    $statement = $pdo->prepare(
        'INSERT INTO contact_messages '
        . '(contact_id, direction, body_text, message_id, content_hash, mailbox, mailbox_uid, uidvalidity) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->execute([
        $contactId,
        'in',
        'migration validation body',
        $messageId,
        $contentHash,
        $mailbox,
        $uid,
        $uidvalidity,
    ]);
}

// Start from a clean, disposable database state.
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['contact_messages', 'mail_sync_state', 'mail_sync_failures', 'contacts'] as $table) {
    $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

runSqlFile($pdo, __DIR__ . '/../fixtures/mysql-base-schema.sql');
$sentinelId = insertContact($pdo, 'Sentinel', 'sentinel@example.test', 'preserve this message');

// Apply twice: the migration must be idempotent.
runSqlFile($pdo, __DIR__ . '/../../migrations/007_contact_threads.sql');
runSqlFile($pdo, __DIR__ . '/../../migrations/007_contact_threads.sql');

foreach (['contact_messages', 'mail_sync_state', 'mail_sync_failures'] as $table) {
    check(tableExists($pdo, $table), 'table ' . $table . ' exists');
}
foreach (['thread_token', 'root_message_id'] as $column) {
    check(columnExists($pdo, 'contacts', $column), 'contacts.' . $column . ' exists');
}
foreach ([
    ['contacts', 'uq_contacts_thread_token'],
    ['contacts', 'idx_contacts_email'],
    ['contacts', 'idx_contacts_root_message_id'],
    ['contact_messages', 'uq_contact_messages_message_id'],
    ['contact_messages', 'uq_contact_messages_content_hash'],
    ['contact_messages', 'uq_contact_messages_mailbox_uid'],
    ['mail_sync_failures', 'uq_mail_sync_failures_uid'],
] as [$table, $index]) {
    check(indexExists($pdo, $table, $index), 'index ' . $index . ' exists');
}

$statement = $pdo->prepare('SELECT message FROM contacts WHERE id = ?');
$statement->execute([$sentinelId]);
check(
    (string) $statement->fetchColumn() === 'preserve this message',
    'existing contact data preserved after migration'
);

// Foreign-key cascade.
$cascadeContact = insertContact($pdo, 'Cascade', 'cascade@example.test', 'cascade');
insertMessage($pdo, $cascadeContact, null, null, null, null, null);
$pdo->prepare('DELETE FROM contacts WHERE id = ?')->execute([$cascadeContact]);
$statement = $pdo->prepare('SELECT COUNT(*) FROM contact_messages WHERE contact_id = ?');
$statement->execute([$cascadeContact]);
check((int) $statement->fetchColumn() === 0, 'foreign key cascade deletes thread rows');

// Foreign key rejects an orphan.
expectFailure(
    $pdo,
    static fn () => insertMessage($pdo, 999999, null, null, null, null, null),
    'orphan contact_id'
);

// Unique constraints.
insertMessage($pdo, null, '<dup@example.test>', null, 'INBOX', 1, 1);
expectFailure(
    $pdo,
    static fn () => insertMessage($pdo, null, '<dup@example.test>', null, 'INBOX', 2, 1),
    'duplicate message_id'
);

insertMessage($pdo, null, null, str_repeat('a', 64), 'INBOX', 3, 1);
expectFailure(
    $pdo,
    static fn () => insertMessage($pdo, null, null, str_repeat('a', 64), 'INBOX', 4, 1),
    'duplicate content_hash'
);

insertMessage($pdo, null, null, null, 'Sent', 1, 1);
expectFailure(
    $pdo,
    static fn () => insertMessage($pdo, null, null, null, 'Sent', 1, 1),
    'duplicate mailbox/UID'
);

// Roll back twice: idempotent and non-destructive for the base table.
runSqlFile($pdo, __DIR__ . '/../../migrations/007_contact_threads.rollback.sql');
runSqlFile($pdo, __DIR__ . '/../../migrations/007_contact_threads.rollback.sql');

foreach (['contact_messages', 'mail_sync_state', 'mail_sync_failures'] as $table) {
    check(!tableExists($pdo, $table), 'table ' . $table . ' removed by rollback');
}
foreach (['thread_token', 'root_message_id'] as $column) {
    check(!columnExists($pdo, 'contacts', $column), 'contacts.' . $column . ' removed by rollback');
}
foreach (['uq_contacts_thread_token', 'idx_contacts_email', 'idx_contacts_root_message_id'] as $index) {
    check(!indexExists($pdo, 'contacts', $index), 'index ' . $index . ' removed by rollback');
}

$statement = $pdo->prepare('SELECT message FROM contacts WHERE id = ?');
$statement->execute([$sentinelId]);
check(
    (string) $statement->fetchColumn() === 'preserve this message',
    'existing contact data preserved after rollback'
);

fwrite(STDOUT, "migration-007: PASS\n");

<?php
declare(strict_types=1);

/**
 * CLI-only IMAP synchronization entry point for cPanel Cron.
 *
 * Exit codes:
 *   0  synchronization completed (or another run holds the lock)
 *   1  one or more folders failed or the log/lock could not be initialised;
 *      cursors were preserved for retry
 *   2  configuration/database dependency missing
 *
 * Usage: /usr/local/bin/php bin/sync-mail.php [--quiet] [--retry-failures]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("Forbidden. This script runs from the command line only.\n");
}

$applicationRoot = dirname(__DIR__);
require_once $applicationRoot . '/includes/bootstrap.php';
require_once $applicationRoot . '/includes/mail.php';

$arguments = array_slice($argv ?? [], 1);
$quiet = in_array('--quiet', $arguments, true);
$retryFailures = in_array('--retry-failures', $arguments, true);

$config = MailConfig::fromEnvironment();
$logFile = $config->logFile;
$logDirectory = dirname($logFile);
if (!is_dir($logDirectory)) {
    @mkdir($logDirectory, 0750, true);
}

$logExisted = file_exists($logFile);
$logHandle = @fopen($logFile, 'a');
if ($logHandle === false) {
    fwrite(STDERR, 'Unable to open the mail synchronization log at ' . $logFile . ".\n");
    exit(1);
}
fclose($logHandle);
if (!$logExisted) {
    @chmod($logFile, 0600);
}

$logger = static function (string $line) use ($logFile, $quiet): void {
    $message = '[' . date('c') . '] ' . $line . "\n";
    $isNew = !file_exists($logFile);
    @file_put_contents($logFile, $message, FILE_APPEND | LOCK_EX);
    if ($isNew) {
        @chmod($logFile, 0600);
    }
    if (!$quiet) {
        fwrite(STDERR, $message);
    }
};

// Single-run lock: overlapping cron invocations exit quietly instead of
// importing the same messages twice.
$lockPath = $logDirectory . '/mail-sync.lock';
$lockHandle = @fopen($lockPath, 'c');
if ($lockHandle === false) {
    fwrite(STDERR, 'Unable to open the mail synchronization lock at ' . $lockPath . ".\n");
    exit(1);
}
if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    fclose($lockHandle);
    $logger('Another synchronization run is already active; exiting.');
    exit(0);
}

define('DB_OPTIONAL', true);
require $applicationRoot . '/includes/db.php';

if (!isset($pdo) || !$pdo instanceof PDO) {
    $logger('Database is unavailable; check DB_* configuration.');
    exit(2);
}

if (!$config->imapReady()) {
    $logger('IMAP credentials are incomplete or insecure; set IMAP_HOST, IMAP_USER and IMAP_PASS, and use SSL/STARTTLS in production.');
    exit(2);
}

try {
    $store = new MailStore($pdo);
    if ($retryFailures) {
        $cleared = $store->clearSyncFailures();
        $logger('Cleared ' . $cleared . ' quarantined synchronization failure(s) for retry.');
    }

    $mailbox = new ImapClient($config);
    $sync = new MailSync($config, $store, $mailbox, null, $logger);
    $summary = $sync->run();

    foreach ($summary['folders'] as $folder => $result) {
        $logger(sprintf(
            '%s: imported=%d skipped=%d last_uid=%d uidvalidity=%d%s',
            $folder,
            (int) $result['imported'],
            (int) $result['skipped'],
            (int) $result['last_uid'],
            (int) $result['uidvalidity'],
            $result['ok'] ? '' : ' error=' . (string) $result['error']
        ));
    }

    if ($summary['ok']) {
        $logger('Synchronization completed successfully.');
        exit(0);
    }

    $logger('Synchronization completed with errors: ' . implode('; ', $summary['errors']));
    exit(1);
} catch (Throwable $exception) {
    $logger('Unexpected synchronization failure: ' . preg_replace('/[\r\n]+/', ' ', $exception->getMessage()));
    exit(1);
}

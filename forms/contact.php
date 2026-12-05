<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}

verify_csrf();
$startedAt = filter_input(INPUT_POST, 'started_at', FILTER_VALIDATE_INT) ?: (filter_var($_POST['started_at'] ?? null, FILTER_VALIDATE_INT) ?: null);
if (input_string($_POST, 'website') !== '' || !$startedAt || time() - $startedAt < 3) {
    redirect(site_url('contact.php?status=sent'));
}
if (!rate_limit('contact', 5, 3600)) {
    http_response_code(429);
    exit('Too many messages. Please try again later.');
}

$name = input_string($_POST, 'name');
$email = input_string($_POST, 'email');
$subject = input_string($_POST, 'subject');
$message = input_string($_POST, 'message');
$allowedSubjects = ['Full-stack web application', 'Responsive website', 'UI/UX design', 'Maintenance or improvements', 'Something else'];

if ($name === '' || text_length($name) > 80
    || !filter_var($email, FILTER_VALIDATE_EMAIL) || text_length($email) > 160
    || !in_array($subject, $allowedSubjects, true)
    || text_length($message) < 20 || text_length($message) > 3000
    || preg_match('/[\r\n]/', $email)) {
    redirect(site_url('contact.php?status=error'));
}

try {
    define('DB_OPTIONAL', true);
    require __DIR__ . '/../includes/db.php';
    require_once __DIR__ . '/../includes/mail.php';

    $stored = false;
    $notified = false;
    $contactId = 0;
    $store = null;

    if ($pdo instanceof PDO) {
        $statement = $pdo->prepare('INSERT INTO contacts (name, email, subject, message) VALUES (?, ?, ?, ?)');
        $statement->execute([$name, $email, $subject, $message]);
        $stored = true;
        $contactId = (int) $pdo->lastInsertId();
        $store = new MailStore($pdo);
        try {
            $store->ensureThreadToken(['id' => $contactId, 'thread_token' => null]);
        } catch (Throwable $tokenFailure) {
            error_log('Portfolio conversation token failed: ' . $tokenFailure->getMessage());
        }
    }

    $mailConfig = MailConfig::fromEnvironment();
    if ($mailConfig->smtpReady()) {
        try {
            $notifier = new EnquiryNotifier($mailConfig, $store);
            $outcome = $notifier->notify($contactId, $name, $email, $subject, $message);
            $notified = $outcome['sent'];
            if (!$notified) {
                error_log('Portfolio SMTP notification failed for enquiry ' . $contactId . ' (stored=' . ($stored ? 'yes' : 'no') . '): ' . $outcome['result']->error);
            }
        } catch (Throwable $mailFailure) {
            error_log('Portfolio notification error: ' . $mailFailure->getMessage());
        }
    }

    if (!$stored && !$notified) {
        throw new RuntimeException('No contact delivery service is currently available.');
    }
} catch (Throwable $exception) {
    error_log('Portfolio contact submission failed: ' . $exception->getMessage());
    redirect(site_url('contact.php?status=error'));
}

redirect(site_url('contact.php?status=sent'));

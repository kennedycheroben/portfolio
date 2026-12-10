<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireAdmin();
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/mail.php';

if (!$pdo instanceof PDO) {
    http_response_code(503);
    exit('Database connection unavailable.');
}

$store = new MailStore($pdo);
$contactId = (int) (filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT) ?: 0);

try {
    $contact = $store->conversation($contactId);
} catch (Throwable $exception) {
    error_log('Conversation view unavailable: ' . $exception->getMessage());
    http_response_code(503);
    exit('The email conversation tables are not available yet. Apply migration 007_contact_threads.sql first.');
}

if ($contact === null) {
    http_response_code(404);
    exit('Conversation not found.');
}

$config = MailConfig::fromEnvironment();
$smtpReady = $config->smtpReady();
$error = '';
$draft = '';

$replyToAddress = static function () use ($config, $contact, $contactId): string {
    if ($config->usePlusToken && !empty($contact['thread_token'])) {
        return $config->plusAddress($contactId, (string) $contact['thread_token']);
    }

    return $config->mailboxAddress();
};

$threadSubject = static function () use ($store, $contactId, $contact): string {
    $latest = $store->latestMessageWithId($contactId);
    if ($latest !== null && trim((string) $latest['subject']) !== '') {
        return MailMessage::replySubject((string) $latest['subject']);
    }

    return MailMessage::replySubject('Portfolio enquiry: ' . (string) $contact['subject']);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = input_string($_POST, 'action');

    if ($action === 'send') {
        $draft = input_string($_POST, 'body', false);
        $body = trim($draft);

        if (text_length($body) < 2) {
            $error = 'Write a reply before sending.';
        } elseif (text_length($body) > 20000) {
            $error = 'Replies are limited to 20,000 characters.';
        } elseif (!$smtpReady) {
            $error = 'SMTP is not configured yet, so the reply cannot be sent.';
        } else {
            try {
                $references = $store->threadReferences($contactId, $contact['root_message_id'] ?? null);
                $inReplyTo = $references !== [] ? $references[count($references) - 1] : null;
                $subject = $threadSubject();

                $mail = new MailMessage(
                    $config->fromEmail,
                    $config->fromName,
                    (string) $contact['email'],
                    $subject,
                    $body,
                    $replyToAddress(),
                    null,
                    $inReplyTo,
                    $references,
                );

                $rowId = $store->insertMessage([
                    'contact_id' => $contactId,
                    'direction' => 'out',
                    'status' => 'queued',
                    'from_email' => $config->fromEmail,
                    'from_name' => $config->fromName,
                    'to_emails' => (string) $contact['email'],
                    'subject' => $subject,
                    'body_text' => $body,
                    'message_id' => $mail->messageId,
                    'in_reply_to' => $mail->inReplyTo,
                    'references_header' => $mail->references !== [] ? implode(' ', $mail->references) : null,
                    'is_read' => 1,
                    'created_by' => isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null,
                ]);

                $result = (new SmtpTransport($config))->send($mail);
                $store->updateOutbound($rowId, $result->ok ? 'sent' : 'failed', $result->ok ? null : $result->error);
                $store->markRead($contactId);

                redirect('conversation.php?id=' . $contactId . ($result->ok ? '&sent=1' : '&failed=1'));
            } catch (Throwable $exception) {
                error_log('Admin reply failed: ' . $exception->getMessage());
                $error = 'The reply could not be sent. ' . text_excerpt($exception->getMessage(), 160);
                $draft = $body;
            }
        }
    } elseif ($action === 'retry') {
        $messageRowId = (int) (filter_input(INPUT_POST, 'message_id', FILTER_VALIDATE_INT) ?: 0);
        $row = $store->retryableMessage($messageRowId, $contactId);

        if ($row === null) {
            $error = 'Only a failed message in this conversation can be retried.';
        } elseif (!$smtpReady) {
            $error = 'SMTP is not configured yet, so the message cannot be retried.';
        } else {
            try {
                $recipient = (string) $contact['email'];
                if (preg_match('/[^,\s<>]+@[^,\s<>]+/', (string) $row['to_emails'], $matches) === 1) {
                    $recipient = $matches[0];
                }
                $references = [];
                if (preg_match_all('/<[^<>]+>/', (string) ($row['references_header'] ?? ''), $matches) > 0) {
                    $references = $matches[0];
                }

                $mail = new MailMessage(
                    $config->fromEmail,
                    $config->fromName,
                    $recipient,
                    (string) $row['subject'],
                    (string) $row['body_text'],
                    $replyToAddress(),
                    (string) $row['message_id'],
                    $row['in_reply_to'] !== null ? (string) $row['in_reply_to'] : null,
                    $references,
                );

                $result = (new SmtpTransport($config))->send($mail);
                $store->updateOutbound($messageRowId, $result->ok ? 'sent' : 'failed', $result->ok ? null : $result->error);

                redirect('conversation.php?id=' . $contactId . ($result->ok ? '&sent=1' : '&failed=1'));
            } catch (Throwable $exception) {
                error_log('Admin retry failed: ' . $exception->getMessage());
                $error = 'The message could not be retried. ' . text_excerpt($exception->getMessage(), 160);
            }
        }
    }
}

try {
    $store->markRead($contactId);
    $messages = $store->messages($contactId);
} catch (Throwable $exception) {
    error_log('Conversation messages unavailable: ' . $exception->getMessage());
    http_response_code(503);
    exit('The email conversation tables are not available yet. Apply migration 007_contact_threads.sql first.');
}

$adminPageTitle = 'Conversation — ' . (string) $contact['subject'];
$adminActiveNav = 'messages';
require __DIR__ . '/includes/admin-head.php';
require __DIR__ . '/includes/admin-sidebar.php';
?>
<main class="admin-main" id="main-content">
  <div class="d-flex justify-content-between align-items-start mb-4 flex-wrap gap-3">
    <div>
      <a href="messages.php" class="text-decoration-none mb-1 d-inline-block" style="color: var(--admin-accent); font-size: 0.875rem;">
        <i class="bi bi-arrow-left"></i> Back to messages
      </a>
      <h1 class="mb-1"><?= e($contact['subject']) ?></h1>
      <div class="msg-meta-info">
        <strong><?= e($contact['name']) ?></strong> &lt;<a href="mailto:<?= e($contact['email']) ?>" style="color: var(--admin-accent); text-decoration: none;"><?= e($contact['email']) ?></a>&gt;
        &middot; received <?= date('M j, Y g:i A', strtotime((string) $contact['created_at'])) ?>
        &middot; <?= count($messages) ?> <?= count($messages) === 1 ? 'message' : 'messages' ?> in thread
      </div>
    </div>
    <div class="msg-actions">
      <span class="badge-unread" style="background: var(--admin-surface-card); color: var(--admin-text); border: 1px solid var(--admin-border);">
        <i class="bi bi-envelope-paper me-1" aria-hidden="true"></i><?= e($config->mailboxAddress() !== '' ? $config->mailboxAddress() : 'Mailbox not configured') ?>
      </span>
    </div>
  </div>

  <?php if (isset($_GET['sent'])): ?>
    <div class="alert alert-success" role="status"><i class="bi bi-check-circle-fill me-2" aria-hidden="true"></i> Reply sent and recorded in this conversation.</div>
  <?php elseif (isset($_GET['failed'])): ?>
    <div class="alert alert-danger" role="alert"><i class="bi bi-exclamation-triangle-fill me-2" aria-hidden="true"></i> Delivery failed. The message was saved so you can retry it.</div>
  <?php endif; ?>

  <?php if ($error !== ''): ?>
    <div class="alert alert-danger" role="alert"><i class="bi bi-exclamation-triangle-fill me-2" aria-hidden="true"></i> <?= e($error) ?></div>
  <?php endif; ?>

  <article class="msg-card">
    <div class="msg-header">
      <div>
        <div class="msg-subject">Original enquiry</div>
        <div class="msg-meta-info">
          <?= e($contact['subject']) ?> &middot; <?= date('M j, Y g:i A', strtotime((string) $contact['created_at'])) ?>
        </div>
      </div>
    </div>
    <div class="msg-body"><?= MailView::fullBody((string) $contact['message']) ?></div>
  </article>

  <?php if ($messages === []): ?>
    <div class="card">
      <div class="card-body text-center py-4">
        <p class="mb-0" style="color: var(--admin-text-muted);">No email has been sent or received for this enquiry yet. Your first reply will start the thread.</p>
      </div>
    </div>
  <?php else: ?>
    <?php foreach ($messages as $message): ?>
      <?php
      $inbound = (string) $message['direction'] === 'in';
      $status = (string) $message['status'];
      $statusColour = match ($status) {
          'sent' => '#065f46',
          'failed' => '#7f1d1d',
          'queued' => '#78350f',
          default => '#1e3a8a',
      };
      $statusTextColour = $status === 'failed' ? '#fecaca' : '#dbeafe';
      $displayDate = $message['sent_at'] ?: ($message['received_at'] ?: $message['created_at']);
      ?>
      <article class="msg-card <?= $inbound && empty($message['is_read']) ? 'unread' : '' ?>">
        <div class="msg-header">
          <div>
            <div class="msg-subject">
              <span class="badge-unread me-2" style="background: <?= $inbound ? '#1e3a8a' : '#065f46' ?>; color: #dbeafe; font-weight: 600;">
                <i class="bi <?= $inbound ? 'bi-arrow-down-left' : 'bi-arrow-up-right' ?> me-1" aria-hidden="true"></i><?= $inbound ? 'Received' : 'Sent' ?>
              </span>
              <?= e((string) ($message['subject'] ?: '(no subject)')) ?>
            </div>
            <div class="msg-meta-info">
              <?= e((string) (trim((string) $message['from_name']) !== '' ? $message['from_name'] . ' <' . $message['from_email'] . '>' : $message['from_email'])) ?>
              &rarr; <?= e((string) $message['to_emails']) ?>
              &middot; <?= date('M j, Y g:i A', strtotime((string) $displayDate)) ?>
            </div>
          </div>
          <div class="msg-actions">
            <span class="badge-unread" style="background: <?= $statusColour ?>; color: <?= $statusTextColour ?>;"><?= e(ucfirst($status)) ?></span>
            <?php if (!$inbound && $status === 'failed'): ?>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) $contactId ?>">
                <input type="hidden" name="action" value="retry">
                <input type="hidden" name="message_id" value="<?= (int) $message['id'] ?>">
                <button type="submit" class="btn-admin-view btn-sm"><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i> Retry</button>
              </form>
            <?php endif; ?>
          </div>
        </div>
        <div class="msg-body"><?= MailView::body((string) $message['body_text']) ?></div>
        <?php if ($status === 'failed' && (string) $message['error_message'] !== ''): ?>
          <div class="msg-body" style="padding-top: 0; color: #f87171; font-size: 0.8125rem;">
            <i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>Delivery error: <?= e((string) $message['error_message']) ?>
          </div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  <?php endif; ?>

  <?php if ($smtpReady): ?>
    <div class="form-card mt-4">
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) $contactId ?>">
        <input type="hidden" name="action" value="send">

        <label class="form-label" for="replyBody">Reply to <?= e($contact['name']) ?></label>
        <textarea id="replyBody" name="body" class="form-control" rows="8" maxlength="20000" required placeholder="Write a plain-text reply…"><?= e($draft) ?></textarea>
        <div class="form-text">
          Sent as <?= e($config->fromEmail) ?> through <?= e($config->smtpHost) ?>:<?= (int) $config->smtpPort ?>.
          Reply-To: <?= e($replyToAddress()) ?>.
        </div>

        <button type="submit" class="btn-accent mt-3"><i class="bi bi-send me-1" aria-hidden="true"></i> Send reply</button>
      </form>
    </div>
  <?php else: ?>
    <div class="alert alert-warning" role="alert">
      <i class="bi bi-exclamation-triangle-fill me-2" aria-hidden="true"></i>
      SMTP is not configured on this server yet. Add the mailbox credentials to the environment file to enable replies.
    </div>
  <?php endif; ?>
</main>
<?php require __DIR__ . '/includes/admin-footer.php'; ?>

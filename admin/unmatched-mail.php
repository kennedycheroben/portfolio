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
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = input_string($_POST, 'action');
    $messageId = (int) (filter_input(INPUT_POST, 'message_id', FILTER_VALIDATE_INT) ?: 0);
    $contactId = (int) (filter_input(INPUT_POST, 'contact_id', FILTER_VALIDATE_INT) ?: 0);

    if ($action !== 'assign' || $messageId < 1 || $contactId < 1) {
        $error = 'Choose a conversation for this message.';
    } elseif (!$store->assignUnmatched($messageId, $contactId)) {
        $error = 'That message could not be assigned. It may already belong to a conversation.';
    } else {
        redirect('unmatched-mail.php?assigned=1');
    }
}

try {
    $perPage = 50;
    $page = max(1, (int) (filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1));
    $total = $store->unmatchedCount();
    $pageCount = max(1, (int) ceil($total / $perPage));
    $page = min($page, $pageCount);
    $messages = $store->unmatchedMessages($perPage, ($page - 1) * $perPage);
    $contacts = $store->recentContacts(200);
} catch (Throwable $exception) {
    error_log('Unmatched mail view unavailable: ' . $exception->getMessage());
    http_response_code(503);
    exit('The email conversation tables are not available yet. Apply migration 007_contact_threads.sql first.');
}

$adminPageTitle = 'Unmatched Mail';
$adminActiveNav = 'messages';
require __DIR__ . '/includes/admin-head.php';
require __DIR__ . '/includes/admin-sidebar.php';
?>
<main class="admin-main" id="main-content">
  <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
      <a href="messages.php" class="text-decoration-none mb-1 d-inline-block" style="color: var(--admin-accent); font-size: 0.875rem;">
        <i class="bi bi-arrow-left"></i> Back to messages
      </a>
      <h1 class="mb-0">Unmatched mail</h1>
      <p class="mb-0" style="color: var(--admin-text-muted); font-size: 0.875rem;">
        Inbound and outbound messages that could not be matched to a conversation by threading headers. Assign them manually; nothing is discarded.
      </p>
    </div>
  </div>

  <?php if (isset($_GET['assigned'])): ?>
    <div class="alert alert-success" role="status"><i class="bi bi-check-circle-fill me-2" aria-hidden="true"></i> Message assigned to the conversation.</div>
  <?php endif; ?>

  <?php if ($error !== ''): ?>
    <div class="alert alert-danger" role="alert"><i class="bi bi-exclamation-triangle-fill me-2" aria-hidden="true"></i> <?= e($error) ?></div>
  <?php endif; ?>

  <?php if ($messages === []): ?>
    <div class="card">
      <div class="card-body text-center py-5">
        <i class="bi bi-inbox" style="font-size: 2.5rem; color: var(--admin-text-dim); display: block; margin-bottom: 12px;"></i>
        <p class="mb-0" style="color: var(--admin-text-muted);">No unmatched messages. Everything has been routed to a conversation.</p>
      </div>
    </div>
  <?php else: ?>
    <?php foreach ($messages as $message): ?>
      <?php $isInbound = (string) ($message['direction'] ?? 'in') === 'in'; ?>
      <article class="msg-card">
        <div class="msg-header">
          <div>
            <div class="msg-subject">
              <span class="badge-unread me-2" style="background: <?= $isInbound ? '#1e3a8a' : '#065f46' ?>; color: #dbeafe; font-weight: 600;">
                <?= $isInbound ? 'Received' : 'Sent' ?>
              </span>
              <?= e((string) ($message['subject'] ?: '(no subject)')) ?>
            </div>
            <div class="msg-meta-info">
              <?= e((string) ($message['from_name'] !== null && trim((string) $message['from_name']) !== '' ? $message['from_name'] . ' <' . $message['from_email'] . '>' : (string) $message['from_email'])) ?>
              &middot; <?= date('M j, Y g:i A', strtotime((string) ($message['received_at'] ?: ($message['sent_at'] ?: $message['created_at'])))) ?>
              <?php if ((string) ($message['message_id'] ?? '') !== ''): ?>
                &middot; <span title="Message-ID"><?= e(text_excerpt((string) $message['message_id'], 48)) ?></span>
              <?php endif; ?>
            </div>
          </div>
        </div>
        <div class="msg-body"><?= MailView::body((string) $message['body_text']) ?></div>
        <div class="msg-body" style="border-top: 1px solid var(--admin-border);">
          <?php if ($contacts === []): ?>
            <p class="mb-0" style="color: var(--admin-text-muted);">Create a conversation first by receiving a contact enquiry.</p>
          <?php else: ?>
            <form method="post" class="d-flex flex-wrap gap-2 align-items-end">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="assign">
              <input type="hidden" name="message_id" value="<?= (int) $message['id'] ?>">
              <div style="min-width: 320px; flex: 1;">
                <label class="form-label" for="contact<?= (int) $message['id'] ?>">Assign to conversation</label>
                <select class="form-select" id="contact<?= (int) $message['id'] ?>" name="contact_id" required>
                  <option value="">Choose an enquiry…</option>
                  <?php foreach ($contacts as $contact): ?>
                    <option value="<?= (int) $contact['id'] ?>">
                      #<?= (int) $contact['id'] ?> — <?= e((string) $contact['name']) ?> (<?= e((string) $contact['email']) ?>) · <?= e(text_excerpt((string) $contact['subject'], 48)) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <button type="submit" class="btn-accent btn-sm"><i class="bi bi-link-45deg me-1" aria-hidden="true"></i> Assign</button>
            </form>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>

    <?php if ($pageCount > 1): ?>
      <nav aria-label="Unmatched mail pages" class="pagination py-4">
        <?php for ($number = 1; $number <= $pageCount; $number++): ?>
          <a class="btn btn-sm <?= $number === $page ? 'btn-accent' : 'btn-admin-view' ?>" href="?page=<?= $number ?>"><?= $number ?></a>
        <?php endfor; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</main>
<?php require __DIR__ . '/includes/admin-footer.php'; ?>

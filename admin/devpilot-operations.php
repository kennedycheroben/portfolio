<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();
require_once __DIR__ . '/includes/devpilot-bootstrap.php';
if (devpilot_initialize_runtime() !== null) {
    devpilot_unavailable();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $projectId = filter_input(INPUT_POST, 'projectId', FILTER_VALIDATE_INT) ?: 0;
    $operation = is_string($_POST['operation'] ?? null) ? $_POST['operation'] : '';
    $allowedOperations = ['check_health', 'run_discovery', 'get_status'];
    $registry = \DevPilot\Registry::getInstance();
    if ($projectId <= 0 || $registry->get($projectId) === null || !in_array($operation, $allowedOperations, true)) {
        http_response_code(400);
        exit('Invalid operation request');
    }
    $queue = new \DevPilot\Api\OperationQueue();
    $operationId = $queue->queue($projectId, $operation, [], (int) $_SESSION['user_id']);
    try {
        // These three operations are bounded, read-only inspections of server-side project files.
        // Run them in the authenticated request so the UI never implies that queueing means execution.
        if (!$queue->assignToDevice('portfolio-server-readonly', $operationId)) {
            throw new \RuntimeException('The operation could not be claimed for execution.');
        }
        $project = $registry->get($projectId);
        if ($project === null || !is_dir($project->path) || !is_readable($project->path)) {
            throw new \RuntimeException('The registered project directory is missing or unreadable.');
        }
        $result = match ($operation) {
            'run_discovery' => [
                'success' => true,
                'discovery' => \DevPilot\Discovery::detect($project->path),
            ],
            'get_status' => [
                'success' => true,
                'projectId' => $project->id,
                'name' => $project->name,
                'environment' => $project->environment,
                'status' => $project->status,
                'pathReadable' => true,
                'checkedAt' => date(DATE_ATOM),
            ],
            'check_health' => [
                'success' => true,
                'filesReadable' => true,
                'issues' => [],
                'warnings' => ['This checks the registered directory only; it does not make an HTTP request or verify application behavior.'],
                'pathReadable' => true,
                'checkedAt' => date(DATE_ATOM),
            ],
        };
        if (!$queue->complete($operationId, $result)) {
            throw new \RuntimeException('The operation result could not be saved.');
        }
    } catch (\Throwable $error) {
        $queue->fail($operationId, 'Read-only inspection failed: ' . get_class($error));
        error_log('DevPilot read-only operation failed: ' . get_class($error));
    }
    header('Location: devpilot-operations.php?result=' . $operationId, true, 303);
    exit;
}

$registry = \DevPilot\Registry::getInstance();
$operations = new \DevPilot\Api\OperationQueue();
$ops = $operations->list();
$resultOperation = null;
$resultId = filter_input(INPUT_GET, 'result', FILTER_VALIDATE_INT);
if (is_int($resultId) && $resultId > 0) {
    $resultOperation = $operations->get($resultId);
}

$adminPageTitle = 'Operations';
$adminActiveNav = 'devpilot';
$unreadCount = 0;
require __DIR__ . '/includes/admin-head.php';
require __DIR__ . '/includes/admin-sidebar.php';
?>
<main class="admin-main" id="main-content">
  <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <h1 class="mb-0">Operations</h1>
    <a href="devpilot.php" class="btn-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back to DevPilot</a>
  </div>

  <?php if ($resultOperation !== null): ?>
    <div class="card mb-4">
      <div class="card-header"><strong>Latest result · <?= e($resultOperation['operation']) ?></strong></div>
      <div class="card-body">
        <?php if ($resultOperation['status'] === 'completed' && is_array($resultOperation['result'])): ?>
          <p class="text-success">Completed and saved.</p>
          <pre class="mb-0" style="white-space: pre-wrap; overflow-wrap: anywhere;"><?= e(json_encode($resultOperation['result'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}') ?></pre>
        <?php else: ?>
          <p class="text-danger mb-0">The inspection failed. Review the server error log for details.</p>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>

  <?php if (empty($ops)): ?>
    <div class="card">
      <div class="card-body p-5 text-center">
        <p class="mb-3" style="color: var(--admin-text-muted);">No operations recorded.</p>
      </div>
    </div>
  <?php else: ?>
    <div class="table-responsive">
      <table class="table">
        <thead>
          <tr>
            <th>ID</th>
            <th>Project</th>
            <th>Operation</th>
            <th>Status</th>
            <th>Device</th>
            <th>Admin ID</th>
            <th>Queued</th>
            <th>Started</th>
            <th>Completed</th>
            <th>Result</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($ops as $op): ?>
            <tr>
              <td>#<strong><?= $op['id'] ?></strong></td>
              <td>
                <?php if ($op['projectId']): ?>
                  <?php
                  $proj = $registry->get($op['projectId']);
                  echo $proj ? e($proj->name) : 'Unknown';
                  ?>
                <?php else: ?>
                  N/A
                <?php endif; ?>
              </td>
              <td><?= e($op['operation']) ?></td>
              <td>
                <?php
                $badgeClass = match($op['status']) {
                  'completed' => 'badge-status-published',
                  'processing' => 'badge',
                  'pending' => 'badge-status-draft',
                  'failed' => 'badge',
                  'cancelled' => 'badge',
                };
                $statusText = match($op['status']) {
                  'completed' => 'Completed',
                  'processing' => 'Processing',
                  'pending' => 'Pending',
                  'failed' => 'Failed',
                  'cancelled' => 'Cancelled',
                };
                ?>
                <span class="badge <?= $badgeClass ?>"><?= $statusText ?></span>
              </td>
              <td><?= $op['deviceId'] ? e($op['deviceId']) : '<span class="text-muted">Not assigned</span>' ?></td>
              <td><?= $op['adminId'] ? $op['adminId'] : '-' ?></td>
              <td><?= $op['approvedAt'] ? e(date('M j, H:i', strtotime($op['approvedAt']))) : '-' ?></td>
              <td><?= $op['startedAt'] ? e(date('M j, H:i', strtotime($op['startedAt']))) : '-' ?></td>
              <td><?= $op['completedAt'] ? e(date('M j, H:i', strtotime($op['completedAt']))) : '-' ?></td>
              <td><?= $op['status'] === 'completed' ? 'Saved' : ($op['status'] === 'pending' ? 'Waiting' : ($op['status'] === 'failed' ? 'Review failure' : '—')) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</main>
<?php require __DIR__ . '/includes/admin-footer.php'; ?>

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
    http_response_code(410);
    exit('Manual server path registration is disabled. Connect the project through its DevPilot connector.');
}

$adminPageTitle = 'Connect DevPilot Project';
$adminActiveNav = 'devpilot';
$unreadCount = 0;
require __DIR__ . '/includes/admin-head.php';
require __DIR__ . '/includes/admin-sidebar.php';
?>
<main class="admin-main" id="main-content">
  <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <h1 class="mb-0">Connect a project</h1>
    <a href="devpilot.php" class="btn-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back to DevPilot</a>
  </div>
  <div class="row g-4">
    <div class="col-lg-7">
      <section class="card h-100">
        <div class="card-header"><strong>Connect a remote project</strong></div>
        <div class="card-body">
          <ol>
            <li>Open the project's own administrator and choose <strong>Connect DevPilot</strong>.</li>
            <li>Return here and review the pairing request under <strong>Connected customer projects</strong>.</li>
            <li>Approve only the project and read permissions you recognize.</li>
          </ol>
          <p>The project initiates the connection to this Hub. You do not enter its URL, credentials, or server path here.</p>
          <a class="btn-accent" href="devpilot-connected-projects.php">Review project connections</a>
        </div>
      </section>
    </div>
    <div class="col-lg-5">
      <section class="card h-100">
        <div class="card-header"><strong>Local computer projects</strong></div>
        <div class="card-body">
          <p class="mb-0">The local Windows agent is not paired to this Hub yet. DevPilot cannot discover or inspect folders on your computer. This connection option will appear after secure agent pairing is implemented.</p>
        </div>
      </section>
    </div>
  </div>
</main>
<?php require __DIR__ . '/includes/admin-footer.php'; ?>

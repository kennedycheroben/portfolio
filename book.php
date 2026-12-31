<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$pageTitle = 'Book a Call with Kennedy Cheroben';
$pageDescription = 'Book a 45-minute project conversation with Kennedy Cheroben. The schedule is set to Africa/Nairobi time.';
$pagePath = 'book';
$canonicalUrl = canonical_url('book');
$bodyClass = 'booking-page';
$metaRobots = 'index, follow';
$bookingUrl = google_booking_url('BOOKING_URL');
$bookingEmbedUrl = google_booking_url('BOOKING_EMBED_URL');
require __DIR__ . '/includes/head.php';
$activePage = 'book';
require __DIR__ . '/includes/header.php';
?>
<main id="main-content">
  <header class="page-hero shell">
    <p class="eyebrow">Book a conversation</p>
    <h1>Find a time to <em>talk.</em></h1>
    <p class="page-lead">Choose a 45-minute time to discuss your website, software or design project. The schedule uses East Africa Time (Africa/Nairobi, UTC+3); Google Calendar may display slots in your local time zone.</p>
  </header>
  <section class="section-pad booking-section" aria-labelledby="booking-title">
    <div class="shell booking-layout">
      <div class="booking-details">
        <p class="section-index">Project consultation</p>
        <h2 id="booking-title">A focused first conversation.</h2>
        <p>We’ll talk through your goals, context and the next useful step. You can reschedule or cancel from the confirmation email sent by Google Calendar.</p>
        <ul class="booking-facts">
          <li><i class="bi bi-clock" aria-hidden="true"></i> 45 minutes</li>
          <li><i class="bi bi-globe2" aria-hidden="true"></i> Schedule timezone: Africa/Nairobi (UTC+3)</li>
          <li><i class="bi bi-camera-video" aria-hidden="true"></i> Meeting details appear with the booking</li>
        </ul>
        <p class="booking-privacy">Bookings are handled by Google Calendar. Google processes the information you submit under its own privacy terms. See the <a href="<?= e(site_url('privacy.php')) ?>">site privacy policy</a>.</p>
      </div>
      <div class="booking-panel">
        <?php if ($bookingEmbedUrl !== null): ?>
          <iframe class="booking-embed" src="<?= e($bookingEmbedUrl) ?>" title="Google Calendar appointment booking" loading="lazy" referrerpolicy="strict-origin-when-cross-origin"></iframe>
          <p class="booking-fallback">If the booking calendar does not load, <a href="<?= e($bookingUrl ?? $bookingEmbedUrl) ?>" target="_blank" rel="noopener noreferrer">open the booking page in Google Calendar</a>.</p>
        <?php elseif ($bookingUrl !== null): ?>
          <div class="booking-unconfigured">
            <i class="bi bi-calendar2-check" aria-hidden="true"></i>
            <h2>Choose an available time</h2>
            <p>Google Calendar will show current availability and prevent conflicting appointments.</p>
            <a class="button" href="<?= e($bookingUrl) ?>" target="_blank" rel="noopener noreferrer">Open booking calendar <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
          </div>
        <?php else: ?>
          <div class="booking-unconfigured">
            <i class="bi bi-calendar2-check" aria-hidden="true"></i>
            <h2>Booking calendar setup is in progress</h2>
            <p>For now, send a message and we can arrange a time together.</p>
            <a class="button" href="<?= e(site_url('contact.php')) ?>">Get in touch <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </section>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>

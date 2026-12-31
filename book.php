<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$pageTitle = 'Book a Meeting with Kennedy Cheroben | Nairobi, Kenya';
$pageDescription = 'Schedule a focused 45-minute conversation with Kennedy Cheroben about software development, UI/UX design, or a potential collaboration.';
$pagePath = 'book';
$canonicalUrl = canonical_url('book');
$bodyClass = 'booking-page';
$pageStylesheet = 'assets/css/booking.css?v=20261231';

$calendlyUrl = trim((string) (getenv('CALENDLY_EVENT_URL') ?: ''));
$calendlyParts = $calendlyUrl !== '' ? parse_url($calendlyUrl) : false;
$calendlyHost = is_array($calendlyParts) ? strtolower((string) ($calendlyParts['host'] ?? '')) : '';
$bookingConfigured = is_array($calendlyParts)
    && strtolower((string) ($calendlyParts['scheme'] ?? '')) === 'https'
    && in_array($calendlyHost, ['calendly.com', 'www.calendly.com'], true)
    && !empty($calendlyParts['path'])
    && empty($calendlyParts['user'])
    && empty($calendlyParts['pass']);

$embedUrl = '';
if ($bookingConfigured) {
    $separator = str_contains($calendlyUrl, '?') ? '&' : '?';
    $embedUrl = $calendlyUrl . $separator . http_build_query([
        'embed_domain' => 'kennedycheroben.co.ke',
        'embed_type' => 'Inline',
    ]);
}

require __DIR__ . '/includes/head.php';
$activePage = 'book';
require __DIR__ . '/includes/header.php';
?>
<main id="main-content" class="booking-main">
  <section class="booking-hero">
    <div class="shell booking-hero-inner">
      <p class="eyebrow">Let's talk about what you're building</p>
      <h1>Good work starts with a <em>conversation.</em></h1>
      <p class="booking-lead">Choose a time for a focused conversation about your project, product idea, or how we could work together.</p>
      <div class="booking-facts" aria-label="Meeting details">
        <span><i class="bi bi-clock" aria-hidden="true"></i> 45 minutes</span>
        <span><i class="bi bi-globe2" aria-hidden="true"></i> East Africa Time (EAT)</span>
        <span><i class="bi bi-camera-video" aria-hidden="true"></i> Online meeting</span>
      </div>
    </div>
  </section>

  <section class="booking-section section-pad-sm" aria-labelledby="booking-calendar-title">
    <div class="shell booking-layout">
      <div class="booking-intro">
        <p class="eyebrow">Your next step</p>
        <h2 id="booking-calendar-title">Find a time that works.</h2>
        <p>Pick an available slot from the calendar. Once your booking is confirmed, you'll receive the meeting details and a calendar invitation.</p>
        <div class="booking-note">
          <i class="bi bi-shield-check" aria-hidden="true"></i>
          <p><strong>Your privacy matters.</strong> Only available appointment times are shown here. Personal calendar events and details remain private.</p>
        </div>
        <p class="booking-contact">Have a detailed brief to share first? <a href="<?= e(site_url('contact.php')) ?>">Send me a message</a>.</p>
      </div>

      <div class="booking-calendar-panel">
        <?php if ($bookingConfigured): ?>
          <div class="booking-panel-heading">
            <div>
              <p class="eyebrow">Live availability</p>
              <h3>Schedule your meeting</h3>
            </div>
            <span class="booking-duration"><i class="bi bi-clock" aria-hidden="true"></i> 45 min</span>
          </div>
          <iframe
            class="calendly-inline-frame"
            src="<?= e($embedUrl) ?>"
            title="Calendly appointment booking calendar"
            loading="lazy"
            referrerpolicy="strict-origin-when-cross-origin"
            allow="payment"
          ></iframe>
          <p class="booking-external-link">Calendar not loading? <a href="<?= e($calendlyUrl) ?>" target="_blank" rel="noopener noreferrer">Open the booking page in a new tab <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>.</p>
        <?php else: ?>
          <div class="booking-unavailable">
            <span class="booking-status-icon"><i class="bi bi-calendar2-check" aria-hidden="true"></i></span>
            <p class="eyebrow">Calendar setup</p>
            <h3>Online booking is being connected.</h3>
            <p>The appointment calendar will appear here once the scheduling link is configured. In the meantime, you can contact me directly and we'll arrange a suitable time.</p>
            <a class="button" href="<?= e(site_url('contact.php')) ?>">Contact Kennedy <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <section class="booking-bottom surface-section section-pad-sm">
    <div class="shell booking-bottom-inner">
      <div>
        <p class="eyebrow">Prefer email?</p>
        <h2>Share a little context before we meet.</h2>
        <p>Send a short description of the challenge, idea, or project you have in mind.</p>
      </div>
      <a class="button button-outline" href="<?= e(site_url('contact.php')) ?>">Go to contact form <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
    </div>
  </section>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>

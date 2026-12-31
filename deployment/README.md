# Deployment and rollback

## Booking setup

The public `/book` page uses Google Calendar appointment schedules. The portfolio does not hold Google credentials or calendar data. Once a Google account owner completes setup:

1. In Google Calendar, create an appointment schedule named “Project consultation” with a 45-minute duration, the `Africa/Nairobi` time zone and the desired availability.
2. Enable **Check calendars for availability** for every calendar that should block a booking. Google then hides conflicting times and removes a slot after it is booked.
3. Configure booking limits, notice, maximum advance window, meeting details and email notifications in Google Calendar. Use its confirmation email for cancellation and rescheduling.
4. Copy the public booking page link into `BOOKING_URL` in the production environment file. The app accepts only HTTPS URLs hosted on `calendar.google.com`.
5. For an embedded page, set `BOOKING_EMBED_URL` to the Google-provided embed URL from the same schedule. Leave it empty to show a direct booking link. Do not invent or hand-edit schedule identifiers.
6. Confirm the schedule is published and complete a real test booking, then cancel it. Verify the event appears on the intended calendar and that a conflicting time is unavailable.

Until those steps are complete, `/book` shows a contact fallback. This repository has no connected Google account, schedule URL or credentials, so calendar synchronization and conflict prevention have not been end-to-end tested here. The CSP allows frames from `calendar.google.com` only.

Google Calendar is the selected backend because its appointment schedule is the calendar of record: the booking page can be embedded or linked, bookings are added to the calendar, and checked calendars can block conflicts. This avoids a custom OAuth token store or local booking database. Google states that a paid subscription unlocks some features such as a professional booking page and email reminders, so confirm the account's plan before relying on those features. Cal.com is the strongest alternative if a separate scheduler is preferred; it advertises a free individual plan with calendar connections. Calendly is also viable for a single booking type, with advanced multi-calendar and automation features on paid tiers. A direct Google Calendar API integration was not selected because it would require server-side OAuth, token storage and ongoing maintenance without improving this single-host booking flow.

1. Rotate the production database password in cPanel before uploading this build. Treat the previously reported value as compromised. The current application requires database environment variables and contains no password fallback.
2. Back up the current `public_html` files and database from cPanel.
3. Create a production environment file outside `public_html`, using `.env.example` as the key list. Set `APP_ENV=production`, `APP_URL`, rotated database values, authenticated SMTP values, and the Google Calendar booking URL(s) after schedule setup.
4. Point `APP_ENV_FILE` at that external file using the hosting environment. If the host cannot set environment variables, place `.env` in the site root only after confirming this build's `.htaccess` rules are active and return HTTP 403 for `.env`.
5. Upload the reviewed project files. Keep `uploads/projects` writable by PHP but do not grant world-write access.
6. If still pending, run `migrations/001_security_indexes.sql` manually in phpMyAdmin after taking the database backup. It adds query indexes only. The booking feature adds no database tables or migrations.
7. Confirm HTTPS, login, logout, contact storage/email, project create/edit/delete, message actions, the 151-frame hero, `/book`, sitemap and 404/500 handling.
8. Confirm direct HTTP requests to `.env`, diagnostics, migrations, logs, Git metadata and upload scripts are denied.

To roll back, restore the backed-up site files and database. If only the optional indexes must be removed, run `migrations/001_security_indexes.rollback.sql`. Do not restore the exposed password; keep the rotated credential.

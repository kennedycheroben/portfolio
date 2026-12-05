# Deployment and rollback

1. Rotate the database password in cPanel before uploading this build. The prior source contained an exposed production fallback.
2. Back up the current `public_html` files and database from cPanel.
3. Create a production environment file outside `public_html`, using `.env.example` as the key list. Set `APP_ENV=production`, `APP_URL`, rotated database values, and authenticated SMTP values.
4. Point `APP_ENV_FILE` at that external file using the hosting environment. If the host cannot set environment variables, place `.env` in the site root only after confirming this build's `.htaccess` rules are active and return HTTP 403 for `.env`.
5. Upload the reviewed project files (`.cpanel.yml` removes `tests/`, `phpunit.xml`, `AGENTS.md` and `deployment/` from the deployed copy; `DevPilot/` stays on disk because the admin connectors require it, but its `.htaccess` denies HTTP access). Keep `uploads/projects` writable by PHP but do not grant world-write access. Create a writable mail log location outside `public_html` (see `deployment/EMAIL-INTEGRATION.md`).
6. Run `migrations/001_security_indexes.sql` manually in phpMyAdmin after taking the database backup. It adds only query indexes and does not change record meaning.
7. Run `migrations/007_contact_threads.sql` after a fresh backup to enable two-way email conversations. Configure IMAP/SMTP and the five-minute cron job as described in `deployment/EMAIL-INTEGRATION.md`. Use the confirmed repository/deployment directory for `bin/sync-mail.php`; do not assume it is the public document root.
8. Confirm HTTPS, login, logout, contact storage/email, project create/edit/delete, message actions, conversation replies, unmatched mail assignment, the 151-frame hero, and 404/500 handling.
9. Confirm direct HTTP requests to `.env`, diagnostics, migrations, logs, Git metadata, `bin/`, `storage/`, `tests/`, `DevPilot/`, `phpunit.xml` and upload scripts are denied.

To roll back, restore the backed-up site files and database. If only the optional indexes must be removed, run `migrations/001_security_indexes.rollback.sql`. To remove the email conversation tables and additive contact columns, run `migrations/007_contact_threads.rollback.sql` first. Do not restore the exposed password; keep the rotated credential.

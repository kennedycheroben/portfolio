# Two-way email integration

This build turns the portfolio contact form into a small, self-hosted email
conversation system:

- the contact form still stores the enquiry in the existing `contacts` table;
- an authenticated SMTP notification is sent to `CONTACT_TO` with the visitor's
  address in `Reply-To` (replying from any mail client reaches the client);
- the admin Messages screen shows one row per conversation and opens a threaded
  view with a plain-text reply form;
- a cron job imports Inbox and Sent over IMAP, matches replies to conversations
  using `In-Reply-To`, `References`, an optional plus-address token and a
  constrained sender + subject fallback;
- unmatched inbound mail is stored with `contact_id = NULL` and can be assigned
  manually; nothing is discarded.

No PHP `imap` extension is required. The IMAP client is a small socket
implementation and only needs `openssl` (enabled on standard cPanel PHP).

## 0. Hosting paths

Do not assume the deployment directory is the public document root. Confirm all
five paths in cPanel before writing the cron command:

| Purpose | What to use |
| --- | --- |
| Repository/deployment directory | Where `.cpanel.yml` copies the project. The current file names `/home/xqtrqexj/portfolio`; verify this path in the hosting account before using it. |
| Public document root | The directory served for the domain (often `public_html`, but confirm under **Domains**). It may be the deployment directory or a separate path. |
| External environment file | The file referenced by `APP_ENV_FILE`, outside the public document root where possible. |
| External log file | `MAIL_SYNC_LOG`; must be outside the public document root and writable by the cron user. |
| Cron script path | `<repository/deployment directory>/bin/sync-mail.php`, **not** necessarily the document root. |

`.cpanel.yml` is committed with `/home/xqtrqexj/portfolio` because that is the
account's deployment directory, not evidence that `/home/xqtrqexj/portfolio` or
`/home/xqtrqexj/public_html` is the served document root.

### Deployment exposure

`.cpanel.yml` copies the non-hidden project files into `DEPLOYPATH`, then removes
`tests/`, `phpunit.xml`, `AGENTS.md`, `deployment/`, `.phpunit.cache` and the
local `portfolio-deploy.zip` archive. `DevPilot/` must stay on disk because the
admin connectors `require` it at runtime; its own `DevPilot/.htaccess` denies all
direct HTTP access. The root `.htaccess` also returns `403` for `/tests/`,
`/DevPilot/`, `/deployment/` and `phpunit.xml` as a second layer.

These rules rely on the directory being served through Apache/LiteSpeed with
`AllowOverride` enabled (the cPanel default). If overrides are disabled or a
custom server is used, move `DevPilot/` outside the document root and confirm
the HTTP 403 checks in section 4.

## 1. Environment

Copy the new keys from `.env.example` into the production environment file
(outside `public_html` when possible). Leave passwords empty in the repository:

```dotenv
SMTP_HOST=mail.kennedycheroben.co.ke
SMTP_PORT=465
SMTP_ENCRYPTION=ssl
SMTP_USER=contact@kennedycheroben.co.ke
SMTP_FROM=contact@kennedycheroben.co.ke
SMTP_PASSWORD=

IMAP_HOST=mail.kennedycheroben.co.ke
IMAP_PORT=993
IMAP_ENCRYPTION=ssl
IMAP_USER=contact@kennedycheroben.co.ke
IMAP_PASS=

MAIL_INBOX_FOLDER=INBOX
MAIL_SENT_FOLDER=Sent
MAIL_USE_PLUS_TOKEN=0
MAIL_SYNC_LOG=/home/<cpanel-user>/mail-sync.log
MAIL_SYNC_BATCH=250
```

Notes:

- `SMTP_PASS`/`SMTP_PASSWORD` and `IMAP_PASS`/`IMAP_PASSWORD` are accepted as
  aliases. Use the mailbox password created in cPanel; never commit it.
- Port 465 uses implicit TLS; port 587 negotiates STARTTLS automatically.
- Folder names are resolved at runtime with IMAP `LIST`. If your server exposes
  `Sent Items` or `INBOX.Sent`, set `MAIL_SENT_FOLDER` accordingly.
- Keep `MAIL_USE_PLUS_TOKEN=0` unless the server confirms it accepts
  `contact+enq<id>.<token>@domain` addresses. When enabled, replies sent from the
  admin area use this address so they match even if threading headers are lost.
- The log path must be outside the web root and writable by the cron user. If it
  is left unset, `storage/mail-sync.log` is used (denied over HTTP).
- `MAIL_SYNC_BATCH` (default `250`) caps how many messages each folder imports
  per run. The cursor is saved after every message, so a large first sync simply
  continues on the next cron interval.
- Cleartext transports are denied by default: `SMTP_ENCRYPTION=none` or
  `IMAP_ENCRYPTION=none` leaves `smtpReady()`/`imapReady()` false even when
  `APP_ENV` is missing. `MAIL_ALLOW_INSECURE_TRANSPORT=1` is honoured only when
  `APP_ENV` is explicitly `development`, `dev` or `local`; production ignores the
  opt-in, so cleartext credentials are never used there.

## 2. Database migration

Take a full database backup first. Then run these files manually in phpMyAdmin,
in order:

1. `migrations/007_contact_threads.sql`
2. (only for rollback) `migrations/007_contact_threads.rollback.sql`

The migration is additive and idempotent:

- adds `contacts.thread_token` and `contacts.root_message_id`;
- adds indexes on `contacts.email` and `contacts.root_message_id`;
- creates `contact_messages` (threaded messages, `contact_id NULL` = unmatched)
  including a content hash for messages without a Message-ID;
- creates `mail_sync_state` (per-folder UID cursor and last error);
- creates `mail_sync_failures` (durable quarantine for unprocessable messages).

Existing rows and the original `contacts.message` column are untouched. Admin
pages detect a missing migration and fall back to the old list with a warning
instead of failing.

## 3. Cron

Add a single cron entry in cPanel (every five minutes):

```cron
*/5 * * * * /usr/local/bin/php /home/<cpanel-user>/<repository-deployment-directory>/bin/sync-mail.php --quiet
```

Replace `<repository-deployment-directory>` with the path from the table in
section 0. Do not assume `public_html`; verify where `.cpanel.yml` deploys and
where cPanel serves the domain. Behaviour:

- CLI only; direct HTTP access is denied by `bin/.htaccess`.
- `flock` prevents overlapping runs; a second run exits `0` immediately.
- Exit codes: `0` success or already running, `1` one or more folders failed or
  the log/lock could not be opened, `2` configuration or database unavailable.
- Incremental: only UIDs greater than the stored cursor are fetched, with a
  per-folder batch cap (`MAIL_SYNC_BATCH`).
- `UIDVALIDITY` changes trigger a safe rescan; Message-ID, a content hash for
  messages without Message-ID, and `(mailbox, uidvalidity, uid)` uniqueness
  prevent duplicates.
- A message that cannot be parsed or imported is recorded in
  `mail_sync_failures` before the cursor moves past it, so one bad message
  cannot block the rest of the folder. Retry it with
  `bin/sync-mail.php --retry-failures` after fixing the cause.
- Logs include per-folder detected UID counts and per-UID fetch, parse, import,
  duplicate, quarantine or failure-stage results. They contain folder names,
  UIDs and error summaries only — never passwords or full message bodies.
  Remove `--quiet` while diagnosing.

Verify manually before enabling cron (using the confirmed deployment path):

```bash
/usr/local/bin/php /home/<cpanel-user>/<repository-deployment-directory>/bin/sync-mail.php
echo $?
```

## 4. Post-deployment checks

1. Submit a test enquiry; confirm it appears in the admin Messages list.
2. Confirm the notification arrives at `CONTACT_TO` with the visitor address in
   `Reply-To`.
3. Reply from an external mail client; run the sync command; confirm the reply
   appears in the same conversation and the unread badge increments.
4. Reply from the admin conversation view; confirm delivery and that a Sent copy
   is linked (not duplicated) on the next sync.
5. Send a message to the mailbox from an unknown address; confirm it appears
   under **Unmatched mail** and can be assigned.
6. Confirm `https://<domain>/storage/`, `https://<domain>/bin/sync-mail.php`,
   `https://<domain>/tests/`, `https://<domain>/DevPilot/` and
   `https://<domain>/phpunit.xml` return 403, and that `.env` and `.sql` files
   remain denied.

## 5. Limitations and behaviour

- Plain-text replies only. Imported HTML is converted to text and never rendered
  as HTML; all output is escaped.
- Bodies are capped at 256 KB at parse time and 20,000 characters when stored.
- MIME parts marked `Content-Disposition: attachment` and `message/rfc822` are
  ignored when selecting the message body. Only the text body is imported.
- Messages without a Message-ID are deduplicated by a content hash that is
  stable across UIDVALIDITY changes.
- The Sent folder is used to link messages sent through the admin form and to
  import copies sent from webmail. If the host does not copy SMTP mail to Sent,
  admin replies are still recorded in the database at send time.
- Sender + subject matching is intentionally narrow: exactly one contact must
  share the address, the canonical subject must match, and the thread must
  already have outbound mail or a root Message-ID. Everything else is unmatched
  rather than guessed.
- IMAP uses `UID SEARCH UID <last+1>:*`-style incremental reads; no IDLE/push.
  Mail appears within one cron interval. Each run imports at most
  `MAIL_SYNC_BATCH` messages per folder, so on a mailbox with a long history run
  the cron (or `bin/sync-mail.php`) repeatedly until the cursors catch up, then
  review **Unmatched mail**.
- Deleting a conversation deletes its `contact_messages` rows via the foreign
  key cascade and does not delete mail still on the server.

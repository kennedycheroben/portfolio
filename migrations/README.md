# Database initialization

For a new local or staging database, apply `000_core_schema.sql` once, then
apply numbered migrations `001` through `007` once, in ascending order. Use a
MySQL or MariaDB client connected only to the intended non-production
database. Review each migration before execution. The repository does not yet
include a migration ledger, so keep an external record of which migrations
have been applied.

`000_core_schema.sql` is a fresh-install baseline. Do not run it against an
existing database, and do not use a production backup to create a development
database. For an existing installation, inspect its schema and apply only
unapplied migrations. Some numbered migrations are not safe to run twice.

The baseline creates the core `users`, `projects`, and `contacts` tables. It
does not create an administrator account. Create or seed a test-only admin
account locally using a password hash; do not commit development credentials.

# DevPilot Current State

**Reviewed:** 10 December 2026
**Repository baseline:** origin/main at 40503a1, branch codex/devpilot-completion

## Audit findings

- The repository includes two different integration areas: a file-backed project registry and device queue under DevPilot/, and database-backed project connectors and website credential registration. The project connector uses one-time pairing and scoped permissions; the website credential vault is a separate legacy workflow.
- admin/devpilot-projects.php asks for a directory on the portfolio server. A PHP process on Truehost/cPanel cannot inspect a Windows developer machine. The UI previously described this as a local agent flow, but the agent is not paired to the admin queue.
- The included agent's polling path is not usable end to end: its URL reaches an admin-authenticated endpoint, the API does not expose an agent claim route, the poll response does not claim operations, and the agent's token generation/registration differs from DeviceAuth. A pending queue record therefore does not prove execution.
- The older DevPilot/Api/Endpoints operation executor has a device identity variable mismatch in its execution path. It is not the endpoint used by admin/api/devpilot.php.
- Existing project inspection is read-only, but language detection is not a verified adapter capability. The Vanilla PHP adapter explicitly reports build, test, lint, and demo-data as unsupported. No functional Laravel, Node.js, or Python execution adapters or demo-data workflows were found.
- Project, device, and operation state use locked JSON files. Connector pairing, ownership, credential vault, and connected-project state use the portfolio database and migrations 003–006. Migration 007 concerns contact email and is unrelated to DevPilot.
- The admin navigation splits DevPilot, connected projects, and registered websites into separate pages. Dashboard counts mislabeled all operations as pending and showed device metrics as project-health indicators.
- Email threading and synchronization are isolated under includes/mail/, bin/sync-mail.php, migration 007, and related tests. They are not changed by this DevPilot work. The local email feature branch is kept out of this branch.
- Tracked backup and recovery SQL files are excluded by existing ignore rules; they are not included in this change. PR #8/its email work is not copied into this branch.
- CI runs the DevPilot suite on PHP 8.3 with MariaDB. The local custom runner and PHPUnit suite are both available when their dependencies/extensions are installed.

## Implemented in this change

- Reframed the admin dashboard around projects, waiting operations, and failed operations; clarified that the legacy registry is server-side and linked the separate remote connector workflow.
- Removed the absolute filesystem path from the project details page.
- Clarified the limitations of the server project registration flow.
- Made the three existing read-only admin actions execute synchronously against the registered server directory: validate the project, atomically claim the queue record, perform bounded discovery/status/file-access inspection, persist a completed result or failure, and display the result.
- Added a result display so a completed status is backed by persisted execution output. The directory check explicitly does not claim to verify HTTP or application behavior.
- Fixed Windows path validation and registry path construction; made queue and registry JSON replacements safe under Windows concurrency, with recovery for interrupted replacements.

## Still unsupported

- Pairing a local Windows agent to this portfolio admin and executing operations against that machine.
- Remote test/lint/build execution, arbitrary shell commands, framework-specific execution, demo accounts, demo data, production data changes, and automated browser login.
- Project capability claims beyond read-only discovery and directory checks.
- Cancellation, retry, leases/claim expiry, and a relational audit/event log for the legacy file queue.
- A wizard that discovers a local project or pairs a remote project; the remote connector's existing setup remains on devpilot-websites.php.

No AI provider is called by these deterministic read-only operations.

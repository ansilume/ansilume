# CLAUDE.md

## Purpose

Ansilume is a self-hostable automation platform built with **PHP 8.5+** and **Yii2**. It manages inventories, credentials, projects, and job templates, and runs **Ansible playbooks** through a web UI with RBAC, execution history, logging, and auditability. Comparable to AWX, Semaphore, or Rundeck.

This file tells Claude how to work inside this repository.

---

## Current State

The core platform is functional. The following capabilities are implemented and working:

- User authentication with optional TOTP 2FA (each code signs in once) and a sign-in throttle; deactivating an account ends its sessions and deletes its API tokens
- Optional LDAP / Active Directory sign-in (`docs/ldap.md`): accounts bound to their directory entry by its UID (objectGUID), groups mapped to roles, accounts AD disabled or let expire refused and deactivated by `ldap/sync`, which guards against mass changes and records its last run (`ldap_sync_status`: `bin/diagnose`, `/metrics`, the admin API)
- RBAC with roles, permissions, and team-based access
- Projects (git-backed and manual) with sync
- Inventories (static, file-based, dynamic) with `ansible-inventory` parsing, and approval rules on inventories: a gated inventory gates every job template that uses it
- Credentials (SSH key, password, vault, token) with encrypted storage
- Job templates with survey fields, extra vars, verbosity, become, forks, limits, tags
- Job launch, execution, and real-time log streaming
- Runner groups with token-based runner registration, managed by admins
- Cron-based schedules for automated job execution
- Workflows (job, approval and pause steps with success/failure/always branches) and approval rules: admins manage and assign rules, change what a gated job template runs, and change the steps of workflows with an approval step or a gated job step; a rule on an inventory gates every job template that uses it, a launch waits for one rule, and only admins change a gated inventory; a runner starts a job whose job template or inventory has a rule only once the job was approved; nobody approves their own launch (a schedule runs as the user who last changed what or when it runs, or enabled it), the maintenance run applies approval timeouts, and a closed approval gate ends a run as failed unless its On Failure branch continues it
- Workflow steps placed by position (1..n, the run order) and added, edited, moved and removed one at a time in the web UI and the API (`WorkflowStepWriteService`), keeping their ID; the steps table names where every branch leads (`WorkflowRouteMap`); a run that waits says what for (Awaiting Approval, Paused, Queued: derived, the stored statuses stay) and links its approval request
- Notifications through email, Slack, Microsoft Teams, webhooks (signed with HMAC-SHA256, with a documented event payload), Telegram, PagerDuty, Mattermost (one status post per workflow run, edited as it moves on, with replies in its thread) and channels of an installation's own (`config/notification-channels.php`), for jobs, workflow runs and each of their steps (started, succeeded, failed, waiting for an approval or a resume), approvals, schedules, runners, project syncs and trigger calls with an unknown token; a template has a level and a workflow filter and delivers only what the user it delivers as may see; every delivery is queued in the outbox and sent by the notification-worker with retries, and listed on the template's page and in the API
- Inbound triggers (a template's trigger token, sent in a header) and outbound webhooks
- REST API (v1) for projects, inventories, credentials, templates, jobs, schedules
- Audit logging for security-relevant actions
- Job artifacts and host summaries via Ansible callback plugin
- Failed jobs that a later run of the same job template recovered (`RecoveredFailures`: a success that started after the failure finished, no dry run) leave the dashboard's Failed Jobs (last 24h) and Jobs Today; a muted line counts them instead. The job page, the job list (`recovered by #N`, filter `recovered`) and the API (`recovered_by_job_id`, `recovered=1|0`) name the run that recovered them, and MTTR follows the same rule
- ansible-lint of job templates and projects in the queue-worker, queued by a save, Run Lint and the API, with the state on the pages and in the API (`lint`)
- Project files read in the web UI and the API (`ProjectFileReader`: the page `project-file/view` and `GET /api/v1/projects/{id}/files/content`; `GET /api/v1/projects/{id}/files` lists what the project page lists, `ProjectFilesListing`): every file of a git project's checkout on the server as text with syntax highlighting, linked from the project page, a job template and a job; never decrypted (vault ciphertext masked), every refusal with its reason (`ProjectFile`), every content read audited (`project.file-read`); a job records the commit its runner ran (`job.scm_revision`), which the job page compares with the server's copy; only admins set the directory of a manual project (`project.local-path`), which never lies inside another project's checkout nor holds them all (`ProjectCheckout`)
- Selftest playbook for runner health verification
- Metrics endpoint for monitoring
- Docker-based deployment

Focus is now on **hardening, operational polish, and extending** the existing platform — not greenfield building.

---

## Primary Technology Stack

- **PHP 8.5+** with strict typing
- **Yii2** framework
- **MariaDB 12.3** (`mariadb:12.3`, the bundled database; an external MySQL or MariaDB works too), every table in utf8mb4 with the collation `utf8mb4_unicode_ci`
- **Redis 8.12** (`redis:8.12-alpine`) for the queue, the cache and the sessions
- **Composer** for PHP dependencies
- **Docker / docker compose** for development and deployment
- **Ansible** executed by isolated runner processes, never from web requests: the images run the community package `ansible` 15.1.0 on ansible-core 2.22.1 with ansible-lint, from PyPI in the venv `/opt/ansible`, every package pinned with its hash (`docker/ansible/requirements.txt`, `AnsibleToolchainTest`)

Prefer boring, stable, well-understood technologies over trendy ones.

---

## Architecture Principles

1. **Thin controllers, rich services**
   - Controllers orchestrate requests and responses only.
   - Business logic belongs in service classes under `services/`.

2. **No Ansible execution in the request thread**
   - Web requests create job records.
   - Jobs are executed asynchronously by runner workers.
   - Job state is persisted and visible in the UI.

3. **Clear separation of concerns**
   - Models handle persistence and validation.
   - Services handle workflows.
   - Queue workers handle execution.
   - Views stay simple.

4. **Default to secure behavior**
   - Validate all input.
   - Escape all output (`Html::encode()`).
   - Restrict access by role.
   - Never expose secrets in logs or HTML.

5. **Idempotent and recoverable jobs**
   - Job records survive worker restarts.
   - State transitions are explicit.
   - Failures are visible and debuggable.

6. **Auditability**
   - Important actions are traceable via `AuditService`.
   - Changes to credentials, templates, launches, and permissions are attributable to a user.

---

## Optimization Priority

When making implementation choices, optimize in this order:

1. Correctness
2. Security
3. Maintainability
4. Operational clarity
5. Simplicity
6. Performance
7. Developer convenience

Do not trade correctness or safety for speed.

---

## Domain Language

Use consistent naming in code and UI.

- **Project**: a source of automation content, typically a git-backed repository
- **Project File** (the reader): one file of a git project's checkout on the server as `ProjectFileReader::readAndAudit()` answers it (`ProjectFile`): its text, never decrypted, with inline vault values as `[vault-encrypted]` (`VaultValueMasker::MARKER`, line numbers kept): `!vault` blocks, and every `$ANSIBLE_VAULT;` envelope at the start of a quoted or plain value, YAML or JSON, up to its closing quote or with its lines of hex digits (`VaultEnvelopeMasker`), a whole-file vault as a badge without its content, the credentials of URLs redacted (`GitSyncDiagnostics::redactUrl()`); or a refusal with its outcome, HTTP status (`ProjectFile::STATUSES`) and reason, a constant of `ProjectFile`. It is the server's copy from the last sync (`ProjectFileController::VERSION_NOTE`); manual projects are answered `ProjectFile::MANUAL_PROJECT`; no editor, no download, no sync when it opens (a Sync button for `project.update`). Reading needs `project.read-files` and view access to the project; every read that passes them is audited once as `project.file-read` (`AuditLog::ACTION_PROJECT_FILE_READ`, `via` web or api), refusals included, never with the content
- **Inventory**: hosts and groups used by Ansible
- **Credential**: SSH key, username/password, vault secret, token, etc.
- **Job Template**: reusable launch definition for a playbook execution
- **Job**: one concrete execution of a template
- **Commit** (of a job, `job.scm_revision`): the commit of a git project a job ran, 40 or 64 lower-case hex digits, as its runner read it from its checkout after its sync and reported it with the completion (`scm_revision`); stored by `JobRevision::record()` before the completion, once (the first report wins), only for a job whose launch record names a git project, any other shape ignored without failing the completion; null for jobs of manual projects, of runners of 2.15.3 and older, of a failed sync and from before the column (`m000097`); a requeue clears it (`JobReclaimService`). The job page shows it with whether the server's copy is at the same commit and links the playbook into the reader (`JobCommit`), the job's API detail adds `playbook`, `project_id` and `server_commit` (`JobCommit::apiFields()`)
- **Runner**: background process that claims and executes jobs
- **Runner Group**: logical grouping of runners; a job template names the runner group whose runners run its jobs, and each runner authenticates with a token of its own
- **Schedule**: cron-based automatic execution of a job template; runs as the user who last changed what or when it runs, or enabled it ("Runs as", `created_by`); its cron expression must meet `CronExpressionRules` and have a run (`Schedule::validateCronExpression()`): the library accepts expressions it never runs, or runs at other times than they say (`CronExpressionRulesTest` pins each kind); `php yii schedule/check` lists the schedules whose stored expression a save refuses, and the schedules list, the schedule's page, its edit form and the API (`cron_expression_problem`) say why (`Schedule::cronExpressionProblem()`); its runs come from `CronRuns`: on the night the clocks go back a time that comes twice runs once, unless the minute or the hour field starts with `*`, and a time the clocks skip runs when it would have come by the clock before the change
- **Trigger**: inbound endpoint (`/trigger/...`) that launches a job or workflow template with the template's trigger token, sent in the `X-Trigger-Token` header
- **Webhook**: outbound HTTP delivery of job events to an external URL
- **Artifact**: output produced by a job (host summaries, structured data)
- **Audit Log**: immutable record of meaningful user/system actions
- **LDAP Account**: a user with `auth_source` `ldap`, bound to one directory entry by its UID (`user.ldap_uid`: objectGUID on AD as its 32 hex digits, `LdapGuid`; entryUUID on OpenLDAP); `LdapAccountMatch` decides which account an entry is, and an account of the same username with another UID is never taken over (`LdapUserProvisioner::UID_CONFLICT`). Once it has a UID its username and email come from the directory (`LdapManagedNames`), and while `LDAP_ROLE_MAPPING` maps a group its roles too (`LdapManagedRoles`); the forms and the API refuse to change them
- **Sign-in Throttle** (`loginRateLimiter`, `app\services\LoginRateLimiter`): counts every sign-in attempt of a name (a local account's name per client address, so that nobody locks out the local superadmin from elsewhere), of a directory account (its UID, else its DN: every name of one AD account shares one limit, checked before the bind) and the failures of an address, each in a window that slides from the last attempt (`LOGIN_MAX_FAILURES` 5, `LOGIN_MAX_FAILURES_PER_IP` 100, `LOGIN_FAILURE_WINDOW` 900 s; 0 turns a limit off), in Redis; a refused sign-in is audited as `user.login.throttled` and answered like a wrong password; `php yii login/unthrottle <username>|--ip=<address>|--all` clears counters (`user.login.unthrottled`). The address is the client's unless the request comes from a proxy that `TRUSTED_PROXIES` names (`TrustedProxies`: IPs and CIDRs, only `X-Forwarded-For` believed)
- **Notification**: an event that a notification template delivers. Where the event happens nothing is sent: `NotificationDispatcher::dispatch()` writes a delivery for each template that listens to it, whose level and workflow filter take it, whose channel sends something for it (`EventSubscription`) and whose user it delivers as may see it (`NotificationVisibility`); the notification-worker sends it. Send Test (`sendSingle()`) sends at once. The events are those of `NotificationTemplate::eventGroups()` (21; docs/notifications.md lists them with their variables, `event_id` and `occurred_at` among them); `webhook.invalid_token` reaches a template at most once every 5 minutes, each further call audited as `notification.throttled`
- **Notification Template**: a channel with its config, the events it listens to, its level (`all`, or `essential`: of the workflow events only `NotificationTemplate::ESSENTIAL_WORKFLOW_EVENTS`), its workflow filter (`workflow_scope` `all`, or `selected`: the workflow templates of `notification_template_workflow_template`; a selection whose workflow templates were all deleted takes no run; an editor adds or removes only those they may see, `NotificationWorkflowFilter`), a subject and a body with `{{ variables }}`; viewers view, operators create, change and test, admins delete (`notification-template.*`)
- **Delivers as** (`notification_template.delivers_as`): the user whose access decides what a notification template delivers: who last changed what or where it delivers (its channel, a key of its channel's `destinationKeys`, its events, level, workflow scope or filter; `NotificationIdentity`, as `ScheduleRunAs`; a key's value in another shape, as the edit form and the API post it back, is no change: a missing key, null, '' and an empty list or map are alike, a scalar counts by its text, a map in any key order, `NotificationIdentity::meaning()`); a new template delivers as its creator, and any save of one whose user is inactive makes the saver its user. Set by the server only, audited in `notification-template.updated` as `delivers_as {from, to}`; `created_by` stays the creator, set by the create actions only. The user must be active, hold the permission of the event's group and see its object (`NotificationVisibility::PERMISSIONS`), checked when the event happens and again at delivery, with the roles as they are then; a message of a job or an approval event of a run goes out without the run's context (`workflow.*`, `step.*`) once that user may no longer see the run's workflow (`RunContext::without()`); a template whose user is inactive delivers nothing, which its page, the API (`delivers_as_inactive`) and `bin/diagnose` say
- **Notification Delivery**: one row of the outbox (`notification_delivery`): a template's message, status post or reply (`kind`) for one event, with the event's variables as they were and the objects it is about (`workflow_job_id`, `job_id`, `approval_request_id`, `project_id`, `job_template_id`). The notification-worker sends it (`NotificationDeliveryService::deliver()`): a conditional claim, a wait for the earlier deliveries of the same template and run, a second visibility check, the send; a transient error (no answer, a timeout, TLS, `408`, `425`, `429`, `5xx`) is tried again after 30 s, 2, 10 and 30 min, 1, 2 and 4 h, at most 8 attempts, a `Retry-After` up to 1 h; it ends `delivered`, `failed`, `skipped` or `superseded`, with one audit entry without a user (`notification.dispatched`, `.failed`, `.skipped`; none when superseded). The maintenance run's `notification-sweep` queues again what is due longer than 2 min (`REPUSH_AFTER_SECONDS`) only while the notification queue holds no message that waits, that a worker took or whose delay has passed (`NotificationQueueDepth`: while it holds one the worker is behind or away, and pushing more only adds duplicates in the Redis of the sessions), gives back what a worker claimed more than 3 min ago (`STALE_SENDING_SECONDS`), and removes what finished more than 30 days ago (`RETENTION_SECONDS`)
- **Notification Worker**: the service `notification-worker` (container `ansilume_notification_worker`), `php yii worker/start --queue=notificationQueue`: it runs the notification queue (`notificationQueue`, channel `ansilume-notifications`, TTR 120 s) on the app image with the app's `.env`, in `docker-compose.yml`, `docker-compose.prebuilt.yml` and the deploy role, so that no notification waits behind a project sync; its heartbeat (`WorkerHeartbeat::NOTIFICATION_KEY_PREFIX`) counts as no queue-worker
- **Channel**: how a notification template delivers: a `ChannelDefinition` (label, class, `requiredKeys`, `secretKeys`, `secretMaps`, `boundTo`, `urlSchemes`, `destinationKeys`, `configRules`); the built-in ones are `ChannelRegistry::BUILT_IN` (email, slack, teams, webhook, telegram, pagerduty, mattermost), an installation's own come from the git-ignored `config/notification-channels.php` (code from the checkout or an image built on Ansilume's, never a mount or the database); a wrong definition, or a file that returns no array or does not parse, stops every process at its start with the message in its log: the web and the console application bootstrap `notificationDispatcher`, whose `init()` reads the file (`NotificationDispatcher::$channelsFile`, `ChannelRegistryAtStartTest`), never `config/services.php` while it loads, before Yii's error handler exists. A channel that sends only some events implements `SelectiveChannelInterface` (PagerDuty: `workflow.step_started` and `workflow.step_succeeded` raise no incident, so its templates get no delivery of them)
- **Mattermost Channel** (`mattermost`): a bot posts to one channel through Mattermost's REST API v4 (10.11 ESR or later, `server_url` https only; `bot_token` bound to `server_url`; `channel_id`, or `team` and `channel`; an optional `mention`, never `@all`, `@channel` or `@here`). Saving asks Mattermost nothing; Send Test and the first delivery after a change of the server, the token or the channel check that the token is a bot's, the channel exists and the bot is a member (`MattermostDestination`), kept in `channel_state` (never show its `fingerprint`). A workflow run gets one **Status Post** per template (`notification_thread`), rendered from the run's state for the user it delivers as and edited on every change of the run whatever the template's events and level, and the run's events as replies in its thread (`RunThread::REPLY_EVENTS`, the mention first for `RunThread::ATTENTION_EVENTS`); every value it did not write is escaped (`MattermostText`: Markdown with backslashes, every `@` followed by a zero-width space), a text cut at 8000 characters; a delivery makes at most `MattermostApi::MAX_REQUESTS` (7) requests. Mattermost answers the edit of a deleted post and an edit it does not allow alike (403): a refused edit is looked up (`MattermostApi::getPost()`), a post it no longer has, or one that is not the bot's own in the channel, is posted anew, and the bot's own fails for good (`MattermostApiException::EDIT_NOT_ALLOWED`), never a new post per change of a run; a delivery's create whose answer may have been lost (no answer, `5xx`) is sent once more with the same pending post ID after `MattermostApi::CREATE_RETRY_PAUSE_MS`, once per delivery and while a request is left, as Mattermost keeps the ID only 30 s and the next attempt comes later
- **Signed Webhook**: a webhook template with a `signing_secret` (bound to `url`) signs each request (`X-Ansilume-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<body>">`); every webhook request names its event (`X-Ansilume-Event`) and its delivery (`X-Ansilume-Delivery`, the same on every retry); `payload` `event` sends `NotificationEventPayload` (web/openapi.yaml `webhooks.notificationEvent`)
- **Survey Field**: configurable launch-time parameter on a job template
- **Workflow Template**: ordered job, approval and pause steps with success/failure/always branches
- **Workflow Job**: one run of a workflow template (the UI's Workflow Jobs; no longer "Executions"); each step it executes is a workflow job step
- **Position**: a step's place 1..n in its workflow, by (`step_order`, `id`): the run order, which every page and message uses ("3. Deploy", 'step 3 "Deploy"'; a step's ID is "step ID 43"); `step_order` is an internal sort key, shown on no page, that every add, move and remove renumbers
- **Start Step**: position 1, where every run starts
- **Branch**: a step's On Success, On Failure or Always: empty (null) goes on with the next position (after the last step the run ends with the step's outcome), 0 ends the workflow (the run succeeds after a success, fails otherwise), a step ID leads to that step, one at the same or an earlier position is a loop (↺), and one that no longer exists fails the run
- **Waiting state**: Awaiting Approval, Paused or Queued (`waiting_for`: `approval`, `resume`, `runner`) of a run and its current step; derived for display and the API, never stored: a waiting run is stored as `running`
- **Approval Rule**: who must approve a launch (approver list, required approvals, timeout); gates a job template, an inventory (every job template that uses it) or a workflow approval step; a launch waits for one rule; managed and assigned by admins (`approval-rule.update`)
- **Gated Inventory**: an inventory with an approval rule; every launch of every job template that uses it waits for that rule; only admins (`approval-rule.update`) change it, every field but its name and description (`GatedInventoryLock`), delete it, give a job template this inventory or change the job templates that use it
- **Gated Job Template**: a job template whose launches wait for an approval rule: its own, or its inventory's (`JobTemplateGate`); a job template on a gated inventory has no rule of its own or the same rule; only admins (`approval-rule.update`) change what it runs, every field but its name and description (`GatedJobTemplateLock`); a job step that uses one is a gated job step
- **Approval Request**: the pending decision on one job that waits for approval (`pending_approval`); records what required it (`required_by`: `job_template`, `inventory` or `approval_step`); never decided by the user who launched the job
- **Recovered failure**: a failed or timed-out job after which a job of the same job template succeeded that started after it finished and was no dry run (`RecoveredFailures`); the first such job by start time recovered it (`recovered_by_job_id`). Canceled and rejected jobs are no failures, and a job without a job template is never recovered

Do not invent multiple names for the same concept.

---

## Repository Structure

```
ansible/              Callback plugin, selftest playbook
assets/               Yii2 asset bundles
bin/                  Scripts (release)
commands/             Yii2 console commands (runner, worker, schedule, setup, health)
components/           Reusable framework components
config/               Environment-aware configuration (web, console, test, common)
controllers/          HTTP controllers (web UI + api/v1/ + api/runner/)
deploy/               Deployment artifacts
docker/               Dockerfiles, entrypoints, nginx config
helpers/              Utility classes (FileHelper)
jobs/                 Async job handlers (SyncProjectJob, LintTemplateJob, LintProjectJob, DeliverNotificationJob)
mail/                 Email templates (job notifications, password reset)
migrations/           Forward-only database migrations
models/               ActiveRecord models and form models
services/             Business logic (15+ service classes)
tests/                Unit + integration tests, mirroring src structure
views/                Yii2 view templates
web/                  Web root (index.php, assets)
```

---

## Coding Rules

### General
- Write clear, readable, production-oriented PHP.
- Prefer small, focused classes and methods.
- Avoid clever abstractions unless they clearly reduce complexity.
- Favor explicit code over magic.
- Do not introduce a new dependency unless it clearly pays for itself.

### Scrutinizer-CI compliance
All code must pass Scrutinizer-CI without issues. Proactively avoid common findings:
- **Class complexity**: Keep classes focused. If a class grows beyond ~15 methods, extract a separate class. Never combine unrelated concerns (e.g. filesystem scanning + git operations).
- **Method complexity**: Keep cyclomatic complexity per method low (target A rating). Extract helper methods for branches, loops, and early returns.
- **Nullable types**: When a model property is nullable (e.g. `$model->scm_url`), cast explicitly before passing to methods that expect non-null (`(string)$model->scm_url`). Scrutinizer cannot see guards across method boundaries.
- **Casts**: No space between cast and value: `(string)$var`, `(int)$var`, not `(string) $var`.
- **PHPDoc array shapes**: Use explicit keys (`array{0: string, 1: int}`) not positional (`array{string, int}`).
- **Return type analysis**: Avoid extracting methods where the return type depends on pass-by-reference semantics (e.g. `stream_select`) — Scrutinizer's static analysis cannot follow these correctly.
- **Spacing**: No alignment spacing. Single space around `=` and `=>`.
- **No numeric literal separators**: write `1048576`, not `1_048_576`. Scrutinizer's parser fails on them and skips the whole file. `tests/unit/config/ScrutinizerConfigTest.php` enforces this for every analysed file.
- **PHPMD 3** (`phpmd.xml`, run by `bin/tests-style.sh`): each limit is a `maximum`, the highest value it accepts, as PHPMD 2 accepted it: cyclomatic complexity 9, NPath 199, 99 lines per method, 599 per class, 9 parameters, 15 public methods. Run it by hand as `vendor/bin/phpmd analyze <dir or files> --format text --ruleset phpmd.xml --no-progress`: the positional form (`phpmd <dir> text phpmd.xml`) prints a deprecation, which the suite counts as a violation (`StyleSuitePhpmdTest`).
- **Scrutinizer only analyses**: `.scrutinizer.yml` is the complete config (the settings on scrutinizer-ci.com stay empty) and runs PHP/JavaScript analysis and PSR-12, nothing else. Never add services, PHPUnit, migrations or `.env` setup there; its services and toolchain broke builds for months, and every test already runs in GitHub Actions. Read `docs/ci.md` before changing `.scrutinizer.yml`; `ScrutinizerConfigTest` enforces the rules.

### Formatting
- **No alignment spacing.** Always use exactly one space around `=` and `=>`. Never pad with extra spaces to align columns. Scrutinizer and phpcs enforce this.
- **No `@` error suppression operator.** Use explicit checks (`if (file_exists(...))`) instead.
- Follow PSR-12 strictly. The test suite enforces this via phpcs.

### PHP
- Use strict typing (`declare(strict_types=1)`) in every PHP file.
- In application code, start a process with `app\components\ProcessStarter::open()`, never with `proc_open()` (test helpers may): where PHP uses posix_spawn, since 8.3 (glibc 2.29 or newer, as in the images), a program that cannot start, or a working directory that cannot be entered, makes `proc_open()` warn, and the error handlers turn the warning into an exception before any `!is_resource()` check runs; a NUL byte in a command element throws a `ValueError` on every version (`ProcessStarterTest`).
- A request that reads a project checkout or an artifact file reads what the web server's user (www-data) may not read, or what a sync or the artifact cleanup removes meanwhile: `scandir()`, `file_get_contents()`, `fopen()` and `ZipArchive::addFile()` warn, the error handlers turn the warning into an exception, and the page answered 500. List such a directory and open such a file with the SPL classes (`FilesystemIterator`, `SplFileObject`), which throw instead of warning (`ProjectFilesystemScanner`), or keep the warning of that one call from the error handler with a scoped `set_error_handler()` (`ArtifactFile`, `ArtifactArchive`), and answer with the reason; open a file once and send that stream. Never follow a symlink of a checkout into a directory: a repository could make the page list the server's own directories or loop. `is_readable()` and `file_exists()` ask `access()`, which checks the real user, not the effective one: tests that run as root use `RunsUnprivileged`. The reader (`ProjectFileReader`), which shows a file's content, also holds against a sync that changes the checkout while it reads: it walks the path one segment at a time from the checkout's real path, reads each link once and refuses a symlinked directory or a target outside the checkout (`ProjectFilePath::resolve()`), checks the type with lstat before it opens (a FIFO is never opened), opens the file once with `SplFileObject`, then checks that the file it opened is the one at the path it checked (`ProjectFilePath::refuseSwapped()`: its real path and the dev and inode of `fstat()` and `stat()`) and that the checkout's commit did not change meanwhile; reads at most `ProjectFile::MAX_BYTES` + 1 bytes; and catches `\RuntimeException` and `\ValueError` of the SPL calls. A double swap between `realpath()` and `stat()` stays possible, as PHP has no `openat()` or `O_NOFOLLOW`: a documented limit.
- Compute a schedule's runs with `CronRuns` (`Schedule::nextRunOf()`, `Schedule::firstRunFrom()`), never with the cron library's `getNextRunDate()`, `getPreviousRunDate()`, `getMultipleRunDates()` or `isDue()` in the schedule's timezone: on the nights the clocks change the library runs a time twice or an hour early or skips it, and up to 3.6.0 it went back to an earlier one or found none (`CronRunsTest`, whose `testNothingElseAsksTheLibraryForRuns` enforces this). `CronRuns` asks the library only in UTC which wall-clock times an expression holds. When new time zone data changes when runs come (a new PHP line, or a patch release of one: 8.5.13 brought 2026.6, which keeps America/Havana and Cuba at UTC-4 over the winter of 2026, where 8.5.12's 2026.5 turned the clocks back, so 2.15.1 ran their schedules an hour late, and nobody noticed it in time), the migration that computes the stored next runs anew keeps a run whose time passed between its new time and the time stored, after the schedule's last run and change (it stores the moment of the update, `m000090`'s `owesRun()`), and never moves a next run earlier where the old data ran it early (`timeOfEarlyRun()`): storing only the first run after the update drops that day's run (`RecomputeScheduleNextRunsForTimeZoneDataMigrationTest`). Such a migration picks its schedules by the zone PHP reads from the stored timezone (`(new \DateTimeZone($zone))->getName()`, without case), not the stored text, which may carry blanks or a `(` before the name (`m000095_000000_recompute_schedule_next_runs_for_cuba`, `RecomputeScheduleNextRunsForCubaMigrationTest`). `tests/unit/TimeZoneRulesTest.php` compares the offset rules of every zone a schedule can store (every identifier of `DateTimeZone::ALL_WITH_BC` and every abbreviation PHP reads) from `TimeZoneRules::FROM` to 2040 with `tests/fixtures/time-zone-rules.json`, and fails with the zones that changed, the PHP and time zone data of the run and of the fixture, and what to do; the CI builds with pull, so a PHP release with new rules turns PHPUnit red on its own. Never only write the fixture anew: see how the zones changed (the `diff` command of its message), write such a migration with update notes where a stored next run moves, and only then write the fixture with `docker compose exec -T app php tests/time-zone-rules.php > tests/fixtures/time-zone-rules.json`; on a PHP older than the fixture's, build the images anew instead (docs/ci.md).
- Yii's error handler throws for every error PHP reports, deprecations included (php.ini sets no `error_reporting`), in the web app, the console, the queue worker, the runners and the tests: on PHP 8.5 `curl_close()` failed delivered notifications, `setAccessible()` 405 tests, and yii2-redis 2.0.20's implicitly nullable `SocketException::__construct()` turned every Redis socket error into an `ErrorException`. Three guards show a new PHP line's or a dependency's deprecations at once: `tests/unit/DeprecatedPhpCallsTest.php` finds, in every PHP file of the repository (tests and `yii` included), each use of a function, method or constant that the running PHP deprecates (read by reflection, `PhpDeprecations`: no list to keep) and of `$http_response_header`; `tests/unit/ProductionClassesLoadTest.php` loads every class of the production packages in a fresh PHP process and fails on each error Yii would throw while one loads; the lint suite's syntax check runs `php -l` with every message shown and fails a file on anything but `No syntax errors detected in <file>`, such as a compile-time deprecation (`LintSyntaxCheckTest`). When one fails after a PHP or dependency update, change our code as PHP's message says (it mostly names what to use instead), or update the package to a release without the deprecation (`composer update <package>`); never silence it (`@`, `error_reporting`). Methods and class constants are known by name only: a deprecated name that userland declares too goes unchecked (`USERLAND_METHODS`, `USERLAND_CLASS_CONSTANTS`), so check its calls by hand before you list it; raise `CLASSES_THAT_CANNOT_LOAD` only for a class that needs a package Ansilume does not install.
- Free no handle by hand: `curl_close()`, `curl_share_close()`, `finfo_close()`, `imagedestroy()` and `xml_parser_free()` are deprecated since PHP 8.5, and a handle is freed once nothing refers to it. Read the headers of an HTTP answer with `http_get_last_response_headers()`, and call `http_clear_last_response_headers()` before the request: PHP keeps them for the whole process, so a request that got no HTTP answer would report those of the one before (`RunnerHttpClient::fetchUrl()`, `WebhookService::deliver()`); never read `$http_response_header`, deprecated since 8.5.
- Read a whole number or an ID that can arrive as a float with `SubmittedInteger::of()` or `SubmittedId::of()`, and hand it to a model's integer rule with `SubmittedInteger::orAsSubmitted()`, never with `(int)`, `intval()` or a column's `phpTypecast()` before validation: a value of a request body (`post()`, `bodyParams`, `getBodyParam()`, `getBodyParams()`, `json_decode()` of `getRawBody()`; `config/web.php` parses a JSON body for the web forms too), an attribute that `load()` assigned from one, and a value decoded from stored JSON, such as an approval rule's approver config (`ApproverConfigIds`). A JSON body gives a number beyond the int range (`1e30`, `9223372036854775808`, `1e999`) as a float, whose cast warns on PHP 8.5, a warning the error handler turns into an exception (a 500), and the cast takes `5.5`, `"abc"`, `true` or `[5]` for another number. Every `'integer'`, `'number'` and `'double'` rule is an `app\components\WholeNumberValidator`: the `container` definitions of `config/web.php`, `config/console.php` and `config/test.php` map `yii\validators\NumberValidator` to it, through which `Validator::createValidator()` builds each rule. `NumberValidator` matches its pattern against a float's text, which PHP writes with 14 significant digits: it took `2.9999999999999996` (text `3`) and `0.999999999999999` (text `1`) for whole numbers, which the column's typecast and `SubmittedInteger::of()` then cut to 2 and 0 (`"status": 0.999999999999999` deactivated a user); `WholeNumberValidator` refuses every float that is no whole number, and NAN, and answers every other value as its parent does. Code that needs the rule itself creates a `WholeNumberValidator`, never a `NumberValidator` (`tests/unit/WholeNumberRulesTest.php`). Read an ID with `SubmittedId::of()`, never with `filter_var(…, FILTER_VALIDATE_INT)`, which reads a float by the same text and takes `true` for 1 (`tests/unit/IntegerFiltersTest.php` finds every use of `FILTER_VALIDATE_INT` and `FILTER_SANITIZE_NUMBER_INT`; its `ALLOWED` names those that never read a float or a boolean, with the reason). Refuse a list or an object before `orAsSubmitted()`: Yii's rules take `[]` (a JSON `[]` or `{}`) for empty and skip it, and the column stores 0 or its foreign key refuses 0 with a server error; a caller refuses it with `SubmittedInteger::refusesLists()`, or the model's integer rule takes `'isEmpty' => [SubmittedInteger::class, 'isEmpty']` (`ListsForWholeNumbersTest`). `is_numeric()` is no guard: it holds for every float. A query parameter (`get()`, `getQueryParam()`) is text or a list, never a float, and its `(int)` cast never warns: `requestedPage()` keeps its `(int)` of `?page=`, as `yii\data\Pagination` reads it so (`ApiPaginationTest::testThePageOfMetaIsThePageOfTheRows`). An API list takes the rows of that page from `BaseApiController::modelsOfPage()`, never from its data provider's `getModels()`: a page past the last answers an empty `data` with the requested page in `meta.page`, decided from the total count before any row is read (`ApiPaginationTest::testEveryListOfTheApiTakesItsRowsFromModelsOfPage`). An access check reads an ID as the save stores it, and a value that is no ID fails the check, never counts as no project (`TeamScopingTrait::requireChildOperate()`, `refusesSubmittedProject()`). `tests/unit/RequestIntCastsTest.php` finds an int conversion of a body read or of `$body` or `$overrides`, and one that only `is_numeric()`, `is_scalar()` or `is_float()` guards; it cannot see a value that reaches the conversion as a parameter, a property, a model attribute after `load()`, a value decoded from an attribute, or one that `ArrayHelper::getValue()` returns, so each such site needs a regression test of its own. `tests/integration/controllers/SubmittedNumbersApiTest.php` sends `1e30`, `9223372036854775808`, `1e999`, `-1e30`, `-1e999`, `12.5`, `2.9999999999999996` and `-2.9999999999999996` to every whole-number and ID field of every request body that `web/openapi.yaml` describes (`OpenApiRequestNumbers`), to the IDs of an approval rule's approver config and to the runner API's reports, and `SubmittedNumbersWebFormTest.php` to every such field of the web forms, posted as JSON and rendered with their real views: each number must be refused with a 4xx, a form error or a danger flash, with nothing written, audited or logged (`DatabaseWrites`, `SendsJsonNumbers::logged()`), or answer as the design its case names, and the same body with a whole number must be taken. A field the spec describes without a case fails that test, so a new endpoint or field gets its case in `SubmittedNumbersApiTest::OPERATIONS` together with its spec entry; a new web form field goes into `SubmittedNumbersWebFormTest::FORMS` and a runner API field into `SubmittedNumbersApiTest::RUNNER_API`, where no test notices one that is missing.
- Write CSV with `app\components\CsvText` (RFC 4180 quoting: a quote doubled, no escape character; each line ends with a line feed), never with `fputcsv()`, `fgetcsv()`, `str_getcsv()` or the CSV methods of `SplFileObject`: without the escape argument they are deprecated since PHP 8.4, which the error handler turns into an exception, and with the backslash as escape RFC 4180 readers read a name with `\"` wrong (`CsvTextTest::testNothingElseCallsACsvFunction` enforces this).
- Compute a share in percent with `app\components\Percent` (`rate()`, `ofQuota()`: part * 100 / whole), never as part / whole * 100: since PHP 8.4 `round()` rounds the float as it is, so that order rounds an exact half down (23 of 160: 14.37, not 14.38; `PercentTest`, `AnalyticsRatesTest`).
- New notification channels go into `ChannelRegistry::BUILT_IN` as a `ChannelDefinition`, never as constants on `NotificationTemplate`, which has the 15 public methods PHPMD allows (a new public method there needs an allowed prefix, or a class of its own). A workflow transition announces its notification only after the conditional update that made it returned true (`WorkflowRunEvents`, `WorkflowStepEventsTest`); derive what a step waits for with `WorkflowRunStates::waitingForOf()` and a wait's text with `Banner::title()`, never with a copy of their rules.
- Keep to PHP 8.3 syntax although the floor is 8.5: no property hooks, no asymmetric visibility (`public private(set)`), no `new Foo()->bar()` without parentheses, no pipe operator (`|>`), until every tool that reads the code handles them. Probed on 2026-12-10: `php -l`, PHPStan 2.4.0 (it analyses them: a wrong return through `|>`, a write to a `private(set)` property), PHPUnit 13.5.2 (`createStub()` and `createMock()` of an interface with a property hook, the hook configurable with `PropertyHook::get()`), php-cs-fixer 3.95, PHPMD 3.0.0 and phpcpd 9.2.0 handle all four; phpcs 4.0.4 (PSR-12) reports false errors on a property hook with a body (`get => …`, `set(…) { … }`: `Visibility must be declared on property "$this"`, `There must not be more than one property declared per statement`), in `bin/tests-style.sh` and in Scrutinizer's `tests` node, which runs the same phpcs (an interface's `{ get; }` passes); whether Scrutinizer's analyzer and its own PHPMD and PHPCPD (`tools`) read any of the four is unknown, as they run only there, and the analyzer skips a whole file it cannot parse (docs/ci.md, "Code that Scrutinizer's analyzer cannot read"). Find out with a commit that uses one feature in one file Scrutinizer analyses and that inspection's issues of the file (`A parse error occurred` means it cannot); take a feature up only once Scrutinizer reads it and, for hooks, phpcs no longer reports them.
- Add type hints for method arguments and return values.
- Avoid static god-classes.
- Prefer constructor injection or explicit dependency wiring over hidden globals.
- Keep methods short enough to understand without scrolling.

### Shell scripts
- Most shell code here runs with `set -e` (the scripts in `bin/`, the docker entrypoints, the run steps of the workflows), most of it with `pipefail` too: a command whose failure the script handles, reports or tolerates runs in a condition (`if ! out=$(cmd); then`), keeps its status after `||` (`rc=0; out=$(cmd) || rc=$?`) or tolerates its failure in the substitution (`out=$(cmd || true)`, for a pipeline too), never as a plain statement followed by a test of `$?`, `PIPESTATUS` or an empty result, which `set -e` never reaches: it ends the script at the statement without the script's message. `ErrexitExitStatusTest` finds a test of `$?` or `PIPESTATUS` after a statement; no test finds a plain capture whose empty result is tested after it, so check every new capture for it. A suite of `bin/tests-*.sh` that `set -e` still ends early names the line and the command it ended at (`bin/tests-common.sh`, `SuiteEndedEarlyTest`).
- Pass a captured output to `grep -q`, `head` and awk with `exit` as a here-string (`grep -q … <<< "$OUT"`), never through `echo "$OUT" |`, which fails under `pipefail` once the reader stops (`PipefailCapturedOutputTest`). Never pipe a command into grep with `-q`, `-m`, `-l` or `-L` either (`docker exec … | grep -q ok`): capture its output first and hand it over as a here-string (`grep -q ok <<< "$probe"`, `grep -q . <<< "$(cmd || true)"`); ShellCheck 0.12 reports it as SC2337, and `PipefailGrepRaceTest` covers the workflows and `bin/tests-common.sh`, which ShellCheck cannot judge.
- The lint suite runs ShellCheck in the version it pins (`SHELLCHECK_VERSION` in `bin/tests-lint.sh`): a `shellcheck` of that version on PATH, or else its image by digest through docker, and it fails where neither runs; it never skips ShellCheck (`LintSuiteFindingsTest`). Raise the version and the image's digest together.
- A check of `bin/tests-*.sh` judges its tool by the exit code: it passes on the code of a clean run (with the line a good run prints where there is one: PHPUnit's `OK`, yii migrate's `Migrated up successfully`, Playwright's `N passed`, as Playwright exits 0 when every test was skipped), reports findings on the code for findings only together with the line that names them (phpcpd's `Found N code clones`; PHPStan's `[ERROR] Found N errors` without `Result is incomplete`; `composer audit`'s `Found N security vulnerability advisories`, `Found N abandoned packages` or `Found N packages matching filters`, the malware list: both tools exit 1 for an error of the command too; `tests/repository-advisories.php`'s `Found N repository advisories`, which exits 2 when it did not complete), and fails on any other code as `did not complete (exit N)` or `failed (exit N)` with the tool's last lines (`show_output_tail` in `bin/tests-common.sh`). PHPUnit exits 1 for a PHPUnit warning as well (a test class without tests), under `OK, but there were issues!`, and its check fails; PHPUnit 13.5 without a code coverage driver, and a run that selects no test, run none and exit 1 under `No tests executed!`. Every style tool runs as `php -d display_errors=stderr`, as the app container's php.ini only logs a fatal error (`StyleSuiteExitStatusTest` checks each call). Never read a pass from a missing count or marker: `$(… || echo "0")` passed a phpcs and a PHP-CS-Fixer that crashed, "Connection refused" in a failing integration run turned it into a skip, and a `composer audit` that could not reach Packagist passed, as did one that found a package on Packagist's malware list and a Playwright run that ended with an error after "N passed". Whether the test database can be reached is decided from its migration, before the integration run (`SuiteCountFallbackTest` finds a count with a fallback to 0; `StyleSuiteExitStatusTest`, `PhpunitSuiteExitStatusTest`, `LintSuiteComposerAuditTest` and `E2eSuiteExitStatusTest` run the suites with tools that did not complete).

### Yii2
- Use Yii2 conventions unless there is a strong reason not to.
- Keep controllers thin.
- Use form models for user input scenarios when ActiveRecord is not the right boundary.
- Use transactions when multiple writes must succeed together.
- Centralize repeated policy checks and workflow logic.
- The web session is `app\components\RedisSession`: a request writes back only what it changed itself. One that changed nothing refreshes the expiry (`SessionTimestampHandler`), one that changed something while another request changed the stored session stores its changes on top of it (`SessionMerge`, flash counters flash by flash), unless its session ID changed (a sign-in); an empty session is removed. yii2-redis wrote back at the end of every request the whole session it had read, so two requests of one session that overlapped lost what the other wrote (the debug toolbar request of a page that showed a flash dropped the flash of the next form's POST in an E2E run) or brought back the sign-in of a session a sign-out destroyed (`RedisSessionTest`, `SessionMergeTest`). Nothing locks between the merge's read and the write, and two requests that change the same key keep the last: keep what must not get lost out of the session.

### Database
- Every schema change must be made through migrations.
- Never edit old migrations after they are applied; add a new migration instead.
- Add indexes deliberately.
- Model state explicitly rather than encoding meaning in nullable fields.
- Ask whether a failure was recovered with `RecoveredFailures`, never with a query of your own: `recoveredBy()` for a page of jobs, `filterRecovered()` for a job query, `recoveryCondition()` in raw SQL such as MTTR. Its forms read one entry of `idx_job_template_status_check_started` per failure; a correlated EXISTS of a success "started after the failure finished" reads every success of the template up to that point (48 s for the job list's filter on 300,000 jobs, against 20 ms).
- Lock order: approval_request before job (`ApprovalSettlement`); the job_template row FOR UPDATE before the inventory rows LOCK IN SHARE MODE, read in one statement in ascending ID order (`JobLaunchService`, `GatedJobTemplateLock`, `JobTemplateGate::readInventoryRules()`); an inventory save locks only its own row, first, and never takes a locking read of job_template (`InventoryWriteService`); the notification_template row FOR UPDATE before its notification_delivery rows (`NotificationOutbox::enqueueThrottled()`) and before its workflow filter (`NotificationWorkflowFilter::write()`); the job_template row FOR UPDATE before its schedule rows FOR UPDATE (`JobTemplateDeletionService::softDeleteLocked()`, `ScheduleEnablement::disableOfTemplateBeingDeleted()`).
- Every table and every string column is utf8mb4 with the collation `utf8mb4_unicode_ci`, and so is the database's default: a table created without options takes the default the server chose (`utf8mb4_general_ci` on MariaDB 10.11 and `utf8mb4_uca1400_ai_ci` on 12.3 without the server options, `utf8mb4_0900_ai_ci` on MySQL 8), and a comparison of its strings with another table's fails with `Illegal mix of collations`; twelve tables were created so up to 2.17.2 and `m000098_000000_unify_collation` converts them, after checking that no unique key would collide (`ß` and `ss` are one value under `utf8mb4_unicode_ci`; `UnifyCollationMigrationTest`). Every new `createTable()` passes `app\components\TableOptions::UTF8MB4_UNICODE_CI`, and DDL that names a character set names `COLLATE utf8mb4_unicode_ci` too: on MariaDB 11.2 and later `CHARACTER SET utf8mb4` alone takes `character_set_collations` (`utf8mb4_uca1400_ai_ci`), not `collation_server` (`MigrationTableOptionsTest`, whose `ALLOWED` lists the older migrations; `SchemaCollationTest` checks the test database).
- `innodb_snapshot_isolation` stays off: since MariaDB 11.6.2 (on by default, 12.3 too) a locking read or a write in a REPEATABLE READ transaction fails with `Record has changed since last read` (1020) and rolls back the whole transaction when another transaction changed the row after this one's first plain read, of any table, and an INSERT or UPDATE fails so when the row of a foreign key it sets changed; Ansilume's transactions are written for the newest row, as 10.11 gives it. The bundled database turns it off (`loose-innodb_snapshot_isolation = OFF` in both `my.cnf`, `--loose-innodb-snapshot-isolation=OFF` in the prebuilt db service's `command:`, `DatabaseServerOptionsTest`), and every connection of the app turns it off for its session on `afterOpen`, on every server (`app\components\DbSessionSettings`: `SET SESSION innodb_snapshot_isolation=OFF`, which needs no privilege; MariaDB has the variable since 10.11.8, off by default up to 11.6.1, and a server without it, MySQL or MariaDB 10.11.7 and older, answers 1193, which it ignores, while every other error closes the connection and fails its opening, so that its next use opens it anew and sets it again (Yii's `open()` sets the PDO before `afterOpen` and would keep the connection active); `DatabaseSessionConfigTest`, `DbSessionSettingsTest`). New code stays correct with it on as well: a transaction takes its locks before any plain read of the rows it writes and of the foreign-key parents of the rows it inserts or updates, or decides with one conditional UPDATE without a transaction, as `JobClaimService::claim()` does (`SnapshotIsolationRaceTest` runs the claim and the delete of a job template with it on and off).
- A process that keeps running holds no database connection while it waits: the database closes a connection that sat idle longer than its `wait_timeout` (28800 seconds by default), and every query on it then fails with 2006 or 4031. The queue worker (`worker/start`), in whose process yii2-queue runs every job, closes the application's connection before and after each queue job (`WorkerController::attachWorkerEvents()`, `WorkerJobDbConnectionTest`); up to 2.13.1 it kept one, and after a night without a project sync every sync failed until it restarted. php-fpm opens one per request, the schedule-runner per run of `schedule/run` and `maintenance/run`, the queue-worker per job (a project sync, a lint run), the notification-worker (`worker/start --queue=notificationQueue`, the same events; `WorkerJobDbConnectionTest` runs each case for both queues) per delivery, and the runners none: `tests/unit/docker/IdleDatabaseConnectionTest.php` lists every process that the compose files and the deploy role keep running with what it does with its connection (`PROCESSES`), and a new one, or another command for one, goes on it with its reason.
- A process that keeps running decides each piece of work with the roles the users hold then: `yii\rbac\DbManager` keeps the role assignments of every user it checked (`checkAccessAssignments`) for the life of the process, and only an `assign()` or `revoke()` of the same process, or `invalidateCache()`, makes it read them again, never a change made in the web UI. The queue-worker and the notification-worker forget them before each queue job (`WorkerController::attachWorkerEvents()`, `WorkerJobRoleAssignmentsTest`, which runs both workers in both directions); without that, the template of an admin who was made an operator kept getting the `project.sync_*` events of every team and its pending deliveries were still sent, and the deliveries of a user who was made an admin were skipped for good, until the worker restarted. php-fpm and the schedule-runner make a new application per request or run. A new long-running process that checks access (`checkAccess()`, `Viewer`, `ProjectAccessChecker`, `WorkflowAccessChecker`, `NotificationVisibility`) forgets the assignments before each piece of work.

### Frontend / Views
- Keep UI utilitarian, clean, and operator-friendly.
- Favor clarity over flashy design.
- Always escape output with `Html::encode()`, even for seemingly static strings.
- Never leak sensitive values to the browser.
- A script's fetch() asks for JSON, whatever its method (`headers: { 'Accept': 'application/json' }`, and `credentials: 'same-origin'` for a GET), so that signed out it is refused with 403 instead of being sent to the login page, which for a GET also keeps the fetched address to return to after the next sign-in; it handles a refusal (401, 403) before it reads the answer as JSON, and treats any other answer that is not OK as a failure. `tests/unit/views/FetchAsksForJsonTest.php` enforces the header for every fetch( in views/ and web/js/.

---

## Security Requirements

These are mandatory.

1. Never commit secrets.
2. Never log raw credentials, private keys, vault secrets, tokens, or decrypted secret material.
3. Redact secrets in logs and UI: never echo stored secrets back, and show password survey answers, notification channel secrets (the `secretKeys` and `secretMaps` of each channel's `ChannelDefinition`: `ChannelRegistry::BUILT_IN` and the installation's `config/notification-channels.php`; a placeholder keeps a secret bound to another key, `boundTo`, such as the webhook channel's `headers` and `signing_secret` to `url` and Mattermost's `bot_token` to `server_url`, only while that key keeps its stored value; the config of a channel the installation does not have shows every value as `$encrypted$`) and the webhook signing secret only as `$encrypted$` (`SurveySecrets::PLACEHOLDER`); a form or API request that sends `$encrypted$` back keeps the stored value. A repository URL is shown and logged without the credentials of its userinfo (`GitSyncDiagnostics::redactUrl`), and so is every text a sync stores: on the project page, in its sync output and errors, in the logs, in the job log and in notifications; only the API and the edit form show it in full, to those who may update the project.
4. Protect all state-changing actions with authorization checks.
5. Use CSRF protection for browser forms.
6. Validate and sanitize all user-controlled input.
7. Treat git repositories, playbook paths, extra vars, and shell arguments as untrusted input.
8. Avoid shell interpolation where possible.
9. When shell execution is required, escape arguments safely and keep commands auditable. Pass a URL, branch or other value a user controls to git after `--`, where git cannot read it as an option; `git pull` hands its refspecs on to `git fetch` without `--`, so fetch and merge instead (`ProjectService::gitPull()`, `RunnerProjectSync`).
10. Runner processes must execute with the least privilege practical.
11. Mark every parameter that carries a plaintext secret, a token, credentials, survey answers, static inventory content, the runner's claim payload or job output with `#[\SensitiveParameter]`, so stack traces in logs and error pages leave its value out. `tests/unit/SensitiveParametersTest.php` lists every mark (`MARKED`) and requires them per class (`MUST_BE_MARKED`): extend both when you add such a parameter.
12. Approval gates fail closed: only admins (`approval-rule.update`) manage approval rules and assign them to job templates and inventories, change what a gated job template (a job template with a rule of its own or on a gated inventory, `JobTemplateGate`) runs, every field but its name and description, change a gated inventory (an inventory with a rule), every field but its name and description, delete it and give a job template such an inventory (`GatedInventoryLock`, `GatedJobTemplateLock`), and change the steps of a workflow with an approval step or a gated job step (a job step whose job template is gated), whether a step is added, edited, moved or removed, and give a job step a gated job template; a launch waits for one rule: a job template on a gated inventory has no rule of its own or the same rule, and a launch that meets two different rules is refused before anything is written; a runner starts a job whose job template or inventory has a rule only once the job was approved, and fails a job whose inventory is gone or names no hosts before it runs (`JobClaimService`); the user who launched a job never decides on its approval (`ApproverEligibility`). The launcher is the user who chose what runs as far as Ansilume controls it: a schedule runs as the user who last changed what or when it runs, or enabled it, and only admins change a gated job template, a gated inventory or the steps of a workflow with an approval step or a gated job step. The project (repository, branch, SCM credential) and the credentials a gated job template uses keep their own permissions, and so does its inventory while the inventory has no rule, so whoever changes them is not the launcher and may approve; whoever may create or change a project can make its sync present any token or username and password credential to a server of their choosing, as credentials are not team-scoped; and a gated file or dynamic inventory takes its hosts from its project's repository when the job runs, so whoever may change that project or push to its repository changes them: documented limits until project and credential locks (`docs/updating.md`, "What an approval rule does not stop" of 2.12.0) that new code must not widen. Who may approve follows the users' roles, team memberships and the teams' projects, so whoever may change those (by default only admins) changes who may approve without `approval-rule.update`: a documented limit too (`docs/updating.md`, "Known limits" of 2.11.0); for the rule of an inventory too, the job template's project counts. A launch whose approval could never be granted is refused before anything is written.
13. Signed-out visitors reach only the login, password-reset and error pages, the trigger endpoint and the health checks (`/health`, and `/metrics` for monitoring): the default role applies to signed-in users only (`app\components\AuthManager`). A new page that a signed-out visitor must reach goes on the public list of `tests/integration/controllers/GuestAccessTest.php`, with its reason. In dev mode (`YII_ENV=dev`) `config/web.php` also loads the debug and gii modules, which everyone who reaches the stack can open, signed out too: `GuestAccessTest` runs with `YII_ENV=test` and does not see them, so a dev stack must never be reachable by others; `bin/diagnose` warns while nginx of a stack with `YII_ENV=dev` is published on another address than loopback (`report_development_mode()`, `DiagnoseDevelopmentModeTest`). `config/debug.php` censors the secrets its request panel would keep, but not the URL of a request (`tests/unit/config/DebugCensorTest.php`): a new form field or `.env` value that carries a secret goes on its list.
14. Only a superadmin sets or clears a user's superadmin flag, and a role is assigned only by a superadmin or by a user who holds every permission the role grants, its child roles and the default role included (`app\services\RoleGrantPolicy`); the admin role (`RoleGrantPolicy::ADMIN_ROLE`), which gives every team-restricted project on top of its permissions, and a role that contains it, only by a superadmin or a user who holds the admin role (`RoleGrantPolicy::ADMIN_ROLE_REFUSED`); keeping a role the user has assigns nothing. `user.created` and `user.updated` record `roles` and `is_superadmin` as `{from, to}` (`app\services\UserPrivileges`). A user who is no superadmin changes or deletes another user (the Edit User form, opened or saved, the status toggle, Delete, `PUT` and `DELETE /api/v1/users/{id}`) only when that user is no superadmin, they may assign every role assigned to that user and, unless they hold the admin role, their teams give them every team-restricted project the user's teams give the user, with at least the same role (`app\services\UserChangePolicy`); otherwise the answer is 403 (`UserChangePolicy::refusalOf()`: `CHANGE_REFUSED`, `ADMIN_ROLE_CHANGE_REFUSED` where the admin role is all they lack, or `TEAM_ACCESS_REFUSED`), after the 404 and before every other check, and the pages offer no Edit, toggle or Delete. A new action that writes another user's account (password, email, username, status, TOTP, auth source, API tokens) asks `UserChangePolicy::refusalOf()` first. The only active superadmin edits their own account; only a save that would clear their flag or deactivate them, and their deletion, are refused (`UserController::ONLY_SUPERADMIN`, `UsersController::ONLY_SUPERADMIN_DEMOTED`, `ONLY_SUPERADMIN_DEACTIVATED`, `ONLY_SUPERADMIN_DELETED`); only active superadmins count (`User::activeSuperadminExists()`), an inactive one may be demoted, deactivated or deleted, and `php yii setup/admin` creates a superadmin while no active superadmin exists (`SetupController::ACTIVE_SUPERADMIN_EXISTS` otherwise). A user who is no superadmin creates a role only with permissions they hold, and changes or deletes a role (the Edit Role form, opened or saved, Delete, `PUT` and `DELETE /api/v1/roles/{name}`) only when they may assign it, adding to it only permissions they hold (`app\services\RoleChangePolicy`, which `RoleService` takes for every write); otherwise the answer is 403 (`RoleChangePolicy::CHANGE_REFUSED`) after the 404 and before every other check, or `RoleChangePolicy::PERMISSION_REFUSED` for a permission they do not hold (an error of the Permissions field on the web, a 403 of the API after its 422s), and the pages offer no Edit or Delete for such a role and disable the permissions they do not hold. New code that writes a role (its permissions, description or existence) goes through `RoleService` with a `RoleChangePolicy`. Team management is administrative: whoever may change a team's members or projects (the admin role or the superadmin flag: `TeamController`, `TeamsController`) decides who reaches which team-restricted project, and a project that no team has is open to every signed-in user (`app\services\ProjectAccessChecker`), so removing a project's last team opens it: a documented limit (`docs/updating.md`, "Known limits" of 2.11.0) that new code must not widen.
15. An account deactivated in Ansilume (the status toggle, the Edit User form, `PUT /api/v1/users/{id}`) stays inactive whatever the directory says: an LDAP sign-in or `ldap/sync` activates again only an account that `ldap/sync` deactivated because the directory no longer had the user (`user.ldap_sync_disabled`), and every other change of an account's status clears that mark.
16. Only admins register, move and delete runners, regenerate runner tokens, and create or change runner groups (`runner-group.create`, `runner-group.update`; the operator role no longer holds them). A runner receives the decrypted credentials, the inventory and the extra vars of every job of its group, whatever the team, approved jobs included, so whoever registers a runner or holds a runner token can take over those jobs. A custom role with these permissions, and whoever holds the bootstrap secret (`RUNNER_BOOTSTRAP_SECRET`), can do the same: documented limits (`docs/runners.md`). New code that issues a runner token or puts a runner into a group requires `runner-group.update`.
17. Every outbound HTTP request to an address a setting names, the notification channels and the outbound webhooks, goes through the component `outboundHttp` (`app\components\OutboundHttpClient`; the channels through `ChannelHttp`), never curl, `file_get_contents()` or a stream of its own: only absolute `http` and `https` URLs, checked before curl sees them, and no redirect followed (a `3xx` is an error); TLS peer and host verification always on, with `OUTBOUND_CA_BUNDLE` for more CAs and no setting that turns it off; a header with a line break or a NUL byte refused; connect 5 s, total 15 s, at most 65536 bytes of the answer read. Its errors (`OutboundHttpException`) are made of message constants and name the channel (`SlackChannel: HTTP 404.`): the HTTP status, Mattermost's error id and request ID, or the kind of failure, never the URL, a token, a header, the request body or the answer's content; mark every parameter that carries a URL, a token, a header or a body `#[\SensitiveParameter]`. A notification template is saved only with the schemes its channel's `urlSchemes` allow (`NotificationTemplate::URL_SCHEME_REFUSED`, `HTTPS_REQUIRED`: Mattermost's `server_url` is https only); a channel that sends to an address of its config binds every secret that goes there (`boundTo`), so that no stored secret goes to an address its editor chose. Up to 2.14.0 the channels took any scheme of curl and their errors held the start of the answer, which Send Test, the API and the audit log showed (`OutboundHttpClientTest`, `OutboundHttpTransferTest`, `ChannelSchemeRegressionTest`).
18. The reader of project files (`ProjectFileReader`), which shows the content of a file of a git project's checkout, needs `project.read-files` (operators and admins, not viewers; `ProjectFileLink::PERMISSION`) and view access to the project (`ProjectAccessChecker::canView()`), never decrypts or runs anything (`ProjectFileReaderNeverDecryptsTest`), and refuses with a reason of `ProjectFile`: a path that is no text, empty, longer than 512 bytes, with a control character or a `..` segment; any segment that starts with `.` (`.git/config` holds the remote URL with its credentials); a path whose target leaves the checkout or that passes through a symlinked directory; a vault password source (the root `ansible.cfg`'s `vault_password_file` and `vault_identity_list` sources, files and scripts, and the root names of `VaultFindings::passwordSourcePaths()`); every file while the root has an `ansible.cfg` it cannot read (`cfg_unreadable`: it fails closed); a file that is no regular file, gone, unreadable, binary or larger than 524288 bytes; and a project that is manual, syncing or has no checkout. It masks vault ciphertext (`!vault` blocks and every other `$ANSIBLE_VAULT;` envelope at the start of a quoted or plain value, `VaultEnvelopeMasker`) and redacts the credentials of URLs, but shows plaintext secrets as committed: a documented limit, as they belong in Ansible Vault (`docs/updating.md`, "Known limits of the reader"). Only admins choose where a project's files are: setting or changing a manual project's directory, making a project manual and changing a git project's `local_path` need `project.local-path` (`LocalPathPolicy`, `REFUSED`); for everyone a manual project's directory never lies inside the checkout of another project, `runtime/projects/<ID>` of another project (`ProjectCheckout::OTHER_CHECKOUT`; a directory under the workspace whose first name is no number is nobody's checkout), nor is the workspace or a directory above it (`HOLDS_CHECKOUTS`), by its name and by its real path, checked on every save (`Project::validateLocalPath()`), whenever the directory is read (`ProjectCheckout::root()`: the project page, Parse Inventory, lint, the vault scan) and at the claim. A runner's own filesystem stays out of reach: a symlink only a runner has is not seen (a documented limit). New code that reads a project's files finds them with `ProjectCheckout::root()`, and the claim with `jobDirectory()`, never from `local_path` or `ProjectService::localPath()` on its own; new code that shows their content goes through the reader.
19. Paths and patterns a user chooses that Ansible reads go through `AnsiblePathRules`, so that none leads out of the project: the playbook of a job template (a control character, a `..` segment; a leading `/` starts at the project's root), the source path of a file or dynamic inventory (a control character, a leading `/`, a leading `~`, a `..` segment, a `$`, a `,`; a `~` further on is part of a name; a static inventory's is neither read nor checked) and the limit of a job template or a launch (any `@`, which Ansible reads as a file of host patterns on the runner and prints into the job log); only `/` separates segments. They are checked on save (`AnsiblePathValidator`: `JobTemplate`, `Inventory`, and `Job` for a new record or a changed limit, so that every launch path refuses an `@` limit and old jobs still save), at the claim before any credential is decrypted (`JobClaimRefusedException`: `playbook_refused`, `inventory_source_refused`, `limit_refused`), in lint (`LintService`, which also refuses a playbook that leads out of the checkout through a symlink or whose real path starts with `~`, and hands ansible-lint the playbook after `--` as `./<playbook>`) and in Parse Inventory (`InventoryService::resolveFile()`, before it reads). The claim joins the playbook and the source path onto the job's directory; a source path that starts with `~` or holds a `,` is refused (`AnsiblePathRules::HOME`, `HOST_LIST`), as up to 2.16.0 Ansible read it as a home directory on the runner or a list of hosts. `php yii ansible-path/check` lists the stored values the rules refuse. A symlink in the repository is followed on the runner: a documented limit, as a repository's playbooks run code there and lint runs its code in the queue-worker (`docs/updating.md`, "Known limits" of the update after 2.16.0). The rules close only these three values: Ansible evaluates extra vars on the runner (those of a launch, a trigger's body, a schedule, survey answers and the job template's own), and the variables of a static inventory, so a Jinja lookup there (`lookup('file', …)`) reads the runner's files, which a value such as `ansible_host` prints into the job log, and connection variables (`ansible_connection`, `ansible_*_interpreter`, `ansible_ssh_common_args`) run commands on it; the rules do not keep whoever may launch a job template, hold its trigger token or change an inventory away from the runner's files, nor a repository, whose playbooks run code on the runner and which whoever may create a project chooses. A runner is no boundary between the teams of its group: a documented limit (`docs/updating.md`, "Known limits" of the update after 2.16.0; `docs/runners.md`; rule 16) that new code must not present as closed. New code that hands such a value to Ansible checks it there.
20. Deactivating an account (the status toggle, the Edit User form, `PUT /api/v1/users/{id}`, `ldap/sync`) ends its sessions and remember-me cookies and deletes its API tokens before the status is written (`DeactivationRevokesAccessBehavior` on every `User` save, `tokens_revoked` in the audit entry); activating it again restores neither. A bulk `User::updateAll()` of the status runs no behaviour and revokes nothing: new code deactivates with a save of the model.
21. A TOTP code signs in once (RFC 6238, 5.2): `TotpService::acceptCode()` stores the code's time step (`user.totp_last_used_step`) with one conditional UPDATE, so of two requests with one code only one passes, an older step is refused and a replay counts toward the lockout; the code that confirmed the setup cannot sign in, and the code that signed in does not disable TOTP. Sign-ins go through the sign-in throttle before any password check, and a username with a control character (C0, DEL, C1) is refused before it takes a slot (`LoginForm::USERNAME_CONTROL_CHARACTER`). Only the proxies of `TRUSTED_PROXIES` may name the client's address.
22. LDAP fails closed: an account that AD disabled (`userAccountControl`) or let expire (`accountExpires`) is refused at sign-in even when the bind passed and deactivated by `ldap/sync` (`AdAccountState`); a failed or incomplete group search refuses the sign-in and is never read as no group (`LdapLookupResult::GROUPS_FAILED`); an invalid `LDAP_ROLE_MAPPING` or a refused transport setting (`LdapSettings`: `LDAP_ENCRYPTION`, `LDAP_VERIFY_PEER`, `LDAP_TIMEOUT` 1 to 120 s, `LDAP_CA_CERT`, `LDAP_HOST`'s entries, `LdapHosts`) refuses every LDAP sign-in and stops `ldap/sync` before a connection opens. `ldap/sync` stops before it changes anything when it would disable more than `LDAP_SYNC_MAX_MISSING_PERCENT` (20) of the active LDAP accounts as missing (`LdapSyncPlan`) or revoke a role from more than `LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT` (50) of its holders (`LdapRoleRemovalGuard`), each from 2 accounts on, unless `--force`. `LDAP_TIMEOUT` bounds every operation (connect, StartTLS, binds, searches) and a DC that stops answering costs one timeout. AD's refusal reason (`AdBindRefusal`: data 525 to 775) goes into the audit entry `ldap.login.failed` only; the sign-in form answers every failure alike and the directory's diagnostic text is never kept.

If a proposed implementation is convenient but weakens security, reject it and choose the safer path.

---

## Ansible Execution Rules

- Never execute Ansible directly from a web controller.
- Use a persisted job record before execution starts.
- The claim (`JobClaimService`, `JobClaimGate`) fails a job before execution, before any credential is decrypted, when its job template, the inventory it was launched with or the template's current inventory has an approval rule and the job was not approved (its request approved, or timed out with the approve action), when its inventory is gone or names no hosts (a static one without content, a file one without a source path) or its launch record names none, when its project is gone or its launch record names none (`project_missing`), when its manual project has no directory (none, `''` or only blanks: `project_directory_missing`) or one that lies inside the checkout of another project or holds the checkouts of all projects (`ProjectCheckout::refusalOf()`, `project_directory_refused`), and when the source path of its file or dynamic inventory, its playbook or its limit leads out of the project (`AnsiblePathRules`: `inventory_source_refused` with the inventory's checks, then `playbook_refused` and `limit_refused` after the directory; a refused limit of a job launched without one, which runs with its job template's, says to change the job template's Limit, `JobClaimRefusedException::TEMPLATE_LIMIT_REFUSED`); a git project's job runs in its checkout (`ProjectCheckout::jobDirectory()`), whatever its `local_path` says, a manual project's job in its directory, and no job in a directory of the claim's choosing (`/tmp/ansilume/projects` up to 2.16.0, which a local user of a runner host could create); the claim's job.started entry stays, and job.finished records `claim_refusal`; the claim payload a runner receives stays the same. It keeps its keys; only the value of `inventory_path` and the command's `-i` changed: the source path of a file or dynamic inventory reaches the runner joined onto the job's directory, as the playbook does (`playbook_path`).
- Build a deterministic runner payload from project + inventory + credential + template + launch vars.
- ansible-lint never runs in a web request: a save of a job template (web and API), its clone, Run Lint and `POST /api/v1/projects/{id}/lint` call `LintService::queueForTemplate()` / `queueForProject()`, which set `lint_queued_at` and push `LintTemplateJob` / `LintProjectJob` to the queue-worker's `queue`. Only those jobs and `SyncProjectJob`'s lint phase call `runForTemplate()` / `runForProject()`, which store the result and clear the mark in one UPDATE, only up to the time they serve, so that a newer request keeps its mark; `tests/unit/LintNeverRunsInARequestTest.php` fails on any call of `runForTemplate(` or `runForProject(` under `controllers/` or `views/`. ansible-lint runs with `PRE_COMMIT=1` (`LintService::SKIP_VERSION_CHECK`), never with `--offline`. A manual project's directory must exist in the queue-worker.
- Store stdout/stderr incrementally via the callback plugin.
- Record start time, end time, exit code, final status, launcher identity, and the commit a git project's job ran (`job.scm_revision`, which the runner reports with the completion and `JobRevision::record()` stores before it).
- Job statuses: `pending`, `queued`, `running`, `succeeded`, `failed`, `canceled`, `timed_out`, `pending_approval`, `rejected` (`Job::statuses()`).
- Keep runner implementation replaceable for future containerized or remote execution.

---

## Data Model

Core entities (all backed by ActiveRecord models and migrations):

- `user`, `auth_assignment`, `auth_item` — authentication and RBAC; `user.totp_last_used_step`, the time step of the last TOTP code the account accepted; `user.ldap_uid`, the UID of an LDAP account's directory entry
- `ldap_sync_status` — one row (id 1): the last run of `ldap/sync` that was no dry run (`last_run_at`, `last_exit_code`, `last_success_at`; `LdapSyncStatus`, stale after 25 hours), shown by `bin/diagnose`, `/metrics` (`ansilume_ldap_sync_last_success_timestamp`) and `GET /api/v1/admin/ldap/test`
- `team`, `team_member`, `team_project` — team-based access
- `project` — git or manual automation content source
- `inventory` — static, file, or dynamic host definitions; an optional approval rule (`approval_rule_id`) makes it a gated inventory
- `credential` — encrypted secrets (SSH, password, vault, token)
- `job_template` — reusable playbook launch configuration
- `job` — concrete execution instance; `scm_revision`, the commit its runner ran (`JobRevision`, null when none was reported)
- `job_log` — incremental execution output
- `job_artifact`, `job_host_summary`, `job_task` — structured execution results
- `runner_group`, `runner` — execution infrastructure
- `schedule` — cron-based automation
- `workflow_template`, `workflow_step` — workflow definitions, a step's position derived from (`step_order`, `id`); `workflow_job`, `workflow_job_step` — workflow runs and their step executions, which keep the step's name and type when the step is removed
- `approval_rule`, `approval_request`, `approval_decision` — approval gates, their requests and the votes on them; a request records what required it (`approval_request.required_by`)
- `webhook` — outbound event deliveries (inbound triggers use `trigger_token` on `job_template` and `workflow_template`)
- `notification_template` — channel, config, events, `level`, `workflow_scope`, `channel_state` (server-managed), `created_by`, `delivers_as`; `notification_template_workflow_template` — its workflow filter
- `notification_delivery` — the notification outbox, with the objects of its event (`workflow_job_id`, `job_id`, `approval_request_id`, `project_id`, `job_template_id`); `notification_thread` — a template's status post of a workflow run
- `audit_log` — immutable action trail
- `api_token` — API authentication

Avoid opaque JSON unless it is genuinely schema-flexible (extra vars, artifact metadata).

---

## Testing

The test suite is split into independent scripts under `bin/` that can run in parallel:

| Script | Contents |
|--------|----------|
| `bin/tests-lint.sh` | Syntax, strict_types, security, XSS, CSRF, offline, migrations, consistency, composer, OpenAPI, ansible-lint, shell checks |
| `bin/tests-style.sh` | phpcs PSR-12, php-cs-fixer, PHPMD, PHPCPD |
| `bin/tests-phpstan.sh` | PHPStan static analysis |
| `bin/tests-phpunit.sh` | PHPUnit unit + integration tests, coverage, migration end-to-end |
| `bin/tests-e2e.sh` | Playwright E2E browser tests |

`bin/tests.sh` runs all suites sequentially for manual use.

Combined, the suites cover:

- PHPUnit (unit + integration tests)
- Playwright E2E browser tests (full UI walkthrough per role)
- `declare(strict_types=1)` enforcement
- PHP syntax check (excluding `vendor/`, `docker/`)
- phpcs PSR-12 compliance (strict, no excuses)
- PHPMD (cyclomatic complexity, unused code)
- PHPCPD (copy-paste detection)
- PHPStan static analysis
- XSS / output escaping audit
- `@` error suppression detection
- Controller consistency checks (RBAC, CSRF, base class)

### PHPStan level strategy

The long-term goal is to reach **PHPStan level max (10 since PHPStan 2, which added it)** with zero errors. Levels are raised incrementally — every level increase must be accompanied by fixing all new findings before merging. The current enforced level is tracked in `phpstan.neon`. When adding new code, always write PHPDoc array shapes (`@param array<string, int>`, `@return array{key: type}`) and precise return types so that higher levels pass without rework.

Always run the full test suite — never partial or `--fast`.

### Coverage requirement

Every new feature or change must have **100% test coverage**. Every public method, every branch, every error path. No exceptions, no "I'll add tests later".

### E2E browser tests are mandatory

Every feature that touches the UI **must** be covered by Playwright E2E tests in `tests/e2e/tests/`. This is not optional and not separate from the coverage requirement — it is part of it.

- When adding a new controller or view, add matching `*.spec.ts` files covering the happy path, validation errors, and RBAC (admin/operator/viewer).
- When modifying an existing controller or view, extend the existing spec files so the new behavior is exercised in a real browser.
- When adding a new permission or role check, add an RBAC spec that proves the right roles are allowed and the wrong roles are blocked (403 or hidden UI).
- When seeding new entities is needed, extend `commands/E2eController.php` (keep it idempotent, always prefixed `e2e-`).
- PHPUnit coverage alone does **not** satisfy Definition of Done for UI features. The test is whether a real browser click-through works end-to-end.

### Regression tests for every bug

Whenever a bug is found — reported by a user, caught in production, discovered in review, or hit during development — you must write a test that would have caught it **before** shipping the fix. No bug gets fixed without a test that locks in the fix.

- **PHPUnit regression test** when the bug lives in a service, model, API, or other PHP layer.
- **Playwright regression test** when the bug manifests in the UI, in a form submission, in navigation, or in an RBAC/permission check visible to the user.
- The test must **fail on the unfixed code** and **pass on the fixed code**. Verify this explicitly — don't just assume.
- Name or comment the test so it is clear it was written for a specific bug (e.g. "regression: schedule with empty cron was accepted"). This makes future refactors safe.
- If the bug was caused by a missing edge case, add tests for the full class of edge cases, not just the one instance.

The rule is simple: **a bug may only happen once**. The second time is a test failure, not an incident.

### Application components in tests

The tests of a PHPUnit process share one Yii application. A test that replaces a component keeps it and puts it back with `RestoresComponents` (right after `parent::setUp()`, before any write), except `db`: the trait puts back definitions, from which Yii makes a new connection, while the authManager keeps the one it was created with and writes outside the transaction of every later test (`WorkerJobDbConnectionTest` did so: 616 later tests failed on the roles and assignments that stayed in the test database). A test that replaces `db` keeps the connection object and puts that back; `RestoresComponents` refuses `db`, and `DbTestCase` fails a test whose authManager writes through another connection than `Yii::$app->db` (`DbTestCaseConnectionTest`, `RestoresComponentsTest`).

### What makes a good test

Tests must verify that **the application works and does not break**. Each test should answer: "What would go wrong if this code had a bug?"

**Write tests that:**
- Verify real behavior end-to-end (service creates a job, API returns correct response, permission is denied)
- Cover the happy path AND the failure paths (invalid input, missing records, permission denied, network errors)
- Catch regressions — if someone changes the code, a test must fail
- Test authorization (correct role can access, wrong role is rejected)
- Test validation (invalid input is rejected with the right error)
- Test state transitions (job goes from pending to running to succeeded/failed)
- Test every API endpoint (correct response codes, response structure, auth required, invalid input rejected)
- Use realistic data, not trivial "assert 1 === 1" stubs

**Do NOT write tests that:**
- Only test that a method exists or returns a type
- Assert trivial getters/setters with no logic
- Duplicate what the framework already guarantees (e.g. testing that ActiveRecord saves a field)
- Test implementation details instead of behavior (e.g. "method X was called 3 times")
- Pass with any return value (e.g. `assertNotNull` when the real assertion should check the value)

---

## Definition of Done

A task is not done unless:

- The code works end-to-end for the intended use case
- Authorization is correct
- Validation is present
- Errors are handled clearly
- Migrations are included when needed
- **Tests with 100% coverage** are added — happy path, error paths, authorization, validation
- **Playwright E2E tests** exist for any UI-facing change — per-role click-through plus RBAC
- **API endpoint** exists for the feature (no UI-only functionality)
- **API endpoint is tested** — response codes, response structure, auth, validation, error cases
- **If this work fixes a bug**: a regression test exists that fails without the fix and passes with it
- No secrets are exposed
- Naming is consistent with the domain language
- The code fits the existing structure and style
- Basic operator UX is considered

---

## How Claude Should Work

When given a feature request:

1. Understand the user goal
2. Inspect the current codebase structure
3. Identify affected models, services, controllers, views, migrations, and tests
4. Propose the simplest architecture-compatible implementation
5. Implement in small, coherent steps
6. Summarize what changed, risks, and follow-up work

If the request is underspecified, make reasonable assumptions that fit this file and document them briefly. Do not get stuck asking unnecessary questions when a sensible default exists.

### Dev checkout AND prebuilt image — both paths must stay working

Every change has to run correctly for **both** deployment paths. They diverge in subtle ways that break silently if only one is considered:

- **Dev / git checkout** — `docker-compose.yml` with `.:/var/www` bind-mounted into `app`, `queue-worker`, `schedule-runner`, `runner-1`, `runner-2`. Containers are built locally from `docker/php/Dockerfile` (with `USER_ID`/`GROUP_ID` build args that remap `www-data` to the host UID). Code is read live from the host; `composer install` runs in the entrypoint on every start. Operators can't pick up updated `Dockerfile` or `entrypoint.sh` changes without `docker compose up -d --build`.
- **Prebuilt images** — `docker-compose.prebuilt.yml` pulls `ghcr.io/ansilume/ansilume:latest`, `ghcr.io/ansilume/ansilume-nginx:latest`, `ghcr.io/ansilume/ansilume-runner:latest`. The runner image has its **own** `/var/www` and no bind mount, so anything the server writes to `/var/www/runtime/projects/` is **not visible** to the runner; the runner must clone the project itself. Operators pick up updates via `docker compose pull && docker compose up -d`, not `up --build`.

Keep these in sync:

- When `commands/RunnerController.php` changes, check `docker/runner/Dockerfile` still ships what the runner needs (packages, collections), and `docker/php/Dockerfile` / `Dockerfile.prod` match for the shared container image.
- The Ansible toolchain is one pinned set for every image: `docker/ansible/requirements.in` names `ansible`, `ansible-core` and `ansible-lint`, and `docker/ansible/requirements.txt` is the lock pip-compile makes of it, every package with its hashes (the command is in the `.in` file); the three Dockerfiles install its pip first, on its own (laid over the venv's pip by `--ignore-installed`, the old pip's metadata stayed), then the lock with `pip install --require-hashes --ignore-installed` into `/opt/ansible` (`--system-site-packages`, so that Debian's Python libraries of playbooks, pywinrm, kerberos, selinux …, stay in reach), link its commands into `/usr/local/bin` and put the venv last on PATH (`ENV PATH="${PATH}:/opt/ansible/bin"`): first, interpreter discovery would pick its python3.13 for a localhost the inventory names instead of `/usr/bin/python3.13` (Ansible's implicit localhost runs on the venv's Python, the one of ansible-playbook), and without it ansible-lint warns "PATH altered" on every run. No `ansible-galaxy collection install` in an image and never `--ignore-certs`: collections come with the package (`AnsibleToolchainTest`). Every Ansible command prints nothing on stderr for `--version`, so no warning of an import reaches a job log or a lint run (`AnsibleToolchainRunTest`: cryptography 51 made every job log start with a DSA deprecation warning, so `requirements.in` keeps `cryptography<51` until ansible-core no longer imports DSA). The ansible-core line still gets fixes (`AnsibleToolchainTest::END_OF_LIFE`, which fails from the line's end of life on), and a move of the line comes with update notes that name it (`ansible-core <line>` in a section `## After updating from …` and in the Rollback). A runner without Docker installs the same lock (`docs/runners.md`, `RunnerWithoutDockerDocsContractTest`). Dependabot proposes updates of the lock weekly.
- The lint suite checks the packages of `composer.lock`, require-dev included, against the security advisories their maintainers publish in their GitHub repositories (`tests/repository-advisories.php`, `tests/advisories/`), which `composer audit` knows only once GitHub reviewed them: it missed the advisories of phpdotenv, egulias, predis and pdepend that 2.16.4 locked. Where GitHub reviewed an advisory and names the package its ranges count, wider or narrower than the repository's, a repository's range of a release line without a lower bound gets the lower bound of its line (`RepositoryAdvisories::linesOf()`), and an advisory that names no package holds every version; a package of a read-only split repository (symfony/*, yiisoft/yii2, phpstan/phpstan) is also checked against the repository that publishes its advisories (`RepositoryAdvisories::PUBLISHED_IN`), and the pages of a repository's advisories are those of GitHub's Link header (it pages by cursor). An advisory that does not concern Ansilume goes into `config.audit.ignore` of `composer.json` with its reason, the list `composer audit` reads too. It needs a GitHub token (60 requests an hour without one): `GITHUB_TOKEN`, else the GitHub CLI's; the CI hands the lint job the workflow's read-only token (`LintSuiteRepositoryAdvisoriesTest`, docs/ci.md).
- Every Symfony component of `composer.lock` (symfony/*, require-dev included; the contracts and polyfills have lines of their own) stays on the LTS line 7.4, which gets bug fixes until November 2028 and security fixes until November 2029: `composer.json` requires symfony/yaml `^7.4` and its `conflict` keeps each component `>=8.0` out, so that neither a plain `composer update` nor Dependabot moves one to a line of eight months (on 2026-12-09 a plain update took eleven of them to 8.2.0, as symfony/mailer, php-cs-fixer, phpmd, pdepend and yii2-queue allow 8.x). A component that enters the lock goes into the conflict too, and `composer update --lock` writes the lock's hash (`SymfonyLtsLineTest`, which fails from the end of the line's bug fixes on). The move to 8.4 LTS (November 2027) changes the line, the conflict and the test together.
- The tools of the development stack (Adminer, Mailpit under the service name `mailhog`, swagger-ui) and the Playwright image are pinned by tag and digest, and Dependabot proposes their updates with those of the Dockerfiles, the compose files, the PHP packages (minor and patch only), the Ansible toolchain and the actions; of php, nginx, mariadb and redis only patch tags, as their lines move with update notes (`DevelopmentImagesTest`, `DependabotConfigTest`). Adminer has no auto-login and no credential. The Playwright image, `tests/e2e/package.json` and `tests/e2e/package-lock.json` name one release (`npm ci`), so a Dependabot update of the image needs the package and the lock in the same pull request.
- When `docker/php/Dockerfile` gains a PHP extension, `Dockerfile.prod` installs it too, unless it serves only the tests, as pcov does (`tests/unit/docker/PhpExtensionParityTest.php`, `DEV_ONLY`): the released app image `ghcr.io/ansilume/ansilume` had no ldap extension up to 2.10.1.
- When the server payload grows a new field (`JobClaimService::buildExecutionPayload`), **the runner must consume it** and **no runner can legitimately assume the field is always present** — old runner images may still connect to a new server after upgrade.
- When `docker-compose.yml` gets a new service or volume, check if `docker-compose.prebuilt.yml` needs the same treatment (and vice-versa). The `web_assets` volume that was missing from the prebuilt compose — letting nginx 404 on `/assets/<hash>/jquery.js` — is the canonical case of this failure mode.
- When a runtime directory gets a new ownership requirement (chown in entrypoint), make sure `docker/php/entrypoint.sh`, `docker/php/entrypoint-prod.sh`, and `docker/runner/entrypoint.sh` all agree.
- The bundled Redis is one image in `docker-compose.yml`, `docker-compose.prebuilt.yml` and the deploy role's `ansilume_redis_image` (`redis:<line>-alpine`, at least `RedisImageTest::OLDEST_LINE`): the line decides the Alpine base, as Redis moves no line to a newer Alpine (`redis:7.2-alpine` stayed on Alpine 3.21, end of life 2026-11-01). Every redis service mounts the named volume `redis_data` at `/data`, and its file declares it, in every combination of the deploy template with `ansilume_redis_local`: since 8.6 the redis images declare no `VOLUME /data`, so without it every new redis container lost the sessions, the cache and the queue (`RedisImageTest`). A Redis cannot load what a newer line wrote (7.2 exits with `Can't handle RDB format version 15` on 8.10's data, 8.10 with `Can't handle RDB format version 17` on 8.12's, and Compose hands it `redis_data` even from a compose file that does not name it), so every move of the line comes with update notes that say how to go back: a section `## After updating from …` of docs/updating.md that names `redis:<line>-alpine` and removes the volume under **Going back.** (`docker volume rm`), and a Rollback paragraph that names `Redis <line>`; `RedisImageTest` fails a move without them. `Redis810UpdateDocsContractTest` pins what the notes of the move to 8.10 say: the messages and commands as they were run, the `-f docker-compose.prebuilt.yml` form for an installation the quickstart made from source (its `.env` names no compose file, so a plain `docker compose up -d` there starts the development stack), and `git checkout main -- docker-compose.yml docker/mysql/my.cnf` for a source installation started from `docker-compose.yml`, which has no images to pin (the `my.cnf` too since main's compose file runs MariaDB 12.3). `Redis812UpdateDocsContractTest` pins those of the move to 8.12, which keeps the data (8.12 loads what 8.10 saved) and goes back by keeping 8.12: the compose file of the newer release with the images pinned, or the container and the volume removed.
- The bundled MariaDB is one image in `docker-compose.yml`, `docker-compose.prebuilt.yml` and the deploy role's `ansilume_db_image`: a line tag, `mariadb:<major>.<minor>` (`mariadb:12.3`), never the tag of a patch release, of a line at least `MariadbImageTest::OLDEST_LINE`, so that every pull brings the patch releases that carry the security fixes (12.3.4: 13 CVEs, CVSS up to 7.5); every update path pulls it (the quickstart's update, the manual updates, the deploy role's `pull: always`), and a database started without a pull keeps its release. `bin/diagnose` reports the release of the running `db` (Image Versions) and warns below its `MARIADB_MIN_VERSION`, with the pull command in the form of the compose file that started it, and for a release of an older line with the backup command first and the notes of `MARIADB_LINE_NOTES`: raise it, and the update notes, with each security release of the line (`DiagnoseMariadbVersionTest`, `Mariadb123UpdateDocsContractTest`; `Mariadb101120UpdateDocsContractTest` pins the notes of 10.11.20 as they were). The server options are the same in `docker/mysql/my.cnf`, the deploy role's `templates/my.cnf` and the `command:` of the prebuilt db service, which mounts no file: `character-set-server=utf8mb4`, `collation-server=utf8mb4_unicode_ci`, `character-set-collations=utf8mb4=utf8mb4_unicode_ci` (the connections' `SET NAMES utf8mb4` takes its collation from it, `utf8mb4_uca1400_ai_ci` on 12.3 otherwise) and `innodb_snapshot_isolation=OFF`, the last two with the prefix `loose-`, so that a MariaDB that does not know them starts with a warning (`character-set-collations` came with 11.2, `innodb_snapshot_isolation` with 10.11.8; 10.11.4 refuses an unknown option without the prefix); `innodb_file_per_table` is the default and deprecated in 12.3 (`DatabaseServerOptionsTest`). The deploy role writes every file that a container reads as another user than root readable by others (0644: its `my.cnf`, and the `php.ini` of build mode, which every PHP process but php-fpm's master reads as www-data; `DatabaseServerOptionsTest` finds them in the role's tasks and compose template): mariadbd reads `my.cnf` as `mysql` (ID 999) of its container and skips a file it cannot read without a word, so up to 2.17.2, with 0640, a role whose system user and group were not 999 ran without its options (`utf8mb4_general_ci`, 151 connections on 10.11; `DatabaseServerOptionsTest`). Moving the line (10.11 to 12.3 in the update after 2.17.2) upgrades the data directory (`mariadb-upgrade`, which `MARIADB_AUTO_UPGRADE` runs at the first start), which the older line cannot use: 10.11 on the data of 12.3 ends with `FATAL ERROR: Upgrade failed` and restarts without end, and `docker compose up -d` fails: with `docker-compose.yml` (Adminer needs the db) and the deploy role (every service needs it) on the db, after ten seconds to a minute or more as the db's restarts meet Compose's polls, with `dependency failed to start: container ansilume_db is unhealthy`, with `docker-compose.prebuilt.yml` (whose services take the db as optional, `required: false`) after the warning `optional dependency "db" failed to start` once the app gives up waiting for the database, with `dependency failed to start: container ansilume_app is unhealthy` (nginx needs a healthy app; `Mariadb123UpdateDocsContractTest` pins these shapes). A move comes with update notes that name the new image in a section `## After updating from …` of docs/updating.md (`MariadbImageTest` fails without them), say to back up first and that only a backup goes back, and give the way back that keeps the new line (the newer compose file with the images pinned; a source checkout takes `git checkout main -- docker-compose.yml docker/mysql/my.cnf` on the older tag, both files, as main's compose file runs 12.3 and the code of 2.17.2 and older needs that `my.cnf` there, which `Mariadb123UpdateDocsContractTest` requires of every such command in docs/); the quickstart's update dumps the database before it pulls when the running line differs from the new compose file's (`backup-mariadb-<old>-before-<new>-<time>.sql` in the install directory, written as `….sql.partial` under umask 077 and renamed once it ends with `-- Dump completed`, after a check of the free space; only the container of the service counts, never a one-off of `docker compose run db` (label `com.docker.compose.oneoff`); a stopped db container is started on its own image and dumped only when the line moves or cannot be told, as the line of its data, else of its image's tag, decides before any start, so that an update that keeps the line never stops on a container that cannot start; a server of an older line on data of the new line already is not dumped; a db without a container stops the update unless the volume's data is of the new line already (an image whose tag names no line, `mariadb:lts` or a digest, only warns `Could not tell whether the update moves the bundled MariaDB to another line` and goes on without a backup or a start), and so does a compose file that names an older line than the data's; every such stop and a failed dump end the update with exit 1 before any container is replaced; three stops (no container, an older line, a stopped container that does not start) put back the compose file the stack ran with, while a backup that fails, does not fit or is interrupted keeps the new one, so that the printed pull and up -d finish the update once the database is backed up; `MARIADB_START_SECONDS` takes whole seconds only, `QuickstartMariadbBackupTest`). The backup commands of the docs, the quickstart and `bin/diagnose` run `(umask 077 && … mariadb-dump --single-transaction … > file)`, as the dump holds the whole database (`DatabaseCommandsDocsContractTest`, whose `PAST_BACKUPS` lists the notes of past releases that keep their command). An external database is the operator's to update. The db service checks its health with the image's `healthcheck.sh --connect --innodb_initialized`, never with a password on its command line, and sets `MARIADB_AUTO_UPGRADE=1`, which creates the check's user for a data directory an older image initialised without one and runs `mariadb-upgrade` when the line moves; nothing names a client by its mysql name (`mysqladmin`, `mysqldump`), which the images of 11 and later no longer ship (`DatabaseHealthcheckTest`).
- The notification-worker (`notification-worker`, container `ansilume_notification_worker`, `php yii worker/start --queue=notificationQueue`) runs the app image as the queue-worker does, in `docker-compose.yml`, `docker-compose.prebuilt.yml` and the deploy role: the same image or build, `.env`, dependencies, network, restart policy and health check, but no project checkouts (`NotificationWorkerServiceTest`); a change to the queue-worker's service goes to it too. Its `stop_grace_period` (120 s) and the notification queue's TTR (120 s) outlast the longest delivery, `MattermostApi::MAX_REQUESTS` (7) requests at the client's 15 s and the channel's pauses before an edit or a create is sent again (`NotificationQueueConfigTest`, which also requires every config comment to name the limit by its constant): a channel that needs more raises the TTR, the grace period and `NotificationDeliveryService::STALE_SENDING_SECONDS` together, in config/web.php, config/console.php, config/test.php, both compose files and the deploy role. With the prebuilt images its application log is its own, inside its container: `docker compose logs` shows only its start. `bin/diagnose` names a compose file without it and the templates that deliver as an inactive user, and warns while `APP_URL` is unset, empty or a loopback address; the deploy role sets `APP_URL` from `ansilume_app_url` (only when set). An image of 2.14.0 or older has no `--queue` and restarts it without end: going back keeps it off (`docs/updating.md`, `WorkflowNotificationsUpdateDocsContractTest`).
- Nothing writes `runtime/logs` as root: php-fpm's workers, the queue-worker, the notification-worker, the schedule-runner and the runners run as www-data, and Yii silently drops every log line of a process that cannot append to its log file (a root-owned `app.log` lost every error of the web UI and the API after each prebuilt update up to 2.13.1). The app entrypoints run the migrations as www-data (`gosu www-data`) and, right before the command starts, run `chown -R www-data:www-data /var/www/runtime/logs` and create `app.log` as www-data. A health check that runs PHP runs it as www-data (`["CMD", "gosu", "www-data", "php", "/var/www/yii", "health/check"]` in `docker-compose.yml`, `docker-compose.prebuilt.yml` and the deploy role), and `php yii health/check` fails while its user cannot append to `runtime/logs/app.log` (`HealthController::LOG_FILE_NOT_WRITABLE`). The runner image runs as www-data, and the tests log to `runtime/logs/test.log` (`EntrypointLogOwnershipTest`, `HealthcheckUserTest`, `TestApplicationLogFileTest`).
- A script, a document, the deploy role, a workflow, a compose file or the API spec that runs Yii in a container of the app image (`php yii`, the yii script, `bin/diagnose`'s `PHP_BOOT` probes) runs it as www-data: `docker compose exec -u www-data app php yii …`, `docker exec -u www-data "$app_container" …`, or `dc_www_data` in `bin/tests-phpunit.sh`. `tests/unit/YiiExecUserTest.php` finds every such exec in `bin/`, `docs/`, `README.md`, `deploy/`, `.github/`, the compose files and `web/openapi.yaml` (`YiiExecScan`, which also reads the Ansible exec modules); its `AS_ROOT` lists those that run as root on purpose, with their reason, such as the E2E data commands, whose seed makes files that www-data may not read. PHPUnit stays root (`RunsUnprivileged`). Every console route that they or the images name (`php yii <route>`, the yii script by its path) exists: `tests/unit/NamedConsoleRoutesExistTest.php` asks the console application of `config/console.php` (`createController()`, `createAction()`) for each route that `YiiExecScan::routesIn()` finds; the plans of past work under `docs/superpowers/` are left out (`NOT_SCANNED`).
- When changing a subprocess env contract (`GIT_CONFIG_*`, `ANSIBLE_*`), verify that both the server-side path (`ProjectService`) and the runner-side path (`RunnerController` → `GitEnvBuilder`) stay in sync — they serve the same operation from two places and must not drift.
- A sync of an existing checkout points its origin at the project's current URL before it fetches, on the server (`ProjectService::gitPull()`) and on runners (`RunnerProjectSync`): keep both paths doing so.
- A runner installed without Docker (`docs/runners.md`, "Running Without Docker") lives in `/var/www` and takes its settings from `.env`: the runner reads `API_URL` and `RUNNER_*` from `$_ENV` only, which the php.ini of the distributions (`variables_order = "GPCS"`) leaves empty, and the server's claims and the runner's code name paths under `/var/www` (the token cache, `GitEnvBuilder::GIT_HOME`, `PlaybookEnvironment::ANSIBLE_HOME`, `/var/www/runtime/projects/<id>`, the Selftest project). `RunnerWithoutDockerDocsContractTest` starts the runner under GPCS and compares these paths, so a change to how the runner reads its settings or where it keeps its files changes the docs too.

"Works on my dev checkout" is not a ship-gate. Before finishing a change that touches process startup, filesystem layout, subprocess env, or inter-container contracts, think through what the operator sees in both modes.

---

## Push Workflow

Do not run tests after every task — only when the user says **"PUSH IT"**.

When the user says "PUSH IT", follow this exact sequence:

1. **Always run every test suite as a subagent — never as a background `Bash` command.** Dispatch one `Agent` call (subagent_type=general-purpose) per `bin/tests-*.sh` script (excluding `bin/tests-common.sh`) in a single message so they run in parallel. Each agent runs its suite, captures the output, and reports back a concise pass/fail summary plus any failure detail. This keeps multi-megabyte test output out of the main context window.

   **Never** shortcut this by calling `./bin/tests-*.sh` via `Bash(run_in_background=true)` — the output still piles into context, and multiple failed suites produce enough noise to destabilise the session. If a single suite must be re-run mid-debug (e.g. after a targeted fix), that one re-run via Bash is fine, but the full-suite runs that gate a release are agents-only.

   Never use `--fast`.

2. **All suites must pass.** Zero errors, zero warnings. If any suite fails, fix the issue and re-run the failing suite(s) (again as a subagent) until clean.
3. **Commit** all changes.
4. **Ask the user via the `AskUserQuestion` tool** which release flavour they want. Single question, single-select, exactly four options (the picker auto-appends an `Other` fallback — that's fine, ignore it for typical use):
   - **PLAIN** — plain commit, no release. Action: `git push`.
   - **PATCH** — bug-fix release. Action: `./bin/release patch`, then `git push --follow-tags`.
   - **MINOR** — feature release. Action: `./bin/release minor`, then `git push --follow-tags`.
   - **MAJOR** — breaking-change release. Action: `./bin/release major`, then `git push --follow-tags`.

   Use `header: "Release type"` and a clear question like "Wie soll ich pushen?" / "How should I push this?". Do NOT ask via plain text — the picker is the source of truth so the answer is unambiguous and consistent across every PUSH IT cycle.

   For a security release, or one whose operators must act, pass notes: `./bin/release patch --notes "<why, and what operators must do>"`. The GitHub release of the tag starts with them (`docs/releasing.md`); without notes it says only which commits changed.
5. **After the push, check the pushed commit** once GitHub Actions and Scrutinizer have finished, with the commands in `docs/ci.md`, and report both results. A red build in either is fixed before new work starts.

Never push without all green test suites. Never skip asking about the release type.

---

## Preferred Implementation Style

### Prefer
- Service classes for business logic
- Action classes for discrete workflows
- Small helper objects for payload building and command composition
- Explicit DTO-like structures when passing execution data between layers
- Constants for state values
- Policy checks in reusable places

### Avoid
- Fat controllers
- Giant ActiveRecord models containing all business logic
- Duplicated authorization logic
- Hidden side effects in getters/setters
- Mixing HTML rendering, persistence, and process execution in one class
- Premature microservices

---

## Migration Strategy

- Create forward-only migrations
- Backfill carefully when new non-nullable columns are introduced
- Add indexes for common filters (status, template_id, project_id, created_at)
- Avoid destructive changes unless clearly required
- Prefer incremental schema evolution
- Seed migrations should be idempotent (check before insert)

---

## Logging and Observability

- Important lifecycle events are logged
- Job execution is inspectable from the UI (logs, artifacts, host summaries)
- Errors include operator-usable context
- Sensitive values are redacted
- Rule for all code, old and new: a database error (`yii\db\Exception`, or a `PDOException` that escaped Yii's wrapping) is logged with its class, SQLSTATE and driver error code only (`app\components\DbErrorSummary`), never with its message, which carries the SQL statement with its values. The same holds wherever an error is kept or shown: audit entries (such as the error of `notification.failed`), notifications and answers. Other exceptions may keep their message where it carries no SQL: `app\components\ErrorText` gives the message of any other error and the summary of a database error. When you touch code that logs `$e->getMessage()` of an exception that can be a database error, convert it. Errors that nothing catches are logged by `app\components\WebErrorHandler` (`config/web.php`) and `app\components\ConsoleErrorHandler` (`config/console.php`, `config/test.php`), and failed queue jobs by `app\components\QueueLogBehavior` (the queue's `as log` in `config/console.php`): for a chain that holds a database error they write what `app\components\ExceptionLogText` gives, never a message that can carry SQL or a Redis command with its values. Every log target is `app\components\RedactingFileTarget` (`config/web.php`, `config/console.php`, `config/test.php`), which writes an exception logged as an object whose chain holds a database error as `ExceptionLogText` gives it, so that the framework's own `Yii::error($e)` (such as `yii\db\Connection`'s failed rollback) cannot write its message; a log target of another kind needs the same redaction. Keep them wired in every config, and never log an exception that can be a database error as an object or as its string form yourself (`Yii::error($e)`, `(string)$e`): both carry its message and those of the exceptions it wraps, and no target can redact the string form; `ExceptionLogText::of()` gives its chain without them.
- A notification never keeps the process of its event from going on: `NotificationDispatcher::dispatch()` never throws, a producer calls it after its transaction committed and names the objects of its event under `NotificationDispatcher::REFS` (`NotificationRefs`; an event without them reaches no template), and a failure of a notification or a webhook never stops a workflow advance (`JobCompletionService::ANNOUNCE_FAILED`). A channel's error never leaves `NotificationDeliveryService::deliver()`, where the queue's log behaviour would log its message: it is kept as `ErrorText` gives it, at most 500 characters, in `last_error` and its one audit entry; a failed push is logged with `DbErrorSummary` only.
- Build every link that leaves Ansilume in a notification with `app\components\AppLinks` from `params.appBaseUrl` (`APP_URL`) alone, never from the request's host (a runner's report arrives as `Host: nginx`; an empty `APP_URL=` gives paths) and never with `Url::to()` or the URL manager, which throw in the console processes (the notification-worker, the queue-worker, the maintenance run).
- A git command, git's output and any other text that can hold a repository URL pass through `GitSyncDiagnostics::redactUrl` before they are logged, stored or shown (`ProjectService`, `ProjectSyncProcessRunner`, `RunnerProjectSync`); a notification channel logs its HTTP code, never its URL
- User-facing and logged messages live in class constants (sprintf patterns), so the docs and tests can quote them
- Metrics endpoint available for monitoring
- Selftest playbook verifies runner health

---

## API and Extensibility

**Every feature must be available via the REST API.** The UI is one client — the API is the primary interface. When building a new feature, always implement the API endpoint alongside (or before) the UI. There must be no UI-only functionality.

Business logic lives in services, not controllers, so workflows are reusable by:

- REST API endpoints (`controllers/api/v1/`)
- Runner API endpoints (`controllers/api/runner/`)
- CLI commands (`commands/`)
- Cron schedules (`ScheduleService`)
- Inbound triggers (`TriggerController`)

### OpenAPI spec is mandatory

The canonical OpenAPI 3.1 spec lives at `web/openapi.yaml` and is served
publicly by nginx at `/openapi.yaml` (CORS-enabled). A Swagger UI container
(`docker compose up -d swagger`, port `8088` by default) consumes it and gives
operators an interactive API explorer.

The spec is part of the contract, not documentation that can lag behind:

- **Every new endpoint** (new route, new verb on an existing route) must be
  added to `web/openapi.yaml` in the same commit as the controller change.
- **Every change to an existing endpoint** — new field, renamed field,
  changed response shape, new status code, tightened validation — must be
  reflected in the spec in the same commit.
- **Every new schema** (request body, response body, nested object) must
  have a named entry under `components.schemas` and be referenced via `$ref`.
  Never inline request/response types when they are reused.
- **Examples are required** for non-trivial POST/PUT bodies so Swagger UI
  users can hit "Try it out" without guessing.
- **Secrets must never appear** in spec examples or default values —
  placeholders only (e.g. `"-----BEGIN OPENSSH PRIVATE KEY-----\n...\n..."`).
- **The spec version** (`info.version`) should track the application version
  and be bumped together with `./bin/release`.

A test in `bin/tests-lint.sh` validates that `web/openapi.yaml` parses as valid YAML
and resolves all `$ref`s. If you add an endpoint without updating the spec,
the suite will fail.

---

## Performance Guidance

Do not optimize prematurely. However:

- Avoid N+1 queries in common list pages
- Paginate large job history views
- Stream or chunk logs sensibly
- Keep queue workers resilient for long-running jobs
- Cache only where it meaningfully reduces load

---

## UI Guidance

The UI should feel like an operator console.

- Clear navigation
- Predictable forms
- Obvious launch flow
- Visible job status and timestamps
- Readable logs with ANSI color support
- Useful empty states
- Strong feedback on validation and failures

Prefer operational clarity over visual experimentation.

---

## Things Claude Must Not Do

- Do not rewrite unrelated parts of the codebase just for style
- Do not add unnecessary frameworks or front-end rewrites
- Do not replace Yii2 unless explicitly asked
- Do not introduce breaking schema changes casually
- Do not bypass permissions for convenience
- Do not store secrets in plain logs, HTML, JS, or fixtures
- Do not collapse architecture into a single monolithic controller/model
- Do not leave TODO-only implementations presented as complete
- Do not use alignment spacing (extra spaces before `=` or `=>`)
- Do not use `@` error suppression

---

## When Tradeoffs Are Needed

Prefer:

- boring over clever
- explicit over magical
- secure over convenient
- maintainable over short
- incremental over sweeping rewrites

---

## Development Commands

```bash
docker compose up -d          # Start development environment
bin/tests.sh                  # Full test suite sequentially (runs all bin/tests-*.sh)
bin/tests-lint.sh             # Run only lint/static checks
bin/tests-style.sh            # Run only code style checks
bin/tests-phpstan.sh          # Run only PHPStan
bin/tests-phpunit.sh          # Run only PHPUnit (unit + integration)
bin/tests-e2e.sh              # Run only Playwright E2E
./bin/release                 # Version bump + tag (run before push)
```

Inside the Docker container (via `docker compose exec php`):

```bash
php yii migrate               # Run pending migrations
php yii setup/init            # Initial setup (admin user, roles, demo data)
php yii runner/start           # Start a runner worker
php yii worker/listen          # Start queue worker
php yii schedule/run           # Execute due schedules
composer install               # Install PHP dependencies
```

---

## Roadmap Focus

### Completed

1. ~~**Hardening**~~ — security hardening, input validation, race conditions (v2.0.23)
2. ~~**Operational polish**~~ — relative timestamps, breadcrumbs, table filters, offline check (v2.0.24)
3. ~~**First-run reliability**~~ — quickstart pre-flight checks, diagnostics, health checks (v2.0.25)
4. ~~**API CRUD endpoints**~~ — all resources (Projects, Job Templates, Schedules, Runner Groups, Teams, Users, Webhooks, Audit Logs) have full REST API with tests and OpenAPI spec
5. ~~**Runner group assignment**~~ — runners can be moved between groups via web UI and REST API, with active-job guards and audit logging (v2.0.26)
6. ~~**Team scoping**~~ — multi-tenant resource isolation: projects assigned to teams with viewer/operator roles; all child resources (templates, inventories, jobs, schedules, approval requests) inherit access transitively; workflows belong to the projects of their job steps (seeing needs view, changing/launching/resuming/canceling operator access to every one; steps with a missing job template fail closed) via `WorkflowAccessChecker`; analytics and the dashboard are scoped; schedules (run as the user who last changed what or when they run, or enabled them), triggers (run as the user who generated the token) and workflow job steps re-check that user at launch time; enforced across web UI and REST API
7. ~~**LDAP/AD integration**~~ — optional Active Directory / OpenLDAP authentication as addon (local users remain alongside; password ops disabled for LDAP users; group-to-role mapping; auto-provisioning; `ldap/sync` console command for lifecycle reconciliation; admin diagnose endpoint). See `docs/ldap.md`.
8. ~~**Inventory-level approvals**~~ — approval rules on inventories (`approval_rule_id`): a rule on an inventory gates every launch of every job template that uses it, one rule per launch, only admins change a gated inventory and the job templates that use it, and runners start a gated job only once it is approved (v2.12.0)
9. ~~**PHP 8.5**~~ — images, runners and the composer stages on PHP 8.5 (`php:8.5-fpm`, `php:8.5-cli` with the binary of `composer:2.10`), the floor `>=8.5`, Scrutinizer on `default-jammy` with 8.5.8, PHPMD 3, yii2-redis 2.1.2; CSV through `CsvText`, whole numbers of requests through `SubmittedInteger`, the next runs of schedules computed anew with PHP 8.5's time zone data (`m000090`), and guards for what a PHP line deprecates (`DeprecatedPhpCallsTest`, `ProductionClassesLoadTest`, the lint suite's syntax check)
10. ~~**Redis 8.10**~~ — `redis:8.10-alpine` (Alpine 3.23, supported until 2027-11-01) instead of `redis:7.2-alpine` in the three places, the named volume `redis_data` at `/data`, the update notes with the one-time sign-out and the verified way back, and a troubleshooting entry for `Can't handle RDB format version 15` (`RedisImageTest`, `Redis810UpdateDocsContractTest`)
11. ~~**Workflow notifications and Mattermost**~~ — workflow step events and waits for every channel, a Mattermost channel with one status post per run, signed webhooks with an event payload, channels of an installation's own, queued delivery with retries by the notification-worker, templates scoped to the user they deliver as, and the outbound HTTP fix (only http and https, no redirects, no answer in errors)
12. ~~**Lint in the background, recovered failures**~~ — ansible-lint in the queue-worker instead of the save of a job template (`LintNeverRunsInARequestTest`), and failed jobs that a later run recovered off the dashboard (`RecoveredFailures`), as a customer asked
13. ~~**Project files, a job's commit, manual project directories**~~ — the reader of a git project's files in the web UI and the API (`ProjectFileReader`, `project.read-files` for operators and admins, vault ciphertext masked, every read audited), the commit each job ran (`job.scm_revision`, reported by the runner), and the directories of manual projects set by admins only (`project.local-path`, `LocalPathPolicy`), never inside another project's checkout nor holding them all (`ProjectCheckout`), as issue #29 asked
14. ~~**A supported Ansible**~~ — the community package `ansible` 15.1.0 on ansible-core 2.22.1 and ansible-lint from PyPI, pinned with hashes, in `/opt/ansible` of every image instead of Debian's `ansible` 12.0.0 on ansible-core 2.19 (end of life November 2026); the collections jobs run are the bundle's, no `ansible-galaxy --ignore-certs` into `/root/.ansible`; runners without Docker install the same lock (`AnsibleToolchainTest`, `AnsibleToolchainRunTest`)
15. ~~**Redis 8.12**~~ — `redis:8.12-alpine` instead of `redis:8.10-alpine` in the three places: 8.12 loads what 8.10 wrote, so nobody is signed out; going back keeps 8.12 (the compose file of the newer release with the images pinned), as 8.10 exits with `Can't handle RDB format version 17` until the container and the volume `redis_data` are removed (`RedisImageTest`, `Redis812UpdateDocsContractTest`)
16. ~~**MariaDB 12.3**~~ — `mariadb:12.3` (LTS, community support until 2029-06-12) instead of `mariadb:10.11` in the three places, `MARIADB_MIN_VERSION` 12.3.4: the first start upgrades the data directory, so the quickstart's update backs up first and only a backup goes back to 10.11 (`FATAL ERROR: Upgrade failed`), going back keeps 12.3; every table in `utf8mb4_unicode_ci` (`m000098_000000_unify_collation`, `TableOptions`), the same server options in the three places, and `innodb_snapshot_isolation` off on the server and per session (`DbSessionSettings`), with the claim of a job and the delete of a job template correct with it on too (`MariadbImageTest`, `Mariadb123UpdateDocsContractTest`, `SnapshotIsolationRaceTest`)
17. ~~**Active Directory hardening, single-use TOTP codes**~~ — tested against a Samba AD DC (`tests/ad/run.sh`): accounts bound by objectGUID, AD-disabled and expired accounts refused and deactivated, deactivation revokes sessions and API tokens, DN mapping and nested groups, paged group search, failed group searches refuse, sync guards and `ldap_sync_status`, strict transport settings with `LDAP_CA_CERT`, several DCs and one `LDAP_TIMEOUT` per DC, the sign-in throttle with `login/unthrottle` and `TRUSTED_PROXIES`, and TOTP codes that sign in once (`m000099`, `m000100`; v2.19.0)

### Next

1. **HA / scaling** — multi-worker, runner failover, queue reliability
2. **Advanced features** — artifact management
3. **Project and credential locks** — project settings (repository URL, branch, SCM credential, vault source; the local path is admin-only since `LocalPathPolicy`) and the credentials of gated work changed only by admins, and credentials scoped to teams (plan step 11), so that whoever changes them no longer approves the jobs they affect and a project's sync no longer presents a credential its user may not use; until then documented limits (security rule 12, `docs/updating.md` "What an approval rule does not stop" of 2.12.0)
4. **The next PHP line, before 2029-12-31** — PHP 8.5 gets bug fixes until 2027-12-31 and security fixes until 2029-12-31, and a line in security support gets time zone data seldom: PHP 8.3 got 2026.1 with 8.3.31 (2026-05-07) and none since, so PHP 8.3.36 kept 2026.1 and schedules in 11 zones ran an hour off until `m000090`. Known for PHP 8.6 (8.6.0 released 2026-11-19, checked 2026-11-20): its docker images (`php:8.6-fpm`, `php:8.6-cli`, Debian trixie) have no PECL but `phpize` and `docker-php-ext-install` (redis and pcov then need PIE or a phpize build) and are built ZTS only, and ezyang/htmlpurifier (v4.19.1, required by Yii2; Ansilume itself uses no HtmlPurifier, no `html` format) allows at most `~8.5.0`, so the lock refuses 8.6 until a release allows it: its master allows `~8.6.0` since 2026-11-11 (commit 4a7c7b82, which changed only its CI and tests), unreleased on 2026-11-20. Raise `PhpBaseImageTest::OLDEST_LINE` with every place it reads
5. **The next Redis line** — 8.12 (GA 2026-11-22) is a Standard release of Redis, with fixes for six months after the next minor (8.10 until about 2027-05-22); each line writes another RDB format (8.12: 17), so the move's update notes need the way back again. Raise `RedisImageTest::OLDEST_LINE` with the three places
6. **The next ansible-core line before 2028-05** — ansible-core 2.22 reaches its end of life in May 2028 (`AnsibleToolchainTest::END_OF_LIFE` fails from 2028-05-01 on); the community package `ansible` 15 gets releases only until Ansible 16 (ansible-core 2.23, about May 2027), so move with it. A job does not install a project's `collections/requirements.yml` (lint does): AWX installs it at the project sync with Galaxy credentials an admin assigns; a feature of its own before the images may drop the full bundle (plan of 2026-12-08)
7. **Symfony 8.4 LTS between November 2027 and 2028-11-30** — Symfony 7.4 LTS gets bug fixes until November 2028 and security fixes until November 2029 (symfony.com, checked 2026-12-09); 8.4 LTS comes in November 2027 and needs PHP 8.4. `SymfonyLtsLineTest::END_OF_BUG_FIXES` fails from 2028-11-30 on: move `LINE`, `CONFLICT`, composer.json's require and conflict together
8. **The next MariaDB LTS line before 2029-06-12** — MariaDB 12.3's community support ends on 2029-06-12 (mariadb.org maintenance policy; check the dates and the next LTS line then). The move upgrades the data directory and has no way back but a backup: update notes with the backup first (`Mariadb123UpdateDocsContractTest` shows the shape; freeze its current-state bindings), then `MariadbImageTest::OLDEST_LINE`, the three places, `MARIADB_MIN_VERSION`, `MARIADB_LINE_NOTES` and the README badge together; check the server options and their `loose-` prefixes against the new line

### Completed (Advanced Features)

- ~~**Launch surveys**~~ — survey fields on job templates with editor UI, launch-time input, merge into extra vars, API support
- ~~**Relaunch/retry**~~ — re-launch finished jobs with same parameters (extra vars, limit, verbosity, check mode), UI button + RBAC

Strengthen the core before adding new surface area.

---

## North Star

Ansilume should be a dependable automation control plane for operators.

Every change should move toward:
- clearer execution flows
- safer credential handling
- better auditability
- easier maintenance
- more predictable operations

When in doubt, build the thing an infrastructure team would trust to use.

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

Rules:
- When graphify-out/graph.json exists, run `graphify query "<question>"` before your first grep, search or source-file read for a codebase question, and put this rule in every subagent prompt that explores code. Read raw files only for lines the graph or an earlier read already located. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. When the answer is under a Markdown heading, `graphify section "<heading>"` prints that section's text, so the .md need not be opened. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).
- The graph is local: `graphify-out/` is git-ignored (`.gitignore`) and kept out of every image (`.dockerignore`), so a fresh clone has none until it is built. Set it up once per clone: `uv tool install graphifyy`, then `/graphify .` in Claude Code for the full graph (code by its syntax tree, docs, plans and screenshots by subagents), and `graphify hook install` for the git hooks that rebuild the code part in the background after each commit, checkout, merge and rebase. The hooks never read docs: after a change to `docs/`, `CLAUDE.md` or `README.md`, run `/graphify . --update`.
- The hooks of `.claude/settings.json` (`graphify hook-guard`) do nothing where graphify is not installed. The graph only points to the code: CLAUDE.md, the tests and the code itself stay the authority, and the Push Workflow's suites decide what passes.

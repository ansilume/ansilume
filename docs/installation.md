# Installation

## Quickstart (recommended)

The interactive installer handles everything — prerequisites check, configuration, secrets, database setup, migrations, and admin user creation.

```bash
curl -fsSL https://raw.githubusercontent.com/ansilume/ansilume/main/bin/quickstart | bash
```

You will be asked:
- **Deployment mode** — prebuilt images (default) or build from git source
- **Install directory** — where to create the configuration files (default: current working directory `.`; point it at an empty subdirectory if you want a dedicated tree)
- **Database** — new managed MariaDB container (default) or connect to an existing server
- **HTTP port** — default `8080`
- **Admin account** — username, email, password

All secrets (`COOKIE_VALIDATION_KEY`, `APP_SECRET_KEY`, `RUNNER_BOOTSTRAP_SECRET`, database passwords and `REDIS_PASSWORD` for the bundled Redis) are generated automatically.

When the containers are up, the quickstart verifies the install from the host
(health endpoint, login redirect, login page, one published asset) and exits
non-zero if anything fails. Open the printed URL with an explicit **`http://`**
prefix — there is no TLS listener out of the box, and browsers that force
`https://` will show the site as down. A bare `curl` on the URL prints nothing
(empty 302 body); use `curl -IL <url>` to verify by hand. See
[troubleshooting.md](troubleshooting.md) for details.

---

## Manual setup — prebuilt images

No git required. Pulls directly from the GitHub Container Registry. Images are published for `linux/amd64` and `linux/arm64` — Docker picks the matching architecture automatically (works on x86 servers, AWS Graviton, Raspberry Pi 4/5, …).

```bash
# 1. Create a working directory
mkdir ansilume && cd ansilume

# 2. Download the compose file and .env template
curl -fsSL https://raw.githubusercontent.com/ansilume/ansilume/main/docker-compose.prebuilt.yml -o docker-compose.yml
curl -fsSL https://raw.githubusercontent.com/ansilume/ansilume/main/.env.prod.example         -o .env

# 3. Generate secrets
sed -i \
  -e "s|COOKIE_VALIDATION_KEY=CHANGE-ME|COOKIE_VALIDATION_KEY=$(openssl rand -hex 32)|" \
  -e "s|APP_SECRET_KEY=CHANGE-ME|APP_SECRET_KEY=$(openssl rand -hex 32)|" \
  -e "s|RUNNER_BOOTSTRAP_SECRET=CHANGE-ME|RUNNER_BOOTSTRAP_SECRET=$(openssl rand -hex 24)|" \
  -e "s|DB_ROOT_PASSWORD=CHANGE-ME|DB_ROOT_PASSWORD=$(openssl rand -hex 16)|" \
  -e "s|DB_PASSWORD=CHANGE-ME|DB_PASSWORD=$(openssl rand -hex 16)|" \
  -e "s|REDIS_PASSWORD=CHANGE-ME|REDIS_PASSWORD=$(openssl rand -hex 32)|" \
  .env

# 4. Start
docker compose up -d

# 5. Create the first admin user
docker compose exec -u www-data app php yii setup/admin admin admin@example.com yourpassword
```

Open **http://localhost:8080**.

> Migrations run automatically on startup. The first `setup/admin`, run while no user exists, also seeds the demo project and selftest template. While no active superadmin exists, `setup/admin` creates a new superadmin, the way back in when no superadmin can sign in (see [troubleshooting.md](troubleshooting.md#no-superadmin-can-sign-in-any-more)); while one exists it answers `An active superadmin already exists. Aborting.` and changes nothing. Console commands run as `www-data` (`-u www-data`), the user of the web server, so that what they log to `runtime/logs/app.log` stays writable for it (see [troubleshooting.md](troubleshooting.md#app-or-queue-worker-container-is-unhealthy-the-log-file-cannot-be-written)).

---

## Manual setup — build from source

```bash
git clone https://github.com/ansilume/ansilume.git
cd ansilume

cp .env.example .env

sed -i \
  -e "s|^COOKIE_VALIDATION_KEY=.*|COOKIE_VALIDATION_KEY=$(openssl rand -hex 32)|" \
  -e "s|^APP_SECRET_KEY=.*|APP_SECRET_KEY=$(openssl rand -hex 32)|" \
  -e "s|^RUNNER_BOOTSTRAP_SECRET=.*|RUNNER_BOOTSTRAP_SECRET=$(openssl rand -hex 24)|" \
  .env

# Linux: export host UID if it differs from 1000
# export UID GID

docker compose up -d --build

docker compose exec -u www-data app php yii setup/admin admin admin@example.com yourpassword
```

> This uses the development compose file. Its runners mount the source tree,
> so playbooks can read `.env` and change the code, and `.env.example` sets
> `YII_ENV=dev` and `YII_DEBUG=1`, which turn on the debug toolbar and verbose
> error pages. In production, use the prebuilt images or the
> [Ansible deploy role](deployment.md).
>
> With `YII_ENV=dev` the debug and gii modules answer everyone who reaches
> the stack, signed in or not, and the development compose file publishes
> the web port on every interface of the host. The debug module's request
> panel leaves out request bodies, passwords, credential secrets, survey
> answers, channel secrets, cookies and the secrets of `.env`
> (`config/debug.php`), but it still lists every URL requested, with the
> token of a trigger URL or a password-reset link in it, and its other
> panels show the configuration with every value of `.env`
> (`APP_SECRET_KEY`, the database password, `COOKIE_VALIDATION_KEY`,
> `RUNNER_BOOTSTRAP_SECRET`), the stored record of the signed-in user, the
> mails sent, with their password-reset links, and every SQL statement
> with its values. A dev stack must never be reachable by others.

---

## External database

To connect to an existing MySQL or MariaDB server, set the following in `.env`, with `COMPOSE_PROFILES` empty, as the quickstart does when you choose an external database:

```dotenv
DB_HOST=your-db-host
DB_PORT=3306
DB_NAME=ansilume
DB_USER=ansilume
DB_PASSWORD=your-password
COMPOSE_PROFILES=
```

Without the `internal-db` profile, the bundled MariaDB container (the `db` service) does not start. Leave the `db:` service in `docker-compose.yml`: the other services name it in `depends_on`, and Docker Compose refuses a file without it (`service "app" depends on undefined service "db": invalid compose project`, or another service in place of `app`).

The database and user must exist before starting the stack. Ansilume only needs standard DML/DDL permissions — no `SUPER` or `GRANT` required.

---

## Configuration reference

All configuration is via `.env`. Variables with no default are required; everything else falls back to the value shown.

### Core

| Variable | Description |
|---|---|
| `YII_ENV` | Environment selector — `prod` or `dev` (`prod` when unset, and in `.env.prod.example`). `dev` turns on the Yii debug toolbar and gii and lets the `e2e/*` test commands run; production must use `prod` |
| `APP_ENV` | Informational only: the compose files pass it to the containers and `bin/diagnose` shows it, but Ansilume does not read it. `YII_ENV` and `YII_DEBUG` decide how Ansilume runs |
| `YII_DEBUG` | `1` (also `true`, `on` or `yes`) turns on verbose error pages with stack traces and the test-only web endpoints under `/e2e/`; anything else, `0` included, turns them off. Leave at `0` in production |
| `APP_URL` | Externally reachable base URL (e.g. `https://ansilume.example.com` or `http://10.1.42.102:9911`). Every link of a notification (the Mattermost status posts and webhook payloads among them) is made from it alone, never from a request: set but empty (`APP_URL=`), those links are paths without an address. Password-reset mails and the OpenAPI spec are made from it too; set but empty, a password-reset mail takes the address of the request it was asked for in. Unset, it is `http://localhost:8080`, which only the host itself reaches, and `bin/diagnose` warns while it is such a localhost address. The deploy role sets it from `ansilume_app_url`. |
| `NGINX_PORT` | Host port for the web UI (default: `8080`) |
| `COOKIE_VALIDATION_KEY` | Yii2 cookie signing key — at least 32 characters |
| `APP_SECRET_KEY` | AES-256 key that encrypts credentials, TOTP secrets and password survey answers — at least 16 characters, 32 random characters recommended (`openssl rand -hex 32`); never change it once credentials, TOTP secrets or survey answers are stored, as that makes them unreadable |
| `SESSION_COOKIE_SECURE` | Only send the session cookie over HTTPS (default: `true` in prod). Set to `false` if you deliberately terminate TLS outside Ansilume and cannot forward `X-Forwarded-Proto`. |
| `SESSION_TIMEOUT` | Session lifetime in seconds (default: `43200` = 12h) |
| `TRUSTED_PROXIES` | The reverse proxies in front of the bundled nginx whose `X-Forwarded-For` names the client, as comma-separated IP addresses or CIDR ranges (default: empty, no forwarding header is believed). Without it every client behind a proxy has its address, in the audit log and for the sign-in throttle; see [ldap.md](ldap.md#client-addresses-behind-a-proxy) |

### Database

| Variable | Description |
|---|---|
| `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASSWORD` | Database connection |
| `DB_ROOT_PASSWORD` | MariaDB root password — only needed for the managed container |
| `COMPOSE_PROFILES` | Set to `internal-db` (default) to start the bundled MariaDB container; leave empty when using an external database |

### Redis

| Variable | Description |
|---|---|
| `REDIS_HOST` / `REDIS_PORT` / `REDIS_DB` | Redis connection (used for queue, cache and sessions) |
| `REDIS_PASSWORD` | Redis password. When set, the bundled Redis container requires it. Empty means no authentication. Quickstart generates one. Avoid `$` in the value |

### Runners

| Variable | Description |
|---|---|
| `RUNNER_BOOTSTRAP_SECRET` | Shared secret for runner self-registration |

### Jobs

| Variable | Description |
|---|---|
| `JOB_PROGRESS_TIMEOUT` | Seconds without log progress before a running job is considered stuck (default: `600`) |
| `JOB_RECLAIM_MODE` | What to do when a stuck job is reclaimed: `fail` (default) or `requeue` |
| `JOB_QUEUE_TIMEOUT` | Max seconds a job may stay queued before being failed (default: `1800`) |

### Email / notifications

| Variable | Description |
|---|---|
| `SMTP_HOST` / `SMTP_PORT` | SMTP server (default: port `587`). Leave `SMTP_HOST` empty to send no email: each mail is then written as a file to `runtime/mail` inside the container that sends it (the app for password resets, the notification-worker for email notifications, which count as delivered). |
| `SMTP_ENCRYPTION` | `tls` (default), `ssl`, or empty for plaintext |
| `SMTP_USER` / `SMTP_PASSWORD` | SMTP credentials (optional) |
| `SENDER_EMAIL` | `From:` address on outgoing mail (default: `noreply@example.com`) |
| `ADMIN_EMAIL` | The email that the quickstart asks for and gives the first admin account. Ansilume sends no alert to it: alerts such as `runner.offline` go to the notification templates that listen to them (see [notifications.md](notifications.md#events)) |
| `OUTBOUND_CA_BUNDLE` | A PEM file of CAs that the notification channels and the outbound webhooks trust on top of the system's, for an endpoint whose certificate an internal CA issued: a path inside the app, queue-worker, notification-worker and schedule-runner containers (see [notifications.md](notifications.md#outbound-http)). TLS verification is always on |

### Artifacts

| Variable | Description |
|---|---|
| `ARTIFACT_MAX_FILE_SIZE` | Max single artifact file size in bytes (default: `10485760` / 10 MB) |
| `ARTIFACT_MAX_BYTES_PER_JOB` | Max total artifact bytes per job (default: `52428800` / 50 MB) |
| `ARTIFACT_MAX_TOTAL_BYTES` | Global cap across all jobs, `0` = unlimited (default: `0`) |
| `ARTIFACT_RETENTION_DAYS` | Days to keep artifacts, `0` = forever (default: `0`) |
| `ARTIFACT_MAX_JOBS_WITH_ARTIFACTS` | Keep at most N most-recent jobs' artifacts per template, `0` = unlimited (default: `0`) |
| `MAINTENANCE_ARTIFACT_CLEANUP_INTERVAL` | Seconds between scheduled cleanup runs (default: `86400` = 24h) |

### LDAP / AD (optional)

| Variable | Description |
|---|---|
| `LDAP_ENABLED` | `false` by default. Set to `true` to enable — see [ldap.md](ldap.md) for the full variable set. Prebuilt images: 2.11.0 or later (see [ldap.md](ldap.md#container-images)). |

### Audit

| Variable | Description |
|---|---|
| `AUDIT_SYSLOG_ENABLED` | Mirror audit events to syslog (default: `false`) |
| `AUDIT_SYSLOG_IDENT` | Syslog ident (default: `ansilume`) |
| `AUDIT_SYSLOG_FACILITY` | Syslog facility constant (default: `LOG_LOCAL0`) |

---

## Development setup

```bash
git clone https://github.com/ansilume/ansilume.git
cd ansilume

cp .env.example .env

docker compose up -d

# Follow logs
docker compose logs -f app queue-worker

# Run migrations manually if needed
docker compose exec -u www-data app php yii migrate

# Create admin user
docker compose exec -u www-data app php yii setup/admin admin admin@example.com yourpassword

# Full test suite
bin/tests.sh
```

### Linux UID alignment

The PHP containers match `www-data` to your host UID. If your UID is not `1000`:

```bash
export UID GID
docker compose up -d --build
```

Add `export UID GID` to your shell profile to make it permanent.

---

## Updating

See [updating.md](updating.md) for how to update an existing installation — interactive, unattended, manual, and rollback procedures.

---

## Production deployment via Ansible

Ansilume includes an Ansible role for automated production deployment, upgrades, and rollbacks. See [deployment.md](deployment.md) for the full guide.

```bash
cd deploy
ansible-playbook site.yaml -i inventory/production.yaml --ask-vault-pass
```

---

## Troubleshooting

See [troubleshooting.md](troubleshooting.md) for common issues — container race conditions, runner registration, health checks, and more.

Run the diagnostics script at any time:

```bash
./bin/diagnose
# or remotely:
curl -fsSL https://raw.githubusercontent.com/ansilume/ansilume/main/bin/diagnose | bash
```

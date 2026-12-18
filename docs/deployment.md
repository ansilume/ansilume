# Production Deployment

Ansilume ships with an Ansible role in `deploy/` that automates production installation.

## Prerequisites

- Target server: Debian 12+, Ubuntu 22.04+, AlmaLinux 8/9, or RHEL 8/9
- **Docker and Docker Compose plugin** must be installed on the target server (the role verifies this but does not install Docker)
- Ansible 2.14+ on the control machine
- `community.docker` collection 3.7.0 or later (`ansible-galaxy collection install community.docker`)
- SSH access to the target server with `become` (sudo) privileges

## Quick start

```bash
cd deploy

# 1. Configure your inventory
cp inventory/production.yaml inventory/myenv.yaml
# Edit inventory/myenv.yaml — add your server(s)

# 2. Set secrets (use ansible-vault for production!). group_vars/all/ applies
#    to every host; a group_vars/vault.yaml would apply to a group "vault" only.
mkdir -p group_vars/all
ansible-vault create group_vars/all/vault.yaml
# Add:
#   vault_cookie_validation_key: <openssl rand -hex 32>
#   vault_app_secret_key: <openssl rand -hex 32>
#   vault_db_password: <openssl rand -hex 16>
#   vault_db_root_password: <openssl rand -hex 16>
#   vault_runner_bootstrap_secret: <openssl rand -hex 24>
#   vault_redis_password: <openssl rand -hex 32>

# 3. Reference vault in group_vars
cat >> group_vars/ansilume.yaml <<EOF
ansilume_cookie_validation_key: "{{ vault_cookie_validation_key }}"
ansilume_app_secret_key: "{{ vault_app_secret_key }}"
ansilume_db_password: "{{ vault_db_password }}"
ansilume_db_root_password: "{{ vault_db_root_password }}"
ansilume_runner_bootstrap_secret: "{{ vault_runner_bootstrap_secret }}"
ansilume_redis_password: "{{ vault_redis_password }}"
EOF

# 4. Deploy
ansible-playbook site.yaml -i inventory/myenv.yaml --ask-vault-pass
```

## What the role does

1. **Validates** that production secrets are set (fails fast if defaults remain)
2. **Verifies** Docker and Docker Compose are installed and running
3. **Creates** a system user and deployment directory (`/opt/ansilume`)
4. **Clones** the repository (or extracts a release archive)
5. **Templates** all configuration files (`.env`, `docker-compose.yaml`, nginx, PHP, MariaDB)
6. **Starts** the full container stack via Docker Compose, from the
   `docker-compose.yaml` it renders, never from the repository's
   `docker-compose.yml`, which is the development stack; containers of the
   project that file does not have are removed. An override you put into
   the install directory (labels for a TLS proxy, say) is part of the stack
   too: the first of `compose.override.yml`, `compose.override.yaml`,
   `docker-compose.override.yml` and `docker-compose.override.yaml`, as
   Compose picks it. `.env` names the files
   and the project (`COMPOSE_FILE`, `COMPOSE_PROJECT_NAME`), so
   `docker compose` run by hand in the install directory uses them too.
   Every build pulls its base image, so a base rebuilt with security fixes
   reaches the next deploy.
7. **Waits** for the health endpoint to return HTTP 200

The role is fully idempotent — running it again only applies changes.

## Architecture

The production stack consists of:

| Container | Purpose |
|-----------|---------|
| `app` | PHP-FPM application server |
| `nginx` | Web server / reverse proxy |
| `db` | MariaDB database (optional — see external DB) |
| `redis` | Cache, sessions, job queue |
| `queue-worker` | Runs project syncs and lint from the Redis queue |
| `notification-worker` | Sends the notifications from a Redis queue of their own (`worker/start --queue=notificationQueue`), so that none waits behind a project sync; runs the app image as the queue-worker does, with the same `.env` (`OUTBOUND_CA_BUNDLE` included); needs Redis, the database and outbound connections to the endpoints of the notification templates (see [notifications.md](notifications.md#the-notification-worker)) |
| `schedule-runner` | Every minute: due schedules and maintenance (stale project syncs, artifact retention, approval timeouts, deleted job and workflow templates and the jobs of ended workflow runs, the notification deliveries whose queue message was lost or whose worker stopped, encryption of old survey answers); its own failures are in its `runtime/logs/app.log`, not in `docker compose logs` |
| `runner-1..N` | Pull-based Ansible execution agents |

The runners sit on their own network (`ansilume_runner_network_name`, default
`runners`) that only nginx joins. Playbooks therefore reach the server only
through nginx, never php-fpm, the database, Redis or the workers. In both image modes the
runners use the standalone runner image (build mode builds it from
`docker/runner/Dockerfile`) and mount nothing from the install directory, so
playbooks cannot read `.env` either. The runners clone git projects
themselves. A manual project only runs on them when its path exists inside the
runner image, like the bundled selftest.

The queue-worker lints projects and job templates: a save of a job template
and **Run Lint** queue a lint run, which the queue-worker makes, never the
app. A manual project's directory must therefore exist in the queue-worker
too, not only in the app, whose project page lists its files. With the
prebuilt images the two share only `runtime/projects`: mount a manual
project's directory into both, or keep it in `runtime/projects` under a
name that is no number, such as `runtime/projects/playbooks`. The checkouts
of the git projects are `runtime/projects/<ID>`: a manual project's
directory may not lie inside `runtime/projects/<ID>` of another project,
nor be `runtime/projects` or a directory above it, which hold the checkouts
of all projects (see
[updating.md](updating.md#after-updating-from-2153-or-older-project-files-a-jobs-commit-manual-project-directories)).
The bundled selftest is in both images.

## Using an external database

To connect to an existing MariaDB/MySQL server instead of running a local container:

```yaml
# group_vars/ansilume.yaml
ansilume_db_local: false
ansilume_db_host: db.internal.example.com
ansilume_db_port: 3306
ansilume_db_name: ansilume
ansilume_db_user: ansilume
ansilume_db_password: "{{ vault_db_password }}"
```

When `ansilume_db_local: false`:
- No MariaDB container is deployed
- The app connects directly to the specified host
- You are responsible for creating the database and user beforehand

## Using an external Redis

Similarly, to use an existing Redis instance:

```yaml
ansilume_redis_local: false
ansilume_redis_host: redis.internal.example.com
ansilume_redis_port: 6379
ansilume_redis_db: 0
ansilume_redis_password: "{{ vault_redis_password }}"
```

With the local Redis, set `ansilume_redis_password` as well: the container
then requires it. The role warns when it is empty. Only set it when
`ansilume_version` is a release newer than 2.4.6; older releases ignore it and
lose their Redis connection.

## Configuration reference

All variables are documented in `deploy/roles/ansilume/defaults/main.yaml`. Key categories:

### Paths and source

| Variable | Default | Description |
|----------|---------|-------------|
| `ansilume_install_dir` | `/opt/ansilume` | Installation directory on the target |
| `ansilume_repo_url` | GitHub URL | Git repository to clone |
| `ansilume_version` | `main` | Branch or tag to deploy; quote a version (`"2.10"`): unquoted, YAML reads 2.10 as 2.1 |
| `ansilume_release_archive` | `""` | Local tarball path (skips git clone) |
| `ansilume_use_prebuilt_images` | `false` | Pull the images from ghcr.io instead of building them |
| `ansilume_image_tag` | `ansilume_version` without its `v`, or `latest` | Tag of the prebuilt images: `2.12.2` for `v2.12.2`, `latest` for a branch such as `main` |

### Secrets (must override)

| Variable | Description |
|----------|-------------|
| `ansilume_cookie_validation_key` | Yii2 cookie signing key (min 32 chars) |
| `ansilume_app_secret_key` | AES-256-CBC key for credential encryption |
| `ansilume_db_password` | Database user password |
| `ansilume_db_root_password` | MariaDB root password (local DB only) |
| `ansilume_runner_bootstrap_secret` | Runner self-registration shared secret |
| `ansilume_redis_password` | Redis password (recommended; empty means no AUTH) |

### Infrastructure

| Variable | Default | Description |
|----------|---------|-------------|
| `ansilume_db_local` | `true` | Deploy local MariaDB container |
| `ansilume_db_image` | `mariadb:12.3` | Image of the local MariaDB container: a line tag, whose pull at each run brings the newest release of the line. MariaDB cannot go back to an older line on data a newer one upgraded: see [updating.md](updating.md#after-updating-from-2172-or-older-mariadb-123) before you change it |
| `ansilume_redis_local` | `true` | Deploy local Redis container |
| `ansilume_nginx_port` | `8080` | Port nginx listens on |
| `ansilume_runner_count` | `2` | Number of runner containers |
| `ansilume_runner_network_name` | `runners` | Network for the runners; must differ from `ansilume_network_name` |

### Notifications

| Variable | Default | Description |
|----------|---------|-------------|
| `ansilume_app_url` | `""` | The address your users open Ansilume at (`APP_URL`), such as `https://ansilume.example.com`: the base of the links of notifications and password-reset mails. Empty: `http://localhost:8080`, which only the server reaches; `bin/diagnose` warns about it |
| `ansilume_outbound_ca_bundle` | `""` | A PEM file of CAs that the notification channels and the outbound webhooks trust on top of the system's (`OUTBOUND_CA_BUNDLE`), as a path inside the containers; with the prebuilt images, mount the file with an override in the install directory (see [notifications.md](notifications.md#outbound-http)) |

### Mail

| Variable | Default | Description |
|----------|---------|-------------|
| `ansilume_smtp_host` | `""` | SMTP server (empty = no mail) |
| `ansilume_smtp_port` | `587` | SMTP port |
| `ansilume_smtp_encryption` | `tls` | `tls`, `ssl`, or empty |
| `ansilume_smtp_user` | `""` | SMTP username |
| `ansilume_smtp_password` | `""` | SMTP password |
| `ansilume_admin_email` | `admin@example.com` | Written to `.env` as `ADMIN_EMAIL`. Ansilume sends no alert to it: alerts go to the notification templates that listen to them (see [notifications.md](notifications.md#events)) |
| `ansilume_sender_email` | `noreply@ansilume.local` | From address |

## Scaling runners

To increase the number of runner containers:

```yaml
ansilume_runner_count: 4
```

Each runner auto-registers using the bootstrap secret and polls for jobs independently.

## HTTPS / TLS

The nginx container listens on HTTP only. For HTTPS, place a reverse proxy in front:

- **Traefik**: Add labels to the nginx container
- **Caddy**: Reverse proxy to `localhost:8080`
- **nginx on host**: Proxy pass with SSL termination
- **Cloud LB**: Terminate TLS at the load balancer

A proxy logs the URLs it forwards. Ansilume's nginx masks trigger tokens and
password-reset tokens in URLs in its own access log, but not in the logs of
a proxy in front of it, and not in its error log, which cannot be masked.
Have the systems that call triggers send the token in the `X-Trigger-Token`
header, which access logs do not record by default. While some still send
it in the URL (`?token=` or `/trigger/<token>`, deprecated), keep the query
strings and the `/trigger/` paths out of the proxy's logs. See
[updating.md](updating.md#after-updating-from-281-or-older-encrypted-password-answers-trigger-tokens-in-a-header-logs-without-secrets).

## Backup

Critical data to back up:

1. **Database** — `mariadb-dump` (the command of [updating.md](updating.md#before-you-update)) or volume snapshot of `db_data`
2. **`.env` file** — contains encryption keys; losing `APP_SECRET_KEY` makes stored credentials, TOTP secrets and password survey answers unreadable
3. **`runtime/projects/`** — cloned git repositories (can be re-synced, but saves time)

Redis needs no backup: its volume `redis_data` holds the sessions, the
cache and the queue of project syncs, nothing that must be kept. Without
them everyone is signed out: a user who signed in with **Remember me** is
signed in again by its cookie, everyone else signs in again. A sync that
waited in the queue must be started again, and Ansilume fills the cache
again by itself. The queue messages of lint runs and of notifications need
none either: every delivery of a notification is kept in the database, and
the maintenance run queues it again; a lint run that waited shows **Lint
queued** until the template is saved again or **Run Lint** queues a new one.

To restore a database backup, see [Rollback](updating.md#rollback); a
backup taken after the update to encrypted survey password answers needs
one more command there.

## Updating

```bash
cd deploy
ansible-playbook site.yaml -i inventory/myenv.yaml --ask-vault-pass -e ansilume_version=v1.2.0
```

The role pulls the new version, rebuilds containers, and runs migrations automatically.

## Troubleshooting

See [troubleshooting.md](troubleshooting.md) for common issues and the diagnostics script.

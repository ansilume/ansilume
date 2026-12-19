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

1. **Validates** that production secrets are set (fails fast if defaults remain), and that every setting it writes to `.env` fits there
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
| `ansilume_trusted_proxies` | `""` | The reverse proxies in front of the bundled nginx whose `X-Forwarded-For` names the client (`TRUSTED_PROXIES`), as comma-separated IP addresses or CIDR ranges; see [ldap.md](ldap.md#client-addresses-behind-a-proxy) |

### LDAP and sign-in settings

The role writes `.env` anew on every run: set these through their
variables, never in `.env` on the host. Each writes the setting in its
brackets, with Ansilume's default; see [ldap.md](ldap.md#the-deploy-role).

| Variable | Default | Description |
|----------|---------|-------------|
| `ansilume_login_max_failures` | `5` | Failed sign-ins of one name within the window before it is throttled (`LOGIN_MAX_FAILURES`; `0` turns it off). Keep it at most half the lowest lockout threshold of the domain: see [ldap.md](ldap.md#throttling) |
| `ansilume_login_max_failures_per_ip` | `100` | Failed sign-ins from one client address within the window (`LOGIN_MAX_FAILURES_PER_IP`; `0` turns it off) |
| `ansilume_login_failure_window` | `900` | Seconds a failed sign-in counts (`LOGIN_FAILURE_WINDOW`) |
| `ansilume_ldap_enabled` | `false` | Sign users in against Active Directory or another LDAP directory (`LDAP_ENABLED`); see [ldap.md](ldap.md) |
| `ansilume_ldap_host` | `""` | Domain controllers (`LDAP_HOST`): a string, or a list, which the role joins with blanks |
| `ansilume_ldap_port` | `389` | `LDAP_PORT`: 389 for `starttls`, 636 for `ldaps`, 3268/3269 for a Global Catalog |
| `ansilume_ldap_encryption` | `none` | `none`, `starttls` or `ldaps` (`LDAP_ENCRYPTION`); use `ldaps` or `starttls` in production |
| `ansilume_ldap_verify_peer` | `true` | Check the directory's certificate (`LDAP_VERIFY_PEER`); keep it `true` and give the CA |
| `ansilume_ldap_ca_cert_file` | `""` | The PEM file of the directory's CA on the controller: the role copies it to `docker/ldap/ca.pem` in the install directory, mounts it into `app`, `queue-worker`, `notification-worker` and `schedule-runner` at `/etc/ssl/ldap/ca.pem` and sets `LDAP_CA_CERT` to it; empty removes the copy |
| `ansilume_ldap_ca_cert` | `""` | `LDAP_CA_CERT` as a path inside the containers, for a file that is there already; not together with `ansilume_ldap_ca_cert_file` |
| `ansilume_ldap_timeout` | `5` | `LDAP_TIMEOUT`, seconds per connect, handshake, bind and search (1 to 120) |
| `ansilume_ldap_base_dn` | `""` | `LDAP_BASE_DN`, where users are searched |
| `ansilume_ldap_bind_dn` | `""` | `LDAP_BIND_DN`, the service account (see [ldap.md](ldap.md#the-service-account)) |
| `ansilume_ldap_bind_password` | `""` | `LDAP_BIND_PASSWORD`; keep it in Ansible Vault. Not together with `ansilume_ldap_bind_password_file` |
| `ansilume_ldap_bind_password_file` | `""` | `LDAP_BIND_PASSWORD_FILE`, a file inside the containers that holds the password |
| `ansilume_ldap_user_filter` | `(&(objectCategory=person)(objectClass=user)(sAMAccountName=%s))` | `LDAP_USER_FILTER` |
| `ansilume_ldap_attr_username` | `sAMAccountName` | `LDAP_ATTR_USERNAME` |
| `ansilume_ldap_attr_email` | `mail` | `LDAP_ATTR_EMAIL` |
| `ansilume_ldap_attr_display_name` | `displayName` | `LDAP_ATTR_DISPLAY_NAME` |
| `ansilume_ldap_attr_uid` | `objectGUID` | `LDAP_ATTR_UID`, a stable identifier; do not change it later |
| `ansilume_ldap_group_filter` | `(&(objectClass=group)(member=%s))` | `LDAP_GROUP_FILTER` |
| `ansilume_ldap_group_name_attr` | `cn` | `LDAP_GROUP_NAME_ATTR` |
| `ansilume_ldap_group_base_dn` | `""` | `LDAP_GROUP_BASE_DN`; empty: `LDAP_BASE_DN` |
| `ansilume_ldap_role_mapping` | `{}` | `LDAP_ROLE_MAPPING` as a mapping from group DNs (or names) to role names; the role writes it as JSON |
| `ansilume_ldap_default_role` | `""` | `LDAP_DEFAULT_ROLE` |
| `ansilume_ldap_auto_provision` | `true` | `LDAP_AUTO_PROVISION`: create an account at a directory user's first sign-in |
| `ansilume_ldap_sync_max_missing_percent` | `20` | `LDAP_SYNC_MAX_MISSING_PERCENT` |
| `ansilume_ldap_sync_max_role_removal_percent` | `50` | `LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT` |

The role refuses, before it changes anything, a value that `.env` cannot
hold in single quotes (a single quote, a line break, a backslash at the
end: a bind password with one needs `ansilume_ldap_bind_password_file`),
a `LOGIN_*` value that is no whole number, both variables of a pair and a
role mapping that is no mapping; its message names the variables, never
their values. It writes `.env` without showing its difference, so that
`--diff` prints no password.

### Further settings of .env

| Variable | Default | Description |
|----------|---------|-------------|
| `ansilume_extra_env` | `{}` | Further settings of `.env` the role has no variable for, as a mapping (`{SESSION_TIMEOUT: 28800, JOB_QUEUE_TIMEOUT: 3600}`), written at its end in single quotes. A key the role writes itself is refused, with the variable to set instead |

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

Set `TRUSTED_PROXIES` to the address the proxy connects to nginx from, and
have it append the client to `X-Forwarded-For`
(`proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;`):
otherwise every client has the proxy's address, in the audit log and for
the sign-in throttle, where 100 wrong passwords from anyone throttle every
sign-in (see [ldap.md](ldap.md#client-addresses-behind-a-proxy)).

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

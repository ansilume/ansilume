# Updating Ansilume

This guide covers how to update an existing Ansilume installation to the latest version.

Every release has a GitHub release that says what it changes, security
releases included: watch the repository with **Watch → Custom → Releases** to
be notified. Releases up to 2.12.0 have none; their changes are in the
sections below. A version without a GitHub release since then failed the
checks of its release (the smoke test or the vulnerability scan): do not
install it, and do not pin it.

## Before you update

1. **Back up your `.env` file** — it contains your secrets and configuration.
2. **Back up your database** — in case a migration needs to be investigated.

```bash
cp .env .env.backup
(umask 077 && docker compose exec -T db sh -c 'mariadb-dump --single-transaction -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' > backup.sql)
```

The single quotes leave the user, the password and the database to the
shell of the database container, which has them from `.env`: your own
shell does not read `.env`. The subshell with `umask 077` makes the dump
readable by you only, whatever your umask: it holds the whole database,
with the password hashes, the TOTP secrets and the encrypted credentials.
`--single-transaction` dumps the tables as one consistent snapshot while
the stack runs.

In a source installation, or one deployed with the role, keep these copies
outside the install directory, for example in `/root`: the images are built
from that directory.

Update while no job runs. The update creates the runners anew, and Docker
kills a playbook that still runs 10 seconds after it asked the runner to
stop. Its job then stays **Running**, and so does a workflow run that
waits on it: the runner reports in again as the same runner, and
`php yii job/reclaim-stale` takes only the jobs of runners that are
offline. Cancel such a job, check its hosts, and launch it again.

Database migrations run automatically when the app container starts. You do not need to run them manually.

---

## Quickstart update (recommended)

The quickstart script supports updating existing installations. It detects whether you installed via prebuilt images or from source and handles both modes automatically.

### Interactive

Re-run the quickstart from your install directory. It will detect the existing `.env` and offer an update option:

```bash
cd /path/to/ansilume
curl -fsSL https://raw.githubusercontent.com/ansilume/ansilume/main/bin/quickstart | bash
```

Choose **[2] Update** when prompted. The script will:

- Pull the latest source (git) or re-download the compose file (prebuilt)
- Merge any new configuration variables into your `.env` (existing values are never overwritten)
- Pull the latest container images
- Restart all services
- Wait for the app to become healthy

### Unattended

Use `--update` for fully non-interactive updates (suitable for cron or scripts):

```bash
cd /path/to/ansilume
curl -fsSL https://raw.githubusercontent.com/ansilume/ansilume/main/bin/quickstart | bash -s -- --update
```

Add `-v` for debug output or `-vv` for full Docker output:

```bash
curl -fsSL https://raw.githubusercontent.com/ansilume/ansilume/main/bin/quickstart | bash -s -- --update -v
```

If no existing installation is found (no `.env` in the current directory), the script exits with an error.

The update ends with exit code 1 when the images cannot be pulled, when the
containers cannot be started, or when the checks after the start fail, so a
cron job or pipeline can alert on it. A failed start shows compose's exit
code and the last lines of its output (with `-vv` all of it), points to the
logs and the diagnostics, and ends the update there. Compose quotes values of
`.env` when it cannot read them or reads a variable from them, and they can
hold a secret: the quickstart leaves every line about `.env`, a variable, a
template or an interpolation out of what it shows, and names
`docker compose config --quiet`, which shows them. Up to 2.13.1 the update
reported a failed start as "Containers updated", and ended with "Update
complete" and exit code 0 while the old containers still answered.

---

## Manual update — prebuilt images

```bash
cd /path/to/ansilume

# 1. Re-download the latest compose file
curl -fsSL https://raw.githubusercontent.com/ansilume/ansilume/main/docker-compose.prebuilt.yml -o docker-compose.yml

# 2. Pull latest images
docker compose pull

# 3. Restart
docker compose up -d
```

Migrations run automatically on container startup.

---

## Manual update — source (git)

```bash
cd /path/to/ansilume

# 1. Pull latest changes
git pull --ff-only

# 2. Pull the images of nginx, MariaDB and Redis
docker compose pull --ignore-buildable

# 3. Rebuild the images and recreate every container, so that the app runs
#    the migrations and every service loads the new code and configuration
docker compose up -d --build --force-recreate
```

Every build pulls its base image (`pull: true` in `docker-compose.yml`), so
a base image rebuilt with security fixes, such as `php:8.2-fpm` with PHP
8.2.35 for 2.12.1, arrives with the update. Up to 2.12.1 it did not, see
[After updating from 2.12.1 or older](#after-updating-from-2121-or-older-base-images-the-deploy-role-nginx-130).
The builds need Docker Hub (`php:8.5-fpm`, `composer:2.11`), which limits
anonymous pulls: `docker login` lifts the limit. When a build fails after
`git pull`, the running containers already serve the new code without its
migrations: fix the cause and run step 3 again, or go back to the release
you updated from until a build gets through (`git checkout v2.16.0` from
2.16.0, `git checkout v2.15.3` from 2.15.3, `git checkout v2.15.1` from
2.15.1, `git checkout v2.14.0` from 2.14.0, `git checkout v2.13.1` from
2.13.1, `git checkout v2.12.2` from 2.12.2; right after `git pull`,
`git describe --tags ORIG_HEAD` names it, and a commit after a release as
`v2.13.1-1-gc017f1c`, which `git checkout` takes too), and
`git checkout main` again before the next update. Updating from 2.13.1 or
older, a container that starts again before the build got through does
not come up, see
[After updating from 2.13.1 or older](#after-updating-from-2131-or-older-php-85-time-zone-data-csv-exports-whole-numbers),
and from 2.12.2 or older
[After updating from 2.12.2 or older](#after-updating-from-2122-or-older-php-83-cron-expressions-unreadable-files)
as well.

If `git pull` fails with merge conflicts, you have local modifications. Either stash them (`git stash`) or reset to upstream (`git reset --hard origin/main`).

---

## What happens during an update

1. **Compose file** — prebuilt installations get the latest `docker-compose.yml` from GitHub. Source installations get it via `git pull`.
2. **Container images** — all services pull the latest images from `ghcr.io/ansilume/`.
3. **Database migrations** — the app container's entrypoint runs `php yii migrate --interactive=0` as `www-data` on every start. This is idempotent and safe to run repeatedly.
4. **Configuration** — the quickstart merges new `.env` variables that were introduced in newer versions. Your existing values are never modified.
5. **Health check** — the quickstart waits for the app container to report healthy.
6. **HTTP verification** — the quickstart then probes the stack from the host through the published port: the `/health` endpoint, the `/` → `/login` redirect, the login page, and one published asset (catches a missing `web_assets` volume). If any check fails, the script prints what failed, points you at the diagnostics script, and **exits with status 1**. Unattended runs (cron, CI) can rely on that exit code.

---

## Verifying the update

After updating, verify the application is running correctly:

```bash
# Check container status
docker compose ps

# Check app health
docker compose exec -u www-data app php yii health/check

# Check the health endpoint (adjust the port to your NGINX_PORT)
curl -s http://localhost:8080/health

# Follow the login redirect — a bare `curl` on the base URL prints nothing,
# because the 302 to /login has an empty body. Use -IL to see the headers.
curl -IL http://localhost:8080/
```

Run the diagnostics script if anything looks wrong:

```bash
curl -fsSL https://raw.githubusercontent.com/ansilume/ansilume/main/bin/diagnose | bash
```

---

## After updating from 2.18.0 or older: Yii 2.0.56, security fixes of the framework

**Who must act:** source installations and runners installed without
Docker, which take the new packages as below, and API clients that send a
whole number with a final line break or a text field as an empty list,
which are refused now (below). The fixes come with the release; no
setting changes.

**Ansilume runs on yiisoft/yii2 2.0.56.** On 2026-12-18 the Yii team
published eleven advisories for yiisoft/yii2 2.0.55 and older, which 2.18.0
locked, and fixed them in 2.0.56; `composer audit` and the repository
advisories of the lint suite report each of them for 2.18.0.
`composer.json` now requires `~2.0.56`, so no lock takes a release with
them again. The advisories, and what they mean for Ansilume:

- GHSA-g7vq-gg3g-5pf9 (high): a route with a hyphen before a digit or an
  underscore (`step-2` for `step2`) reached an action or a controller
  under a second name, past filters that name it by its ID. No action of
  Ansilume has a digit in its name; the one controller with a digit, that
  of the E2E tests, answered `e-2e/…` as `e2e/…`, with the same checks of
  its own (it answers only in debug mode). Such a route now answers 404.
- GHSA-wwp6-3v9j-rvhm (high): an object graph of
  `yii\widgets\ActiveField` ran code when PHP unserialized it. Ansilume's
  queue unserializes only its own job classes (`AllowlistQueueSerializer`);
  the cache and the sessions in Redis are written by Ansilume only.
- GHSA-gcmh-9pjj-7fp4 (high): an object configuration from outside the
  application could attach an event handler (`on <event>`) that names
  `self`, `static` or `parent` and so run code. Ansilume creates objects
  from its own configuration only.
- GHSA-7h2p-8q5p-h4h8 (high): a `multipart/form-data` request with deeply
  nested field names (`a[b][c]…`) took the PHP process's memory and time.
  Yii now limits the nesting.
- GHSA-977r-mvwm-vgmc and GHSA-hf8j-cjrj-739c: a POST whose
  `X-HTTP-Method-Override` header or `_method` field named another method
  could be taken for a request without CSRF validation. Yii now validates
  the CSRF token of such a request as the POST it is. Ansilume does not
  use the header-only mode of GHSA-hf8j-cjrj-739c.
- GHSA-3g8x-5x32-5jjj: a sign-in in a request whose session had not
  started yet kept the session ID it came with (session fixation). The
  sign-in pages of Ansilume ask whether the visitor is signed in already
  before they sign in, which starts the session of an ID that came with
  the request, so its ID was replaced; Yii now starts the session itself.
- GHSA-rmxv-69x5-63hp, GHSA-2q3v-f6g8-4cmp, GHSA-m6cp-c4q2-54px and
  GHSA-v86j-g45c-7g78: cross-site scripting through `Formatter::asUrl()`
  with a `javascript:` URL, through tag and attribute names of `Html`,
  through a JSONP callback name, and through a path appended to the
  script's URL. Ansilume uses neither `asUrl()` nor JSONP, and names its
  tags and attributes in its own code; Yii now strips such a path.

**A whole number with a final line break is refused.** Yii's integer
rule took a number followed by a line break, such as `"3\n"`, for the
number, as its pattern ended with `$`, which also matches before a final
line break. 2.0.56 refuses it, and so does Ansilume wherever it checks a
whole number or an ID with that rule (`WholeNumberValidator`,
`SubmittedInteger`): in the forms, the API and the filters of the lists,
it is refused as `" 3"` and `"3.0"` are,
with the field's error (`422` from the API, such as
`Approval rule must be an integer.`), and a filter of the job list
(`finished_since`) so written filters nothing. An `approval_rule_id` sent
so is no rule ID: `403` for a user without `approval-rule.update`, `422`
for admins. A JSON number, and digits without a line break, are taken as
before.

**A text field sent as an empty list is refused.** Yii's string rule
skipped an empty list (`[]` or `{}` in a JSON body) as an empty value, so
a schedule's `timezone` sent so was stored as `UTC`. 2.0.56 refuses it as
it refuses every list: `422` `Timezone must be a string.`, and the same
error of its field for every other text field. Send `null` or `""` for an
empty value, or leave the field out.

**Source installations.** The steps of
[Manual update — source](#manual-update--source-git) recreate every
container, whose start installs the new packages. Whoever runs
`composer install` in a running stack instead restarts the processes that
keep the framework loaded: `docker compose restart queue-worker
notification-worker schedule-runner runner-1 runner-2`. A runner
installed without Docker takes the release with `git pull` and
`composer install --no-dev` (see
[Running Without Docker](runners.md#running-without-docker)).

**Going back.** Nothing to do: 2.0.56 changes no schema and no setting.
2.18.0 brings the eleven advisories back: pin it only for as long as you
must (see [Rollback](#rollback)).

## After updating from 2.18.0 or older: sign-ins, LDAP and Active Directory

**Who must act:** every installation, with LDAP or without:

- Behind a reverse proxy, a NAT or Docker's userland proxy (a port
  published on `127.0.0.1` or `::1`, or rootless Docker) every client has
  one address, and the new throttle counts its failed sign-ins together:
  100 wrong passwords from anyone throttle every sign-in from it, the
  local superadmin's included. Set `TRUSTED_PROXIES` or size
  `LOGIN_MAX_FAILURES_PER_IP` before the update (**The client address
  behind a proxy**, below).
- A role installation whose `.env` holds settings added by hand moves them
  into the role's variables before the next run (**The deploy role sets
  LDAP and the sign-in throttle**, below).
- Deactivating a user, local accounts too, now ends their sessions and
  deletes their API tokens, which activating them again does not bring
  back (**Deactivating a user ends their sessions and API tokens**).
- Sign-ins are throttled, usernames are trimmed and at most 255
  characters long, a source installation reads `.env` as PHP does, nginx
  follows a recreated app, the users list searches every page, and the
  quickstart's update keeps the override file: each is below.

Installations with `LDAP_ENABLED=true` read the whole list, check
`LDAP_USER_FILTER` and the new `LOGIN_*` settings, and see
[ldap.md](ldap.md#sign-in) for each change in full.

**Sign-ins are throttled.** Up to 2.18.0 nothing throttled password
sign-ins: one client locked an Active Directory account out within a
second through Ansilume and could try about 1000 passwords a minute. Now
a username takes `LOGIN_MAX_FAILURES` (5) attempts and a client address
`LOGIN_MAX_FAILURES_PER_IP` (100) failed ones per `LOGIN_FAILURE_WINDOW`
(900 seconds); a throttled sign-in is refused with the generic error, the
right password too, and audited as `user.login.throttled`. `0` turns a
limit off. The name of a local account counts per client address, so that
nobody keeps the local superadmin out from another address. Every name of
a directory account counts against one counter of the account (`jdoe` and `jdoe@corp.example.com` with a filter that
takes the user principal name), and the window slides: every attempt
starts it again. Keep `LOGIN_MAX_FAILURES` at most half the lowest lockout
threshold of the domain and of every fine-grained password policy, and
`LOGIN_FAILURE_WINDOW` longer than their lockout counter reset time. A
username with a control character, such as a NUL byte, is refused with
`Username must not contain control characters.` and audited as
`user.login.failed`.

**The client address behind a proxy.** A new setting, `TRUSTED_PROXIES`
(IP addresses or CIDR ranges, empty by default), names the reverse
proxies in front of the bundled nginx whose `X-Forwarded-For` names the
client; only the right-most address that is not one of them is believed,
and no header of any other client. Without it every client behind a
proxy, a NAT or Docker's userland proxy has one address, and 100 wrong
passwords from anyone throttle every sign-in from it, the local
superadmin's too, for `LOGIN_FAILURE_WINDOW`: set `TRUSTED_PROXIES`, or
size `LOGIN_MAX_FAILURES_PER_IP` for everyone behind the address (see
[ldap.md](ldap.md#client-addresses-behind-a-proxy)). The audit log records
the clients' addresses once it is set.
`docker compose exec -u www-data app php yii login/unthrottle <username>`
(or `--ip=<address>`, or `--all`) clears a throttle at once, audited as
`user.login.unthrottled`.

**Computer accounts no longer sign in.** The default `LDAP_USER_FILTER` is
`(&(objectCategory=person)(objectClass=user)(sAMAccountName=%s))`; the old
default, `(&(objectClass=user)(sAMAccountName=%s))`, let every computer
account sign in with its machine password, and every domain user may
create computer accounts. A computer account is refused whatever the
filter, and `ldap/sync` disables an Ansilume account whose entry is one.
An installation that sets the old filter in `.env` should add
`(objectCategory=person)`.

**A filter may name the username more than once.** A `LDAP_USER_FILTER`
with two `%s` (the account name or the user principal name) or with `%1`
(what Docker Compose leaves of an unquoted `%1$s`) answered every LDAP
sign-in with an error page (HTTP 500) and stopped `ldap/sync`. `%s` and
`%1$s` now take the username as often as they appear; any other `%`
sequence refuses every LDAP sign-in with the reason
`LDAP_USER_FILTER is invalid: …` in `ldap.login.failed`, and
`ldap/test-connection` and `GET /api/v1/admin/ldap/test` report it.

**An account stays with its directory entry.** A directory user deleted
and created again under the same name, and a user whose name differs from
an account's only by an accent (`jürgen` and `jurgen`, `strauß` and
`strauss`, which the database's collation takes for one name), signed in
to the existing account with its roles, teams and API tokens. Such a
sign-in is now refused and audited (`ldap.user.uid_mismatch`), and
`ldap/sync` disables an account whose entry was replaced. If the new entry
is the same person, clear the account's LDAP UID with
`PUT /api/v1/users/{id}` and `{"ldap_uid": ""}`: the next sign-in binds it
to the new entry. An `objectGUID` entered in its string form
(`84be745b-3356-43eb-925d-f7968b9ec0f6`) on the user form or the API is
stored in the directory's form.

**Users whose directory email Ansilume cannot store sign in.** A user whose
`mail` belongs to another account, is no valid address or is missing could
not sign in at all. A new account now gets `<username>@ldap.local`, and an
existing one keeps its address (`ldap.user.synced` records
`email_refused`).

**Every refused sign-in leaves its audit entry, with why.** A User-Agent
longer than 512 characters or a username padded past 65535 characters made
the audit log drop the entry: sign-ins, failed ones and the creation of
API tokens left no trace. The username is now trimmed and at most 255
characters long, and audit fields are cut to their columns. A local
account that the user form or the API saved with blanks around its name
(`bob ` pasted) signs in by the name with or without them, and both no
longer store such blanks. A NUL byte in
a password answered HTTP 500. `ldap.login.failed` now records Active
Directory's reason (`User bind failed (account disabled (AD data
533)).`, a locked, expired or must-change-password account, a member of
Protected Users with `52f`, and any other sub-code as `refused by Active
Directory (AD data <code>)`) instead of invalid credentials for every
refusal, a failed user search instead of a
user not found, and why an account could not be saved; it and
`user.login.failed` name the account concerned (`object_type` `user`
and its `object_id`), and a name of no account no object. The user
still sees only `Incorrect username or password.`

**One bind per sign-in, and the same time for every name.** A sign-in
bound as the user twice, so a wrong password counted twice toward the
domain's lockout, and a wrong password for a local account answered about
0.3 s slower than for any other name. Now every sign-in binds once and
checks one bcrypt hash, and while LDAP is enabled a refused sign-in of a
local account searches the directory as a directory sign-in does (without
a bind), so that it no longer answers faster; its right password still
signs in without the directory.

**Every LDAP user holds `viewer`.** Nothing changed here, but the comment
of `.env.example` said that an empty `LDAP_DEFAULT_ROLE` left a directory
user without permissions: every signed-in user holds Ansilume's default
role `viewer`. Limit who signs in with `LDAP_USER_FILTER` (a group with
`memberOf`) or `LDAP_AUTO_PROVISION=false` (see
[Who may sign in](ldap.md#who-may-sign-in)).

**Check `LDAP_ROLE_MAPPING` before the update.** Run
`docker compose exec -u www-data app php yii ldap/test-connection` after
the update: it now prints `Role mapping:`, and `INVALID` with the reason
when the value is no JSON object of group names and role names, has an
empty key or role, or has two keys that differ only by case and map to
different roles. Up to 2.18.0 such a value became an empty mapping
without a word, and every sign-in and `ldap/sync` revoked the mapped
roles of every LDAP user; now it refuses every LDAP sign-in with the
reason `LDAP_ROLE_MAPPING is invalid: …` in `ldap.login.failed`, and
`ldap/sync` stops with exit code `78` and changes nothing. Quote the value
in single quotes: an unquoted value with a blank stops the `.env` of a
source installation from loading, and Docker Compose cuts an unquoted
value at ` #`.

**Map group DNs.** A key of `LDAP_ROLE_MAPPING` may now be a group's DN,
which names exactly one group: a name key (`Ansilume Admins`) gives its
role to every group of that name, also one in another OU, so
`ldap/test-connection` and `GET /api/v1/admin/ldap/test` warn of each.
Keys compare without case for every letter (`Ä-Admins` and `ä-admins`),
and role names as Ansilume stores them (`Viewer`, `operator `). Up to
2.18.0 a mapped role spelled otherwise than stored answered the web
sign-ins of the user with an error page (HTTP 500) and stopped
`ldap/sync` at that user. A mapped role that does not exist gives no role, is logged,
and `ldap.user.roles_changed` records it as `unknown_roles`.

**A failed group search refuses the sign-in.** A sign-in whose group
search fails is refused (`Group search failed: …` in `ldap.login.failed`)
and keeps the account's roles; up to 2.18.0 the user was signed in with
the roles of no group, and an admin lost admin. The group search reads its
answer page by page, so a user in more than 1000 groups (Active
Directory's `MaxPageSize`) signs in. `POST /api/v1/admin/ldap/test` with a
password answers such a user `found: false` with the group search's
error, as a lookup without a password did already.

**Without a mapping, roles are managed in Ansilume.** With
`LDAP_ROLE_MAPPING` empty, a sign-in and `ldap/sync` no longer revoke the
roles an admin granted to an LDAP user; a new account still gets
`LDAP_DEFAULT_ROLE`. With a mapping, the directory decides the roles as
before, and the Edit User form says so.

**Groups outside the base DN and nested groups.** The new
`LDAP_GROUP_BASE_DN` names where groups are searched (default:
`LDAP_BASE_DN`). Only direct memberships count, as before; for nested
groups set `LDAP_GROUP_FILTER` to the in-chain rule
`(&(objectClass=group)(member:1.2.840.113556.1.4.1941:=%s))`. The primary
group (`Domain Users`) is never found. See
[Groups and roles](ldap.md#groups-and-roles), which also says that the
directory never sets or clears the superadmin flag.

**A key that names no group fails the test, and ldap/sync stops before
it revokes a role from most of its holders.** A group filter that matches
nothing, a key of `LDAP_ROLE_MAPPING` with a typo, and a mapped group
moved to another OU or renamed (its DN key then names no group) made
`ldap/sync` revoke the role from every LDAP user who held it, every LDAP
admin lost admin, and the run and `ldap/test-connection` said nothing
wrong. Now `ldap/test-connection` and `GET /api/v1/admin/ldap/test` look
every key up and fail with the keys that name no group
(`Role mapping: <n> group(s), <n> NOT FOUND`, exit code `1`;
`role_mapping.missing_keys` in the API's answer), and `ldap/sync` stops
without a change when it would revoke a role from more than
`LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT` (`50`) of the LDAP accounts that hold
it, at least 2: it prints
`[ldap] This sync would revoke the role "<role>" from <n> of <n> LDAP account(s), more than LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT (50%) …`,
records `ldap.sync.refused` and exits with `1`; `--force` revokes them.
A sign-in still takes the roles of a user in no mapped group, and
`ldap.user.roles_changed` now says so (`no_mapped_group`). Run
`php yii ldap/test-connection` after the update, and before moving or
renaming a mapped group add its new DN to the mapping (see
[Groups and roles](ldap.md#groups-and-roles)). A cron job of `ldap/sync`
after a deliberate change of many users' groups needs `--force` once.

**ldap/sync counts what it changed.** Its last line is now
`[ldap] Done. updated=<n> unchanged=<n> disabled=<n> re-enabled=<n> errors=<n>`:
`updated` counts only the accounts it changed, `unchanged` the others; a
script that reads the line needs the new field. `--dry-run` names each
role it would add or remove (`roles +<added> -<removed>`) and each
attribute it would change. An error while one account is saved counts as
an error and the run goes on with the next user.

**nginx follows a recreated app.** `docker compose up -d` after a change
of `.env` recreates the app container; nginx kept its old address and
answered `502 Bad Gateway` until `docker compose restart nginx`. The
nginx configuration of the images and the deploy role looks the app up
again (`resolver 127.0.0.11`). A source installation gets it with the
checkout; an installation with its own nginx configuration restarts
nginx after recreating the app.

**Accounts Active Directory disabled or let expire are disabled.** Up to
2.18.0 an account disabled in Active Directory, the usual first step of
an offboarding, stayed active in Ansilume with its sessions, remember-me
cookie, API tokens and roles, unless `LDAP_USER_FILTER` left such
accounts out; an expired account stayed active in any case. Now a
sign-in that the directory accepts for such an account is refused
(`Account disabled in the directory (userAccountControl).`,
`Account expired in the directory (accountExpires).`), and `ldap/sync`
disables it as it disables a user the directory no longer has, with that
reason: `- <username>: disabled in the directory → DISABLE (…)`. Its API
tokens are deleted. Enabled again in the directory, the account comes
back with the next `ldap/sync` or sign-in, without its tokens. Run
`php yii ldap/sync --dry-run` after the update to see which accounts the
first run disables.

**Renamed directory users keep their account.** Up to 2.18.0
`ldap/sync` looked every account up by its Ansilume username: a user
renamed in the directory was disabled, with their API tokens deleted, at
every run until they signed in again, and a new user given the freed
name was refused. Now `ldap/sync` finds the account by its LDAP UID, and
a sign-in or `ldap/sync` gives it the directory's new name (`username
{from, to}` in `ldap.user.synced`). The username and the email address
of an LDAP account that has signed in are the directory's: the Edit User
form shows them read-only, and `PUT /api/v1/users/{id}` answers `422`
(`The username of an LDAP account comes from the directory: change it
there, and the next sign-in or ldap/sync brings it here.`) for another
value. A script that renamed LDAP accounts through the API stops there.

**ldap/sync stops before it disables many accounts.** A wrong
`LDAP_BASE_DN` or `LDAP_USER_FILTER`, or a service account that lost its
read rights, made the directory find nobody, and `ldap/sync` disabled
every LDAP account, deleted their API tokens and exited with `0`. Now it
looks every account up first and stops without a change when it would
disable more than `LDAP_SYNC_MAX_MISSING_PERCENT` (`20`) of the active
LDAP accounts as missing, at least 2: it prints
`[ldap] <n> of <n> active LDAP account(s) would be disabled because the directory has no entry of them, more than LDAP_SYNC_MAX_MISSING_PERCENT (20%) allows: sync stopped, no user changed. …`,
records `ldap.sync.refused` and exits with `1`. When those users did
leave, run `php yii ldap/sync --force`. A run that disables the last
active superadmin prints `[ldap] No active superadmin is left after this
sync: …` and exits with `1`; a dry run warns before. With
`LDAP_ENABLED=false`, `ldap/sync` now exits with `78` while active LDAP
accounts exist, as they keep their sessions and API tokens and nothing
disables them (ldap.md, "Turning LDAP off"). A connection the domain
controller drops during a run is opened again once.

**LDAP settings that cannot be used stop LDAP.** Up to 2.18.0 a value of
`LDAP_ENCRYPTION` other than `starttls` and `ldaps` (`ssl`, `tls`,
`start_tls`, `LDAPS`) connected in clear text and sent every password so,
every value of `LDAP_VERIFY_PEER` but `true`, `1`, `yes` and `on` turned
certificate verification off (and `false` for every LDAP connection of the
process), `LDAP_TIMEOUT=5s` or `0` became no timeout, and `LDAP_BIND_DN`
with an empty `LDAP_BIND_PASSWORD` bound anonymously, which Active
Directory refuses, so every LDAP sign-in failed without a reason. Now such
a value, an entry of `LDAP_HOST` that is no host name, address or URI, and
an unreadable `LDAP_CA_CERT` or `LDAP_BIND_PASSWORD_FILE` stop every LDAP
connection before any password is sent: every LDAP sign-in is refused
with the setting's message as the reason of `ldap.login.failed` (such as
`LDAP_ENCRYPTION is 'ssl', not none, starttls or ldaps. No connection to the directory is opened until it is fixed.`),
`ldap/sync` exits with `78`, and `ldap/test-connection` and
`GET /api/v1/admin/ldap/test` name it. Run
`php yii ldap/test-connection` right after the update: it exits with `1`
and an `Error:` line while a setting is refused. Local accounts sign in
as before.

**A domain controller that does not answer no longer holds the web UI.**
Up to 2.18.0 `LDAP_TIMEOUT` bounded only the connect: a domain controller
that accepted the connection and never answered held every LDAP sign-in,
each with a PHP worker, until no worker was left and the web UI answered
no one, local admins included. Now `LDAP_TIMEOUT` (1 to 120 seconds)
bounds the TLS handshake, every bind and every search too (see the known
limit of TLS 1.3 in [ldap.md](ldap.md#tls-and-the-ca-of-your-directory)).
`LDAP_HOST` takes several domain controllers, separated by blanks or
commas (quote the value), and a connection tries the next when one cannot
be reached.

**TLS: LDAP_CA_CERT and the reason of a failure.** `LDAP_CA_CERT` names
the CA file of the directory, mounted into the containers (ldap.md, "TLS
and the CA of your directory"); a failed TLS connection now says why
(`certificate verify failed`, a host name the certificate does not name)
with a hint, where it said only `Can't contact LDAP server`. A user bind
that the connection broke or timed out is recorded as
`User bind failed before the directory judged the password: …`, no longer
as a wrong password. `LDAP_BIND_PASSWORD_FILE` reads the service
account's password from a file, such as a Docker secret.

**Checking the directory: test-connection and the API.**
`ldap/test-connection` and `GET /api/v1/admin/ldap/test` read
`LDAP_BASE_DN` (and `LDAP_GROUP_BASE_DN`) now: a base DN that does not
exist, or that the service account may not read, fails them
(`Base DN search: FAILED`, `Reading LDAP_BASE_DN failed: …`, exit code
`1`), where they said `OK`. They show the port, the URIs, whether the
certificate is checked, the CA file and the timeout, and warn of plain
LDAP, of an unchecked certificate and of a missing service account. The
connection of the API's answer has the new fields `port`, `uri`,
`verify_peer`, `ca_cert`, `timeout`, `base_dn_search` and `warnings`.
`GET` and `POST /api/v1/admin/ldap/test` answered `404` to every request
in every release up to 2.18.0; they now answer as documented, to admins
only.

**Deactivating a user ends their sessions and API tokens.** This holds
for local accounts too. Up to 2.18.0 **Deactivate**, the Edit User form
and `PUT /api/v1/users/{id}` with a `status` other than 10 kept the
account's API tokens and its `auth_key`: activated again, the user's old
browser sessions, remember-me cookies (30 days) and API tokens worked
again. Now deactivating gives the account a new `auth_key` and deletes
its API tokens (`tokens_revoked` in the audit entry); activating it again
brings neither back, and the user creates new tokens.

**A source installation reads `.env` as PHP does.** On a git checkout
(`docker-compose.yml`) the app container's entrypoint read `.env` with the
shell (`. /var/www/.env`) to find the database: the documented Active
Directory settings, such as `LDAP_USER_FILTER=(&(objectClass=user)…)`,
stopped it with `Syntax error: "(" unexpected`, and the container
restarted without end; a JSON value such as `LDAP_ROLE_MAPPING` lost its
quotes, so the web UI ran with no mapping while the console read it
right. The entrypoint now reads the database settings with phpdotenv, as
the app does, and says which file it cannot read. phpdotenv refuses an
unquoted value with a blank (`LDAP_BIND_DN=CN=svc ansilume,…`): quote
such values in single quotes, as [ldap.md](ldap.md#configuration) shows.
The prebuilt images read `.env` through Compose and are not affected.

**LDAP accounts in the user form and the API.** **New User** creates an
LDAP account without a password and refuses one (up to 2.18.0 it
required one and dropped it). While `LDAP_ROLE_MAPPING` maps a group, the
Edit User form shows the Role of an LDAP account disabled and
`PUT /api/v1/users/{id}` answers `422` for a role the account does not
have, as the next sign-in replaced it; a script that set roles of LDAP
accounts through the API stops there. An LDAP UID that another account
has answers `422` (`This LDAP UID belongs to another account.`) instead
of `500`, and one that is no `objectGUID` while `LDAP_ATTR_UID` is
`objectGUID` answers `422` (`The LDAP UID is no objectGUID: …`).
`user.updated` records a change of the LDAP UID, the DN, the username or
the email address as `identity: {<field>: {from, to}}`. A `username`,
`email`, `password`, `auth_source`, `ldap_dn` or `ldap_uid` that is no
string, and a `username` or `password` of `POST /api/v1/admin/ldap/test`
that is no string, answer `422` (`username must be a string.`) where they
answered `500`.

**Finding users.** The users list searches username and email address on
every page, with a filter by source; `GET /api/v1/users` takes `q` and
`auth_source`. The old filter box, which hid rows of the page shown
only, is gone.

**What the audit log and the diagnostics say.** The `ldap.user.*` entries
of `ldap/sync` name no user as the actor (`user_id` empty) and carry
`via: sync`; those of a sign-in name the user and carry `via: sign-in`.
Up to 2.18.0 `ldap/sync` entries named the user they concerned, so the
audit log listed a deactivation as the deactivated user's own act. A
report that reads `user_id` of these entries reads `object_id` instead.
`ldap.test.performed` records what the user's bind gave (`user_bind`) and
why a test failed (`error`). A test of `POST /api/v1/admin/ldap/test`
with a password counts toward the lockout of the account in Active
Directory, as a sign-in does, and so against the sign-in throttle of the
account: while it is throttled the test sends no bind and answers
`The sign-ins of the directory account are throttled.` `ldap/test-user` and the API's
`default_roles` name the role every signed-in user holds (`viewer`).
**Forgot password?** tells directory users, while LDAP is enabled, to
reset their password in the directory. The OpenLDAP example of
`LDAP_GROUP_FILTER` in `.env.example` named `posixGroup`, which lists its
members by `memberUid` and never matched; it names `groupOfNames` now.

**The deploy role sets LDAP and the sign-in throttle.** Up to 2.18.0 the
role had no variable for any `LDAP_*` or `LOGIN_*` setting nor for the
CA of the directory, and it writes `.env` anew on every run: a setting
added to `.env` by hand was gone after the next run, and LDAP with it. It
now has one variable for each (`ansilume_ldap_enabled`,
`ansilume_ldap_host`, … `ansilume_login_max_failures`, with Ansilume's
defaults and LDAP off), `ansilume_ldap_ca_cert_file`, a CA file on the
controller that it copies, mounts at `/etc/ssl/ldap/ca.pem` and names in
`LDAP_CA_CERT`, and `ansilume_extra_env` for any other setting of `.env`
(list in [deployment.md](deployment.md#ldap-and-sign-in-settings)). It
refuses, before it changes anything, a value `.env` cannot hold (a single
quote, a line break, a backslash at the end), a key of
`ansilume_extra_env` it writes itself and both of a pair, naming the
variables only, and writes `.env` without showing its difference.
**Who must act:** a role installation whose `.env` holds settings added
by hand: move them into the role's variables (the bind password into
Ansible Vault) before the next run, which writes `.env` without them.

**The quickstart's update keeps the override.** `bin/quickstart --update`
of an installation made from source named only
`docker-compose.prebuilt.yml`, so the containers it recreated lost the
mounts of a `docker-compose.override.yml` beside it, such as the CA of
`LDAP_CA_CERT` or `OUTBOUND_CA_BUNDLE`: every LDAP sign-in over TLS failed
after an update. It now names the first of `compose.override.yml`,
`compose.override.yaml`, `docker-compose.override.yml` and
`docker-compose.override.yaml` it finds. Commands you run by hand there
still need `-f docker-compose.prebuilt.yml -f docker-compose.override.yml`;
[ldap.md](ldap.md#tls-and-the-ca-of-your-directory) shows where the mount
goes for each kind of installation and how to get the CA, whose root the
command it showed up to 2.18.0 (`openssl s_client -showcerts`) never
printed.

**When ldap/sync last succeeded.** A migration
(`m000100_000000_create_ldap_sync_status`) adds the table
`ldap_sync_status`, where every `ldap/sync` with LDAP enabled that is no
dry run records its time and exit code. `bin/diagnose` shows the last
success under **LDAP Sync** and warns when none succeeded, it is more than
25 hours old or the last run failed; `/metrics` gives
`ansilume_ldap_sync_last_success_timestamp`,
`ansilume_ldap_sync_last_run_timestamp` and
`ansilume_ldap_sync_last_exit_code` while LDAP is enabled, and
`GET /api/v1/admin/ldap/test` gives them as `sync`. Up to 2.18.0
nothing showed whether the sync that offboarding depends on still ran,
and the crontab entry of ldap.md wrote its output to a log, so a failing
sync alerted no one. **Who must act:** replace that entry with the script
of [ldap.md](ldap.md#console-commands), which mails the output of a
failed run, and alert on
`time() - ansilume_ldap_sync_last_success_timestamp > 90000`. The first
`bin/diagnose` after the update warns `No ldap/sync has succeeded yet` until
the next run.

**Going back.** One schema change: the table `ldap_sync_status`, which
2.18.0 does not read; leave it, as a later update keeps it. 2.18.0 ignores
the `LOGIN_*`
settings and accepts the sign-ins listed above again; accounts that
`ldap/sync` disabled because their entry was replaced or is a computer
stay inactive, and the email addresses of `@ldap.local` stay. 2.18.0
reads neither `LDAP_GROUP_BASE_DN` nor a DN key of `LDAP_ROLE_MAPPING`,
which maps no group there: with DN keys, every sign-in and `ldap/sync`
of 2.18.0 revoke the mapped roles. Before going back, write the mapping
with group names (`{"Ansilume Admins":"admin"}`), and remove
`LDAP_GROUP_BASE_DN` or move it into `LDAP_BASE_DN`. A role granted to an
LDAP user in Ansilume without a mapping is revoked at their next sign-in
on 2.18.0.
2.18.0 ignores `LDAP_SYNC_MAX_MISSING_PERCENT` and `--force` (an unknown
option stops `ldap/sync`: remove it from cron), and its `ldap/sync`
re-activates an account this release disabled because Active Directory
disabled it or let it expire, as long as its user search finds the entry:
before going back, add `(!(userAccountControl:1.2.840.113556.1.4.803:=2))`
to `LDAP_USER_FILTER`. 2.18.0 ignores `LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT`
too, and its `ldap/test-connection` does not look the keys of
`LDAP_ROLE_MAPPING` up: run this release's `ldap/test-connection` before
going back. An account renamed in the directory keeps its new
username; 2.18.0 finds it by that name. 2.18.0 ignores `LDAP_CA_CERT` and
`LDAP_BIND_PASSWORD_FILE` (set `LDAPTLS_CACERT` and `LDAP_BIND_PASSWORD`
before going back), reads `LDAP_HOST` as one host, and takes a misspelled
`LDAP_ENCRYPTION` or `LDAP_VERIFY_PEER` as clear text or no verification
again: check both are spelled as ldap.md says.
2.18.0 takes a role of an LDAP account again while the directory manages
its roles (the next sign-in replaces it), answers `500` to an LDAP UID of
another account and to a list where text belongs, ignores `q` and
`auth_source` of `GET /api/v1/users`, and writes the entries of
`ldap/sync` as the user's own again; entries this release wrote keep
`via`. Its entrypoint of a source installation reads `.env` with the
shell again: before going back, make sure no value of `.env` holds `(`,
`)`, `&`, `|` or a blank unquoted, or the app container does not start.

The deploy role of 2.18.0 has none of the LDAP and sign-in variables:
its next run writes `.env` without them, so LDAP is off until you add
its settings to `.env` by hand after every run, and it no longer mounts
`docker/ldap/ca.pem`. Its quickstart recreates a
source installation without the override again: run
`docker compose -f docker-compose.prebuilt.yml -f docker-compose.override.yml up -d`
after its update.

## After updating from 2.18.0 or older: the queue runs on yii2-queue 3

**The queue runs on yii2-queue 3.0.** The project syncs and lint runs of
the queue-worker and the notification deliveries of the
notification-worker run on yiisoft/yii2-queue 3.0.2 instead of 2.3.9.
The compose files, the services and the settings stay as they are. The
messages in Redis keep their keys and their format (`<ttr>;<job>`): what
2.18.0 queued before the update runs after it, a delivery delayed for a
retry at its time, and what the new release queues runs after going back
to 2.18.0. Nothing needs to be drained before the update.

**A job whose worker stopped still runs again.** yii2-queue 3.0 brings
back the change of 2.3.8 that dropped such a job without running it (see
[After updating from 2.16.4 or older](#after-updating-from-2164-or-older-composer-211-dependency-fixes-queue-jobs-of-a-worker-that-stopped)).
Ansilume's jobs now tell the queue to run them again: a project sync or a
lint run whose worker stopped while it ran it (a restart, an update, the
kernel's OOM killer) runs again once its time limit has passed since a
worker took it, 3600 seconds, and a notification delivery after 120
seconds, as in 2.18.0. A job that failed does not run again, as before.

**Source installations.** The steps of
[Manual update — source](#manual-update--source-git) recreate every
container, whose start installs the new packages. Whoever runs
`composer install` in a running stack instead restarts the two processes
that keep the queue's code loaded, so that they run the new code:
`docker compose restart queue-worker notification-worker`. Until then a
worker still runs 2.3.9, which reads the messages of either release.

**Other packages.** yiisoft/yii2-symfonymailer 5.0.0 sends the mails, on
Symfony Mailer 7.4 as before; the release requires yiisoft/yii2 2.0.55 and
yiisoft/yii2-redis 2.1.3, which 2.18.0 ran already. The development stack
gets yiisoft/yii2-debug 2.1.29 and yiisoft/yii2-gii 2.3.0. Nothing to do.

**Without `SMTP_HOST` mail goes to files.** With `SMTP_HOST` empty
or unset (the deploy role writes `SMTP_HOST=` when `ansilume_smtp_host` is
empty), the mailer failed when it was created, with `Transport
configuration array must contain either "dsn", or "scheme" and "host"
keys.`: a password reset logged that error and sent nothing, and an email
notification failed after its retries. Each mail is now written as a file
to `runtime/mail` inside the container that sends it (the app for
password resets, the notification-worker for email notifications, which
count as delivered), as the configuration always meant. To send mail, set
`SMTP_HOST` (see [installation.md](installation.md)).

**Going back.** Nothing to do for the queue: it changes no schema and no
setting, and 2.18.0 runs the messages the new release queued (see
[Rollback](#rollback)).

## After updating from 2.18.0 or older: a two-factor code signs in once

**Each TOTP code is accepted once.** Up to 2.18.0 a code of the
authenticator app was accepted again for as long as it was current, so a
code read over someone's shoulder or relayed by a phishing proxy signed
in a second time. Ansilume now keeps, for each account, the time step of
the last code it accepted (the column `user.totp_last_used_step`, which
the migration `m000099_000000_add_user_totp_last_used_step` adds) and
takes a code only for a later step, as RFC 6238 section 5.2 requires: on
the sign-in, when two-factor authentication is disabled, and for the code
that confirms its setup, which therefore does not sign in afterwards. One
conditional write takes the code, so two requests with the same code
never both pass. A used code gets the error of a wrong one (`Invalid
code. N attempts remaining.`) and counts toward the lockout (5 attempts,
5 minutes). Disabling two-factor authentication forgets the step.

**What users notice.** Whoever signs in twice within the same 30 seconds,
or disables two-factor authentication right after signing in, waits for
the next code of the app. Nothing else changes, and no setting turns it
off.

**Recovery codes are taken with one conditional write too.** They were
single-use already, but two sign-ins with the same recovery code at the
same moment could both pass, and two with different codes could bring the
first one back. Two confirmations of one setup at the same moment enable
it once: the second shows no recovery codes and says `Two-factor
authentication is already enabled.`

**Going back.** 2.18.0 ignores the new column, which stays, and accepts a
code again while it is current.

## After updating from 2.17.2 or older: MariaDB 12.3

**The bundled database runs MariaDB 12.3.** The db service of
`docker-compose.prebuilt.yml`, of `docker-compose.yml` and of the deploy
role (`ansilume_db_image`) runs `mariadb:12.3` instead of `mariadb:10.11`.
MariaDB 10.11 gets community support until 2028-02-16; 12.3 is a long-term
support line, released on 2026-05-28, with community support until
2029-06-12 (see the
[maintenance policy](https://mariadb.org/about/#maintenance-policy)). The
tag names the line, so every pull brings its newest release, 12.3.4 now.
The move upgrades the data directory, which MariaDB 10.11 cannot use
again: only a backup made before the update goes back to 10.11.

**Back up first.** Run the backup of [Before you update](#before-you-update)
in the install directory (in an installation the quickstart made from
source, add `-f docker-compose.prebuilt.yml` after `docker compose`), and
keep the file outside that directory:

```bash
(umask 077 && docker compose exec -T db sh -c 'mariadb-dump --single-transaction -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' > backup.sql)
```

Up to 2.17.2 these notes gave the command without `umask 077` and
`--single-transaction`: under the usual umask 022 it wrote a file that
every user of the host can read. Make the files it wrote, by hand or
from a script that copied it, readable by their owner only
(`chmod 600 backup.sql`), and change such scripts to the command above.

The quickstart's update (`--update`, or **[2] Update**) now backs up the
database by itself when the line of the running database differs from
the line of the image the new compose file names, before it pulls any
image: into the install directory, as
`backup-mariadb-10.11-before-12.3-<date>-<time>.sql`, readable by its
owner only, and it checks that the dump ends with `-- Dump completed`.
The dump is written as `backup-mariadb-….sql.partial`, readable by its
owner only from its first byte, and gets its name only once it ends so;
an update interrupted meanwhile (Ctrl-C) removes the partial file. Before
it dumps, the quickstart checks that the install directory has room for
the database, a tenth more and 1024 MB for the running stack.
When the backup fails, comes out empty or ends early, or the room is
short, the update stops with
`Backing up the database failed (<reason>), so the update stops before any container is replaced`
and exit code 1, the reason
`too little free space: <directory> has <n> MB free, and the dump needs about <n> MB, …`
among them: the old containers keep running, and the quickstart
prints the command that backs up by hand, readable by its owner only
(`(umask 077 && docker compose … exec -T db sh -c 'mariadb-dump --single-transaction …' > backup-mariadb-….sql)`),
and the one that finishes the update.

A database whose container is stopped (exited, or restarting after each
crash) is started only when the line moves or cannot be told without it:
the quickstart reads the line of the data in the volume `db_data`, as for
a database without a container below, else the line of the container's
image. Of the new line already, the update goes on without starting it;
of a newer line, it stops as for an older line below. Otherwise the
container is started on the image it has and backed up once it is
healthy, within 120 seconds; one that does not start stops the update with
`The stopped bundled database (service db) did not start on the image it has (<reason>), so it cannot be backed up and the update stops before any image is pulled`.
A database that runs an older line on data of the new line already, such
as 10.11 between its restarts on data that 12.3 upgraded, is not backed
up: that dump would be no way back. Only the container of the service
counts: the containers that `docker compose run db` leaves behind are no
database, and the quickstart never starts them.
A database without a container, as after `docker compose down`, cannot
be dumped. The quickstart then reads the line of the data in the volume
`db_data` (through an image that is already on the host, without a pull)
and goes on only when there is no such volume or its data is of the new
line already; otherwise it stops with
`The bundled database (service db) has no container, so it cannot be backed up before MariaDB 12.3 upgrades its data directory of MariaDB 10.11, and the update stops before any image is pulled`
and prints the command that starts the database with the compose file it
ran with (`docker compose up -d db`, with the installation's `-f`): run
it, then the update again. When the image of the new compose file names
no line in its tag (`mariadb:lts`, a digest alone), the quickstart cannot
tell a move: it warns `Could not tell whether the update moves the bundled MariaDB to another line`
and goes on without a backup, for a database without a container and for
a stopped one, which it does not start then. A compose file that names an older line than
the one of the data, such as `mariadb:10.11` on the data of 12.3, stops
the update before any dump or pull with
`The data of the bundled database is of MariaDB 12.3, and the new compose file names the older line 10.11, which cannot start on data that a newer line upgraded, so the update stops before any image is pulled`.
On these three stops the quickstart puts back the compose file the stack
ran with: a prebuilt installation gets back its copy from before the
download, a checkout the commit from before the update (`git reset --keep`).
A backup that fails or does not fit, and one interrupted with Ctrl-C, keep
the new compose file, and a checkout its new commit: back up by hand, then
finish the update with `docker compose pull` and `docker compose up -d`
(with the installation's `-f`), as the quickstart prints after a failed
backup. A plain `docker compose up -d` before the backup starts MariaDB
12.3 on the data without one.

The quickstart that the commands of
[Quickstart update](#quickstart-update-recommended) download is the new
one; a `./bin/quickstart --update` of a checkout of 2.17.2 or older runs
the old script, which backs up nothing: take the backup by hand first. An
external database is not backed up.

**The first start upgrades the data directory.** `MARIADB_AUTO_UPGRADE=1`
(see
[After updating from 2.17.0 or older](#after-updating-from-2170-or-older-the-databases-health-check-and-backup))
makes the first start of 12.3 back up the system tables into the data
directory and run `mariadb-upgrade` on them; `docker compose logs db`
shows:

```
[Note] [Entrypoint]: MariaDB upgrade information missing, assuming required
[Note] [Entrypoint]: Backing up system database to system_mysql_backup_unknown_version.sql.zst
[Note] [Entrypoint]: Starting mariadb-upgrade
The --upgrade-system-tables option was used, user tables won't be touched.
[Note] [Entrypoint]: Finished mariadb-upgrade
```

The tables, their rows and the users stay as they were, and the app logs
in as before. On the hosts of the tests the database reported healthy 33
to 47 seconds after its first start (the app waits for it); a data
directory that 10.11.2 created also logs
`[Note] [Entrypoint]: Creating healthcheck users`.

**Every table in utf8mb4_unicode_ci.** Twelve tables of Ansilume and the
`migration` table were created without a collation of their own and took
their database's default: `utf8mb4_unicode_ci` with the `my.cnf` that
`docker-compose.yml` and the deploy role mount, like the other 26 tables,
but `utf8mb4_general_ci` where `docker-compose.prebuilt.yml` started
MariaDB 10.11 without one, as in the quickstart's installations, and
where MariaDB could not read the deploy role's `my.cnf` (see **Who must
act**),
`utf8mb4_uca1400_ai_ci` on a MariaDB 12.3 without it and
`utf8mb4_0900_ai_ci` on MySQL 8. A comparison of their strings with those
of the other tables fails there with `Illegal mix of collations`, and an
update of MariaDB keeps the collations of the tables. The migration
`m000098_000000_unify_collation` converts the database's default and every
table with another collation, of its own or of a column, to
`utf8mb4_unicode_ci`; a table in `utf8mb4_unicode_ci` throughout stays as
it is. The app container's log (`docker compose logs app`) names each
table before and after, for example:

```
    > Database ansilume: default utf8mb4_general_ci changed to utf8mb4_unicode_ci.
    > Converting table job_task (utf8mb4_general_ci) to utf8mb4_unicode_ci ...
    > Converted table job_task in 0.1 s.
```

An installation of `docker-compose.yml`, or of the deploy role whose
database read its `my.cnf`, has every table in `utf8mb4_unicode_ci`
already and logs only the host of the host summaries (see below):

```
    > Converting table job_host_summary (utf8mb4_unicode_ci): column host to utf8mb4_bin (compared exactly), the rest to utf8mb4_unicode_ci ...
    > Converted table job_host_summary in 0.1 s.
```

A database that has nothing left to convert logs
`Every table is utf8mb4_unicode_ci already.` instead. In the tests of this
move, with 300,000 rows in `job_task` and 10,000 in `job_host_summary`, the
migration took under 2 seconds; a table that MariaDB has to copy took about
2 seconds per 300,000 rows there, so a large database can take minutes,
during which the app waits.

**Host names compare exactly.** Ansible host names are case-sensitive,
but the host of a job's host summary (`job_host_summary.host`) compared
them case- and accent-insensitively: a job's host summaries of `Web01` and
`web01`, or of `café` and `cafe`, were one row with the counts of both and
the name of one of them, so a failure on one host was shown on the other.
The migration gives that column the collation `utf8mb4_bin`, which
compares host names byte by byte, on every installation; each host gets
its own host summary from now on. Host summaries that were merged before
the update stay as they are, and the analytics count `Web01` and `web01`
as two hosts from now on.

The collations count other strings as equal: `ß` and `ss` are one value
under `utf8mb4_unicode_ci`, two under `utf8mb4_general_ci`. Before it
converts anything, the migration checks every unique key with a string
column of the tables it converts. The host summaries of `straße` and
`strasse`, the case the tests of this move found, no longer stop it, as
their hosts now compare exactly; the other unique keys of these tables
hold IDs and names that Ansilume writes, so the stop is unlikely. Where
rows would become equal, it converts nothing and the app container stops
with `[entrypoint] ERROR: database migrations failed`, after a line that
names the table, the key and the query that finds the rows with their
primary keys:
`Table … cannot be converted to utf8mb4_unicode_ci: … value(s) of its unique key … belong to more than one row under that collation, …`.
See
[The app does not start: a table cannot be converted to the collation of the others](troubleshooting.md#the-app-does-not-start-a-table-cannot-be-converted-to-the-collation-of-the-others).

**The server options.** The bundled database now runs with the same
options in every form: `docker/mysql/my.cnf`, which `docker-compose.yml`
mounts, the `my.cnf` the deploy role writes, and the flags of the db
service of `docker-compose.prebuilt.yml` (`command:`), which mounts no
file:

- `character-set-server=utf8mb4` and
  `collation-server=utf8mb4_unicode_ci`, so that the database and every new
  table get `utf8mb4_unicode_ci`;
- `character-set-collations=utf8mb4=utf8mb4_unicode_ci`, as the app's
  connections (`SET NAMES utf8mb4`) take their collation from it, not from
  `collation-server`: `utf8mb4_uca1400_ai_ci` on 12.3 otherwise;
- `innodb_snapshot_isolation=OFF`. MariaDB turns it on by default since
  11.6.2: a transaction that read a row which another one changed before it
  writes the row then fails with
  `Record has changed since last read in table '…'` (error 1020) and is
  rolled back, where 10.11 writes the newest row. Ansilume's transactions
  are written for the newest row: with it on, two runners that ask for a
  job at the same moment, or a job template deleted while its schedule
  runs, could fail with a server error. The app also turns it off for each
  of its database connections, on every server
  (`SET SESSION innodb_snapshot_isolation=OFF`, which needs no privilege; a
  server that does not know the variable, MySQL or MariaDB 10.11.7 and
  older, answers it with error 1193, and the connection goes on as it
  is), and the claim of a job and the delete of a job template work with
  it on too.

`character-set-collations` is new in MariaDB 11.2, and
`innodb_snapshot_isolation` came with 10.11.8, off by default up to
11.6.1. Both carry the prefix `loose-` (`--loose-` for the flags), so
that a MariaDB without them starts with a warning: 10.11.20 logs
`mariadbd: unknown variable 'loose-character-set-collations=utf8mb4=utf8mb4_unicode_ci'`,
10.11.4 (like every release up to 10.11.7) that and the same for the
snapshot option: `loose-innodb_snapshot_isolation=OFF` with the `my.cnf`
of `docker-compose.yml` and the deploy role,
`loose-innodb-snapshot-isolation=OFF` with the flags of
`docker-compose.prebuilt.yml`.
`innodb_file_per_table` is gone from `my.cnf`: 12.3 warns that it is
deprecated, and it is the default.

**Scripts that call `mysqldump`, `mysql` or `mysqladmin` break.** The
images of MariaDB 12.3 have only `mariadb-dump`, `mariadb` and
`mariadb-admin`: the old names end with `sh: 1: mysqldump: not found`
(exit code 127), and a backup written with `> backup.sql` is empty. Change
such scripts and cron entries before the update to the backup of
[Before you update](#before-you-update), which writes the file readable by
its owner only; on 10.11 both names work.

**Who must act:**

- **Prebuilt images:** the quickstart's update and the manual update
  download the new compose file, which brings the image. This holds for
  an installation the quickstart made from source too: it runs
  `docker-compose.prebuilt.yml`. Back up first (the quickstart's update
  does it).
- **Source installations** started from `docker-compose.yml`: back up,
  then steps 2 and 3 of
  [Manual update — source (git)](#manual-update--source-git) pull
  `mariadb:12.3` and start it on `db_data`.
- **The deploy role** takes the image from `ansilume_db_image`,
  `mariadb:12.3` now, and writes the new `my.cnf`. An inventory that sets
  `ansilume_db_image`, to `mariadb:10.11` as the role's default was or to
  a copy in a registry of your own, keeps that image: back up, then set it
  to `mariadb:12.3`, or a copy of it, or remove the setting. Up to 2.17.2
  the role wrote `my.cnf` with mode 0640, for its system user and group,
  while MariaDB reads it as the user `mysql` (ID 999) of its container:
  unless that user or that group had the ID 999, MariaDB skipped the file
  without a word and ran with its own defaults, `utf8mb4_general_ci` for
  the database and 151 connections instead of 200 on 10.11.20. The role
  now writes it with mode 0644 (it holds no secret) and restarts the
  stack, and the migration converts the tables that took
  `utf8mb4_general_ci`. To see whether your database read it, run
  `docker exec <ansilume_compose_project>_db sh -c 'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" -N -e "SELECT @@max_connections"'`
  before the update: 151 means it did not.
- **An external database** (`DB_HOST` names no bundled `db`, and
  `COMPOSE_PROFILES` leaves out `internal-db`, or the deploy role with
  `ansilume_db_local: false`) is not changed by the update; only the
  migration runs on it. The app turns snapshot isolation off for its own
  connections on every server that knows the variable, so nothing needs
  to change on the server.

After the update, check the release and the health of the database (the
deploy role names the container `<ansilume_compose_project>_db`):

```bash
docker compose exec db mariadb --version    # mariadb from 12.3.4-MariaDB, or newer
docker inspect -f '{{.State.Health.Status}}' ansilume_db    # healthy
```

The diagnostics script says it too, under **Image Versions**:
`MariaDB 12.3.4 (service db): 12.3.4 or newer, with the security fixes of its line`.
A database still on 10.11 makes it warn
`MariaDB 10.11.20 of the bundled database is of the line 10.11, older than 12.3`,
with the command that backs it up first, which the **Diagnosis Summary**
repeats.

**Going back.** Keep MariaDB 12.3 when you go back: keep the compose file
of this release and pin the images of 2.17.2
(`ANSILUME_IMAGE_TAG=2.17.2`, see [Rollback](#rollback)). The database
stays on 12.3 with the options of this release, and the migration needs
no revert: 2.17.2 runs on tables in `utf8mb4_unicode_ci`, as the
development stack always had them. An installation the
quickstart made from source keeps its checkout of this release, which holds
that compose file, sets the pin in `.env` and starts with
`docker compose -f docker-compose.prebuilt.yml up -d`. With the deploy
role, run the role of this release with `ansilume_version: "v2.17.2"`: the
role you run keeps MariaDB 12.3 and its `my.cnf`. A source installation
started from `docker-compose.yml` builds its images from the checkout and
has none to pin: it checks out the code of 2.17.2 and keeps the compose
file and the `my.cnf` of this release, which `git checkout main` takes
back before the next update:

```bash
git checkout v2.17.2
git checkout main -- docker-compose.yml docker/mysql/my.cnf
docker compose up -d --build
```

A compose file of 2.17.2 or older (one downloaded again,
`git checkout v2.17.2` alone, the deploy role of 2.17.2), or the image
alone set back to `mariadb:10.11`, starts MariaDB 10.11 on the upgraded
volume `db_data`. It fails its own `mariadb-upgrade` and exits, and again
after each restart; `docker compose logs db` shows:

```
[ERROR] InnoDB: The change buffer is corrupted or has been removed on upgrade to MariaDB 11.0 or later
ERROR 1805 (HY000) at line 853: Column count of mysql.proc is wrong. Expected 21, found 22. The table is probably corrupted
FATAL ERROR: Upgrade failed
```

`docker compose up -d` fails with exit code 1. With `docker-compose.yml`
it fails after ten seconds to a minute or more with
`dependency failed to start: container ansilume_db is unhealthy`: Adminer
(profile `internal-db`, which `.env` turns on) needs the database, and
none of the services that wait for the database or for the app is started
(`not started: condition "service_healthy" of service "db" not met`).
With `docker-compose.prebuilt.yml`, whose services start without the
database (`required: false`), it warns
`optional dependency "db" failed to start: container ansilume_db is unhealthy`,
starts the app and the workers, and fails once the app gives up waiting
for the database (`[entrypoint] ERROR: database not reachable after 60s`
in `docker compose logs app`), after one to four minutes in the tests,
with `dependency failed to start: container ansilume_app is unhealthy`:
nginx needs a healthy app. With the deploy role, whose services need the
database (`condition: service_healthy`), starting the stack fails as with
`docker-compose.yml`, with
`dependency failed to start: container ansilume_db is unhealthy`, and the
app does not start. Check `docker compose ps` and
`docker compose logs db`.

Starting MariaDB 12.3 again on the volume repairs it: its log says
`MariaDB upgrade not required`, and the data is intact. A compose file of
2.17.0 or older, without `MARIADB_AUTO_UPGRADE`, starts 10.11 on the
upgraded data without the upgrade and reports it healthy, after
`[ERROR] InnoDB: The change buffer is corrupted or has been removed on upgrade to MariaDB 11.0 or later`:
MariaDB does not support such a downgrade; do not run it.

**Back to MariaDB 10.11 only from a backup.** The backup made before the
update goes back, and so does one made on 12.3 right before you go back,
which loses nothing: MariaDB 10.11 reads both. Set the image back to
`mariadb:10.11` (the compose file of the release you go back to, or
`ansilume_db_image`), then, in the install directory, stop the stack,
remove the database's container and volume, start the empty database,
restore the backup and start the rest
(`docker volume ls --filter name=db_data` names the volume when the
project is not called `ansilume`):

```bash
docker compose stop
docker compose rm -sf db
docker volume rm ansilume_db_data
docker compose up -d --wait db
docker compose exec -T db sh -c 'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' < backup.sql
docker compose up -d
```

In an installation the quickstart made from source, which runs
`docker-compose.prebuilt.yml` and whose `.env` names no compose file, add
`-f docker-compose.prebuilt.yml` to each `docker compose` command: there a
plain `docker compose up -d` builds and starts the development stack of
`docker-compose.yml` in place of your containers.

```bash
docker compose -f docker-compose.prebuilt.yml stop
docker compose -f docker-compose.prebuilt.yml rm -sf db
docker volume rm ansilume_db_data
docker compose -f docker-compose.prebuilt.yml up -d --wait db
docker compose -f docker-compose.prebuilt.yml exec -T db sh -c 'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' < backup.sql
docker compose -f docker-compose.prebuilt.yml up -d
```

See also
[The database does not start after going back: "FATAL ERROR: Upgrade failed"](troubleshooting.md#the-database-does-not-start-after-going-back-fatal-error-upgrade-failed).

## After updating from 2.17.1 or older: Redis 8.12

**Redis 8.12.** The bundled Redis of `docker-compose.prebuilt.yml`, of
`docker-compose.yml` and of the deploy role (`ansilume_redis_image`) runs
`redis:8.12-alpine` instead of `redis:8.10-alpine`. 8.10 is a standard
release of Redis, which gets security and critical fixes for six months
after the next line comes out: 8.12 came out on 2026-11-22, so the fixes
of 8.10 are expected to end around 2027-05-22. 8.12.2 carries the
security fixes of 2026-12-08. Its image runs on the same Alpine 3.23,
which gets fixes until 2027-11-01, loads the same modules, is under the
same licenses and takes about as much memory when idle (23 MB); it is
about 3 MB larger to download. 8.12 removes no command and no setting
that Ansilume uses: its sessions, cache, queue and health checks work on
it as on 8.10.

**Nobody is signed out.** Redis 8.10 saves its data into the volume
`redis_data` when its container stops, and Redis 8.12 loads it at its
start: the sessions, the cache and the queue of project syncs stay. Its
log shows the release that wrote them, such as
`Loading RDB produced by version 8.10.5`. Requests that reach Redis while
its container is replaced, a few seconds, fail, as at every update.

**Who must act:**

- **Prebuilt images:** the quickstart's update and the manual update
  download the new compose file, which brings the image. This holds for
  an installation the quickstart made from source too: it runs
  `docker-compose.prebuilt.yml`.
- **Source installations** started from `docker-compose.yml`: steps 2
  and 3 of [Manual update — source (git)](#manual-update--source-git) pull
  `redis:8.12-alpine` and start it on `redis_data`.
- **The deploy role** takes the image from `ansilume_redis_image`,
  `redis:8.12-alpine` now. An inventory that sets `ansilume_redis_image`,
  to `redis:8.10-alpine` as the role's default was or to a copy in a
  registry of your own, keeps that image: set it to `redis:8.12-alpine`,
  or a copy of it, or remove the setting.
- **An external Redis** (`REDIS_HOST` names a Redis of your own) is not
  changed by the update. The redis container of
  `docker-compose.prebuilt.yml` and `docker-compose.yml` still starts, on
  Redis 8.12, and holds nothing; the deploy role with
  `ansilume_redis_local: false` runs none.

After the update, check the release of Redis (the deploy role names the
container `<ansilume_compose_project>_redis`):

```bash
docker exec ansilume_redis redis-server --version    # Redis server v=8.12.2 or later
```

**Going back.** Redis 8.10 cannot load what Redis 8.12 wrote: 8.12 writes
the RDB format 17, 8.10 reads up to 15. Keep Redis 8.12 when you go back:
keep the compose file of this release and pin the images of 2.17.1
(`ANSILUME_IMAGE_TAG=2.17.1`, see [Rollback](#rollback)): 2.17.1 runs on
Redis 8.12 too, and Redis keeps its data. An installation the quickstart
made from source keeps its checkout of this release, which holds that
compose file, sets the pin in `.env` and starts with
`docker compose -f docker-compose.prebuilt.yml up -d`. With the deploy
role, run the role of this release with `ansilume_version: "v2.17.1"`:
the role you run keeps Redis 8.12. A source installation started from
`docker-compose.yml` builds its images from the checkout and has none to
pin: it checks out the code of 2.17.1 and keeps the compose file and the
`my.cnf` of this release, which `git checkout main` takes back before the
next update:

```bash
git checkout v2.17.1
git checkout main -- docker-compose.yml docker/mysql/my.cnf
docker compose up -d --build
```

Since the update after 2.17.2, the compose file of `main` runs MariaDB
12.3, and its `my.cnf` turns off the snapshot isolation of 12.3, which
the code of 2.17.2 and older needs off: take both files, never the
compose file alone. While the database still runs MariaDB 10.11
(`docker compose exec db mariadb --version`), back it up first, as
[After updating from 2.17.2 or older](#after-updating-from-2172-or-older-mariadb-123)
says: the first start of 12.3 upgrades its data directory, which 10.11
cannot use again.

A compose file of 2.17.1 or older (one downloaded again,
`git checkout v2.17.1` alone, the deploy role of 2.17.1) runs
`redis:8.10-alpine`, or `redis:7.2-alpine` up to 2.14.0, on the volume
`redis_data`. Redis exits at once, and again after each restart:
`docker compose up -d` ends with
`dependency failed to start: container ansilume_redis is unhealthy`, and
`docker compose logs redis` shows:

```
# Can't handle RDB format version 17
# Fatal error loading the DB, check server logs. Exiting.
```

The same happens when only the image goes back, in `docker-compose.yml`
or with `ansilume_redis_image`. Remove the redis container and the
volume, and start Redis again. `docker volume ls --filter name=redis_data`
names the volume when the project is not called `ansilume`; with the
deploy role, run the commands in the install directory, where `.env`
names the compose files and the project:

```bash
docker compose rm -sf redis
docker volume rm ansilume_redis_data
docker compose up -d
```

In an installation the quickstart made from source, which runs
`docker-compose.prebuilt.yml` and whose `.env` names no compose file, add
`-f docker-compose.prebuilt.yml` to each `docker compose` command: there a
plain `docker compose up -d` builds and starts the development stack of
`docker-compose.yml` in place of your containers.

```bash
docker compose -f docker-compose.prebuilt.yml rm -sf redis
docker volume rm ansilume_redis_data
docker compose -f docker-compose.prebuilt.yml up -d
```

Once the volume is removed, Redis starts empty: everyone is signed out (a
user who signed in with **Remember me** is signed in again by its cookie,
everyone else signs in again), and a project sync that waited in the queue
must be started again. A lint run that waited in the queue never comes:
its job template or project shows **Lint queued** until you save the job
template again or click **Run Lint** on the project's page (see
[Lint stays "Lint queued"](troubleshooting.md#lint-stays-lint-queued)).
Removing only the container is not enough: the next start loads
`redis_data` again. See also
[Redis does not start after going back](troubleshooting.md#redis-does-not-start-after-going-back-cant-handle-rdb-format-version-17).

## After updating from 2.17.0 or older: the database's health check and backup

**The bundled database checks its health with its image's own check.**
Up to 2.17.0 the db service of `docker-compose.yml`,
`docker-compose.prebuilt.yml` and the deploy role ran `mysqladmin ping`
with the database user's password on its command line, which `docker
inspect` shows, and counted a refused login as alive. It runs the image's
`healthcheck.sh --connect --innodb_initialized` now, which logs in with a
user the image keeps for it (`healthcheck`, from `.my-healthcheck.cnf` in
the data directory) and reports healthy once InnoDB has started. The
images of MariaDB 11 and later no longer ship `mysqladmin` and
`mysqldump`: this prepares the move of the line, as 10.11 gets fixes
until 2028-02-16.

**`MARIADB_AUTO_UPGRADE=1` creates the check's user where it is missing.**
Older images initialised a data directory without it: 10.11.2 created
none, 10.11.4 did. The db service sets `MARIADB_AUTO_UPGRADE=1` now, so the
first start after the update creates the user in such a data directory,
after a backup of the system tables into it; the database's log says:

```
[Note] [Entrypoint]: MariaDB healthcheck configuration file missing, assuming desirable
[Note] [Entrypoint]: Backing up system database to system_mysql_backup_10.11.2-MariaDB.sql.zst
[Note] [Entrypoint]: Creating healthcheck users
```

A data directory with the user starts as before. Without the variable
such a database stays unhealthy (`healthcheck innodb_initialized
failed`), and the app, which waits for it, never starts. The variable also
runs `mariadb-upgrade` when the line of the image moves, after the same
backup; a patch release of 10.11 does not. After the update the database
reports healthy:

```bash
docker inspect -f '{{.State.Health.Status}}' ansilume_db    # healthy
```

The deploy role names the container `<ansilume_compose_project>_db`. An
external database changes nothing.

**The backup runs `mariadb-dump`.** The backup of
[Before you update](#before-you-update) and the one the quickstart
suggests ran `mysqldump`; they run `mariadb-dump` now, the same program
under the name the images of MariaDB 11 and later keep:
`docker compose exec -T db sh -c 'mariadb-dump -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' > backup.sql`.
Change scripts and cron entries that copied the old command before the
line moves; on 10.11 both names work.

**Going back.** The images of 2.17.0 run with the new compose files, so
pinning 2.17.0 needs nothing else. A git checkout started from
`docker-compose.yml` runs `git checkout v2.17.0` and `docker compose up -d`,
which starts the database with the old check; a source installation that
the quickstart made runs the prebuilt compose file, whose name its `.env`
does not give, so it adds `-f docker-compose.prebuilt.yml` to the second
command: `docker compose -f docker-compose.prebuilt.yml up -d`. The check's user and the backup of the
system tables (`system_mysql_backup_*.sql.zst`, only where the user was
created) stay in the data directory and do no harm.

## After updating from 2.17.0 or older: the tools of the development stack

The tools of this section run only in a development stack, a git checkout
started from `docker-compose.yml`: no prebuilt image ships them. The
bundled database of every installation changes as the section above says.

**Adminer 6.3.2 asks for the login.** Up to 2.17.0 `docker-compose.yml`
ran `adminer:4-standalone`, which is no longer built (CVE-2026-25892 and
four more), and mounted `docker/adminer/index.php`, which logged in to the
database by itself with the password of its environment: whoever reached
its port had the database. Adminer 5 and later cannot run that file (the
class it extends moved into the namespace `Adminer`, and the login form
sends a token), so it is gone and the container holds no credential,
which keeps the database to those who know its password. Its login form
names the server `db`; type the user, the password and the database of
`.env` (`DB_USER`, `DB_PASSWORD`, `DB_NAME`).

**Mailpit 1.35.1 replaces MailHog.** MailHog (`mailhog/mailhog:latest`)
has had no release since 2020 (CVE-2022-50908) and ran on amd64 only.
Mailpit takes its place under the service name `mailhog`, so
`SMTP_HOST=mailhog` and `SMTP_PORT=1025` of `.env` stay, and serves its web
UI on the same port (`MAILHOG_PORT`, 8025). Its API is `/api/v1`, not
MailHog's `/api/v2`, and a POST to a page of its web port answers 405
where MailHog answered 404. The messages MailHog held are gone: it kept
them in memory only.

**swagger-ui 5.36.0 and Playwright 1.66.1.** Up to 2.17.0 swagger-ui
5.17.14 ran on Alpine 3.19, past its end of life, and the image of the E2E
suite was Playwright 1.52.0, whose `npm install` took the newest
`@playwright/test` 1.x and downloaded its browsers again. Now the image,
`tests/e2e/package.json` and its new `package-lock.json` name one release,
and `npm ci` installs the lock. Every tool of the development stack is
pinned by its digest, and Dependabot proposes their updates, as it does
for the images of the Dockerfiles and the PHP packages.

After `git pull`, start the stack and build the E2E image anew; `docker
compose up -d` pulls the new images, as their tags changed:

```bash
docker compose up -d
docker compose --profile e2e build playwright
```

**`bin/diagnose` warns of a development stack that others reach.** With
`YII_ENV=dev` gii and the debug toolbar serve every address that reaches
nginx, and through gii whoever reaches it writes and runs code in the app
container, whose `.env` holds every secret. Its new section Development
Mode warns while nginx is published on another address than loopback:
`YII_ENV is dev and nginx is published on every address of this host
(0.0.0.0:8080): gii and the debug toolbar let everyone who reaches it write
and run code in the app container`. Set `YII_ENV=prod`, or publish nginx on
127.0.0.1 only, as `.env.example` shows.

**The lint suite checks the repository advisories of the dependencies.**
It reads from GitHub the advisories that maintainers publish in the
repositories of the locked packages, which `composer audit` knows only
once GitHub reviewed them, and needs a token for it: `GITHUB_TOKEN`, or a
signed-in GitHub CLI (`gh auth login`). Without one it fails with
`Repository advisory check did not complete (exit 2)` once GitHub's limit
of 60 requests an hour is reached, which one run exceeds ([docs/ci.md](ci.md)).

**Going back.** `git checkout v2.17.0`, then `docker compose up -d` and
`docker compose --profile e2e build playwright`: the old images come back
by their tags, Adminer with its auto-login.

## After updating from 2.16.5 or older: Ansible 15 on ansible-core 2.22

**The images run Ansible 15.1.0 on ansible-core 2.22.1.** Up to 2.16.5
the app and runner images installed Debian 13's `ansible` 12.0.0 on
ansible-core 2.19.11. ansible-core 2.19 reached its end of life in
November 2026, and 2.19.11 lacks the fixes of CVE-2026-89091,
CVE-2026-105929 and CVE-2026-84503 (2.19.15) and of CVE-2026-130644
(2.20.12, 2.21.7, 2.22.1): `ansible-galaxy`, which ansible-lint runs for
the `requirements.yml` of a project, could write outside its directories,
and the `git` module could read wrong parameters from a repository. Its
ansible.posix 2.1.0 had CVE-2026-11837 (`authorized_key` run as root
followed symlinks; fixed in 2.2.1). The images now install from PyPI,
into `/opt/ansible`, the community package `ansible` 15.1.0 with its 92
collections, ansible-core 2.22.1 and ansible-lint 26.11.1, every package
pinned with its hash in `docker/ansible/requirements.txt`. ansible-core
2.22 gets fixes until its end of life in May 2028. The modules of a job on
a localhost that its inventory names, as the Selftest's does, still run on
the image's `/usr/bin/python3.13`, with the same Python libraries as
before (pywinrm, kerberos, selinux, jmespath, netaddr …). A play on
`hosts: localhost` whose inventory does not name localhost (Ansible's
implicit localhost) runs its modules on the Python that runs
`ansible-playbook`, as before: that is now the one of `/opt/ansible`
instead of `/usr/bin/python3`. It sees the same libraries, but takes the
venv's newer copies of those the venv has (cryptography 50 instead of 43,
PyYAML 6.0.4 instead of 6.0.2); set `ansible_python_interpreter:
/usr/bin/python3` for localhost to keep the old one. SDKs that collections need, such as boto3, proxmoxer or pyVmomi, were
never part of the images.

**The collections that jobs run change.** Jobs ran the collections of
Debian's `ansible` 12.0.0 (community.general 11.2.1, ansible.posix 2.1.0).
The newer copies of community.general, ansible.posix and community.crypto
that the images also downloaded, without TLS verification, lay in
`/root/.ansible`, where no job looked. Jobs now run the collections of
`ansible` 15.1.0 (community.general 14.1.0, ansible.posix 2.2.2,
community.crypto 3.6.0; `ansible-galaxy collection list` in a runner's
container lists them all). The package no longer has:

- `awx.awx`, `cisco.dnac` (successor `cisco.catalystcenter`, not
  compatible) and `junipernetworks.junos` (successor `juniper.device`),
  removed in Ansible 14;
- `community.digitalocean` (archived; `digitalocean.cloud`) and
  `ibm.qradar` (unmaintained), removed in Ansible 13;
- `cyberark.pas` and `netapp.cloudmanager`, removed in Ansible 15.

A playbook that uses such a collection stops at its start with
`couldn't resolve module/action '<name>'`. Collections with a new major version remove modules and options; among
those playbooks use most:

- community.general 14: the `keycloak_*` modules now redirect to
  `middleware_automation.keycloak`, which the package does not have; the
  `yaml` callback is gone, so an `ansible.cfg` with
  `stdout_callback = community.general.yaml` stops every job at its start
  (use `callback_result_format = yaml`); the `hiera` lookup and the
  `facter`, `sensu_*`, `atomic_*`, `oneandone_*`, `jboss`, `layman` and
  `linode` modules are gone;
- community.postgresql 5: the aliases `login`, `db`, `host`, `port` and
  `unix_socket` are gone (use `login_user`, `login_db`, `login_host`,
  `login_port`, `login_unix_socket`), and so is `postgresql_set`;
- community.vmware 7: the cluster and content library modules moved to
  `vmware.vmware`; hetzner.hcloud 7: `datacenter` and `hcloud_datacenter`
  are gone (use `location`, `hcloud_location`); community.proxmox 2:
  `validate_certs` is true by default; amazon.aws and community.aws 12
  need boto3 and botocore 1.38.23 or later; community.mysql only
  redirects to `ansible.mysql`; azure.azcollection 4 removed the modules
  of retired Azure services.

The porting guides of Ansible 13, 14 and 15
(docs.ansible.com, "Porting guides") list every change. To get a removed
collection or another version back, build a runner image of your own on
Ansilume's (see
[Bundled Ansible collections](credentials.md#bundled-ansible-collections)),
or commit the collection into the project, in `collections/` next to the
playbook, where ansible-core looks first. A job still does not install
the `collections/requirements.yml` of a project; lint does.

**Vault values and passwords show as `$REDACTED$`.** ansible-core 2.22
masks every value of a vault-encrypted file or variable, the vault
password, and the passwords and keys of the connection and of become,
wherever they appear in the job log, inside other text too. A short value
masks every occurrence of its characters: with `db_port: "22"` in a vault
file, a task that prints `connect to 10.22.1.1 on port {{ db_port }}`
shows

```text
connect to 10.$REDACTED$.1.1 on port $REDACTED$
```

and an SSH password `root` masks the word `root` everywhere. Keep values
that are no secret out of vault files. The values themselves work as
before; only the output changes. `debug` no longer shows a vaulted value,
at any verbosity: write it to a file with `copy` (mode `0600`) to check
it. The task list of a job masks them too (its task names, from the
callback plugin). Results no longer carry
`VALUE_SPECIFIED_IN_NO_LOG_PARAMETER` for a `no_log` option: they keep
the value, masked.

**What else ansible-core 2.20 to 2.22 change for playbooks.** The porting
guides of ansible-core 2.20, 2.21 and 2.22 list every change; these stop
jobs:

- A managed host needs Python 3.9 or later. On Python 3.8, such as that of
  Ubuntu 20.04, every module fails with
  `Ansible requires Python 3.9 or newer on the target.`: install a newer
  Python there and name it in `ansible_python_interpreter`.
- The `paramiko` connection is gone (`ansible_connection=paramiko`: `the
  connection plugin 'paramiko' was not found`); `smart` uses `ssh`.
- `interpreter_python` and `ansible_python_interpreter` no longer take
  `auto_legacy` or `auto_legacy_silent`: use `auto_silent`.
- `uri` takes only `all`, `safe`, `none` or `urllib2` for
  `follow_redirects`, no longer `yes`, `no`, `true` or `false`.
- `include_vars` needs a list for `extensions` and `ignore_files`, and
  `yum_repository` lost options such as `keepcache`.
- `password_hash` and the `password` lookup hash with the system's crypt
  instead of passlib: a `user` task with a hashed password may report a
  change once.

Job logs get deprecation warnings for what ansible-core 2.24 removes: a
fact used as a top-level variable (`ansible_distribution` instead of
`ansible_facts['distribution']`; `inject_facts_as_vars = True` in
`ansible.cfg` silences it), the `vars` dictionary
(`vars['name_' + x]`), a failure that a module signals only by its `rc`,
and `apt_key` and `apt_repository` (2.25, use `deb822_repository`). The
Selftest uses `ansible_facts['hostname']` now and runs without one. At
`-vvv` the job log no longer shows the raw output of `ssh`.

**Lint.** The lint output of every job template and project starts with
two deprecation warnings of ansible-core 2.22 (`oneline` and `tree`
callbacks, removed in 2.23), where it started with warnings of the
`cryptography` library before; the verdict is unchanged. ansible-lint runs
the same ansible-core and collections as jobs, as before.

**Update every runner.** The server works with runners of older images,
which keep their Ansible: Debian's 2.19.11 up to 2.16.5. Until every
runner of a group runs the new image, its jobs behave differently by
runner (vault values in plain text on the old ones). The update recreates
the bundled runners: the quickstart's update and the manual update of the
prebuilt images pull their image (an installation the quickstart made from
source too: it runs `docker-compose.prebuilt.yml`), step 3 of
[Manual update — source (git)](#manual-update--source-git) builds it, and
the deploy role builds or pulls it. Update the runner on every other host
too, with `docker compose pull` and `docker compose up -d` there: a pulled
image takes effect only once the container is created anew. A runner
installed without Docker (see
[Running Without Docker](runners.md#running-without-docker)) needs Python
3.13 or later. After its update in `/var/www` it installs the Python
libraries of the images and the toolchain, and removes the distribution's
`ansible`: the venv sees the system's Python packages, and ansible-core
would still find that package's collections, those of Ansible 12 with the
ones Ansible 15 removed:

```bash
sudo apt-get install python3-venv python3-cryptography python3-dnspython python3-httplib2 python3-jinja2 python3-jmespath python3-kerberos python3-libcloud python3-netaddr python3-packaging python3-passlib python3-selinux python3-winrm python3-xmltodict python3-yaml
sudo python3 -m venv --system-site-packages /opt/ansible
sudo /opt/ansible/bin/pip install --require-hashes -r docker/ansible/requirements.txt
sudo ln -sf /opt/ansible/bin/ansible* /usr/local/bin/
sudo apt-get remove ansible
```

`ansible-playbook --version`, run as the runner's user, then prints
`ansible-playbook [core 2.22.1]`; until then it runs the distribution's
Ansible.

**Going back.** Nothing to do for the database: this release changes no
schema and no setting. Going back to 2.16.5 (see [Rollback](#rollback))
brings back ansible-core 2.19.11 with its end of life and the advisories
above, and the collections of Ansible 12; playbooks changed for 2.22, such
as `ansible_facts['…']` for top-level facts, still run on it. A runner
without Docker goes back to the distribution's Ansible:
`sudo rm /usr/local/bin/ansible*` and `sudo apt-get install ansible`
(removed by this update, or never installed on a runner set up with its
steps); `command -v ansible-playbook` then names
`/usr/bin/ansible-playbook`. Without the package `ansible-playbook` is no
longer found, and every job there fails.

---

## After updating from 2.16.4 or older: Composer 2.11, dependency fixes, queue jobs of a worker that stopped

**The images are built with Composer 2.11.** Up to 2.16.4 they took the
Composer binary from `composer:2.10`, a line that gets no fixes since
Composer 2.11.0 (2026-10-29). Composer 2.10.3 is affected by
GHSA-jhfp-4ppm-crmm (High, 8.8), which `--no-scripts` and `--no-plugins` do
not prevent, and by four more advisories, fixed in 2.11.0, 2.11.2 and
2.11.3. The
prebuilt images run `composer install` in their build only; a source
installation now pulls `composer:2.11` from Docker Hub when it builds (see
[Manual update — source](#manual-update--source-git)).

**Dependency fixes.** The release updates the PHP packages within their
lines, among them these with advisories:

- vlucas/phpdotenv 5.8.1 (GHSA-9wq6-fmxc-f5rf, GHSA-cj75-hrg2-rf88,
  GHSA-v37r-475v-c294, GHSA-3jfq-76j9-qmgg: a crafted `.env` could crash
  PHP or take long to parse),
- egulias/email-validator 4.0.5 (GHSA-9h5m-6mj8-8r36: bytes after a domain
  literal; Ansilume's mailer refused the control characters before it),
- predis/predis 3.8.0 (GHSA-8hxw-46gv-qcm9; Ansilume does not use predis),
- pdepend/pdepend 3.1.0 (GHSA-3v6p-9fw4-w68r; development only),
- symfony/yaml 7.4.25 (parse times of deeply nested or aliased YAML, as in
  a static inventory).

`composer audit` reports none of these: they are advisories of the
packages' repositories, outside the database it reads.

**A runner without Docker stops on a `.env` with an unclosed quote.** A
value that opens a double quote and does not close it, as
`RUNNER_NAME="bare-runner-1`, made phpdotenv 5.6.3 drop that line and every
line after it without a word, as long as no later line held a double
quote: the runner ran without those settings. It now stops at its start
with:

```text
Failed to parse dotenv file. Encountered a missing closing quote at ["bare-runner-1].
```

The message quotes the value, at most its first 80 bytes: when it is a
secret, treat the output as one. (With a double quote on a later line,
both releases stop, with `Encountered unexpected whitespace at […]`.)
Close the quote, or remove it, and start the runner again. Docker Compose
has always refused such a `.env` itself (`unterminated quoted value`), so
this changes nothing for the containers of the compose files and the
deploy role: only a runner installed without Docker (see
[Running Without Docker](runners.md#running-without-docker)) reads its
`.env` with phpdotenv alone. One more change of phpdotenv reaches the same
runners: a comment with `="` in it, such as `# set X="y` or
`A=1 # x="y`, made 5.6.3 drop the lines after it, which now take effect.
Settings that were dropped before take effect now: check them.

**A project sync or a lint run whose worker stopped runs again.** When
the queue-worker stopped while it ran a job (a restart, an update, the
kernel's OOM killer), the queue hands the job out again once the job's
time limit has passed since a worker took it (3600 seconds for a project
sync and a lint run). yii2-queue 2.3.8, up to 2.16.4, dropped it then
without running it: a project stayed **Syncing** until the maintenance run
reset it, and a lint run stayed queued on its page until the next save,
Run Lint or sync of its project. yii2-queue 2.3.9 runs it again, as
releases before 2.3.8 did; a sync and a lint run start anew. A
notification delivery whose worker stopped is no different from before:
its delivery stays claimed until the notification sweep gives it back,
after 3 minutes, and the job that the queue hands out again (after 120
seconds) finds it claimed and sends nothing.

**Schedules: nothing changes.** The cron library (3.6.1) now finds the
runs around the clock changes of Lord Howe Island, which change by 30
minutes; Ansilume asks it only in UTC (`CronRuns`), so no stored next run
moves.

**Going back.** Nothing to do: this release changes no schema and no
setting. Going back to 2.16.4 (see [Rollback](#rollback)) brings back the
dependencies and the Composer 2.10 builds with their advisories, and the
dropped queue jobs.

---

## After updating from 2.16.2 or older: MariaDB 10.11.20

**The bundled database runs MariaDB 10.11.20.** MariaDB 10.11.20 of
2026-11-16 (in the `mariadb:10.11` image since 2026-11-28) fixes 13 CVEs of
10.11.19, with CVSS scores from 4.4 to 7.5, such as CVE-2026-101796 and
CVE-2026-101679 (see the
[release notes](https://mariadb.com/docs/release-notes/community-server/10.11/10.11.20)).
Ansilume's compose files and the deploy role name the line, `mariadb:10.11`,
not a release of it, so every pull brings the newest release of the line,
and every way of updating pulls it: the quickstart's update (`--update`, or
**[2] Update**), which pulls every image, the manual update of the prebuilt
images (`docker compose pull`), step 2 of the manual source update
(`docker compose pull --ignore-buildable`), and the deploy role, which
pulls at each run (`pull: always`). A database that was started without a
pull, as by `docker compose up -d` alone, keeps the release it had: the tag
`mariadb:10.11` that `docker compose ps` shows does not say which.

Check the release after the update:

```bash
docker compose exec db mariadb --version    # Distrib 10.11.20-MariaDB, or newer
```

The diagnostics script says it too, under **Image Versions**:
`MariaDB 10.11.20 (service db): 10.11.20 or newer, with the security fixes of its line`,
or, for an older release, a warning with the commands that pull the newest
10.11, which the **Diagnosis Summary** repeats.

When it still names an older 10.11, pull the database and create its
container anew:

```bash
docker compose pull db && docker compose up -d db
```

An installation the quickstart made from source, which runs
`docker-compose.prebuilt.yml` and whose `.env` names no compose file, adds
`-f docker-compose.prebuilt.yml` to both commands, as to each
`docker compose` command:

```bash
docker compose -f docker-compose.prebuilt.yml pull db && docker compose -f docker-compose.prebuilt.yml up -d db
```

Every other installation runs the plain commands in its install directory:
one the quickstart installed from the prebuilt images, one updated by hand
with the downloaded `docker-compose.yml`, a source installation started from
`docker-compose.yml`, and one of the deploy role, whose next run does the
same. The data stays in the volume `db_data`: the update needs no migration
of Ansilume, and no `mariadb-upgrade`, as the database stays on its line.
The app, the workers and the runners lose the database while its container
starts anew, a few seconds: update while no job runs, as for every update.

- **Your own image or tag:** a compose file or `ansilume_db_image` that
  names a release, such as `mariadb:10.11.19`, stays on it. Name the line,
  `mariadb:10.11`, as Ansilume's files do.
- **An external database** (`DB_HOST` names no bundled `db`, and
  `COMPOSE_PROFILES` leaves out `internal-db`, or the deploy role with
  `ansilume_db_local: false`) is yours to update: keep it
  on a supported MariaDB or MySQL release with its security fixes. The
  diagnostics script then says
  `No bundled database (service db): keep your own database on a supported MariaDB or MySQL release with its security fixes`.

**2.16.3 has no release.** The release scan stopped its app and runner
images: `php:8.5-fpm` and `php:8.5-cli` still had OpenSSL 3.5.9-1~deb13u1
while Debian 13 had 3.5.10-1~deb13u1 with fixes of high severity. The app,
runner and development images now install the updates of their Debian
release when they are built (`apt-get upgrade`), as the nginx image does
with those of its Alpine branch. 2.16.3 has no GitHub release, and
`latest` stayed on 2.16.2. Do not install or pin 2.16.3; 2.16.4 has its
changes.

**Going back.** Nothing to do: this release changes no image tag, no
compose file and no schema, and going back to 2.16.2 (see
[Rollback](#rollback)) keeps the database on 10.11.20, on which 2.16.2
runs as on every release of the line. Do not go back to an older release
of MariaDB: it brings back the flaws that 10.11.20 fixes.

---

## After updating from 2.16.0 or older: playbooks, inventory paths and limits stay inside the project

Three values that a user chooses and that Ansible reads as paths can no
longer lead out of the project: the playbook of a job template, the source
path of a file or dynamic inventory, and the limit of a job template or a
launch. Up to 2.16.0 they could reach the checkouts of other projects and
files of the runners and of the queue-worker. They are refused on save, at
launch, when a runner claims a job, by lint and by Parse Inventory.

**Who must act:**

- **Admins:** run the check after the update and change what it lists (see
  **Find the values to change**): until then the jobs that use such a value
  fail before they run, and its job template or inventory saves again only
  with a value the rules take. The check also lists each file or dynamic
  inventory whose source path starts with `~` (a file in a home directory
  on the runners) or contains `,` (a list of hosts typed as a source
  path), which 2.16.0 took.
- **Admins:** a job of a manual project without a directory, or of a
  project that is gone, now fails before it runs: set the directory of each
  manual project that has none and whose job templates are still launched
  (see **Jobs of a project without a directory**).
- **Operators:** a launch with a limit that contains `@` is refused; write
  the host patterns into the limit instead (see **What to do**).
- Nothing else: the update needs no migration, no new setting in `.env`, no
  new service and no new runner image.

**Why.** Up to 2.16.0:

- the playbook of a job template was checked for its length only, and the
  claim joined it onto the job's directory as it was written: a playbook
  `../2/site.yml` ran the playbook of project 2's checkout with this job's
  inventory and credentials, on every runner that has that checkout, and
  `../../../../var/www/.env` made ansible-playbook print a line of a file
  of the runner into the job log, as its parse error;
- a save refused a `..` segment in the source path of an inventory, but the
  claim handed the source path to the runner as it was stored: Ansible read
  an absolute path (`/var/www/.env`) from the runner's own filesystem and
  expanded `~/x` and `$HOME/x` there, and Parse Inventory took the leading
  `/` off, so the server parsed another file than the runner read;
- Ansible reads a pattern of the limit that starts with `@` as a file of
  host patterns, one per line, and prints each line that matches no host
  into the job log as
  `[WARNING]: Could not match supplied host pattern, ignoring: <line>`: the
  limit `@/var/www/.env` put the lines of the `.env` of a runner without
  Docker, its `RUNNER_TOKEN` among them, into the job log;
- lint handed the playbook to ansible-lint in the queue-worker as it was
  written: a `..` playbook linted any file there, one that starts with `-`
  was read as an option (`-r <dir>` loads rule code, `--write` rewrites
  files), and one with a leading `/` was read from the root of the
  filesystem.

Whoever may create or change a job template or an inventory (operators, in
the projects of their teams) could do so, and whoever may launch a job
template, through the limit. The update closes these three values, and
only these: Ansible still evaluates the extra vars of a job and the
variables of a static inventory on the runner, so the same users still
reach the runner's files and run commands there in other ways (see
**Known limits**).

**The rules.** Only `/` separates the segments of a path, as on the Linux
hosts that run Ansible: a backslash is a plain character, and `a..b/x.yml`
or `..\x` is no `..` segment. Each value is refused with the first message
that applies:

- The playbook of a job template: a control character
  (`The path must not contain a control character.`), then a `..` segment
  (`The path must stay inside the project: a ".." segment is not allowed.`).
  A leading `/` stays allowed and starts at the root of the project, as
  before.
- The source path of a file or dynamic inventory: a control character, then
  a leading `/`
  (`The path must be relative to the project: Ansible reads a path that starts with "/" on the runner, outside the project.`),
  then a leading `~`
  (`The path must not start with "~": Ansible reads it as the home directory of a user on the runner.`),
  then a `..` segment, then a `$`
  (`The path must not contain "$": Ansible reads $NAME in an inventory path as an environment variable of the runner.`),
  then a `,`
  (`The path must not contain ",": Ansible reads it as a list of hosts, not as a file.`).
  A `~` further on is part of a name (`inventories/~prod.yml`); a `,` is
  refused anywhere. A static inventory's source path is neither read nor
  checked: its hosts are its content.
- The limit of a job template or a launch: any `@`
  (`The limit must not contain "@": Ansible reads a pattern that starts with "@" as a file on the runner.`).
  Ansible splits the patterns of a limit on `,` and `:` with heuristics,
  and no host or group pattern needs an `@`.

**On save.** The job template form shows the message under **Playbook** or
**Limit**, the inventory form under **Source Path** (file and dynamic
inventories), and `POST` and `PUT` of `/api/v1/job-templates` and
`/api/v1/inventories` answer `422` with it; nothing is written. A job
template or an inventory stored with such a value before the update saves
again only with a value the rules take, a rename and the assignment of an
approval rule included. Cloning such a job template is refused with
`Clone failed: <message> Fix the source template first.`, and assigning a
vault password to job templates reports it as failed, with the message (see
[troubleshooting.md](troubleshooting.md#saving-a-job-template-or-an-inventory-is-refused-the-path-must-stay-inside-the-project)).

**At launch.** A limit that contains `@` is refused before anything is
written: the launch form shows
`Launch failed: The limit must not contain "@": Ansible reads a pattern that starts with "@" as a file on the runner.`,
`POST /api/v1/jobs` answers `422` with it in `error.message` and
`error.fields.limit`, a job trigger answers `422` with
`{"error": "<message>"}`, and **Re-launch** of a job launched with such a
limit before the update shows
`Re-launch failed: The limit must not contain "@": Ansible reads a pattern that starts with "@" as a file on the runner.`
(see
[troubleshooting.md](troubleshooting.md#launch-or-re-launch-refused-the-limit-names-a-file)).
A schedule and a workflow job step pass no limit: they launch with the job
template's, which the claim checks.

**When a runner claims a job.** After the approval, the claim checks the
job's inventory, its source path among the rest, then the directory of its
project, then its playbook, then its limit, before any credential is
decrypted. It catches values stored before the update, and jobs launched
before it that are queued or wait for approval. A job whose value the rules
refuse fails with `exit_code` -1 and a log such as:

- `Job aborted before execution: the playbook it was launched with, "../2/site.yml", is refused: The path must stay inside the project: a ".." segment is not allowed. Set another playbook in its job template, then launch the job template again. The job did not run: no credentials were decrypted or sent to the runner.`
- `Job aborted before execution: the source path of inventory #3 "web-prod" is refused: The path must be relative to the project: Ansible reads a path that starts with "/" on the runner, outside the project. Set another source path, then launch the job template again. The job did not run: no credentials were decrypted or sent to the runner.`
- `Job aborted before execution: the limit it was launched with, "@/etc/passwd", is refused: The limit must not contain "@": Ansible reads a pattern that starts with "@" as a file on the runner. Launch the job template again with another limit. The job did not run: no credentials were decrypted or sent to the runner.`
- `Job aborted before execution: the limit of its job template, "@/etc/passwd", is refused: The limit must not contain "@": Ansible reads a pattern that starts with "@" as a file on the runner. Change the Limit of the job template, then launch it again. The job did not run: no credentials were decrypted or sent to the runner.`

The limit's line says where to change it. A job launched with a limit of
its own gets the first. A job launched without one runs with its job
template's **Limit** and gets the second: a schedule, a workflow job step,
a launch through the API or a trigger that gives no limit, and the
**Re-launch** of such a job.

Its `job.finished` audit entry records
`claim_refusal: playbook_refused` with `job_template_id`,
`claim_refusal: inventory_source_refused` with `inventory_id`, or
`claim_refusal: limit_refused`, with `job_template_id` when the limit is
its job template's (see
[troubleshooting.md](troubleshooting.md#job-aborted-before-execution-the-playbook-the-limit-or-the-inventorys-source-path-is-refused)).
A workflow job step with such a job goes on as after a failed job.

**Lint.** Lint checks the playbook of a job template before it starts
ansible-lint, and stores, in place of its result:

- `The playbook "../2/site.yml" is refused: The path must stay inside the project: a ".." segment is not allowed.`
  for a playbook the claim refuses;
- `Playbook not found: <playbook>` (with
  `Sync the project to fetch the latest files.`), as before, and now also
  for a directory, on which lint ran ansible-lint up to 2.16.0;
- `The playbook "playbooks/site.yml" leads out of the project through a symlink: lint does not follow it.`
  for a playbook that is a symlink out of the checkout, or lies in a
  symlinked directory that leads out of it;
- `The playbook "~root/site.yml" leads out of the project for ansible-lint, which reads "~root/site.yml" from the home directory of a user, as it starts with "~": lint does not run it.`
  for a playbook whose path in the checkout, after every symlink, starts
  with `~`, which ansible-lint reads from the home directory of a user in
  the queue-worker.

ansible-lint gets the playbook after `--` and as `./<playbook>`, without a
leading `/`: a playbook named like an option (`-r`, `--write`) is a path
for it. ansible-lint turns an argument that starts with `--write`, or is
`-p` or `--parseable`, into another option even after `--`, which the `./`
keeps it from. See
[troubleshooting.md](troubleshooting.md#lint-does-not-run-the-playbook-is-refused-or-leads-out-of-the-project).

**Parse Inventory.** The button **Parse Inventory** (**Refresh** once the
inventory was parsed) on the page of a file or dynamic inventory whose
source path the rules refuse shows the message as its error and does not
run ansible-inventory: up to 2.16.0 it took the leading `/` of an
absolute source path off and parsed a file of the checkout, while the
runner read the path from its own filesystem.

**The source path reaches the runner joined onto the job's directory.** The
claim joins the source path of a file or dynamic inventory onto the job's
directory, as it does the playbook: the runner gets `inventory_path` and
the command's `-i` as `<job directory>/<source path>`. The job's command on
its page and `execution_command` in the API read, for example,
`-i /var/www/runtime/projects/3/inventories/prod/hosts.yml` where they read
`-i inventories/prod/hosts.yml`. Runners of every release run it as they
get it. A dynamic inventory without a source path still gets no `-i`.

Up to 2.16.0 Ansible read a source path that starts with `~`
(`~/inventories/prod.yml`) from a home directory on the runner, and one
with a `,` (`web1,web2,`) as a list of hosts. Joined onto the job's
directory, neither names what 2.16.0 read, so the rules refuse both: on
save, when a runner claims a job and by Parse Inventory, and the check
lists them. Make such an inventory a file in the repository, or a static
inventory with its hosts.

**Jobs of a project without a directory.** The claim also fails, before
any credential is decrypted, a job whose project is gone or whose launch
record names none, and a job of a manual project without a directory: none
(null), empty (`''`, what the project form stores for none) or only
blanks. Its log reads, for example:

- `Job aborted before execution: project #4, which the job was launched with, no longer exists, so it has no directory to run in. Give the job template another project, then launch it again. The job did not run: no credentials were decrypted or sent to the runner.`
- `Job aborted before execution: manual project #12 "web" has no directory. Ask an administrator to set its directory in the project settings, then launch the job template again. The job did not run: no credentials were decrypted or sent to the runner.`

Its `job.finished` audit entry records `claim_refusal: project_missing`
with `project_id` (0 when the launch record names none) or
`claim_refusal: project_directory_missing` with `project_id` (see
[troubleshooting.md](troubleshooting.md#job-aborted-before-execution-the-project-is-gone-or-has-no-directory)).
Up to 2.16.0 such a job ran in `/tmp/ansilume/projects`, which nothing on
a runner creates: on a runner host without Docker and without a `/tmp` of
its own (`PrivateTmp=true`), another local user could create it and put a
playbook or an `ansible.cfg` there, which the job ran with its
credentials. A job of a manual project whose directory was stored empty
read its playbook from the root of the runner's filesystem instead: the
playbook `var/www/.env` ran `/var/www/.env`. An admin
(`project.local-path`) sets the project's directory, and each playbook
written from the root of the filesystem (`opt/x/site.yml`) becomes a path
in it (`site.yml` for the directory `/opt/x`).

**Find the values to change.** `php yii ansible-path/check` lists every job
template that is not deleted and whose playbook or limit the rules refuse,
and every file or dynamic inventory whose source path they refuse, with the
reason, and exits with 65 when it lists one:

```bash
docker compose exec -u www-data app php yii ansible-path/check
```

An installation the quickstart made from source adds
`-f docker-compose.prebuilt.yml`, as to each `docker compose` command:

```bash
docker compose -f docker-compose.prebuilt.yml exec -u www-data app php yii ansible-path/check
```

Its output reads, for example:

```text
Job template #7 "deploy": playbook "../2/site.yml" is refused: The path must stay inside the project: a ".." segment is not allowed.
Job template #9 "patch": limit "@/etc/passwd" is refused: The limit must not contain "@": Ansible reads a pattern that starts with "@" as a file on the runner.
Inventory #3 "web-prod": source path "/etc/ansible/hosts" is refused: The path must be relative to the project: Ansible reads a path that starts with "/" on the runner, outside the project.
Inventory #5 "edge": source path "~/inventories/edge.yml" is refused: The path must not start with "~": Ansible reads it as the home directory of a user on the runner.
Inventory #6 "lab": source path "web1,web2," is refused: The path must not contain ",": Ansible reads it as a list of hosts, not as a file.
The claim refuses 5 of them: their jobs fail before they run until the value is changed as the message says.
```

With nothing to change it says
`The claim takes the playbooks and limits of all 14 job template(s) and the source paths of all 2 file and dynamic inventory(ies).`
and exits with 0. It reads the job templates and the inventories, not the
jobs: a job launched before the update with a value the rules refuse,
queued or waiting for approval, fails when a runner claims it. Launch its
job template again once the value is changed. It does not list the
manual projects without a directory: the query under **Manual projects
whose directory is refused** in
[After updating from 2.15.3 or older](#after-updating-from-2153-or-older-project-files-a-jobs-commit-manual-project-directories)
lists every manual project with its directory, and one whose `local_path`
is empty, only blanks or `NULL` has none.

**What to do.**

- A playbook outside the project: put it into the project's repository and
  set its path there as the job template's playbook; a playbook of another
  project's repository goes into this one's, or the job template gets that
  project.
- An inventory outside the project, such as a file on the runners named by
  an absolute source path, with `~` or with `$HOME`: commit it to the
  project's repository and set its path there as the source path, or make
  it a static inventory with its hosts. An inventory that exists only on
  the runners becomes a static inventory or a file in the repository.
- A list of hosts typed as a source path (`web1,web2,`): make it a static
  inventory with these hosts, or a file in the repository.
- A manual project whose playbook lies in a sibling directory
  (`../shared/site.yml`) or whose inventory is at an absolute path
  (`/srv/ansible/inventories/prod.yml`); a manual project has no
  repository, so either:
  - copy the file into the project's directory, on the server and on every
    runner that has it, and set its path there; or
  - have an admin (`project.local-path`) set the project's directory to a
    common parent that holds no checkouts, such as `/srv/ansible` for
    `/srv/ansible/app` and `/srv/ansible/shared` (never `runtime/projects`
    or a directory above it:
    `The directory holds the checkouts of all projects.`), and write the
    playbooks and source paths relative to it (`app/site.yml`,
    `shared/site.yml`, `inventories/prod.yml`).
- A limit that contains `@`: write the host patterns into the limit
  (`web1,web2`), or put the hosts into a group of the inventory and limit
  the job to the group. A limit that the job template stores is changed in
  its **Limit**: its schedules and workflow job steps launch with it.
- A manual project without a directory: an admin (`project.local-path`)
  sets its directory. A job template whose project is gone gets another
  project.

A save of a job template queues its lint run; click **Parse Inventory**
(**Refresh** once it was parsed) on the page of each inventory you changed
to parse it anew.

**Known limits.** A symlink in the repository is followed on the runner: a
playbook or an inventory file that is a symlink to a file of the runner, or
lies in a symlinked directory, is read there. The rules read the paths as
they are written, not where a symlink leads. That is a documented limit,
not a boundary: a repository's playbooks run code on the runner
(`hosts: localhost`), and lint runs code of the repository in the
queue-worker (see
[After updating from 2.4.5 or older](#after-updating-from-245-or-older-playbook-environment-and-exposed-secrets)),
so such a symlink reaches nothing the repository's author could not reach
with code. Lint does not follow a symlink out of the checkout, nor does the
reader of project files.

These rules close the three values Ansible reads as paths, nothing more.
Ansible evaluates extra vars on the runner: those of a launch, of a
trigger's body, of a schedule, survey answers and the job template's own.
It does the same with the variables of a static inventory. A Jinja lookup
there (`{{ lookup('file', '/var/www/.env') }}`) reads a file of the runner,
which a value such as `ansible_host` then prints into the job log, and
connection variables (`ansible_connection`, `ansible_*_interpreter`,
`ansible_ssh_common_args`, such as a `ProxyCommand`) run commands on the
runner. So the rules do not keep whoever may launch a job template, hold
its trigger token or change an inventory away from the runner's files.
Nor do they stop a repository: its playbooks run code on the runner
(`hosts: localhost`), and whoever may create a project chooses its
repository. A runner is no boundary between the teams of its group: a
documented limit, as a runner already holds every credential of the jobs
of its group (see
[Who manages runners](runners.md#who-manages-runners)). Give teams that
must not trust each other runner groups of their own. This is not new in
this release, and the update does not change it.

**2.16.1 has no release.** Its nginx image did not build: Alpine 3.24 got
an nginx package of the same version as the one nginx.org builds into
`nginx:1.30-alpine-slim` (1.30.8-r1), and the image's `apk upgrade`
replaced nginx.org's nginx with Alpine's, which reads `/etc/nginx/http.d`
instead of `/etc/nginx/conf.d`. The prebuilt nginx image now upgrades every
package of its Alpine branch but nginx (`apk upgrade --no-cache --ignore nginx`);
a new nginx comes with a new `nginx:1.30-alpine-slim`, as before. 2.16.1 has
no GitHub release and no images, and `latest` stayed on 2.16.0. Do not
install or pin 2.16.1; 2.16.2 has its changes.

**Going back.** The update has no migration: pin 2.16.0
(`ANSILUME_IMAGE_TAG=2.16.0`, see [Rollback](#rollback)); a source
installation started from `docker-compose.yml` goes back with
`git checkout v2.16.0` and step 3 of
[Manual update — source (git)](#manual-update--source-git), and the deploy
role with `ansilume_version: "v2.16.0"`. Runners need nothing: they run the
commands they get. 2.16.0 runs such values again: the playbooks of other
projects' checkouts, and files of the runners read through the source path
and the limit. Pin it only for as long as you must. Going back further is
as **Going back** of
[After updating from 2.15.3 or older](#after-updating-from-2153-or-older-project-files-a-jobs-commit-manual-project-directories)
says.

---

## After updating from 2.15.3 or older: project files, a job's commit, manual project directories

Operators and admins read the files of a git project in the web UI and the
API, a job records the commit it ran, and only admins set the directory of
a manual project, which may no longer lie inside the checkout of another
project.

**Who must act:**

- **Admins:** check the manual projects (see **Manual projects whose
  directory is refused**) and the custom roles (see **Custom roles**).
- **Admins:** check the repositories of git projects for plaintext secrets
  before the update: afterwards operators read every file of the projects
  they see (see **Known limits of the reader**).
- **Admins:** a custom role that assigns the operator role, or changes the
  users who hold it, without containing it needs `project.read-files` to
  keep doing so (see **Custom roles**).
- **Runners:** update them to see the commit of each job (see **A job
  records its commit**). Runners of older releases keep working.
- Nothing else: the update needs no new setting in `.env` and no new
  service, and runs two migrations (see **Database**).

**Read the files of a project.** The project page links its detected
playbooks and the files of its repository structure to a page that shows
one file (`/project-file/view?id=<project>&path=<file>`), and so do the
page of a job template and the page of a job, for their playbook. It shows
every file of a git project's checkout on the server, not only playbooks,
as text with line numbers and syntax highlighting. Git stays the only way
to change a file: there is no editor and no download. The page shows the
server's copy from the last sync and does not sync when it opens; a user
who may sync the project (`project.update` and operator access to it) gets
a **Sync** button. Its header names the branch, the commit of the checkout
when the file was read (short, the full commit in its title), when the
project last synced and its status, and says
`Jobs fetch the head of <branch> when they start; this is the server's copy from the last sync.`
Manual projects are not read in this release:
`Ansilume shows the files of git projects only.`

**Who may read them.** Reading needs the new permission
`project.read-files` ("Read project files"), which the update grants to
operator and admin, not to viewer, the default role of every signed-in
user, and view access to the project, as the project page does: a user who
holds the permission but may not see the project gets `403` with
`You do not have access to this project.` on the page and `Forbidden.`
from the API. A viewer sees the project page
and its repository structure as before, without the links.

**What the page shows.** The file as the checkout holds it, never
decrypted; the reader runs nothing either:

- a whole-file vault as an **Ansible Vault** badge with
  `The whole file is encrypted with Ansible Vault; its content is not shown.`
  and no content;
- each inline vault value as `[vault-encrypted]` on its first line, the
  other lines of the value empty, so that every line keeps its number,
  under a note such as `Inline vault values shown as [vault-encrypted]: 2.`:
  a `!vault |` or `!vault >` block, and every other `$ANSIBLE_VAULT;`
  envelope at the start of a value, in a single- or double-quoted value
  (YAML or JSON, `{"__ansible_vault": "$ANSIBLE_VAULT;…"}` included, in flow
  mappings and sequences too) up to its closing quote, and in a plain value,
  such as after the verbatim tag `!<!vault> |`, to the end of its line with
  the lines of hex digits after it; a mention of `ANSIBLE_VAULT` without the
  envelope stays;
- the credentials of URLs (`https://user:token@git.example.com/...`)
  redacted, as in the output of a sync;
- invalid UTF-8 replaced, line ends made LF, a byte order mark left out.

It highlights YAML, Jinja2, Python, shell, INI (`.ini`, `.cfg`, `.conf`),
TOML, Markdown and JSON in the browser, from the text it shows; a file of
more than 200000 bytes or 5000 lines is shown without, with
`Shown without highlighting: the reader highlights files of up to 200000 bytes and 5000 lines.`
An empty file shows `The file is empty.`

**What the page refuses.** Each refusal names its reason, on the page and
in the API, and is answered with this HTTP status:

| Outcome | Status | Reason |
|---|---|---|
| `invalid_path` | 400 | `The path must be text.`, `Name the file to show: the path is empty.`, `The path is longer than 512 bytes.`, `The path contains a control character.` or `The path contains a ".." segment.` |
| `hidden_path` | 403 | `Files and directories whose name starts with "." are not shown.`: `.git/config` holds the remote URL with its credentials |
| `outside` | 403 | `The path leads outside the checkout or through a symlinked directory.`; a symlinked file is shown when it leads to a file inside the checkout whose path there has no segment that starts with `.` (else `hidden_path`) |
| `password_source` | 403 | `The file is a vault password source of the project and is not shown.`: the `vault_password_file` and every source of `vault_identity_list` of the root `ansible.cfg`, files and scripts, and `.vault_pass`, `.vault_password`, `vault_pass.txt`, `vault_password.txt` and `.vault-password` in the root |
| `not_found` | 404 | `The checkout has no file at this path.` |
| `unreadable` | 404 | `The file exists, but the web server may not read it.`, also a file in a directory it may list but not enter, which the listing marks unreadable |
| `not_a_file` | 422 | `The path names a directory or another entry that is not a regular file.` |
| `too_large` | 413 | `The file has 600000 bytes; the reader shows files of up to 524288 bytes.` |
| `binary` | 415 | `The file is binary: it has a NUL byte in its first 8192 bytes.` |
| `not_synced` | 409 | `Ansilume shows the files of git projects only.` or `The project has no checkout on the server yet: sync it first.`, also before the first sync of a git project, whatever directory is at its path |
| `syncing` | 409 | `The project is syncing: open the file again once the sync has finished.` or `The checkout changed while the file was read: open it again.` |
| `cfg_unreadable` | 409 | `The repository's ansible.cfg cannot be read, so Ansilume cannot tell which files hold vault passwords: no file of the project is shown until it can be read.` |

The last one refuses every file of the project while the root of its
checkout has an `ansible.cfg` that the server cannot read: a directory, a
symlink out of the checkout or to nothing, a file larger than 1000000 bytes
or one the web server's user may not read (see
[troubleshooting.md](troubleshooting.md#reading-a-project-file-the-repositorys-ansiblecfg-cannot-be-read)).

**Every read is audited.** Each request for a file that passes the access
checks writes one `project.file-read` audit entry, refusals included: the
project, the user, the path, the commit, the size, the outcome and `via`
(`web` or `api`), never the content.

**API.** `GET /api/v1/projects/{id}/files` (`project.view` and view access
to the project, as the project page; not audited) lists what the project
page lists: `branch`, `commit`, `last_synced_at`, `status`, `playbooks`,
`tree`, `unreadable` and `note`.
`GET /api/v1/projects/{id}/files/content?path=<file>`
(`project.read-files` and view access) answers `path`, `commit`, `bytes`,
`language`, `whole_file_vault`, `masked_values` and `content` (null for a
whole-file vault), or a refusal with its status as
`{"error": {"message": "<reason>", "outcome": "<outcome>"}}`.

**Known limits of the reader.**

- Plaintext secrets committed to a repository are shown as they are
  committed: a password in `group_vars/all.yml` without Ansible Vault is
  shown to everyone who may read the project's files. They belong in
  Ansible Vault: encrypt them, and change a secret that was committed in
  plaintext, as the repository's history keeps it.
- The page shows the server's copy from the last sync. A job fetches the
  head of the branch when it starts, which can be newer: the job page
  names the commit the job ran (see **A job records its commit**).
- A sync that swaps a directory of the path, or the file, for a symlink
  while the file is read is caught: after the open the reader checks that
  the file it opened is the one at the path it checked, and refuses it with
  `The checkout changed while the file was read: open it again.` A sync
  that swaps it and swaps it back between those two checks remains
  possible: PHP offers no `openat()` or `O_NOFOLLOW` that would close the
  gap. The commit check and the project's syncing status stay the other
  guards.

**A job records its commit.** A runner of this release reads the commit of
its checkout of a git project after its sync and reports it with the job's
completion (`scm_revision`), also when the job fails after the sync. The
job page shows it in a **Commit** row, short, with the full commit in its
title, and says whether the server's copy is at the same commit:
`The server's copy of the project is at the same commit.` or
`The server's copy of the project differs: it is at <commit>.` A
**Playbook** row names the playbook the job was launched with and links it
to the reader (**View playbook**) for those who may read the project's
files. Both go by the project the job was launched in: a user who may not
see that project, as after its job template moved to another team's
project, sees the commit without the comparison and the link.

Every job of the API has `scm_revision` (`GET /api/v1/jobs` and
`/api/v1/jobs/{id}`, and the answers of `POST /api/v1/jobs` and
`POST /api/v1/jobs/{id}/cancel`); one job, not the list, adds `playbook`,
`project_id` (null for a caller who may not see it) and `server_commit`,
the commit of the server's copy when there is one to compare.

A job has no commit when it ran before the update, in a manual project, on
a runner of an older release, or when its sync failed. The server stores
none for a value of another shape, which never fails the completion, and
none for a job whose launch names no git project. A job put back in the
queue (`JOB_RECLAIM_MODE=requeue`) loses the commit of its stuck run.
Update the runners to get commits (see
[runners.md](runners.md#network-requirements)).

**Only admins set the directory of a manual project.** Up to 2.15.3
everyone with `project.create` or `project.update`, operators by default,
set a manual project's directory to any directory on the server, and a new
project belongs to no team, so every signed-in user may see it. An
operator could point one at the checkout of another team's git project
(`runtime/projects/<id>`) and read its files through the project page,
Parse Inventory, lint and the vault scan. Now:

- Setting or changing the directory of a manual project, making a project
  manual (a new manual project included) and changing the `local_path` of
  a git project need the new permission `project.local-path` ("Set the
  server directory of manual projects"), which the update grants to admin
  only. Operators no longer create manual projects. On the edit form of a
  manual project the **Local Path** field is disabled for them, with the
  hint `Only administrators set the server directory of a manual project.`,
  and their save keeps the stored directory; the **Type** of the form
  offers them no **Manual (no SCM)**, except on the edit form of a manual
  project. A form that sets one anyway, or switches a project to manual,
  gets that message as the field's error, and the API answers `403` with it to `POST /api/v1/projects` of a
  manual project and to a `PUT` that makes a project manual; nothing is
  saved (see
  [troubleshooting.md](troubleshooting.md#the-local-path-of-a-manual-project-is-disabled-only-administrators-set-it)).
- For everyone, admins included, a manual project's directory may not lie
  inside the checkout of another project
  (`The directory lies inside the checkout of another project.`), which is
  `runtime/projects/<ID>` of another project, nor be `runtime/projects`,
  which holds the checkouts of all projects, or a directory above it, such
  as `runtime`, `@runtime` or `/var/www`
  (`The directory holds the checkouts of all projects.`). A directory in
  `runtime/projects` whose name is no number, such as
  `runtime/projects/playbooks`, is no checkout and is allowed. The rule reads
  the directory as it is named, with `.` and `..` resolved, and where it
  really is after symlinks; a directory in the checkout of another project
  is refused by its name even where the server does not have it, as a
  runner may. It is checked on every save, as the error of the **Local
  Path** field or the `422` of `PUT /api/v1/projects/{id}`, and whenever the
  directory is read: the project page says it instead of listing files,
  and Parse Inventory, lint and the vault scan say it instead of reading
  (see
  [troubleshooting.md](troubleshooting.md#saving-a-manual-project-is-refused-the-directory-belongs-to-other-projects)).
- A job of such a project fails when a runner claims it, before any
  credential is decrypted, with a log such as
  `Job aborted before execution: the directory of manual project #12 "web" is refused: The directory lies inside the checkout of another project. Ask an administrator to set another directory in the project settings, then launch the job template again. The job did not run: no credentials were decrypted or sent to the runner.`;
  its `job.finished` audit entry records
  `claim_refusal: project_directory_refused` and `project_id` (see
  [troubleshooting.md](troubleshooting.md#job-aborted-before-execution-the-directory-of-the-manual-project-is-refused)).
- A job of a git project runs in the project's checkout
  (`runtime/projects/<id>`), whatever `local_path` the project had stored,
  before its first sync too: up to 2.15.3 such a job ran in
  `/tmp/ansilume/projects`, which every git project shared before its
  first sync.

The rule cannot see a runner's own filesystem: a manual project's directory
that is a symlink into a checkout only on a runner, where the server cannot
follow it, is not refused there. Only admins set such directories now.

**Manual projects whose directory is refused.** After the update, an admin
checks the manual projects. This read-only query, with the database client
of the `db` container or your own client for an external database, lists
them with their directories as stored and who created them; on a default
installation it lists the Selftest project, whose directory
`/var/www/ansible/selftest` is allowed:

```bash
docker compose exec db sh -c 'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'
```

```sql
-- Manual projects with their directories
SELECT p.id, p.name, p.local_path, p.created_by, u.username AS creator
FROM project p
JOIN user u ON u.id = p.created_by
WHERE p.scm_type = 'manual'
ORDER BY p.id;
```

Open the page of each project it lists: a refused directory shows
`The directory lies inside the checkout of another project.` or
`The directory holds the checkouts of all projects.` in place of its
playbooks and repository structure, as `note` of
`GET /api/v1/projects/{id}/files` does. Give such a project a directory of
its own: copy the files it should hold to a directory outside
`runtime/projects/<ID>` of another project, mounted into the app and the
queue-worker or kept in `runtime/projects` under a name that is no number
(see [deployment.md](deployment.md#architecture)), and set it on the project's
edit form; or make it a git project of the repository it read. Until then
every save of it is refused, a rename included, and its jobs fail at the
claim. What such a project read before the update stays where it was
stored: the hosts that Parse Inventory stored for its file inventories, its
vault entries, and the lint output of the project and its job templates.
Click **Refresh** (Parse Inventory) on each of its file inventories,
**Rescan** and **Run Lint** on the project page, and **Run Lint** on each
of its job templates (or save each): each stores the refusal in place of
what it read.

**Custom roles.** The update grants `project.read-files` to operator and
admin and `project.local-path` to admin, and changes no other role. A
custom role that holds `project.create` or `project.update` no longer
creates manual projects or sets their directories: add
`project.local-path` to it only if its users should choose which directory
on the server a project reads, as an admin does. A custom role whose users
should read the files of projects needs `project.read-files`. A role that
contains the operator role reads files too. A custom role that held every
permission of the operator role without containing it, such as a help
desk's that manages operators, can no longer assign `operator`
(`You cannot assign the role "operator": it grants permissions you do not hold.`)
or change or delete the users who hold it
(`You cannot change or delete this user: they are a superadmin, or a role assigned to them grants permissions you do not hold.`)
until an admin adds `project.read-files` to it, which also lets its users
read the files of the projects they see.

**Database.** The update runs two migrations:

- `m000096_000000_add_project_file_permissions`: the permissions
  `project.read-files` and `project.local-path`, with their grants. It
  changes only the roles; running it again changes nothing, and a
  permission that exists keeps its description.
- `m000097_000000_add_job_scm_revision`: the column `scm_revision` of
  `job` (`VARCHAR(64)`, null); jobs from before the update have none.

**Going back.** To go back to 2.15.3, first revert the migrations of this
release, with this release and before you start 2.15.3: once it runs it
cannot revert them, as it has not their code. `migrate/down 2` reverts
`m000097` and `m000096`:

```bash
docker compose exec -u www-data app php yii migrate/down 2 --interactive=0
```

An installation the quickstart made from source adds
`-f docker-compose.prebuilt.yml`, as to each `docker compose` command. It
drops the commits that jobs recorded and removes both permissions with
their grants, from custom roles too: updating again grants
`project.read-files` to operator and admin and `project.local-path` to
admin only. Then pin 2.15.3 (`ANSILUME_IMAGE_TAG=2.15.3`, see
[Rollback](#rollback)); a source installation started from
`docker-compose.yml` goes back with `git checkout v2.15.3` and step 3 of
[Manual update — source (git)](#manual-update--source-git), and the deploy
role with `ansilume_version: "v2.15.3"`. Runners of this release keep
working with 2.15.3: it ignores the `scm_revision` of their completions and
completes the job as before.

Going back also brings back what this release fixes: operators set the
directories of manual projects again, and a manual project's directory may
again lie inside the checkout of another project or hold the checkouts of
all projects, which the project page, Parse Inventory, lint and the vault
scan then read and its jobs run in. Pin 2.15.3 only for as long as you
must. Going back to 2.15.1 needs the same `migrate/down 2`. Going back
further, `migrate/down 7` with this release reverts these two migrations,
`m000095` and the four of 2.15.0, as going back to 2.14.0 needs, and
`migrate/down 8` `m000090` too, as going back to 2.13.1 or older needs;
the rest is as **Going back** of
[After updating from 2.15.1 or older](#after-updating-from-2151-or-older-php-8513-schedules-in-cuba)
says.

---

## After updating from 2.15.1 or older: PHP 8.5.13, schedules in Cuba

**PHP 8.5.13 fixes security flaws.** The app and runner images run PHP
8.5.13 of 2026-11-19 instead of PHP 8.5.12, the PHP of the images of
2.15.1. They build on `php:8.5-fpm` and `php:8.5-cli` as before, which
bring PHP 8.5.13 now. Of the flaws that 8.5.13 fixes, these concern
Ansilume:

- **PHP-FPM**, which answers every request of the web UI and the API
  behind nginx: request smuggling through a request body that the script
  does not read (CVE-2026-129289), and a use-after-free in its event loop
  through which code that runs as `www-data` in the app container could
  raise its rights to those of PHP-FPM's master process, which runs as
  root (CVE-2026-129291). Its status page, whose fields 8.5.12 did not
  escape (CVE-2026-129292), is off in the images: they set no
  `pm.status_path`.
- **Sessions**, which the web UI keeps in Redis through PHP's session
  functions: a use-after-free when the end of a session is interrupted
  (CVE-2026-129481), and CVE-2026-115560, a mismatch of session
  serializers, which PHP had not fixed when 2.14.0 turned off upload
  progress against it (see **PHP-FPM tracks no upload progress** under
  [After updating from 2.13.1 or older](#after-updating-from-2131-or-older-php-85-time-zone-data-csv-exports-whole-numbers)).
  `session.upload_progress.enabled = Off` stays, as Ansilume shows no
  upload progress. The flaw of session files (CVE-2026-126714) does not
  reach Ansilume, which keeps no session in a file.
- **The engine and the time zones**, in every PHP process of the server
  and the runners: use-after-frees in the backtraces of magic methods
  (CVE-2026-129474), which Yii's components use throughout, in the
  backtrace of a fatal error after shutdown (CVE-2026-129182), and in
  PHP's cache of time zones (CVE-2026-129496), in which Ansilume computes
  the runs of schedules. PHP rates the first and the last as possible
  remote code execution.
- **The requests of the runners**: a runner sends its requests to the
  server with PHP's HTTP stream wrapper (`file_get_contents()` with a
  stream context), and hands it `API_URL` as written. The wrapper could
  send what goes to an `https` URL whose scheme is not written in
  lowercase, such as `HTTPS://ansilume.example.com`, in plain text
  (CVE-2026-128064), and a server that answers with folded headers, such
  as one that stands in for Ansilume's on the path of an `http://`
  `API_URL`, could stop it (CVE-2026-127960). The notification channels
  and the outbound webhooks send with curl, which these two do not
  concern.

The other flaws that 8.5.13 fixes are in parts that Ansilume does not use:
PHP-CGI, SOAP, the signatures of Phar archives, the DOM serializer and the
URI extension. Check the PHP and its time zone data after the update, in
the app and in each runner container (`runner-1` in Ansilume's compose
files, `runner` in
[runners.md](runners.md#docker-compose-standalone-runner)):

```bash
docker compose exec -u www-data app php -r 'echo PHP_VERSION, " ", timezone_version_get(), PHP_EOL;'         # 8.5.13 2026.6
docker compose exec -u www-data runner-1 php -r 'echo PHP_VERSION, " ", timezone_version_get(), PHP_EOL;'    # the same for each runner
```

- **Prebuilt images:** the update pulls the images of this release; there
  is nothing else to do. This holds for an installation the quickstart
  made from source too: it runs `docker-compose.prebuilt.yml`. Update the
  runner on every other host too, with `docker compose pull` and
  `docker compose up -d` there: a pulled image takes effect only once the
  container is created anew. Pin no server or runner to 2.15.1 or older
  (`ANSILUME_IMAGE_TAG`).
- **Source installations** started from `docker-compose.yml`: step 3 of
  [Manual update — source (git)](#manual-update--source-git) builds the
  images on the current `php:8.5-fpm`, as every build pulls its base image
  (`pull: true`), and creates every container anew: they run PHP 8.5.13
  then. A `docker compose up -d` without `--build` keeps the images of
  2.15.1, with PHP 8.5.12.
- **The deploy role** builds the images at each run (`build: always`) on
  the current base images (`pull: true`), or pulls the images of this
  release with `ansilume_use_prebuilt_images`.
- **Images of your own:** one built `FROM` the Ansilume images gets PHP
  8.5.13 with its next build on the images of this release, and one built
  from the Dockerfiles on a build that pulls its base image
  (`docker build --pull`).
- **A runner installed without Docker** (see
  [runners.md](runners.md#running-without-docker)) runs the PHP of its
  host, which the update does not change: update that PHP to 8.5.13 once
  your packages bring it (packages.sury.org, `ppa:ondrej/php`, Remi's
  repository or your distribution), check the PHP its service starts
  (`/usr/bin/php -v`), and restart the runner
  (`sudo systemctl restart ansilume-runner`): the runner that runs keeps
  the PHP it started with. Until then write the scheme of its `API_URL` in
  lowercase in its `.env`, `https://`, not `HTTPS://`, and restart it too:
  the runner reads `.env` only when it starts.

A runner on PHP older than 8.5.13 (the runner images of 2.15.1 and every
release before it, those of 2.13.1 on PHP 8.3 too, and a runner without
Docker on an older PHP of its host) whose `API_URL` starts with
`HTTPS://`, or with `https` in another mix of cases, may have sent its
secrets in plain text and received the credentials of its jobs so: its
runner token, and, when it registers itself, `RUNNER_BOOTSTRAP_SECRET`.
Write the scheme in lowercase, regenerate its token and rotate those
credentials, as for a runner on plain HTTP (see
[runners.md](runners.md#plain-http-warning)). When it registered itself,
set a new `RUNNER_BOOTSTRAP_SECRET` on the server and on every runner
that uses it, as whoever has the secret registers runners: delete the
runners you did not register, and check the audit log for `runner.created`
and `runner.reregistered` entries you cannot account for.

**The nginx image takes the fixes of its Alpine branch.** The prebuilt
nginx image installs the updates of its Alpine branch when it is built
(`apk upgrade --no-cache`). `nginx:1.30-alpine-slim` of 2026-11-18 still
had OpenSSL 3.5.9-r0 and zlib 1.3.2-r1, while Alpine 3.24 had 3.5.9-r1 and
1.4-r0 with fixes of high and critical severity (CVE-2026-95692,
CVE-2026-95691, CVE-2026-107496, CVE-2026-88823, CVE-2026-4738). The
release scan stopped 2.15.2 for them: its images were built, but it has no
GitHub release, and `latest` stayed on 2.15.1. Do not install or pin
2.15.2; this release has its changes. The development stack
(`docker-compose.yml`) and the deploy role without
`ansilume_use_prebuilt_images` run `nginx:1.30-alpine-slim` as Docker Hub
publishes it, and get these fixes once Docker Hub builds it anew
(`docker compose pull nginx`, then `docker compose up -d nginx`).

**Schedules in Cuba run at their time again.** PHP brings its own time
zone data: PHP 8.5.12, which 2.15.1 runs on, has 2026.5 (IANA's 2026e),
and PHP 8.5.13 has 2026.6 (IANA's 2026f, of 2026-10-27). 2026.5 turns the
clocks of Cuba, `America/Havana` and its alias `Cuba`, back to UTC-5 on
2026-11-01 and forward to UTC-4 again on 2027-03-14, as the data of 2.13.1
and older releases do. By 2026.6 Cuba stays at UTC-4 from 2026-03-08 until
2027-11-07 and turns its clocks back to UTC-5 then, as before; from then
on the two agree. Between 2020 and 2040 they differ in no other zone. So
2.15.1 stores and runs the schedules in Cuba an hour late from 2026-11-01
to 2027-03-14: 9:00 at 14:00 UTC, where 9:00 in Havana is 13:00 UTC.
The notes of the update from 2.13.1 warned of it (see
[After updating from 2.13.1 or older](#after-updating-from-2131-or-older-php-85-time-zone-data-csv-exports-whole-numbers)).

The update (migration `m000095_000000_recompute_schedule_next_runs_for_cuba`)
computes anew the next run of every schedule in `America/Havana` and
`Cuba` that is not yet due, as the update from 2.13.1 did for the zones
it changed (`m000090`): a next run that 2.15.1 stored an hour late moves
to its time. An update in the hour after a run's time, where 2.15.1 has
that run an hour later, does not lose the run: when its time came after
the schedule's last run and its last change, the schedule's next run
becomes the moment of the update, so the scheduler launches it as soon as
the migrations have run, and the runs after it at their times. The same
holds for a run that 2.15.1 stored after a run it launched an hour late,
as 9:00 of `0 8,9 * * *` after 8:00. A change after that time (a save,
enabling the schedule) counts as it does without the update: the schedule
runs from the change on. A disabled schedule launches nothing and owes no
run: it gets the first run after the update, and enabling it computes its
next run from then on. A schedule that is due keeps its next run, which
the scheduler launches at once, one run for all the runs that passed; a
schedule whose next run cannot be computed, or that changed meanwhile,
keeps its next run too.

Schedules in other zones keep their next runs, those in
`America/Puerto_Rico` too. An update from 2027-03-14 06:00 UTC on (2:00
in Havana) moves nothing: from then on the next runs 2.15.1 stores are
the same by both data. An update from 2.13.1 or older runs `m000090`
first, which replaces the next run 2.13.1 stored: a run that passed in the
hour before the update still comes, but not the second run of
`0 8,9 * * *` after 2.13.1 launched the first an hour late. The migration
prints how many next runs moved, and how many of them to the moment of
the update, as in
`Computed anew the next runs of the schedules in America/Havana and Cuba that are not yet due, with time zone data 2026.6: 2 moved, 1 of them to now for a run that passed in the past hour.`

With time zone data older than 2026.6, as that of PHP 8.5.12, the
migration moves nothing and says so:
`Moved no next run: the time zone data 2026.5 of this PHP turns the clocks of America/Havana and Cuba back on 2026-11-01, which 2026.6 and later do not.`
It does so when the app container starts the new code on PHP 8.5.12: in
a source installation whose app container starts again after `git pull`
before step 3 has built the images, or on an image of your own built on
an older base. The migration counts as applied all the same, and each next
run stored for a time from 2026-11-01 to 2027-03-14 stays an hour late
until its schedule has run. Once the app container runs PHP 8.5.13, run
the migration once more, as **Going back** below says for an update after
going back.

The notes of the update from 2.13.1 suggested `America/Puerto_Rico`, at
UTC-4 all year, for schedules at Cuba's times until a release brings
2026f: change such schedules back to `America/Havana` now. Puerto Rico
stays at UTC-4, while Cuba turns its clocks back to UTC-5 on 2027-11-07:
from then on such a schedule would run an hour early by Cuba's clocks in
Cuba's winter. The update does not change their zone. Changing a
schedule's time zone makes the user who saves it the user it runs as, who
then never approves its runs; the schedule runs from that save on.

**Going back.** Going back to 2.15.1 needs nothing for the database:
`m000095` changes no schema, its `migrate/down` changes nothing, and
2.15.1 launches the next runs the update stored at those times. The
prebuilt images of 2.15.1 run PHP 8.5.12, with the flaws that 8.5.13
fixes, on the server and on every runner that runs them, and compute the
runs in Cuba with 2026.5 again: every run after the next one an hour late,
until 2027-03-14. Pin them (`ANSILUME_IMAGE_TAG=2.15.1`, see
[Rollback](#rollback)) only for as long as you must. A source installation
started from `docker-compose.yml` goes back with `git checkout v2.15.1`
and step 3, and the deploy role with `ansilume_version: "v2.15.1"` (without
`ansilume_use_prebuilt_images`): both build 2.15.1 on the current
`php:8.5-fpm`, that is on PHP 8.5.13, with its fixes and its time zone
data. To go back further than 2.15.1, first revert the migration of this
release with this release,
`docker compose exec -u www-data app php yii migrate/down 1 --interactive=0`,
which changes nothing: 2.15.1 does not have the migration, so its
`migrate/down` cannot revert it, nor the migrations before it. Going back
to 2.14.0, `migrate/down 5` with this release reverts it and the four
migrations of 2.15.0 together; the rest is as **Going back** of
[After updating from 2.14.0 or older](#after-updating-from-2140-or-older-redis-810-outbound-http-workflow-notifications-mattermost-lint-in-the-background-recovered-failures)
says. Going back to 2.13.1 or older, run `migrate/down 6` instead, which
reverts `m000090` too, whose down changes nothing either: the next update
then runs it again and computes anew the next runs that 2.13.1 put an hour
off in its zones. Without it, the advice of the 2.13.1 notes to run
`m000090` again does not apply, as `m000095` is the newest migration then,
and those next runs stay off until their schedules have run.

Updating again after going back keeps the next runs that 2.15.1 computed
meanwhile, as `m000095` ran already: one that 2.15.1 computed an hour late
in Cuba stays so until its schedule has run. Right after that update, run
the migration once more, which computes them anew, while it is the newest
one: when
`docker compose exec -u www-data app php yii migrate/history 1` names
`m000095_000000_recompute_schedule_next_runs_for_cuba`,
`docker compose exec -u www-data app php yii migrate/redo 1 --interactive=0`
reverts it, which changes nothing, and runs it again. `migrate/redo 1`
redoes the newest migration, whichever it is. An installation the
quickstart made from source adds `-f docker-compose.prebuilt.yml` to these
commands, as to each `docker compose` command.

---

## After updating from 2.14.0 or older: Redis 8.10, outbound HTTP, workflow notifications, Mattermost, lint in the background, recovered failures

**Security fix: notification channels sent to more than http and https.**
Up to 2.14.0 the HTTP notification channels (Slack, Microsoft Teams,
Webhook, Telegram, PagerDuty) took a URL of any scheme that curl knows, and
the error of a send that failed held the start of what the other side
answered. **Send Test** showed that error,
`POST /api/v1/notification-templates/{id}/test` answered it, and the
`notification.failed` audit entry kept it. So a user who may create or
change notification templates, operators by default, could make the app
container read local resources, and read the start of them in those
places. An error could also hold a secret that the endpoint echoed, such as
the ID of an incoming webhook that Mattermost repeats in its errors. The
outbound webhooks (**Webhooks**) followed redirects, a POST turning into a
GET, took any status line with a "2" in it for a success, a `502`
included, and logged PHP's warning text, which held the full URL.

The HTTP channels and the outbound webhooks now send through one HTTP
client: only to absolute `http` and `https` URLs, following no redirect (a
`3xx` answer is an error), with TLS always verified, within 5 seconds for
the connection and 15 for the whole request, and reading at most 64 KiB of
an answer. Its errors name only the HTTP status, or why no answer came,
such as `WebhookChannel: HTTP 404.` or
`WebhookChannel: Could not connect (curl error 7).`, and never the URL, a
header or what the endpoint answered. A template is saved only with http
and https URLs (`webhook_url must be an http or https URL.`), a Mattermost
template only with https. An outbound webhook succeeds only on a `2xx`
answer. Also fixed: the creator of a notification template (`created_by`)
could be set through a field of the edit form; the server sets it, and no
form or request body.

Who must act:

- A template stored with a URL of another scheme fails every delivery
  (`SlackChannel: The URL must use http or https.`), and its next save is
  refused until its URL is an http or https URL. Change such URLs.
- The audit log is immutable: `notification.failed` entries of 2.14.0 and
  older keep the answers they held. Look through them for what the app
  container read and for secrets, and rotate the incoming-webhook URL of
  every channel whose ID or token appears there.
- An endpoint whose certificate an internal CA issued needs that CA in
  `OUTBOUND_CA_BUNDLE`, a PEM file that the app, the queue-worker, the
  notification-worker and the schedule-runner can read (the deploy role:
  `ansilume_outbound_ca_bundle`); see
  [notifications.md](notifications.md#outbound-http). There is no way to
  turn TLS verification off, and the system's CAs stay trusted.

**Redis 8.10.** The bundled Redis of `docker-compose.prebuilt.yml`, of
`docker-compose.yml` and of the deploy role (`ansilume_redis_image`) runs
`redis:8.10-alpine` instead of `redis:7.2-alpine`. Redis 7.2 still gets
fixes, but its image stays on Alpine 3.21, whose support ends on
2026-11-01: since January 2025 Redis has moved no line of its images to a
newer Alpine. 8.10 is the newest stable line of Redis, on Alpine 3.23,
which gets fixes until 2027-11-01. Ansilume's sessions, cache, queue and
health checks work on it as on 7.2.

**Redis keeps its data in the volume `redis_data`.** Redis keeps its data
in `/data`: the sessions, the cache and the queue of project syncs. The
image of Redis 7.2 declares `/data` a volume, so Docker gave it an
anonymous volume, which Docker Compose carries over to a new container only
while the new image declares that volume too. The images of Redis 8.6 and
later declare none: without a volume of its own, Redis 8.10 would lose its
data with every new container, at every update that pulls a new 8.10
release, every `docker compose up -d --force-recreate` and every run of the
deploy role's restart handler. So the redis service mounts the named
volume `redis_data` at `/data` now, in all three, which keeps the data
across new containers, and across `docker compose down` and
`docker compose up -d` too. Docker names the volume after the compose
project: `ansilume_redis_data` for the project `ansilume`, which is the
name of the install directory or the deploy role's
`ansilume_compose_project`.

**The update starts Redis empty, once.** The new container starts on the
new volume, which is empty; the data of Redis 7.2 stays in its old volume
(see **The volume of Redis 7.2 stays behind**). The database, with the
jobs, their logs, the schedules and the workflow runs, is not touched.
What you see:

- Everyone is signed out. A user who signed in with **Remember me** is
  signed in again by its cookie; everyone else signs in again.
- A project sync that had not finished is lost, whether it waited in the
  queue or the update interrupted it. The project stays **Syncing** until,
  once 15 minutes have passed since the sync was queued, the maintenance
  run of the schedule-runner marks it **Error**, with the sync error
  `Sweeper recovered stuck sync after 930 seconds (threshold=900).` Sync
  it again on the project's page or with `POST /api/v1/projects/{id}/sync`:
  both queue a sync at once, also while the project shows **Syncing**. The
  **Sync** of the Projects list stays disabled while the project shows
  **Syncing**.
- The cache starts empty and fills again. Lockouts after too many wrong
  two-factor codes end; the artifact cleanup and the sweep of deleted job
  and workflow templates run at the next maintenance run, as the cache
  keeps when they last ran; and the encryption of old survey password
  answers checks the finished jobs once more, which is safe.

**The volume of Redis 7.2 stays behind.** Docker does not remove the
anonymous volume in which Redis 7.2 kept its data, and after the update no
container uses it. It holds the last snapshot of Redis 7.2 (`dump.rdb`),
the sessions among them. Its name is 64 hexadecimal characters; note it
before the update (`ansilume_redis` is the redis container of the compose
files and of the deploy role's default project):

```bash
docker inspect --format '{{range .Mounts}}{{.Name}}{{end}}' ansilume_redis
```

Once the update has come up, remove that volume, and only it, by its
name: `docker volume rm <name>`. Docker refuses to remove a volume that a
container still uses (`volume is in use`). Do not use
`docker volume prune` for it: that removes every anonymous volume that no
container uses, those of other projects on the host too. If you updated
without noting the name, `docker volume ls --filter dangling=true` lists
the volumes that no container uses; the one of Redis 7.2 holds only
`dump.rdb` (`docker run --rm -v <name>:/data:ro redis:8.10-alpine ls /data`).

**Who must act:**

- **Prebuilt images:** the quickstart's update and the manual update
  download the new compose file, which brings the image and the volume.
  This holds for an installation the quickstart made from source too: it
  runs `docker-compose.prebuilt.yml`. Do not run the steps of the manual
  source update there, as they start the development stack of
  `docker-compose.yml`.
- **Source installations** started from `docker-compose.yml`: it has the
  same image and volume, and steps 2 and 3 of
  [Manual update — source (git)](#manual-update--source-git) pull
  `redis:8.10-alpine` and start it on `redis_data`.
- **The deploy role** takes the image from `ansilume_redis_image`,
  `redis:8.10-alpine` now, and mounts `redis_data` whenever it runs the
  local Redis (`ansilume_redis_local`). An inventory that sets
  `ansilume_redis_image`, to `redis:7.2-alpine` as the role's default was
  or to a copy in a registry of your own, keeps that image: set it to
  `redis:8.10-alpine`, or a copy of it, or remove the setting. Redis 7.2
  starts on the new volume as well, empty once, and Redis 8.10 loads what
  it wrote there when the image moves later. An image of Redis 8.6 or
  later, which lost its data with every new container, keeps it now.
- **An external Redis** (`REDIS_HOST` names a Redis of your own) is not
  changed by the update, and Ansilume keeps working with it as before: its
  sessions, cache and queue stay there, and nobody is signed out. The redis
  container of `docker-compose.prebuilt.yml` and `docker-compose.yml`
  still starts, on Redis 8.10 with its volume, and holds nothing; the
  deploy role with `ansilume_redis_local: false` runs none.

What to do:

1. Before the update, note the name of the volume of Redis 7.2 (see **The
   volume of Redis 7.2 stays behind**), and tell your users that they will
   be signed out.
2. Update. With the deploy role, set `ansilume_redis_image` to
   `redis:8.10-alpine` first where your inventory sets it.
3. Check that Redis 8.10 runs on `redis_data`:

   ```bash
   docker compose exec redis redis-server --version    # Redis server v=8.10.3 or later
   docker inspect --format '{{range .Mounts}}{{.Name}} {{.Destination}}{{end}}' ansilume_redis    # ansilume_redis_data /data
   ```

4. Sync the projects that show **Syncing**, on their pages or with
   `POST /api/v1/projects/{id}/sync`; once they show **Error** with
   `Sweeper recovered stuck sync after …`, 15 minutes after the sync was
   queued, the **Sync** of the Projects list works too.
5. Remove the volume of Redis 7.2 by its name.

**The modules of Redis 8.** On amd64 and arm64 the images of Redis 8 load
the modules RediSearch, RedisJSON, RedisTimeSeries and RedisBloom at every
start, and offer no setting to leave them out. Ansilume uses none of them.
Redis takes about 15 MB more memory when idle (22 MB instead of 8 MB), its
image is larger (about 40 MB to download instead of 16 MB, 162 MB on disk
instead of 57 MB), and its log shows the modules' lines at every start.
Whoever reaches Redis with its password can call their commands too. With
`docker-compose.prebuilt.yml` and the deploy role, Redis stays on the
network of the server's containers, which the runners do not join;
`docker-compose.yml` also publishes it on the host, at `DEV_BIND_ADDRESS`
(`127.0.0.1` by default) and `REDIS_PORT` (6379), where every process of
the host reaches it, and with `DEV_BIND_ADDRESS=0.0.0.0` every machine that
reaches the host. Without `REDIS_PASSWORD`, as in the development stack
unless you set one, whoever reaches Redis calls every command without a
password, those of the modules too, and Redis 8.10 also logs
`# WARNING: Redis does not require authentication and is not protected by network restrictions. Redis will accept connections from any IP address on any network interface.`
at every start (see **Redis can require a password** under
[After updating from 2.4.6 or older](#after-updating-from-246-or-older-runner-network-redis-password-maintenance)).

**The license of Redis 8.** Redis 8 is available under the RSALv2, the
SSPLv1 or the AGPLv3, at your choice, where Redis 7.2 was under the
3-clause BSD license (see https://redis.io/legal/licenses/). Ansilume runs
Redis's image unchanged, in a container of its own, and contains no Redis
code. Where your organisation reviews the licenses of what it runs, review
this one.

**Notifications of workflow runs and their steps.** Three new events,
offered to every channel: `workflow.step_started` and
`workflow.step_succeeded` (info: a step's job was launched, its approval
requested or its pause reached; its job succeeded, its approval was granted
or its pause was resumed), and `workflow.waiting` (warning: the run waits
for an approval or for someone to resume it). `workflow.step_failed` is now
also sent for a step that could not start (an unknown step type, a refused
or failed launch, a missing approval rule), and `workflow.canceled` once
the cancel has ended the running steps. Each event fires once per change,
also when a loop runs a step again; a refused change, such as a second
report of a job that ended, fires nothing.

Every workflow event carries the run's link and progress
(`{{ workflow.url }}`, `{{ workflow.steps_done }}`,
`{{ workflow.steps_total }}`), what the run page says
(`{{ workflow.reason }}`, such as
`Job #42 of step "Deploy" waits for approval.`) and its step
(`{{ step.position }}`, `{{ step.name }}`, `{{ step.type }}`,
`{{ step.waiting_for }}`, ...). The job and approval events of a workflow
step carry them too, to a template whose user may see the run's workflow.
Every approval event links its request (`{{ approval.url }}`), and every
event has `{{ event_id }}` (32 hexadecimal digits, the same for every
template the event reaches) and `{{ occurred_at }}` (Unix time).
[notifications.md](notifications.md#events) lists every event and
variable.

Each template has two new options:

- its workflows: all workflows (the default), or only the runs of the
  workflow templates it names (`workflow_scope` `selected`,
  `workflow_template_ids`), for their workflow events and the job and
  approval events of their steps. A selection whose workflow templates were
  all deleted reaches no run;
- its level: `all` (the default), or `essential`, which of the workflow
  events delivers only `workflow.step_failed`, `workflow.waiting` and the
  run's end.

Existing templates keep level `all` and every workflow.

**A template delivers only what the user it delivers as may see.** Every
notification template now delivers as a user, **Delivers as** on its page
and `delivers_as` in the API: the user who last changed what it delivers or
where to, its channel, its destination (such as a webhook URL, a bot token
or a channel), its events, its level or its workflows. A new template
delivers as its creator. That user must be active, hold the permission of
the event's group (`job.view`, `workflow.view`, `approval.view`,
`project.view`, `job.launch` for `schedule.failed_to_launch`,
`runner-group.view` for the runner events) and see the event's object, a
team-restricted project included. It is checked when the event happens and
again when the delivery is sent, with the roles as they are then: the
queue-worker and the notification-worker read them anew for each job. Without team-restricted projects nothing
changes: every active user sees what their roles allow. With them, a
template of an operator of one team no longer delivers the events of
another team. Before, any template delivered every event it listened to, so
whoever edited an admin's template chose where the events of every team
went.

After the update every template delivers as its creator. **A template
whose creator's account is inactive delivers nothing**: the migration names
such templates
(`Notification template(s) #3, #9 deliver as their creator, whose account is inactive: they deliver nothing until someone saves them.`),
the template's page warns, the API answers `delivers_as_inactive: true`,
and `bin/diagnose` lists them under **Notifications**. Saving such a
template, with any change or none (an empty
`PUT /api/v1/notification-templates/{id}` does it), makes whoever saves it
its user. The `notification-template.updated` audit entry of a change
records the user as `delivers_as` `{from, to}`. A user whom a template
delivers as cannot be deleted, as the creator of a template cannot:
deactivate the account instead.

**Notifications are queued and retried by a new service, the
notification-worker.** The process in which an event happens (a runner's
report, a vote, a web request, the maintenance run) now only writes a
delivery for each template that gets the event, and the new service
`notification-worker` (container `ansilume_notification_worker`,
`php yii worker/start --queue=notificationQueue`) sends it from a Redis
queue of its own, so that none waits behind a project sync and a
notification that fails or is slow never holds up a workflow, the end of a
job or a vote. A delivery that fails for a reason that can pass (no
answer, a timeout, a failed TLS connection, the answer `408`, `425`, `429`
or `5xx`) is tried again after 30 seconds, 2, 10 and 30 minutes, then 1, 2
and 4 hours, at most 8 attempts, or after the endpoint's `Retry-After`, up
to an hour; any other answer outside `2xx` fails it at once. The
deliveries of a workflow run go out in the order of their events, so one
that waits for its next attempt holds back the later ones of the same
template and run. The deliveries are kept in the database: the
maintenance run queues again those whose queue message was lost, once the
queue holds no message for the notification-worker to take (while the
worker is away it adds none, so a delivery gets at most one more message),
gives back those whose worker stopped while it sent them, and removes those
that finished more than 30 days ago
(`[maintenance] ran: notification-sweep (repushed=1, reset=0, purged=0)`).
Up to 2.14.0 a notification that failed was not sent again.

A template's page lists its deliveries (event, kind, status, attempts,
last error, what each is about), as does
`GET /api/v1/notification-templates/{id}/deliveries`, each only those the
reader may see. **Send Test** still sends at once, in the process that
serves the page or the API.

The notification-worker runs the app image, with the `.env` of the app,
and needs Redis, the database and outbound connections to the endpoints of
the templates, which the app and the schedule-runner made before. Its log
lines are in its application log: in a git checkout
`runtime/logs/app.log`; with the prebuilt images inside its container
(`docker compose exec notification-worker tail -n 200 /var/www/runtime/logs/app.log`;
an installation the quickstart made from source adds
`-f docker-compose.prebuilt.yml`). `docker compose logs notification-worker`
shows only that it started.

What to do:

- **Prebuilt images** (`docker-compose.prebuilt.yml`, also an installation
  the quickstart made from source): take the compose file of this release,
  which has the service. The quickstart's `--update` downloads it and now
  checks after an install or an update that the queue-worker, the
  notification-worker and the schedule-runner run. With a compose file of
  an older release, the images of this release queue every notification
  and no container sends them; `bin/diagnose` then reports
  `notification-worker: not in the compose file — the app image queues the notifications for it, and no container sends them: take the compose file of this release`.
- **Source installations** started from `docker-compose.yml`: after
  `git pull`, `docker compose up -d --build` builds and starts the
  notification-worker with the others.
- **The deploy role** renders the notification-worker in every combination
  of its settings. Run the role of this release.
- With `OUTBOUND_CA_BUNDLE` and the prebuilt images, mount the CA file into
  the notification-worker too, as into the app, the queue-worker and the
  schedule-runner (see
  [notifications.md](notifications.md#outbound-http)); with the deploy
  role, in the override of its install directory, which the role uses.
- A firewall that lets only some containers reach the endpoints of the
  templates must let the notification-worker through.

**The links of notifications.** Every link of a notification is made from
`APP_URL` alone, never from a request: the notification-worker sends
outside of any request. Without `APP_URL` the links lead to
`http://localhost:8080`, as before; with an empty `APP_URL=` they took the
address of the request in which the event happened, and are paths without
an address now. `bin/diagnose` now warns while `APP_URL` is not set, empty
or a loopback address such as `localhost`. The deploy role had no way to
set it: set the new `ansilume_app_url` (it writes `APP_URL` only when
set).

**New audit actions, and entries without a user.** `notification.skipped`
(a delivery not sent: the user its template delivers as could no longer
see the event when it was to be sent, such as
`Not sent: the user the template delivers as, #12, is inactive.`, or the
template's channel, changed meanwhile, sends nothing for it) and
`notification.throttled` (a call with an unknown trigger token that a
template got no delivery of: `webhook.invalid_token` reaches a template at
most once every 5 minutes; the new variable `{{ trigger.note }}` says so in
the message). Each delivery writes one `notification.dispatched`,
`notification.failed` or `notification.skipped` entry, for its final
outcome, never one per attempt, and these entries carry no user: they name
the template, the channel, the event, the delivery, its kind and its
attempts. A test send writes its entry as before, with the user who sent
it.

**PagerDuty.** `workflow.step_started` and `workflow.step_succeeded` never
raise an incident, so a PagerDuty template gets no delivery of them, and a
**Send Test** of a PagerDuty template whose events are only those fails
with `Test failed: The pagerduty channel sends nothing for workflow.step_started.`.
Every other event raises or resolves the incident it did before; a job's
and an approval's events keep the incident of their job.

**The Mattermost channel.** A new channel, `mattermost`: a bot posts to
one channel through Mattermost's REST API v4, Mattermost 10.11 ESR or
later, over https only. Its config: `server_url`, `bot_token` (a channel
secret, shown as `$encrypted$`, kept only while `server_url` keeps its
stored value: `bot_token: server_url changed; enter the real value.`), the
channel as `channel_id`, or `team` and `channel` (the names in its
address), and an optional `mention`, one user or group mention, never
`@all`, `@channel` or `@here`. Saving asks Mattermost nothing. **Send
Test**, and the first delivery after the server, the token or the channel
changed, check that the token is a bot's (a personal access token is
refused), that the channel exists and that the bot is a member. A workflow
run gets one status post per template, edited as the run moves on, with
the run's events as short replies in its thread; the replies about a wait,
a failed step and a failed or canceled run start with the mention. A
status post that was deleted, or that Mattermost's edit time limit no
longer lets the bot edit, is posted anew. One that Mattermost still has but
does not let the bot edit (a permission scheme without **Edit Posts** for
members) fails its delivery, saying what to allow, and nothing is posted
anew. Setup: allow bot accounts,
create a bot with the Member role, add it to the team and the channel,
copy its token (see
[notifications.md](notifications.md#the-mattermost-channel)). Where
Mattermost's link previews are on, it may show a preview of the Ansilume
page a reply links, mostly the login page.

**Signed webhooks, and two new headers on every webhook request.** Every
request of the webhook channel now carries `X-Ansilume-Event: <event>` and
`X-Ansilume-Delivery: <delivery ID>`, the same on every retry (**Send
Test** sends `test-` and 16 hexadecimal digits). A receiver whose proxy or
firewall lets only known headers through sees two new ones. With the new
optional `signing_secret`, a channel secret kept only while `url` keeps its
stored value (`signing_secret: url changed; enter the real value.`), every
request also carries
`X-Ansilume-Signature: t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<body>">`;
[notifications.md](notifications.md#verifying-the-signature) shows how to
verify it in PHP and Python. The new optional `payload` sends the
template's subject, body and variables as before (`template`, the default)
or the documented event payload (`event`; `webhooks.notificationEvent` in
`web/openapi.yaml`). A header in the config named `X-Ansilume-Signature`,
`X-Ansilume-Delivery` or `X-Ansilume-Event` is refused at save
(`headers.X-Ansilume-Event is set by Ansilume; leave it out.`) and not
sent. Fixed: a header value that was a list or an object failed every
delivery; it is left out. Headers that are no object of header names and
values, which the API took and the channel then ignored, are refused at
save (`headers must be an object of header names and values.`), and so are
a name that is no header name and a value of more than one line: a
template stored with such headers is refused at its next save until they
are fixed.

**Microsoft Teams.** Fixed: the card of a succeeded job was grey, as its
colour went with `successful`, a status no job has. It is green for a
succeeded job, red for a failed or timed-out one and blue for a running
one. **Send Test** samples `job.status` and `workflow.status` as
`succeeded`, the status of a success, no longer as `successful`.

**Channels of your own.** An installation can add notification channels of
its own, a PHP class and a definition in the git-ignored
`config/notification-channels.php`; with the prebuilt images, in an image
built on Ansilume's (see
[notifications.md](notifications.md#channels-of-your-own)). The edit form
offers a channel of your own with its config as JSON. A wrong definition
stops Ansilume at start: its containers do not come up, the health check
fails, and their log shows `Error: ` and the message, which names the
channel and what is wrong. For code
that extends Ansilume: `NotificationTemplate::SECRET_CONFIG_KEYS`,
`SECRET_CONFIG_MAPS`, `URL_CONFIG_KEYS` and `DESTINATION_CONFIG_KEYS` are
gone; read the channel definitions (`ChannelRegistry::installed()`,
`ChannelRegistry::definitionOf()`).

**API.** `GET`, `POST` and `PUT /api/v1/notification-templates` take and
answer `level`, `workflow_scope` and `workflow_template_ids` (only the
workflow templates the caller may see; a `PUT` keeps those it may not,
`workflow_templates_hidden` counts them, and another ID answers 422
`Workflow template(s) not found: #41.`), and answer `delivers_as` and
`delivers_as_inactive`. `events` takes a list of names as well as
comma-separated text. New: `GET /api/v1/notification-templates/{id}/deliveries`.
Fixed: a list or an object for a text field (`{"name": ["x"]}`) answered
500, in the API and in the web form; it answers 422
`name must be a single value, not a list or an object.`

**Fix: a workflow no longer stops when a notification or a webhook
fails.** An error while the notifications or the outbound webhooks of a
step's job were sent, when the job ended, left the step and its run
running: up to 2.14.0 the channels sent in that process too. The run now
goes on, and the log names the error:
`JobCompletionService: the notification of job #42 failed: <error> (SQLSTATE <state>, driver error <code>); its workflow goes on.`

**Saving a job template no longer waits for ansible-lint.** Up to 2.14.0
the web UI ran ansible-lint while it saved a job template, and **Run
Lint** ran it in the request. That took about two seconds for a small
playbook, and up to 180 seconds while another lint run, such as the lint
phase of a project sync, held the lock of the checkout: longer than nginx
waits for php-fpm (120 seconds), so a save that had succeeded could answer
`504`. Now a save of a job template (in the web UI, and now also through
the API), its clone, **Run Lint** and the new
`POST /api/v1/projects/{id}/lint` queue a lint run, which the queue-worker
makes. The page of the template or the project shows **Lint queued** with
when it was queued, keeps the previous result below it, marked as the
previous run, and reloads itself once the new result is stored; while no
queue-worker runs, it says
`No queue worker is running. Start one with: docker compose up -d queue-worker`.
**Run Lint** says `Lint queued for "<project>".` instead of
`Lint completed for "<project>".`. When Redis cannot be reached, the save
stays and a warning says
`Lint was not queued: the queue could not be reached. Try again once it is back.`
A sync lints the project and its templates in its own job, as before. An
output longer than the 65,535 bytes a lint result keeps is stored as its
start and its end, with the line
`[<n> bytes of the output left out here: a lint result keeps at most 65535 bytes, the start and the end of the output.]`
between them; a result that the database refuses all the same is stored as
`The lint result could not be stored: <error>`. Either way the run ends
**Lint queued**: up to 2.14.0 such an output made the save answer `500`.

The API shows the lint state: every job template and project has `lint`,
with `status` (`not-run`, `clean`, `issues`, `vault-skipped`, or null
without a result), `exit_code`, `checked_at` and `queued_at`; one record
(`GET`, and the answers of `POST` and `PUT`) adds `output`.
`POST /api/v1/job-templates` and `PUT /api/v1/job-templates/{id}` now queue
a lint run. `POST /api/v1/projects/{id}/lint` (`project.update` and
operator access) queues one for the project: it answers `202` with the
project's lint state, or `503` when the queue cannot be reached, and is
audited as `project.linted`.

ansible-lint no longer asks GitHub for a newer release. After every run it
asked `https://api.github.com/repos/ansible/ansible-lint/releases/latest`;
without outbound access every run waited for the check's 10-second timeout
(12 seconds per run instead of 2). Ansilume now runs ansible-lint with
`PRE_COMMIT=1`, which skips exactly that check in ansible-lint 26.10. It
still installs the roles and collections of a project's
`requirements.yml` (no `--offline`).

**A manual project's directory must exist in the queue-worker.** The
queue-worker lints manual projects now, not the app. In a git checkout both
see `/var/www`. With the prebuilt images (and the deploy role with
`ansilume_use_prebuilt_images`) they share only `runtime/projects`: a
manual project whose directory is mounted only into the app gets the lint
result `Project path not found: <path>`. Mount it into the queue-worker as
well (see [deployment.md](deployment.md#architecture)). The bundled
selftest is in both images. If a lint stays **Lint queued**, see
[troubleshooting.md](troubleshooting.md#lint-stays-lint-queued).

**Failed jobs that a later run recovered.** The dashboard points at what
still needs attention. A failed or timed-out job is *recovered* once a job
of the same job template succeeded that started after it finished and was
no dry run; the first such job by start time is the one that recovered it.
A job of a higher ID that started in the second the failure finished counts
too, as a retry on the same runner does. The limit, the inventory and the
survey answers of the two runs are not compared. A success that started
before the failure finished does not count, even when it finished later: it
was already running when the failure ended. Canceled and rejected jobs are
no failures.

- **Failed Jobs (last 24h)** lists only the failures that no later run
  recovered. Below it, a muted line says how many failures of the last 24
  hours a later run recovered, for example
  `2 failed jobs of the last 24 hours were followed by a successful run of the same job template.`
  Its link **Show them** opens the job list of those recovered failures:
  the filter **Recovered** with `finished_since`, the start of the 24 hours,
  which the list names (`Only jobs that finished since <time>.`), with
  **Remove this filter**. When a later run recovered every failure, the
  panel goes and only the line remains.
- The panel and the line look back exactly 24 hours. Up to 2.14.0 the
  panel listed the failures since the start of yesterday, up to 48 hours
  back.
- **Jobs Today** turns red only for a failure of today that no later run
  recovered.
- The chart **Job Outcomes** and **Status (7 days)** still count every
  failure.
- The page of a recovered job says
  `A later run of this job template succeeded: #136` and links that run.
- The job list shows `recovered by #136` next to the status of such a job.
  Its new filter **Recovered** lists the recovered failures, or those that
  no later run recovered.

Every job answer of the API has `recovered_by_job_id`: the ID of the run
that recovered a failed or timed-out job, otherwise `null` (`GET` of
`/api/v1/jobs` and `/api/v1/jobs/{id}`, and the answers of
`POST /api/v1/jobs` and `POST /api/v1/jobs/{id}/cancel`).
`GET /api/v1/jobs` takes `recovered=1` for the recovered failures and
`recovered=0` for those that no later run recovered; any other value is no
filter, as for every filter of the list. It also takes `finished_since`, a
Unix time, for the jobs that finished then or later; a value that is no
whole number of 0 or more is no filter. A filter sent as a list
(`status[]=failed`), in the web job list and in the API, is no filter
either; up to 2.14.0 it answered 500.

The analytics' Mean Time To Recovery (`mttr_seconds`, also in
`GET /api/v1/analytics/summary`) runs from each failure to the run that
recovered it, by the same rule. Up to 2.14.0 a dry run that succeeded
counted as the recovery: for job templates that are checked in dry runs
between real runs, MTTR now runs to the next real run and can be higher,
and a failure that only a dry run followed no longer counts in it.

**Database.** The update runs four migrations:

- `m000091`: the outbox `notification_delivery`, the status posts
  `notification_thread` and the workflow filter
  `notification_template_workflow_template`; `level`, `workflow_scope`,
  `channel_state` and `delivers_as` of `notification_template`, with
  `delivers_as` set to `created_by`; and `events` widened to 1024
  characters, as the form allowed: a template of more events failed with a
  server error.
- `m000092`: the index `idx_job_template_status_check_started` of `job`
  (`job_template_id`, `status`, `check_mode`, `started_at`), with which the
  dashboard, the job list and the API read one index entry per failure. On
  a large `job` table it takes a moment.
- `m000093`: the objects a delivery is about, and an index for the 30-day
  purge.
- `m000094`: `lint_queued_at` of `job_template` and `project`.

**Going back.** To go back to 2.14.0, first revert the migrations of this
release, with this release and before you start 2.14.0: 2.14.0 cannot
create a notification template while `delivers_as` exists, and once it
runs it cannot revert them, as it has not their code. `migrate/down 4`
reverts `m000094`, `m000093`, `m000092` and `m000091`:

```bash
docker compose exec -u www-data app php yii migrate/down 4 --interactive=0
```

An installation the quickstart made from source adds
`-f docker-compose.prebuilt.yml`, as to each `docker compose` command. It
drops the deliveries that were not sent yet
(`Dropped 3 notification delivery(ies) that were not delivered yet: they are never sent.`),
the workflow filters and the levels
(`Removed the workflow filter or level of notification template(s) #3: they deliver every workflow event they listen to again.`),
the index of the recovered failures and the marks of queued lint runs,
and keeps `events` at 1024 characters while a template needs it. 2.14.0
sends its notifications itself again, at once and without retries. Its
queue-worker drops the lint runs that are still queued, with
`Rejected queue message for class not on the allowlist: app\jobs\LintTemplateJob`,
which is harmless: save a template again for a new result.

Going back also brings back what this release fixes. 2.14.0's channels
send to URLs of any scheme and show the start of an answer in **Send
Test**, the API and the audit log (see **Security fix** above): pin it only
for as long as you must. Its templates deliver every event they listen to,
whatever the user they delivered as may see, and a signed webhook arrives
unsigned, with the template payload. 2.14.0 has no `mattermost` channel and
no channels of your own: each template of theirs fails every event it
listens to, with a `notification.failed` audit entry each time, so delete
those templates before you go back.

Then keep the compose file of this release and pin the images of 2.14.0
(`ANSILUME_IMAGE_TAG=2.14.0`, see [Rollback](#rollback)): 2.14.0 runs on
Redis 8.10 too, and Redis keeps its data. Keep the notification-worker of
that compose file off: it would run the code of 2.14.0, whose
`worker/start` has no `--queue` (`Error: Unknown option: --queue`), and
restart without end. Turn it off in an override beside the compose file
(`docker-compose.override.yml`; where you have one, add the service to
it), remove its container once, and start:

```yaml
# docker-compose.override.yml
services:
  notification-worker:
    profiles: ["off"]
```

```bash
docker compose rm -sf notification-worker
docker compose up -d
```

An installation the quickstart made from source keeps its checkout of this
release, which holds that compose file, sets the pin in `.env`, and starts
with `docker compose -f docker-compose.prebuilt.yml -f docker-compose.override.yml up -d`,
after
`docker compose -f docker-compose.prebuilt.yml -f docker-compose.override.yml rm -sf notification-worker`:
a command that names its compose files with `-f` reads no other. With the
deploy role, put the override into the install directory, where the role
uses it, and run the role with `ansilume_version: "v2.14.0"`: the role you
run keeps Redis 8.10 and the notification-worker off. Then run
`docker compose rm -sf notification-worker` in the install directory,
where `.env` names the compose files. Remove the override when you update
again.

A source installation started from `docker-compose.yml` builds its images
from the checkout and has none to pin, and `git checkout v2.14.0` brings
back the compose file of 2.14.0, with Redis 7.2. To keep Redis 8.10,
revert the migrations as above, put the override beside
`docker-compose.yml`, where `docker compose` reads it, remove the
container of the notification-worker
(`docker compose rm -sf notification-worker`), then check out the code of
2.14.0 and keep the compose file and the `my.cnf` of this release:

```bash
git checkout v2.14.0
git checkout main -- docker-compose.yml docker/mysql/my.cnf
docker compose up -d --build --force-recreate
```

Since the update after 2.17.2, the compose file of `main` runs MariaDB
12.3, and its `my.cnf` turns off the snapshot isolation of 12.3, which
the code of 2.17.2 and older needs off: take both files, never the
compose file alone. While the database still runs MariaDB 10.11
(`docker compose exec db mariadb --version`), back it up first, as
[After updating from 2.17.2 or older](#after-updating-from-2172-or-older-mariadb-123)
says: the first start of 12.3 upgrades its data directory, which 10.11
cannot use again.

`git checkout main` before the next update then works without a conflict.
Do not edit `docker-compose.yml` by hand on the tag instead:
`git checkout main` then refuses with
`Your local changes to the following files would be overwritten by checkout`
until you discard the edit (`git checkout -- docker-compose.yml`).

Redis 7.2 cannot load what Redis 8.10 wrote. A compose file of 2.14.0 or
older (one downloaded again, `git checkout v2.14.0`, the deploy role of
2.14.0) runs `redis:7.2-alpine`, and Docker Compose gives it the volume
`redis_data` of the container before, as its image declares `/data` a
volume. Redis exits at once, and again after each restart:
`docker compose up -d` ends with
`dependency failed to start: container ansilume_redis is unhealthy`, and
`docker compose logs redis` shows:

```
# Can't handle RDB format version 15
# Fatal error loading the DB, check server logs. Exiting.
```

The same happens when only the image goes back to `redis:7.2-alpine`, in
`docker-compose.yml` or with `ansilume_redis_image`, and `redis_data`
stays. Remove the redis container and the volume, and start Redis again.
`docker volume ls --filter name=redis_data` names the volume when the
project is not called `ansilume`; with the deploy role, run the commands in
the install directory, where `.env` names the compose files and the
project:

```bash
docker compose rm -sf redis
docker volume rm ansilume_redis_data
docker compose up -d
```

In an installation the quickstart made from source, which runs
`docker-compose.prebuilt.yml` and whose `.env` names no compose file, add
`-f docker-compose.prebuilt.yml` to each `docker compose` command: there a
plain `docker compose up -d` builds and starts the development stack of
`docker-compose.yml` in place of your containers, and its runners mount the
install directory, `.env` included.

```bash
docker compose -f docker-compose.prebuilt.yml rm -sf redis
docker volume rm ansilume_redis_data
docker compose -f docker-compose.prebuilt.yml up -d
```

If you ran the plain `docker compose up -d` there already,
`docker compose -f docker-compose.prebuilt.yml up -d --remove-orphans`
creates the containers of `docker-compose.prebuilt.yml` anew and removes
those that only the development stack has: Adminer, mailhog, swagger-ui
and the second runner.

Once the volume is removed, Redis 7.2 starts empty, and everyone is signed
out once more, as at the update: with the compose file of 2.14.0 on an
anonymous volume of its image, with only the image set back on a new
`redis_data`. Removing only the container is not enough: the next update
would load `redis_data` again, with the sessions and the queued syncs from
before going back. Where the compose file names `redis_data`,
`docker compose up -d --renew-anon-volumes` does not help either: it
renews anonymous volumes only. See also
[Redis does not start after going back](troubleshooting.md#redis-does-not-start-after-going-back-cant-handle-rdb-format-version-15).

---

## After updating from 2.13.1 or older: PHP 8.5, time zone data, CSV exports, whole numbers

**The images run PHP 8.5.** The app and runner images, the development
stack and the deploy role build on `php:8.5-fpm` and `php:8.5-cli`
instead of `php:8.3-fpm` and `php:8.3-cli`: PHP 8.3 gets security fixes
until 2027-12-31, PHP 8.5 until 2029-12-31. The app and runner images
install their PHP dependencies on `php:8.5-cli` with the Composer binary
of `composer:2.10`, no longer in the image `composer:2.6`, whose PHP 8.3
refuses them, and the development image has Composer 2.10 too.
`composer.json` requires PHP 8.5, so `composer install` refuses PHP 8.3
and 8.4. In the database only the next runs of schedules change (see
**Schedules in 11 time zones run at their time again**). Check after the
update:

```bash
docker compose exec app php -v    # PHP 8.5
```

- **Prebuilt images:** the update pulls them; there is nothing else to do.
  This holds for an installation the quickstart made from source too: it
  runs `docker-compose.prebuilt.yml`. Do not run the steps of the manual
  source update there, as they start the development stack of
  `docker-compose.yml`.
- **Source installations** started from `docker-compose.yml`: the update
  builds the images on `php:8.5-fpm`, with the Composer binary of
  `composer:2.10`, from Docker Hub (see
  [Manual update — source (git)](#manual-update--source-git)). Until a
  build gets through, the containers of 2.13.1 serve the new code, which
  delivers no webhooks on PHP 8.3, and one that starts again does not come
  up: its `composer install` refuses the new `composer.lock` on PHP 8.3
  (`Root composer.json requires php >=8.5 but your php version (8.3.36)
  does not satisfy that requirement.`, then
  `[entrypoint] ERROR: composer install failed`). Run steps 2 and 3 right
  after `git pull`: step 3 builds every image before it recreates a
  container. When the build fails, fix the cause and run step 3 again, or
  go back to 2.13.1 (`git checkout v2.13.1`) before a container restarts
  (see
  [A container does not start after the update: composer install failed](troubleshooting.md#a-container-does-not-start-after-the-update-composer-install-failed)).
- **The deploy role** builds the images right after its checkout, on
  `php:8.5-fpm` and, for the bundled runners, `php:8.5-cli`, both with the
  Composer binary of `composer:2.10`. When the build fails, the containers
  of 2.13.1 serve the new code with the same hazard: fix the cause and run
  the playbook again, or run it with `ansilume_version: "v2.13.1"` (or the
  release archive of 2.13.1); a `git checkout` by hand is undone by its
  next run. With `ansilume_use_prebuilt_images` it builds nothing.
- **Runners:** runners of 2.13.1, on its images or installed without
  Docker, keep working with the new server; pull the new image for PHP
  8.5 and Debian's fix of brotli (see **The images of 2.13.1 carry a
  brotli flaw**). A runner installed without Docker (see
  [runners.md](runners.md#running-without-docker)) needs PHP 8.5 before you
  update its code: stop it, install PHP 8.5 with `pcntl`, `posix`, `zip`,
  `curl` and `ffi`, check that the `php` its service starts is 8.5, then
  update the code, run `composer install --no-dev` with that `php`, and
  start it. Debian 13 ships PHP 8.4 and Ubuntu 24.04
  PHP 8.3: take PHP 8.5 from packages.sury.org or `ppa:ondrej/php`, and on
  RHEL, AlmaLinux and Rocky Linux from Remi's repository (`php:remi-8.5`);
  Ubuntu 26.04, Fedora 44 and Alpine 3.24 or later ship it (on Alpine 3.23
  `/usr/bin/php` and `composer` are PHP 8.4, see
  [runners.md](runners.md#prerequisites)). On an older PHP,
  `composer install` refuses the new lock
  (`Root composer.json requires php >=8.5 but your php version (8.4.27)
  does not satisfy that requirement.`) and leaves the dependencies of
  2.13.1 in place: PHP 8.3 starts the new code with them, and the runner
  exits at its first request with
  `Error: Call to undefined function app\components\http_clear_last_response_headers()`.
  PHP 8.4 runs the new code with them without a message: the runner
  starts and runs jobs on the dependencies of 2.13.1 until a later release
  needs PHP 8.5.
  A runner that an older PHP starts after `composer install` ran on PHP 8.5
  exits at once with
  `Composer detected issues in your platform: Your Composer dependencies require a PHP version ">= 8.5.0". You are running 8.4.27.`
  (see
  [A runner installed without Docker does not start after the update](troubleshooting.md#a-runner-installed-without-docker-does-not-start-after-the-update)).
  PHP 8.5 brings a php.ini of its own, which sets `variables_order` to
  `GPCS`, as the php.ini of the distributions do: a runner that took its
  settings from its environment, because the php.ini of its old PHP set
  `EGPCS`, exits with `ERROR: API_URL environment variable is required.`;
  put its settings in `.env` and remove them from its unit, where one that
  is left hides the one in `.env` (see [runners.md](runners.md#setup)).
  Keep the old PHP installed until the runner works, where your packages
  allow it, as those of packages.sury.org and `ppa:ondrej/php` do, and
  name the new one in the unit (`ExecStart=/usr/bin/php8.5 yii runner/start`):
  going back is then `git checkout v2.13.1`,
  `composer install --no-dev` with the old `php`, and that line.
  runners.md said to install such a runner in `/opt/ansilume-runner`,
  with its settings in `Environment=` lines of its unit: so installed, it
  does not start on the PHP packages of the distributions. It needs
  `/var/www`, and its settings in `.env` (see [runners.md](runners.md#setup)).
- **Images and overrides of your own:** an image you build `FROM` the
  Ansilume images gets PHP 8.5 with its next build, and the PHP extensions
  it adds must be built anew: one built for PHP 8.3 does not load, and PHP
  warns at every start
  (`PHP Startup: <extension>: Unable to initialize module`, with
  `Module compiled with module API=20230831` and
  `PHP    compiled with module API=20250925`). OPcache is part of PHP 8.5 and
  on in PHP-FPM, as it was: `docker-php-ext-install opcache` and
  `docker-php-ext-enable opcache` fail on PHP 8.5, and
  `zend_extension=opcache` warns at every start
  (`Failed loading Zend extension 'opcache'`); remove them. In a php.ini
  of your own, PHP 8.5 deprecates `report_memleaks`, and
  `register_argc_argv = On` for PHP-FPM; Ansilume needs neither. Nor has
  it `disable_classes` any more: the classes that setting names are no
  longer disabled. An image you build from the Dockerfiles on a base of
  your own, or a `docker-compose.override.yml` that changes the build of
  the PHP services, needs PHP 8.5 as well.

**The images of 2.13.1 carry a brotli flaw.** Their `libbrotli1`
(1.1.0-2+b7), as that of every older image, has CVE-2026-111497, which
CISA lists as exploited. git decodes the answers of `http` and `https`
servers with it: in the queue-worker and on the runners when they sync a
project, and in the app and the queue-worker when ansible-lint installs
the roles and collections that a project's `requirements.yml` takes from
git (on the save of a job template, on **Run Lint** and after every
sync). Whoever runs such a server, or sits on the path of an `http://`
URL, reaches it. The images of 2.14.0 have Debian's fix. Update the
runner on every other host that runs one too, with `docker compose pull`
and `docker compose up -d` there: a pulled image takes effect only once
the container is created anew. Pin no runner or server to a version
before 2.14.0, such as 2.13.1 or `2.13` (`ANSILUME_IMAGE_TAG`). A runner
installed without Docker runs the git of its host: install its
distribution's fixes for brotli (DSA-6582-1, DLA-4855-1, USN-8956-1) and,
after the compromise of eMudhra's intermediate certificates, for
ca-certificates (DSA-6572-1, DLA-4845-1, USN-8944-1). Check the app and
each runner container (`runner-1` in Ansilume's compose files, `runner`
in [runners.md](runners.md#docker-compose-standalone-runner)): an older
version means that the container still runs an image without the fix.

```bash
docker compose exec app dpkg-query -W libbrotli1         # 1.1.0-2+deb13u1 or later
docker compose exec runner-1 dpkg-query -W libbrotli1    # the same for each runner
```

**PHP-FPM tracks no upload progress.** `docker/php/php.ini`, which the app
image and the development stack load, and the deploy role's php.ini set
`session.upload_progress.enabled = Off`. With PHP's default, `On`, PHP's
own session handler wrote a session file to `/tmp` for every multipart
request that named its upload progress field, also from signed-out
visitors, before Ansilume's code ran: the way into CVE-2026-115560, which
PHP has not fixed yet, and which also needs code that switches the
session's serialize handler, as Ansilume does not. Ansilume keeps its
sessions in Redis and shows no upload progress, so nothing else changes.
A php.ini of your own for the app image sets it too.

**Fatal errors carry a stack trace.** PHP 8.5 writes a stack trace under
a fatal error, such as an exceeded time or memory limit, in the PHP error
log and in the runner's output. It leaves the arguments of the calls out
while `zend.exception_ignore_args = On`, which every Ansilume image sets
and a runner installed without Docker needs (see
[runners.md](runners.md#prerequisites)).

**Schedules in 11 time zones run at their time again.** PHP brings its
own time zone data, and a PHP line in security support gets updates of it
seldom: PHP 8.3 got 2026.1 with 8.3.31 (2026-05-07) and none since, so
PHP 8.3.36, which 2.13.1 runs on, has 2026.1, while PHP 8.5.12 has
2026.5. Their rules differ in 14 zones since 1970, and in 11 of them from
2026 on. `Africa/Casablanca` and `Africa/El_Aaiun` are at UTC+0 since
2026-09-20, where 2026.1 has UTC+1 except in the weeks of Ramadan
(2027-02-07 to 2027-03-14, for example): on 2.13.1 their schedules run an
hour early, except in those weeks. From 2026-11-01 `America/Vancouver`
stays at UTC-7, `America/Edmonton`, `America/Inuvik` and
`America/Yellowknife` at UTC-6, and `America/Winnipeg` and
`America/Rainy_River` at UTC-5, as do `Canada/Pacific`, `Canada/Mountain`
and `Canada/Central`, where 2026.1 turns their clocks back an hour every
November and forward again every March: on 2.13.1 their schedules run an
hour late each year from early November to mid-March. `America/Bogota`,
`Asia/Tehran` and `Iran` differ only in 1992 and 1979, which no schedule
reaches.

The update (migration `m000090`) computes anew the next run of every
schedule that is not yet due, as the update from 2.12.2 did: a next run
that 2.13.1 stored an hour off moves to its time. An update in the hour
after a run's time in the Canadian zones, where 2.13.1 has that run an
hour later, does not lose the run: when its time came after the
schedule's last run and its last change, the schedule's next run becomes
the moment of the update, so the scheduler launches it as soon as the
migrations have run, and the runs after it at their times. The same
holds for a run that 2.13.1 stored after a run it launched an hour late,
as 9:00 of `0 8,9 * * *` after 8:00. A change after that time (a save,
enabling the schedule) counts as it does without the update: the
schedule runs from the change on. A disabled schedule launches nothing,
and enabling it computes its next run from then on.

In `Africa/Casablanca` and `Africa/El_Aaiun` the run 2.13.1 launched an
hour early was that of the hour after it, so a next run there never moves
earlier, and one that is an hour early moves to its time, also when it is
due: the schedule runs once, at its time. A schedule there whose runs are
an hour apart, such as `0 8,9 * * *`, still runs 8:00 once more after
2.13.1 launched it at 7:00, as it would without the update.

Elsewhere a schedule that is due keeps its next run, which the scheduler
launches at once, one run for all the runs that passed; a schedule whose
next run cannot be computed, or that changed meanwhile, keeps its next run
too. An update from 2.12.2 or older runs `m000089` first, which replaces
the next run 2.12.2 stored: a run that passed in the hour before the
update still comes, but not the second run of `0 8,9 * * *` after 2.12.2
launched the first an hour late, and in Morocco a schedule whose run
2.12.2 launched an hour early in the hour before the update runs again at
that run's time. The migration prints how many next runs moved, and how
many of them to the moment of the update, as in
`Computed anew the next runs of the schedules that are not yet due, with time zone data 2026.5: 3 moved, 1 of them to now for a run that passed in the past hour.`
Every other time Ansilume computes in these zones follows the new rules
too. The time zone data of your PHP:

```bash
docker compose exec app php -r 'echo timezone_version_get(), PHP_EOL;'    # 2026.5 or later
```

PHP's 2026.5 is IANA's 2026e. IANA's 2026f (2026-10-27) keeps Cuba at
UTC-4 from 2026-11-01, where 2026e turns its clocks back to UTC-5: from
then on schedules in `America/Havana` (or `Cuba`) run an hour late, on
2.13.1 too, until an Ansilume release brings a PHP with 2026f and
computes their next runs anew. Until then a schedule in
`America/Puerto_Rico`, at UTC-4 all year, runs at Cuba's times, also
before 2026-11-01; change it back to `America/Havana` once that release
runs. Changing a schedule's time zone makes the user who saves it the
user it runs as, who then never approves its runs.

**CSV exports use RFC 4180 quoting.** The analytics CSV exports, **Export CSV**
on the analytics page and `GET /api/v1/analytics/{report}?format=csv`,
would answer with a server error on PHP 8.4 and later, which deprecate how
they called `fputcsv()`
(`fputcsv(): the $escape parameter must be provided as its default value will change`).
They quote fields as RFC 4180 says now, without an escape character: a
quote inside a field is doubled, and a backslash is an ordinary character.
Each line still ends with a line feed, where RFC 4180 ends a line with a
carriage return and a line feed. Only fields with a backslash change:
`C:\temp\x`, which 2.13.1 wrote as `"C:\temp\x"`, is written as it is,
and `a\"b`, which 2.13.1 wrote as `"a\"b"` and spreadsheet tools and
other RFC 4180 readers read as `a\b"`, is written as `"a\""b"`, which
they read back as it was. A reader
that relied on PHP's backslash escape, such as `fgetcsv()` and
`str_getcsv()` with their default escape or Python's `csv` with
`escapechar='\\'`, must read RFC 4180 now.
`GET /api/v1/analytics/{report}?format=csv` answered `500` on every
version (`Response content must not be an array.`); it answers `200` now,
with `Content-Type: text/csv; charset=UTF-8` and
`Content-Disposition: attachment; filename="analytics-approvalSummary-2026-10-26.csv"`,
the report named as in the API's method, where the web export names it as
its link does (`analytics-approval-summary-2026-10-26.csv`). A report
without rows is an empty body, without a header row, as on the web.

**A value that is no whole number is refused.** The API, the job triggers,
the runner API and the web forms posted as JSON read an ID or another
whole number of the request body as the integer rule of the model reads
it: an integer, its digits as text, with a sign or leading zeros (`"+5"`,
`"05"`), or a number without a fraction (`5.0`). The IDs of workflow
steps and of the vault password assignment are read as up to 2.13.1: a
step's `job_template_id` and `approval_rule_id` (`POST` and
`PUT /api/v1/workflow-templates/{id}/steps`, and the `steps` of `POST`
and `PUT /api/v1/workflow-templates`) and an entry of `job_template_ids`
(`POST /api/v1/credentials/{id}/job-templates` and
**Assign to job templates**) take an integer or its digits, also with a
plus sign or with whitespace around them (`"+5"`, `" 5"`), and refuse a
leading zero (`"05"`) and a number with a fraction or an exponent
(`5.0`, `5e0`); a step's `on_success_step_id`, `on_failure_step_id` and
`on_always_step_id`, also in the step form, and its `position` and
`after_step_id`, also of
`POST /api/v1/workflow-templates/{id}/steps/{stepId}/move`, take an
integer or its digits, also with leading zeros (`"05"`), and refuse a
sign, whitespace and a number with a fraction or an exponent (`"+5"`,
`" 5"`, `5.0`). A fraction is refused
however close it is to a whole number: `2.9999999999999996` is no 3,
although PHP writes it as `3` with its 14 significant digits. Up to 2.13.1
they cast it with PHP's `(int)`, which takes any value for some number:
`5.5`, `"5.5"`, `"5e0"`, `" 5"` and `"5abc"` for 5, `2.9999999999999996`
for 2, `"1e3"` for 1000, `"abc"`, `false`, `[]`, `{}` and
`0.999999999999999` for 0, `true` and `[5]` for 1, and a JSON number
beyond the 64-bit range, such as `1e30` or `9223372036854775808`, for an
arbitrary one, `1e999` (infinity) for 0. So `{"forks": 5.5}` saved 5
forks, `"project_id": 5.5` created an inventory in project 5,
`"status": false` deactivated a user, and a runner's `"exit_code": 1e999`
ended its job as succeeded. On PHP 8.5 the cast of a number beyond the
range warns, which would answer with a server error. Such a value is
refused now, before anything is written, as the endpoint refuses an
invalid one (see **API contract change** and **Fixes that change
behaviour**). An empty value (`null`, `""`) keeps its meaning, except a
user's `status` (`null` and `""` answer `422`, where they deactivated the
user), a project's `scm_credential_id` (`""` is no credential, where it
answered `422`), the `verbosity` of a launch (`""` is the job template's,
where it was 0; a list or an object, empty or not, as `verbosity` or
`limit` answers `422`) and a number of a runner's report (`""` answers
`422`, where it was 0). The query parameters `?page=`, the filters
`template_id`, `launched_by` and `runner_group_id` of `GET /api/v1/jobs`,
`group_id` of `GET /api/v1/runners` and `user_id` of
`GET /api/v1/audit-logs` are text and still read with PHP's `(int)`:
`?page=2.5` is page 2. What the web UI and the runners send holds whole
numbers only, as before. See
[An API call or a form refuses a number: it must be a whole number](troubleshooting.md#an-api-call-or-a-form-refuses-a-number-it-must-be-a-whole-number).

**API contract change:**

- `POST /api/v1/jobs`: a `verbosity` that is no whole number answers
  `422` `Verbosity must be an integer.`, with the field in `error.fields`,
  and a `job_template_id` or `template_id` that is no positive whole number
  `422` `job_template_id is required.`, where `12.5` launched the job
  template with ID 12. An empty `verbosity` (`""`) is the job template's,
  where it was 0. A list or an object as the `verbosity` or the `limit` is
  refused also when it is empty (`[]` or `{}`), with
  `Verbosity must be an integer.` or `Limit must be a string.` in
  `error.fields`, where 2.13.1 launched an empty one with the job
  template's limit and at verbosity 0. The job triggers
  (`POST /trigger/fire`, and the deprecated `/trigger/{token}`) answer
  `422` `{"error": "Verbosity must be an integer."}` or
  `{"error": "Limit must be a string."}`.
- `POST` and `PUT /api/v1/job-templates`: a `project_id`, `inventory_id`,
  `credential_id`, `runner_group_id`, `verbosity`, `forks`,
  `timeout_minutes` or `approval_rule_id` that is no whole number answers
  `422` with the field's message, such as `Forks must be an integer.`,
  `Runner must be an integer.` or `Approval rule must be an integer.`; a
  `project_id` that is no ID is refused before the access check of the
  project it names and before the lock of a job template with an approval
  rule, where `12.5` was taken for project 12. On `PUT` a caller who may
  not change the stored job template gets `403` first, and on a job
  template with an approval rule the lock's `403` comes before these
  `422`s for a user without `approval-rule.update`, except for
  `project_id`, and except when the body changes the fields the lock
  guards (all but `name` and `description`) only to values that PHP's
  `(int)` reads as the stored ones (`5.5`, `"5abc"` or `" 5"` where 5 is
  stored, `true` where 1 is, `"abc"`, `false` or `0.5` where 0 is): the
  lock compares the cast values, sees no change, and the field's `422`
  comes. With any other change of such a field the lock's `403` comes. A
  list or an object, also an empty one (`[]` or `{}`), is
  no whole number either: in these fields but `approval_rule_id` it
  answers `422` with the field's message as early as a `project_id` that
  is no ID, before the lock too; as `approval_rule_id` it answers
  `Approval rule must be an integer.` for an admin and is a change of the
  rule (`403`) for everyone else. Up to 2.13.1 an empty one was 0:
  `{"verbosity": []}` saved verbosity 0, `forks` and `timeout_minutes`
  answered that they must be no less than 1, the IDs that the selected
  project, inventory, credential or runner group does not exist, and an
  admin's `"approval_rule_id": []` answered `500`. An entry of
  `credential_ids` is read as an ID too: `2.9999999999999996` and `true`
  answer `422` `credential_ids must contain positive integer credential IDs.`,
  where they named credentials #3 and #1, `" 5"` and `"5 "` too, where
  they were credential 5, and `"05"` is credential 5, where it was
  refused. The lock of a job template with an approval rule reads an entry
  the same way: for a user without `approval-rule.update` an entry that is
  no ID is a change (`403`), and `"05"` for its credential 5 is none.
- `POST` and `PUT /api/v1/inventories`: a `project_id` that is no whole
  number answers `422` `Project Id must be an integer.` before the access
  check of the project it names (on `PUT` a caller who may not change the
  stored inventory gets `403` first), and an admin's `approval_rule_id`
  that is no whole number `422`
  `Approval rule must be an integer.`, also `5.5` or `"5abc"` for an
  inventory whose rule is 5, which answered `200` and kept the rule.
- `POST` and `PUT /api/v1/schedules`: a `job_template_id` that is no whole
  number answers `422` `Job Template Id must be an integer.`, and `null`,
  `""`, `[]` or `{}` `422` `Job Template Id cannot be blank.`, where they
  answered `The selected job template does not exist.`
- `POST` and `PUT /api/v1/projects`: an `scm_credential_id` that is no
  whole number, a list or an object among them, also an empty one (`[]`
  or `{}`), answers `422` `Scm Credential Id must be an integer.`, and
  `""` means no credential, as `null` does, where `""`, `[]` and `{}`
  answered `422` `Scm Credential Id is invalid.`
- `POST` and `PUT /api/v1/approval-rules`: a `required_approvals` or
  `timeout_minutes` that is a list or an object, also an empty one (`[]`
  or `{}`), answers `422` `Required Approvals must be an integer.` or
  `Timeout Minutes must be an integer.` and writes nothing; the approval
  rule form posted as JSON shows the error. Up to 2.13.1 an empty one was
  stored as 0: a rule that needs no approval, so that any vote, a
  rejection too, approved the request, or one whose requests timed out at
  once. The rules that hold 0 are listed by
  `SELECT id, name FROM approval_rule WHERE required_approvals < 1 OR timeout_minutes < 1;`
  in the database client of the `db` container
  (`docker compose exec db sh -c 'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'`);
  give each a valid value on its edit page.
- `POST /api/v1/teams/{id}/members` and `POST /api/v1/teams/{id}/projects`:
  a `user_id` or `project_id` that is no whole number answers `404`
  `User #0 not found.` or `Project #0 not found.`, as a missing one does,
  where `5.5` added #5.
- `POST` and `PUT /api/v1/users`: a `status` that is no whole number
  answers `422` `Status is invalid.` before anything is written, and before
  the `403` of a change of the superadmin flag and the `422`s of the only
  active superadmin. `false`, `null`, `""`, `[]`, `{}`, text such as
  `"abc"` and a fraction below 1, such as `0.999999999999999`, deactivated
  the user, and `10.5` kept them active: send `0` or `10`.
- `POST /api/v1/runners/{id}/move`: a `target_group_id` that is no whole
  number answers `404` `Target runner group not found.`, where `5.5`
  moved the runner into group 5.
- The runner API (`/api/runner/v1/jobs/{id}/...`) answers `422` with
  `{"ok": false, "error": "<message>"}`, and writes nothing of the report,
  for a number it cannot store:
  `sequence must be a whole number from 0 to 4294967295.` for a log chunk
  (`.../logs`),
  `exit_code must be a whole number from -256 to 255.` for a completion
  that did not time out (`.../complete`), and
  `tasks[<key>].seq must be a whole number from -2147483648 to 2147483647.`,
  the same for `duration_ms`, or `tasks[<key>] must be an object.` for
  the task results (`.../tasks`), which are refused as a whole. Up to
  2.13.1 such a number was cast, or answered `500` where the database
  could not store it, and the tasks before it were saved. `""` is refused
  like any other value that is no whole number, where 2.13.1 took it for
  0, so that `"exit_code": ""` ended a job as succeeded; `null` or a
  missing field is 0, as before. Runners send whole numbers in range
  only, so they need no update; what a refused report leaves, see
  [runners.md](runners.md#common-issues).
- `GET /api/v1/analytics/{report}?format=csv` answers `200` with the CSV,
  where it answered `500` (see **CSV exports use RFC 4180 quoting**).
- The date filters of `GET /api/v1/jobs` and
  `GET /api/v1/analytics/{report}` (see **Fixes that change behaviour**).
- The lists (`GET /api/v1/projects`, `/jobs`, `/users` and every other
  list that takes `?page=`) answer a page past the last with `200`, an
  empty `data`, the requested page in `meta.page` and the list's `total`
  and `pages`, so a client that pages until `data` is empty stops. Up to
  2.13.1 they answered the items of the last page again, labelled with the
  requested page, also for `?page=1e30` (`meta.page` 9223372036854775807).
  The pages up to the last answer as before; a client that stops at
  `meta.pages` needs no change.

**Fixes that change behaviour:**

- The web forms posted as JSON, with the CSRF header, answer as the API
  does, where a number beyond the int range answered with a server error
  on PHP 8.5 and other values were cast: the inventory and job template
  forms show the field's error, such as `Project Id must be an integer.`,
  before the access check of the project it names (a user who may not
  change the stored inventory or job template gets `403` first), and show
  a field that held such a number empty; adding a team member or a
  project to a team answers `400`
  `user_id required.` or `project_id required.`; registering or moving a
  runner shows `Runner group not found.` or `Target runner group not found.`;
  the quick launch of a workflow (`/workflow-template/launch`) answers
  `404` `Workflow template #0 not found.`, moving one of its steps `404`
  `Workflow template #5 has no step with ID 0.`, and removing one removes
  nothing. A job template or workflow launched with an `id` that has more
  than digits, such as `?id=5abc`, answers `404`, such as
  `Job template #0 not found.`, where #5 was launched. The forms the
  browser sends hold digits only and work as before.
- In the job template, project and approval rule forms posted as JSON, a
  list or an object, also an empty one (`[]` or `{}`), in an ID or number
  field, and as an inventory's approval rule, shows the field's error,
  such as `Credential Id must be an integer.`, and the field empty, where
  an empty one was saved as 0 (a job template's verbosity, forks and
  timeout, an approval rule's required approvals and timeout) or answered
  with a server error (a job template's credential and approval rule, an
  inventory's approval rule, a project's credential). Sent as the approval
  rule by a user without `approval-rule.update`, it is a change of the
  rule (`403`), and as an inventory's project it is no project, as the
  form's empty choice.
- The launch form refuses a list as the limit or the verbosity, such as a
  crafted `overrides[verbosity][]=`, with
  `Launch failed: Verbosity must be an integer.` or
  `Launch failed: Limit must be a string.`, and launches nothing, as
  `POST /api/v1/jobs` and the job triggers refuse it; up to 2.13.1 it
  ignored the list and launched the job with the job template's limit and
  verbosity. Posted as JSON, an empty list or object (`[]`, `{}`) is
  refused the same way. The form the browser sends holds single values and
  works as before.
- An approver of an approval rule that is no ID, its `team_id` or an
  entry of its `user_ids`, names nobody: the rule's page shows
  `Team: none configured` or `Users: none configured`, and a launch the
  rule gates, with no other approver who may decide, is refused as one
  that could never be approved, with
  `Approval rule "deploy-prod" needs 1 approval(s) from users other than the one who launches, but only 0 of its approvers may decide on this job. An admin can add approvers to the rule.`
  Up to 2.13.1 `true` named user #1, and `"abc"` #0.
- The required approvals of a `users` rule are compared with the users of
  its `user_ids` who exist, active or not, each counted once, as its
  approvers are read: an entry that is no ID (`"abc"`, `true`, `12.5`), a
  user listed twice (also as `"07"` beside `7`) and a user who does not
  exist, such as a deleted one, do not count. Up to 2.13.1 every entry
  counted, so `POST` and `PUT /api/v1/approval-rules` and the approval
  rule form saved a rule that requires more approvals than that, such as
  2 approvals with `{"user_ids": [7, "abc"]}`, whose every launch is
  refused as one that could never be approved. They refuse it now with
  `Required approvals (2) exceeds eligible approvers (1).` (`422` from the
  API) and write nothing. The check runs when a rule is saved, not at a
  launch: a rule saved with such a list still gates its launches, and its
  next save, also one that only renames it, is refused until the rule
  lists enough users or requires fewer approvals. The form the browser
  sends names each chosen user once, and only active users, so it is
  checked as before.
- An `approval_rule_id` written as a whole number in another form than an
  integer or its digits, such as `"+3"`, `"03"`, `"3\n"`, `3.0` or `3e0`
  for rule 3, is that rule wherever it is read: in `POST` and
  `PUT /api/v1/job-templates`, `POST` and `PUT /api/v1/inventories`, and
  the job template and inventory forms, also posted as JSON. The save
  always stored it as rule 3, but up to 2.13.1 the check of who may assign
  a rule, and the audit of a job template, read it as no rule ID. A user
  without `approval-rule.update` who sent the stored rule again so, such
  as with a new name, was refused with `403`
  `Only admins may assign or remove an approval rule: that needs approval-rule.update.`;
  that is no change now, and the rename is saved. An admin who gave a job
  template a rule so got a template gated by it whose
  `job-template.created` or `job-template.updated` entry recorded no
  `approval_rule`, and one who changed the rule so, or sent the stored
  rule again so, an entry with
  `{"from": {"id": 2, "name": "deploy-test"}, "to": null}`, as if the rule
  had been removed. These entries record the rule now, as
  `{"from": ..., "to": {"id": 3, "name": "deploy-prod"}}`, and no
  `approval_rule` when the rule stays as it is. Inventories recorded such
  a rule correctly. A value that is no whole number, such as `" 3"`,
  `"3.0"`, `"3e0"` or `3.5`, is refused as before: `403` for a user
  without `approval-rule.update`, `422` `Approval rule must be an integer.`
  for admins. Since the update after 2.18.0 (yiisoft/yii2 2.0.56) `"3\n"`
  is no whole number either, see **A whole number with a final line break
  is refused** under
  [After updating from 2.18.0 or older](#after-updating-from-2180-or-older-yii-2056-security-fixes-of-the-framework).
- The date filters of the job list (`/job/index`, `GET /api/v1/jobs`) and
  of the analytics reports (`/analytics`, `/analytics/export`,
  `GET /api/v1/analytics/{report}`) ignore whitespace around a date, and a
  date of only whitespace is an empty one: on 2.13.1 `?date_from=%20`
  listed no job. On the job list an empty date is no filter; on the
  analytics reports an empty `date_from` is no lower bound and an empty
  `date_to` the end of today, where `GET /api/v1/analytics/{report}`
  answered `422` `The format of Date From is invalid.`
  (`The format of Date To is invalid.` for `date_to`) to a date of only
  whitespace, the page showed that error without its reports, and the
  export went back to it with `Invalid filter parameters.` A date with a
  NUL byte answered `500` on every version: a NUL at either end is
  dropped, and one inside answers `422` `Date From is invalid.` on the
  analytics reports, while the job list ignores that error, as it ignores
  the error of any date not in `YYYY-MM-DD` form, and applies the date as
  PHP's `strtotime()` reads it.
- With MySQL 8.0.24 or later as the database, PHP 8.4 and later report a
  connection that the server closed after its `wait_timeout` or
  `interactive_timeout` as driver error 4031, where PHP 8.3 reported 2006.
  The application log names it with the driver's text, as it names 2006:
  `yii\db\Exception (SQLSTATE HY000, driver error 4031): The client was disconnected by the server because of inactivity. See wait_timeout and interactive_timeout for configuring this behavior.`
  MariaDB, the database of the compose files, still reports 2006 (see
  [A page or an API call fails with a server error](troubleshooting.md#a-page-or-an-api-call-fails-with-a-server-error)).
- The queue-worker runs each project sync on a database connection of its
  own and closes it when the sync ends. Up to 2.13.1 it kept its
  connection for its whole life: once the queue had sat idle longer than
  the database's `wait_timeout` (28800 seconds, 8 hours, by default on
  MariaDB and MySQL), as overnight, the database had closed it, and every
  project sync of the server failed until the queue-worker restarted,
  with
  `[4] app\jobs\SyncProjectJob (attempt: 1, PID: 1) is finished with error: PDOException (SQLSTATE HY000, driver error 2006): MySQL server has gone away`
  or 4031 in its log, while the project showed `syncing` until the
  maintenance run gave up on the sync after 15 minutes. A `wait_timeout`
  of your own needs to outlast a page or a project sync, not the time the
  queue sits idle (see
  [A page or an API call fails with a server error](troubleshooting.md#a-page-or-an-api-call-fails-with-a-server-error)).
- A password survey answer sent as a JSON number, such as through
  `POST /api/v1/jobs`, a job trigger or a schedule, is masked in the job
  log and in task names in every form in which Ansible prints it. Up to
  2.13.1 the runner masked a number that it reads as a float only in
  PHP's text with 14 significant digits, such as `1.0E+20`, so such an
  answer appeared in clear text wherever Python writes it otherwise: with
  more digits (`0.12345678901234568`, `3.141592653589793`), with an
  exponent (`1e+20`, `1.5e-07`, and `1.2345678901234569e+23` for
  `123456789012345678901234`), and in YAML (`1.0e+20`), which the `yaml`
  result format and the `to_yaml` and `to_nice_yaml` filters write;
  `12345678901234.5` appeared as `********.5`. The launch form sends text
  and was not affected. The runner masks the output, so a runner gets
  this with its own update: a runner of 2.13.1 keeps the old masking with
  the new server.

**The web UI and the API log their errors again after an update.** On
2.13.1 or older each new app container (each update of the prebuilt
images) had a `runtime/logs/app.log` that root created when the
migrations ran, and php-fpm's workers logged no error of the web UI and
the API into it until the container restarted. The migrations and the
health checks of the app and the queue-worker now run as `www-data`, and
the entrypoints hand `runtime/logs` to `www-data` before the command
starts. The health checks also fail now while `www-data` cannot write
`runtime/logs/app.log`, and name the file and the fix (see
[App or queue-worker container is unhealthy: the log file cannot be written](troubleshooting.md#app-or-queue-worker-container-is-unhealthy-the-log-file-cannot-be-written)).
They need `gosu`, which the app image has since 2.2.12: an installation
that pins `ANSILUME_IMAGE_TAG` to an older release keeps the compose file
of that release. The log also gets each HTTP error that Yii's error
handler answers, such as a `401` or a `404`, as an error with a stack
trace (`[error][yii\web\HttpException:404]`): such a line needs no action.

**Console commands run as `www-data`.** The documentation, the quickstart
and `bin/diagnose` run console commands in the app container as
`www-data`, the user of php-fpm's workers:
`docker compose exec -u www-data app php yii …`. Run as root, a command
that found no `runtime/logs/app.log` created it as root's, so the web
UI's errors were lost; one that rotated a full log (10 MB) left copies
that root owns, whose lines later rotations lose. Change your own scripts
and cron entries the same way, such as the nightly `ldap/sync` of
[ldap.md](ldap.md#console-commands):
`docker compose exec -T -u www-data app php yii ldap/sync`.

**The backup and the restore take the database container's credentials.**
The backup of [Before you update](#before-you-update), the restore of
[Rollback](#rollback) and the backup that the quickstart suggests when it
updates passed `-p"$DB_PASSWORD"`, which your shell expands to nothing,
as it does not read `.env`: the backup came out empty, with
`Access denied for user 'ansilume'@'localhost' (using password: NO)`, and
the restore read the first line of the dump as the password. They take
the user, the password and the database from the database container now:
`docker compose exec -T db sh -c 'mysqldump -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' > backup.sql`.
Change scripts and cron entries that copied the old command, and check
the backups they made.

Going back to 2.13.1 needs nothing for the database: the next runs the
update computed anew stay, and 2.13.1 launches them at those times, but it
computes the runs after them with the time zone data of PHP 8.3 again.
Pin its images, or run `git checkout v2.13.1` and step 3, see
[Rollback](#rollback); a runner installed without Docker goes back as
**Runners** above says. The prebuilt images of 2.13.1 bring the brotli
flaw back, on the server and on every runner that runs them (see **The
images of 2.13.1 carry a brotli flaw**): pin them only for as long as you
must. To go back further than 2.13.1, first revert the
migration of this release with this release,
`docker compose exec -u www-data app php yii migrate/down 1 --interactive=0`, which
changes nothing: 2.13.1 does not have the migration, so its
`migrate/down` cannot revert it, nor the migrations before it.

Updating again after going back keeps the next runs that 2.13.1 computed
meanwhile, as `m000090` ran already: one that 2.13.1 computed an hour off
in the 11 time zones stays so until its schedule has run. Right after
that update, run the migration once more, which computes them anew, while
it is the newest one, as in 2.14.0: when
`docker compose exec -u www-data app php yii migrate/history 1` names
`m000090_000000_recompute_schedule_next_runs_for_time_zone_data`,
`docker compose exec -u www-data app php yii migrate/redo 1 --interactive=0`
reverts it, which changes nothing, and runs it again. `migrate/redo 1`
redoes the newest migration, whichever it is.

---

## After updating from 2.12.2 or older: PHP 8.3, cron expressions, unreadable files

**The images run PHP 8.3.** The app and runner images, the development
stack and the deploy role build on `php:8.3-fpm` and `php:8.3-cli`
instead of `php:8.2-fpm` and `php:8.2-cli`: PHP 8.2 gets no security
fixes after 2026-12-31, PHP 8.3 until 2027-12-31. `composer.json`
requires PHP 8.3, so `composer install` refuses PHP 8.2. Nothing in the
database changes. Check after the update:

```bash
docker compose exec app php -v    # PHP 8.3
```

- **Prebuilt images:** the update pulls them; there is nothing else to do.
  This holds for an installation the quickstart made from source too: it
  runs `docker-compose.prebuilt.yml`. Do not run the steps of the manual
  source update there, as they start the development stack of
  `docker-compose.yml`.
- **Source installations** started from `docker-compose.yml`: the update
  builds the images on `php:8.3-fpm` from Docker Hub (see
  [Manual update — source (git)](#manual-update--source-git)). Until a
  build gets through, the containers of 2.12.2 serve the new code, but one
  that starts again does not come up: its `composer install` refuses the
  new `composer.lock` on PHP 8.2 (`Root composer.json requires php >=8.3
  but your php version (8.2.35) does not satisfy that requirement`, then
  `[entrypoint] ERROR: composer install failed`). Run steps 2 and 3 right
  after `git pull`: step 3 builds every image before it recreates a
  container. When the build fails, fix the cause and run step 3 again, or
  go back to 2.12.2 (`git checkout v2.12.2`) before a container restarts.
- **The deploy role** builds the images right after its checkout, on
  `php:8.3-fpm` and, for the bundled runners, `php:8.3-cli`. When the
  build fails, the containers of 2.12.2 serve the new code with the same
  hazard: fix the cause and run the playbook again, or run it with
  `ansilume_version: "v2.12.2"` (or the release archive of 2.12.2); a
  `git checkout` by hand is undone by its next run. With
  `ansilume_use_prebuilt_images` it builds nothing. The role no longer has
  `ansilume_php_image`: it never had an effect, as the role builds from
  the repository's Dockerfiles; remove it from your inventory.
- **Runners:** runners on the images of 2.12.2 keep working with the new
  server; pull the new image for PHP's fixes. A runner installed without
  Docker (see [runners.md](runners.md#running-without-docker)) needs PHP
  8.3 or newer before you update its code; check its programs first, see
  below.
- **Images and overrides of your own:** an image you build `FROM` the
  Ansilume images needs nothing. One you build from the Dockerfiles on a
  base of your own, or a `docker-compose.override.yml` that changes the
  build of the PHP services, needs PHP 8.3 as well.

**A program that does not start.** Where PHP 8.3 starts programs with
`posix_spawn()`, as it does with glibc 2.29 or newer (the images, and
current distributions), it reports a program it cannot run, and a working
directory that is gone or may not be entered, before anything runs. PHP
8.2 started such a process, which ended with exit code 127 or ran in PHP's
own working directory. So two setups that worked with PHP 8.2 stop working
for the programs PHP starts itself: `git`, `ansible-lint`,
`ansible-inventory`, `ssh-keygen`, and `ansible-playbook` for projects
whose vault password source is "Ansilume and repository"; for "Ansilume
only" projects the runner starts `ansible-playbook` through
`/usr/bin/env`, which still handles both. Check a runner installed without
Docker, and an image of your own, before the update:

- a wrapper script without a `#!` line: PHP 8.2 ran it through `/bin/sh`,
  PHP 8.3 refuses it with `Exec format error`;
- a program that only the `PATH` of the job's environment finds, such as
  one in a directory that a Token credential named `PATH` adds: PHP 8.3
  looks programs up in the `PATH` of the runner or server process itself.

Ansilume names the program that did not start, and the working directory
when that is gone or may not be entered:

- A job on a runner fails with exit code -1, and its log ends with
  `[ansilume] The job did not run: ansible-playbook could not be started:
  proc_open(): posix_spawn() failed: No such file or directory`; a git
  sync fails with `Git sync failed: git could not be started: …` and the
  diagnostics. For a project whose vault password source is "Ansilume
  only", the default since 2.8, the runner starts `ansible-playbook`
  through `/usr/bin/env`, which reports a missing one itself, with exit
  code 127, as before. The runner goes on with its next job. Runners up to
  2.12.2 on PHP 8.3 or newer, a runner installed without Docker for one,
  exited instead when `git` was missing, when the project directory could
  not be entered, or when `ansible-playbook` was missing for a project
  whose vault password source is "Ansilume and repository", as for
  projects created before 2.8; the job stayed running until someone
  canceled it. See [runners.md](runners.md#common-issues).
- A sync on the server fails with `git could not be started: …` as the
  project's error, in its `project.sync_failed` notification and as the
  last line of its sync output.
- Lint of a project whose directory the server may list but not enter
  stores `Lint did not run: ansible-lint could not be started in
  <directory>: …`, and its badge says "not run". With PHP 8.2
  ansible-lint checked Ansilume's own files instead, and their findings
  were stored as the project's. This can happen on any installation, as a
  manual project's directory is any directory on the server.
- Parse Inventory shows `ansible-inventory could not be started: …` as the
  inventory's error when `ansible-inventory` is found but cannot run. A
  missing one still gives `ansible-inventory is not installed on this
  server.`, and a missing `ansible-lint` still skips lint.
- Without `ssh-keygen`, an SSH key credential is saved without its key
  details, and Generate Ed25519 Key Pair answers `Key generation failed.`;
  the app log says why.

On a runner installed without Docker on an older glibc, such as 2.28 (EL8,
Debian 10), PHP 8.3 still starts programs as PHP 8.2 did, and the messages
above do not appear: a missing `ansible-playbook` of an "Ansilume and
repository" project, for one, ends the job with exit code 127 and an empty
log.

**Cron expressions that would never run are refused.** The cron library
Ansilume uses accepts expressions it then never runs, or runs at other
times than they say, so a schedule with one was saved without an error.
Saving a schedule, on its page or with `POST` or `PUT /api/v1/schedules`,
now refuses:

- a range that runs backwards, such as `5-1 * * * *`, which never ran:
  `Invalid cron expression: the range 5-1 of the minute field runs
  backwards.` In a list, as in `1,3-1`, that item never matched. Ranges do
  not wrap around: split one that would, as the message suggests, each part
  with the range's step (`22-2` of the hour field as `0-2,22-23`);
- a list in the minute or hour field that the scheduler walks out of order
  and so skips some of its values: `0 18,6 * * *` ran at 18:00 only,
  `5-10,45 * * * *` at minute 45 only, `*,5 * * * *` at minutes 0 and 5
  only: `Invalid cron expression: the scheduler would skip some values of the
  list 18,6 of the hour field.` Write the values in ascending order, as the
  message suggests (`6,18`); it writes the minutes of a list with a range
  with two digits where the scheduler would sort them out of order as text
  (`05,10-50`), and asks for `*` alone instead of a minute list with `*`;
- day-of-week ranges with Sunday: one that starts with Sunday as 7 or `SUN`
  (`SUN-SAT` never ran; write `0-SAT`), Sunday alone as a range (`7-7` and
  `0-0` ran on every day), one that ends with the name `SUN` (`SAT-SUN` ran
  on Saturdays only; write `SAT-7`), `0-7` with a step (`0-7/2` never ran
  on a Sunday; write `0-6/2`), and one that ends with Sunday as 0, which
  ran from Friday to Sunday as `5-0` but which Vixie cron refuses as
  backwards (write `5-7`);
- a step as large as the field's largest value or larger, as the scheduler
  runs many of them at other times than cron: `*/90 * * * *` ran at
  minute 30, `*/59 * * * *` at minute 59 only, a step of 13 months in
  February. Use a step smaller than 59 for minutes, 23 for hours, 31 for
  days of the month, 12 for months and 7 for days of the week, or list the
  values;
- a step after a range of names, such as `MON-FRI/2`, which ran on Sundays:
  write `1-5/2`;
- `W` after the 29th, 30th or 31st: `31W` ran on the 1st of November;
- an expression no date matches, such as `0 0 30 2 *`: `Invalid cron
  expression: the scheduler finds no date that matches it, so the schedule
  would never run.`;
- numbers written with a sign, an exponent or three digits, such as `+5` or
  `1e1`, which are no standard cron, and `L`, `W` or `#` after a range or a
  step, all with
  `Invalid cron expression. Use standard 5-field format: min hour dom mon dow`.

Schedules saved before keep their expression and run as before, skipped
and misplaced runs included, until it is changed; the next save of one
names what to change. `php yii schedule/check` lists every schedule whose
expression a save refuses, with the reason, and exits with 65 when it lists
one:

```bash
docker compose exec -u www-data app php yii schedule/check
```

A line of its output reads
`Schedule #12 "Nightly backup" (0 18,6 * * *): Invalid cron expression: the scheduler would skip some values of the list 18,6 of the hour field. Write its values in ascending order, as in 6,18.`;
change each expression as its message says. Unchanged, a schedule whose
expression never matches has no next run and never runs. The schedules
list marks each such schedule with **Change needed**, the reason in its
tooltip, its page and its edit form say why, and the API gives the reason
as `cron_expression_problem`; every save of it, a rename too, shows the
reason until the expression is changed, and `PUT /api/v1/schedules/{id}`
answers 422 until the body sends an expression a save accepts, with the
reason as its message unless another field of the body is refused first.
See
[troubleshooting.md](troubleshooting.md#saving-a-schedule-is-refused-the-cron-expression).

**Schedules run once on the night the clocks go back.** Up to 2.12.2, on
that night a schedule at the hour that comes twice ran twice (`0 2 * * *`
in `Europe/Berlin` at 2:00 CEST and at 2:00 CET), and one at the hour after
it an hour early as well (`0 3 * * *` at 2:00 CET and at 3:00 CET); in
`Africa/Casablanca`, `Antarctica/Troll` and `Australia/Lord_Howe`
schedules also skipped runs or ran at other times around a change of the
clocks. A time that comes twice now runs once, the first time, unless the
minute or the hour field starts with `*`, as in cron: `*/15 * * * *` and
`0 * * * *` run at each time that comes, the repeated ones too. A time the
clocks skip runs when it would have come by the clock before the change,
as before (2:30 at 3:30). The update computes anew the next run of every
schedule that is not yet due, so a schedule at 3:00 whose next run 2.12.2
computed for the second 2:00 of the coming such night (in Central Europe
25 October 2026) runs at 3:00; the migration prints how many moved, as in
`Computed anew the next runs of the schedules that are not yet due: 3 moved.`
See
[troubleshooting.md](troubleshooting.md#a-schedule-ran-twice-or-an-hour-early-on-the-night-the-clocks-went-back).

**The project page names what the web server cannot read.** A project
directory, a subdirectory or a playbook that the web server's user may not
read, a directory named like a playbook (`site.yml/`), or a symlink to a
directory outside the project, such as `etc -> /etc`, made the project page
answer with a server error. The page now shows what it could read and names
the rest (`The web server cannot read these paths in the project directory,
…`), and says when it cannot reach a manual project's directory at all;
symlinks appear in the repository structure, marked 🔗, and the page never
follows one into a directory, so a `playbooks/` directory that is a
symlink is no longer searched for playbooks, and a symlinked playbook is
listed under Detected Playbooks only when it leads to a file inside the
project. Run Lint and the save of a job template answered
with a server error too when the checkout's `.ansible` was a symlink that
led nowhere; lint no longer uses a symlinked `.ansible`. See
[troubleshooting.md](troubleshooting.md#project-page-the-web-server-cannot-read-paths).

**Artifact downloads of files that are gone or cannot be read.** "Download
All" answered with a server error instead of `No artifacts to download.`
when the job's artifact files were gone, and when one of them could not be
read or was removed by the artifact cleanup during the download; a
download or preview of an artifact whose file the web server cannot read
did too, and so did the preview of a text artifact that is not UTF-8. A
file in a directory the web server may not enter, such as a job directory
or `runtime/artifacts` that a restore by root left closed, was answered as
gone by its download and by the preview of an image or a PDF
(`Artifact file no longer exists on disk.`); the preview of a text artifact
answered `Artifact file could not be read.`, with nothing in the log.
"Download All" now leaves such files out of the archive, and the app log
names them; the download and the preview of such an artifact answer 404
`Artifact file could not be read.`, the web UI and the API alike, with the
reason, and the directory it may not enter, in the app log; and a preview
shows a character it cannot read as `?`. With the prebuilt images, and the
deploy role with `ansilume_use_prebuilt_images`, `runtime/artifacts` is on
no volume: the
artifacts that older versions collected in the queue-worker stayed in that
container, and recreating a container, as every update does, removes the
files while their records stay (see [artifacts.md](artifacts.md)).

Going back to 2.12.2 needs nothing for the database: the next runs the
update computed anew stay, and 2.12.2 launches them at those times. Pin its
images, or run `git checkout v2.12.2` and step 3, see [Rollback](#rollback).
To go back further than 2.12.2, first revert the migration of this release
with this release, `docker compose exec -u www-data app php yii migrate/down 1 --interactive=0`,
which changes nothing: 2.12.2 does not have the migration, so its
`migrate/down` cannot revert it, nor the migrations before it.

---

## After updating from 2.12.1 or older: base images, the deploy role, nginx 1.30

**Source installations pull their base images.** `docker compose up -d
--build` built on the `php:8.2-fpm` that Docker already had: after 2.12.1,
whose images brought PHP 8.2.35 (CVE-2026-109618, CVE-2026-109619), a
source installation kept PHP 8.2.34. Every build in `docker-compose.yml`
pulls its base image now, and the commands under
[Manual update — source (git)](#manual-update--source-git) pull the images
of nginx, MariaDB and Redis too. Check after the update:

```bash
docker compose exec app php -v    # PHP 8.2.35 or later
```

**The deploy role starts the stack it renders.** From a git checkout, its
default, and from a release archive, the role started the repository's
`docker-compose.yml`, the development stack, instead of the
`docker-compose.yaml` it renders: Compose prefers `docker-compose.yml`.
Since the role exists, that stack:

- published MariaDB (3306), Redis without a password (6379, which holds
  the sessions and the queue), Adminer, which logs in to the database by
  itself (8081), mailhog (8025) and swagger-ui (8088) on every address of
  the host up to 2.4.6, and on 127.0.0.1 from 2.5.0 on. Since 2.2.8 Adminer
  and the database start only with `COMPOSE_PROFILES=internal-db`, which the
  role never set, so containers created before kept running with their old
  ports through every update;
- mounted the install directory read-write into the bundled runners: a
  playbook could read `.env` (`APP_SECRET_KEY`, the passwords of the
  database, Redis, SMTP and LDAP, the runner bootstrap secret) and change
  anything in the directory, the code php-fpm runs, `vendor/`, `web/assets/`
  and `.git/` included, whose hooks and configuration run on the host when
  git runs there;
- built the images from source with `ansilume_use_prebuilt_images` too, and
  without a checkout the role pulled tags that do not exist (`v2.12.1`,
  `main`; the images are tagged `2.12.1`);
- never came up on a new installation with the local database since 2.2.8,
  as nothing started the database. From git a new installation never got
  that far: the role created `docker/` in the install directory first, and
  git clones only into an empty directory.

Now the role starts the stack from its own files, `docker-compose.yaml` and
your override, such as `docker-compose.override.yml`, when the install
directory has one (`files`). It removes the containers of the project those files do not
have, Adminer, mailhog and swagger-ui among them (`remove_orphans`), and
writes `COMPOSE_FILE` and `COMPOSE_PROJECT_NAME` into `.env`, so
`docker compose` run by hand in the install directory uses the same files.
It creates `docker/` after the clone, so a new installation from git comes
up. The database stays: both stacks keep it in the volume `db_data` of the
same project. Also:

- The bundled runners get volumes of their own and register again, with
  `ansilume_runner_bootstrap_secret`, under their names in the group
  `default`, which gives them new tokens. A bundled runner an admin had
  moved to another group comes back as a new runner in `default`.
- Manual projects whose files are in the install directory: in prebuilt mode
  the bundled runners no longer have them, in build mode they have the copy
  the role builds into the runner image. Move such projects to git.
- In prebuilt mode the server keeps the project checkouts in the volume
  `runtime_projects`, which starts empty: sync every project once.

What to do, when you deploy with the role from a git checkout or a release
archive:

1. Before the update, look at what the old stack publishes:

   ```bash
   docker ps --format '{{.Names}}  {{.Ports}}'
   ```

   If `ansilume_db`, `ansilume_redis` or `ansilume_adminer` show `0.0.0.0`
   or `[::]`, or you ran 2.4.6 or older with those ports reachable, others
   could read and change the database and the sessions, and so make
   themselves admins: review the users, superadmins, roles, API tokens and
   runners, and follow step 2.
2. If others could reach those ports (step 1), or anyone but an admin could
   launch jobs on the bundled runners, or push to the repository of a
   project whose playbooks ran there, do not run git or the role in the old
   install directory: git hooks or git configuration planted there run on
   the host as the system user, a member of the docker group, the role's own
   clone included. Move the directory aside, and the role clones a fresh
   one:

   ```bash
   mv /opt/ansilume /opt/ansilume.old
   ```

   Copy nothing back from it. To see whether someone ran code, look through
   it without running git in it. Compare it with a fresh clone of the
   version it ran (from a release archive: a fresh extract of it); only the
   files the role writes may differ (`.env`, `docker-compose.yaml`, the
   configuration under `docker/`):

   ```bash
   git clone --depth 1 --branch <version> https://github.com/ansilume/ansilume.git /root/ansilume-ref
   diff -rq -x .git -x vendor -x runtime /root/ansilume-ref /opt/ansilume.old
   ```

   Read `.git/config` and `.git/hooks/`, and those of every checkout under
   `runtime/projects/`; look for `.php` files under `runtime/` and
   `web/assets/`; and when the system user's home is the install directory
   (`ansilume_create_user`), read its `.ssh/authorized_keys`, `.bashrc`,
   `.profile` and `.gitconfig`. `vendor/` compares only with a
   `composer install` of the same `composer.lock`. Anything you did not put
   there means someone ran code on the host or in php-fpm: treat the host
   as compromised, and have every user change their password, as a changed
   login may have collected them. Then rotate as in step 3.
3. To rotate, change the values in your inventory or vault, not in `.env`,
   which the role writes on every run; step 4 applies them:
   - `ansilume_db_password` and `ansilume_db_root_password`: change them in
     MariaDB first (`ALTER USER`), as the container sets them only when it
     creates the database; the root password for every root account
     (`SELECT user, host FROM mysql.user WHERE user = 'root'`, such as
     `root@'%'` and `root@'localhost'`);
   - `ansilume_redis_password`, `ansilume_cookie_validation_key` (signs
     everyone out), `ansilume_runner_bootstrap_secret` (and the external
     runners' copies), and the SMTP and LDAP passwords at their servers;
   - `ansilume_app_secret_key` encrypts the stored credentials, the
     password answers of surveys and the TOTP secrets of two-factor
     authentication, and nothing re-encrypts them (see
     [After updating from 2.4.4 or older](#after-updating-from-244-or-older-clean-up-log-files-and-rotate-secrets)).
     Have every user with two-factor authentication turn it off before
     step 4 and set it up again after; for a user who cannot, clear it in
     the database:
     `UPDATE user SET totp_enabled = 0, totp_secret = NULL, recovery_codes = NULL WHERE username = '…'`.
     After step 4, rotate the stored credentials at their targets (SSH
     keys, vault passwords, tokens) and enter them again, and enter the
     password answers of schedules again.
4. Run the updated role. It needs the `community.docker` collection 3.7.0
   or later, and a quoted `ansilume_version` (`"2.10"`, not `2.10`, which
   YAML reads as 2.1). With `ansilume_use_prebuilt_images`, name a release
   in `ansilume_version` (`v2.12.2`), or keep `main` for `latest`: the role
   pulls the images tagged without the `v` (`ansilume_image_tag`).
5. After the run, under **Runners**: the bundled runners got new tokens when
   they registered again during the update. Move a bundled runner an admin
   had moved before back into its group, and delete its old entry, which
   keeps its old token. After step 1 or 2, also delete every runner you do
   not know, as the bootstrap secret could be read. With
   `ansilume_use_prebuilt_images`, sync every project once.

**A tag for the prebuilt images.** `docker-compose.prebuilt.yml` runs the
Ansilume images with the tag `ANSILUME_IMAGE_TAG`, `latest` when it is not
set. Set it in `.env` to stay on a version, see [Rollback](#rollback).
`bin/quickstart --update` warns while it is set.

**nginx 1.30.** The nginx image and the development stack run
`nginx:1.30-alpine-slim` instead of `nginx:1.25-alpine`, which got no fixes
after 2024. The configuration is the same.

---

## After updating from 2.11.1 or older: approval rules for inventories

An admin can give an inventory an approval rule now: every launch of every
job template that uses the inventory then waits for the rule's approvers
(see **Inventories can have an approval rule**). A launch waits for one
rule only, so a job template on such an inventory has no rule of its own,
or the same rule (see **One approval rule per launch**). Only admins change
such an inventory, but for its name and description, delete it, give a job
template this inventory, and change what the job templates that use it run
(see **Only admins change a gated inventory** and **Job templates on a gated
inventory are gated too**). A runner starts a job whose job template or
inventory has an approval rule only once the job was approved, and a job
whose inventory is gone or names no hosts fails before it runs, where it
ran against the runner itself before (see **Runners start only approved
jobs** and **A job whose inventory is missing or empty fails**). The update
has one migration, and runners need no update (see **Database and
deployment**). What to do:

1. Before the update, run the read-only queries under **Check before the
   update**. Let the jobs that the first query lists run first, or cancel
   them and launch them again after the update: a runner fails them before
   they run once the update is in place. Do not let the jobs that the
   second query lists run first, as they would run against the runner
   itself or with the default inventory of Ansible: give their inventories
   hosts or a source path, or cancel them.
2. Before you give an inventory a rule, run the read-only queries under
   **Check before you give an inventory a rule**, and review the
   schedules, trigger tokens and workflow job steps they list: they keep
   launching as the users they run as.
3. To lock the hosts of a job template that has an approval rule of its
   own, give its inventory the same rule; you may then remove the
   template's own rule. Nothing launches ungated in between (see **One
   approval rule per launch**).
4. Tell the users who are not admins what is for admins now (see **Who may
   do what**), and the approvers that the page of a request says what
   required it and names the inventory its job was launched with (see
   **Approval requests say what required them**).
5. Tell the systems that use the API what changes (see **API contract
   change**).
6. Read **What an approval rule does not stop**, and decide who may create
   projects, and who may change the projects and credentials of gated
   work.

**Check before the update.** Run the read-only queries of this section with
the database client of the `db` container, or with your own client for an
external database:

```bash
docker compose exec db sh -c 'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'
```

From this release on, a runner starts a job of a job template with an
approval rule only once the job was approved: its approval request was
approved, or timed out with the rule's `approve` action. A queued job that
never waited for an approval, because it was queued before its job template
got its rule or was put back in the queue later, fails before it runs (see
**Runners start only approved jobs**). This query, before or after the
update, lists such jobs; let them run before the update, or cancel them:

```sql
-- Queued jobs of job templates with an approval rule that were never approved
SELECT j.id AS job_id, j.job_template_id, t.name AS job_template,
       t.approval_rule_id, j.launched_by, u.username AS launcher,
       FROM_UNIXTIME(j.queued_at) AS queued_at
FROM job j
JOIN job_template t ON t.id = j.job_template_id
LEFT JOIN user u ON u.id = j.launched_by
WHERE j.status = 'queued' AND t.deleted_at IS NULL
  AND t.approval_rule_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM approval_request r
                  WHERE r.job_id = j.id AND r.status IN ('approved', 'timed_out'))
ORDER BY j.id;
```

A job whose inventory is gone, whose launch record names no inventory, or
whose static inventory has no content, ran against the runner itself up to
2.11.1, and a file inventory without a source path gave its jobs the
default inventory of Ansible or of the repository's `ansible.cfg`. Such a
job fails before it runs now (see **A job whose inventory is missing or
empty fails**). This query lists the jobs that wait for approval, to be
queued or for a runner, and would meet that:

```sql
-- Waiting jobs whose inventory is gone or names no hosts
SELECT j.id AS job_id, j.status, t.name AS job_template,
       CAST(JSON_UNQUOTE(JSON_EXTRACT(j.runner_payload, '$.inventory_id')) AS UNSIGNED) AS inventory_id,
       i.inventory_type
FROM job j
JOIN job_template t ON t.id = j.job_template_id AND t.deleted_at IS NULL
LEFT JOIN inventory i
  ON i.id = CAST(JSON_UNQUOTE(JSON_EXTRACT(j.runner_payload, '$.inventory_id')) AS UNSIGNED)
WHERE j.status IN ('pending', 'queued', 'pending_approval')
  AND (i.id IS NULL
    OR (i.inventory_type = 'static' AND COALESCE(i.content, '') REGEXP '^[[:space:]]*$')
    OR (i.inventory_type = 'file' AND COALESCE(i.source_path, '') REGEXP '^[[:space:]]*$'))
ORDER BY j.id;
```

Give each inventory that the query lists its hosts, or its source path,
before its jobs reach a runner; a job whose `inventory_id` is empty or
names no inventory any more cannot run: cancel it, and launch its job
template again.

**Inventories can have an approval rule.** An admin gives an inventory an
approval rule on its edit form, under **Approval**, or with
`approval_rule_id` in the API (see **Giving an inventory a rule**). Every
launch of every job template that uses the inventory then waits for the
rule, from the web UI, the API, a schedule, a trigger, a re-launch or a
workflow job step alike: the job is `pending_approval`, and its approval
request names the rule and records that the inventory required it (see
**Approval requests say what required them**). A gated inventory is an
inventory with an approval rule, and a job template whose launches wait for
a rule, its own or its inventory's, is a gated job template. The pages say
so:

- the list of inventories marks a gated inventory with the badge
  `needs approval` after its type, titled
  `Every launch of a job template that uses this inventory waits for approval (rule "deploy-prod").`;
- the page of an inventory names its rule under **Approval rule**, and
  lists the job templates that use it in the card **Job templates**, each
  with its own rule, or says `No job template uses this inventory.`; the
  card counts the others, as in
  `+ 2 job template(s) in projects you cannot see` and
  `1 deleted job template(s) still refer to this inventory, for the history of their jobs.`;
- the page of a job template names the rule of its inventory, when the
  inventory has one, under **Inventory's approval rule**, beside
  **Approval rule**, which stays the template's own;
- the launch page says, above the template summary,
  `The job will wait for approval before it runs: rule "deploy-prod" (inventory "web-prod").`,
  or `The job will wait for approval before it runs: rule "deploy-prod" (job template).`
  for the template's own rule;
- the page of a schedule says under **Approval**, after **Runs as**,
  `Each run waits for approval: rule "deploy-prod" (inventory "web-prod").`
  or `Each run waits for approval: rule "deploy-prod" (job template).`

A launch whose approval could never be granted is refused before anything
is written, as for a job template's own rule:
`Approval rule "deploy-prod" needs 1 approval(s) from users other than the one who launches, but only 0 of its approvers may decide on this job. An admin can add approvers to the rule.`
Who may decide is judged by the job template's project, for the rule of
its inventory too. The launch page shows such a refusal in a warning before
the launch, and keeps its **Launch Job** button. The rule gates launches,
not the jobs that already run.

**Who may do what.** The built-in roles hold these permissions by default;
superadmins hold every permission:

| Action | Permission | Viewer | Operator | Admin |
|---|---|---|---|---|
| See inventories, their approval rule and the job templates that use them | `inventory.view` | yes | yes | yes |
| Create an inventory | `inventory.create` | no | yes | yes |
| Change an inventory without a rule, and the name and description of one with a rule | `inventory.update` | no | yes | yes |
| Delete an inventory without a rule | `inventory.delete` | no | no | yes |
| Give an inventory a rule, change or remove it; change the hosts of a gated inventory or delete it; give a job template a gated inventory, or change what a job template on it runs | `approval-rule.update` | no | no | yes |
| Approve or reject a job that waits for an inventory's rule, as an approver of the rule | `approval.decide` | no | yes | yes |

The operator role does not hold `inventory.delete`, so the refusal to
delete a gated inventory (see **Only admins change a gated inventory**)
meets only custom roles that hold it without `approval-rule.update`. Team
scoping applies as before: changing an inventory needs operator access to
its project, and seeing it view access.

**Giving an inventory a rule.** As an admin, open the inventory, choose
**Edit**, choose the rule under **Approval**, and save with **Save
Changes**. The field says
`Every launch of a job template that uses this inventory waits until the rule's approvers approve it. Only admins (approval-rule.update) may assign or remove a rule.`
Through the API:

```bash
curl -X PUT -H "Authorization: Bearer <api token>" \
     -H "Content-Type: application/json" \
     -d '{"name": "web-prod", "inventory_type": "static", "approval_rule_id": 3}' \
     https://ansilume.example.com/api/v1/inventories/7
```

`"approval_rule_id": null` removes the rule; sending the rule the inventory
has, or leaving the field out, changes nothing. The answers:

- `200` with the inventory, its `content` and its `source_path`;
- `403`
  `Only admins may assign or remove an approval rule: that needs approval-rule.update.`
  when a user without `approval-rule.update` sends another value than the
  rule the inventory has (none, for a new one), `null` and `""` included,
  and nothing is written;
- `422` `The selected approval rule does not exist.` for an ID that names
  no rule, and `Approval rule must be an integer.` for a value that is no
  whole number;
- `422`
  `Job templates that use this inventory have another approval rule of their own: "Deploy web". A launch waits for one rule only, so give them this rule or none first.`
  while live job templates on the inventory have another rule of their
  own; it names those the user may see, and counts the others, as in
  `"Deploy web" and 2 in projects you cannot see` (see **One approval rule
  per launch**);
- `422`
  `A dynamic inventory with an approval rule needs a source path: without one, jobs use the default inventory of Ansible or of the repository's ansible.cfg, which no rule gates.`
  for a dynamic inventory without a source path;
- `422` `approval_rule_id must be a single value, not a list or an object.`
  for a list or an object in a field of the body, which it names.

The edit form shows the errors of `422` under its fields, and a refused
change of the rule as an error page; a list or an object, which the form
does not send, gives the form back with the field empty. The inventory's
`inventory.updated` audit entry records the change as `approval_rule`
`{"from": ..., "to": {"id": 3, "name": "deploy-prod"}}` (see **Approval
requests say what required them**).

A static inventory whose content is INI, as the seeded selftest and demo
inventories are, can be given a rule, and renamed, on its edit form and
through the API like any other: its content is checked only when it is
new or changes, or when its type changes. Content that you change must be
a YAML mapping; INI is refused, as for a new inventory with the content of
the seeded selftest inventory:
`Invalid YAML: Unable to parse at line 2 (near "localhost ansible_connection=local").`
Up to 2.11.1 every save of such an inventory was refused so, also one
that changed only its name.

**Check before you give an inventory a rule.** This read-only query, with
the inventory's ID in place of `<inventory id>`, lists the live job
templates that use the inventory, each with its own rule, the enabled
schedules of the template and the users they run as, the user its trigger
runs as, and the live workflows with a job step for it:

```sql
-- Job templates on inventory <inventory id>, with their own approval rule
SELECT t.id AS job_template_id, t.name AS job_template, t.project_id,
       t.approval_rule_id AS own_rule_id, r.name AS own_rule,
       (SELECT GROUP_CONCAT(s.id ORDER BY s.id) FROM schedule s
         WHERE s.job_template_id = t.id AND s.enabled = 1) AS enabled_schedules,
       (SELECT GROUP_CONCAT(DISTINCT s.created_by ORDER BY s.created_by) FROM schedule s
         WHERE s.job_template_id = t.id AND s.enabled = 1) AS schedules_run_as,
       IF(t.trigger_token IS NULL, NULL,
          COALESCE(t.trigger_token_created_by, t.created_by)) AS trigger_runs_as,
       (SELECT GROUP_CONCAT(DISTINCT w.id ORDER BY w.id)
          FROM workflow_step ws
          JOIN workflow_template w ON w.id = ws.workflow_template_id
         WHERE ws.job_template_id = t.id AND w.deleted_at IS NULL
           AND CAST(ws.step_type AS BINARY) = 'job') AS workflows
FROM job_template t
LEFT JOIN approval_rule r ON r.id = t.approval_rule_id
WHERE t.inventory_id = <inventory id> AND t.deleted_at IS NULL
ORDER BY t.id;
```

A job template whose `own_rule_id` names another rule than the one you
give the inventory keeps the assignment from being saved (see **One
approval rule per launch**): give it the inventory's rule, or none, first.
The schedules, the trigger and the workflow job steps the query lists
keep launching as the users they run as, who never approve these jobs, but
who chose them before the rule (see **What an approval rule does not
stop**): review them. Jobs that wait in the queue when the inventory gets
its rule were never approved, so a runner fails them before they run. This
query lists them, by the inventory they were launched with or the one their
job template uses now:

```sql
-- Queued jobs on inventory <inventory id> that were never approved
SELECT j.id AS job_id, j.job_template_id, t.name AS job_template, j.launched_by,
       FROM_UNIXTIME(j.queued_at) AS queued_at
FROM job j
JOIN job_template t ON t.id = j.job_template_id
WHERE j.status = 'queued' AND t.deleted_at IS NULL
  AND (CAST(JSON_UNQUOTE(JSON_EXTRACT(j.runner_payload, '$.inventory_id')) AS UNSIGNED) = <inventory id>
       OR t.inventory_id = <inventory id>)
  AND NOT EXISTS (SELECT 1 FROM approval_request r
                  WHERE r.job_id = j.id AND r.status IN ('approved', 'timed_out'))
ORDER BY j.id;
```

Let them run before you give the inventory its rule, or launch them again
afterwards: the new jobs wait for approval.

**One approval rule per launch.** A launch waits for one approval rule,
and each job has one approval request. A job template on a gated inventory
therefore has no rule of its own, and waits for the inventory's, or has the
same rule, and then its request records the job template (see **Approval
requests say what required them**). Where two different rules would meet,
the change is refused:

- giving an inventory a rule while live job templates on it have another
  rule of their own: `422` from `PUT /api/v1/inventories/{id}`, an error of
  the rule field on the edit form,
  `Job templates that use this inventory have another approval rule of their own: "Deploy web". A launch waits for one rule only, so give them this rule or none first.`;
- giving a job template another rule than its inventory's, or another
  inventory whose rule differs from the template's own: `422` from
  `POST` and `PUT /api/v1/job-templates`, an error of the rule field on
  the edit form,
  `Inventory "web-prod" has the approval rule "deploy-prod": a job template on it may have only that rule as its own, or none.`
  The edit form tells admins under the rule field
  `Its inventory "web-prod" has the approval rule "deploy-prod": every launch waits for it. Leave this rule empty, or choose the same one.`,
  and offers them every inventory, a gated one as
  `web-prod · needs approval: deploy-prod`.

A launch that meets two different rules all the same, for example after a
change made in the database directly, is refused before anything is
written:
`Job template #7 and its inventory #3 have different approval rules, and a launch waits for one rule only. An admin can remove the template's own rule or give it the inventory's rule.`,
and a workflow before its run exists:
`Step "Deploy": its job template and its inventory have different approval rules, and a launch waits for one rule only. An admin can remove the template's own rule or give it the inventory's rule.`
The steps table marks such a step
`job template and inventory have different approval rules · runs fail here`,
and the API says `approval_rules_differ` in its `cannot_run`. This
read-only query lists the job templates whose own rule differs from their
inventory's; it normally lists nothing:

```sql
-- Job templates whose own approval rule differs from the approval rule of their inventory
SELECT t.id AS job_template_id, t.name AS job_template, t.approval_rule_id AS own_rule_id,
       i.id AS inventory_id, i.name AS inventory, i.approval_rule_id AS inventory_rule_id
FROM job_template t
JOIN inventory i ON i.id = t.inventory_id
WHERE t.deleted_at IS NULL
  AND t.approval_rule_id IS NOT NULL AND i.approval_rule_id IS NOT NULL
  AND t.approval_rule_id <> i.approval_rule_id
ORDER BY t.id;
```

Giving an inventory a rule never ungates a job template: a template with a
rule of its own keeps it, and must have the same one. Removing a template's
own rule leaves it waiting for its inventory's rule, where the inventory
has one. A template with the same rule as its inventory records
`job_template` in its requests. To switch an inventory from rule A to rule
B without a moment in which its job templates launch ungated, set the own
rule of its job templates to none (they stay gated by A, through the
inventory), give the inventory rule B, then give the job templates rule B
of their own if they should have it.

**Only admins change a gated inventory.** The schedules, triggers and
workflows of the job templates that use an inventory launch their jobs as
the users they run as, who never approve them. So a user who changed the
hosts of a gated inventory chose where these jobs run, and could approve
them alone. Now only users with `approval-rule.update` (admins and
superadmins) change a gated inventory: its type, content, source path and
project, and any field a later release adds, but not its name and
description, which stay open to everyone who may change the inventory. A
field sent with the value it has is no change, so the body of
`GET /api/v1/inventories/{id}` sent back with a new name is accepted.
Everyone else gets `403`
`This inventory has an approval rule: only admins may change its hosts (approval-rule.update). You may change its name and description.`
in the web UI and from `PUT /api/v1/inventories/{id}`, and nothing is
saved; a change of the rule itself is refused first, with the message under
**Giving an inventory a rule**. The inventory's page and its edit form tell
them
`This inventory has an approval rule: every launch of a job template that uses it waits for approval. Only admins (approval-rule.update) may change its hosts or delete it, give a job template this inventory, or change what the job templates that use it run. You may still change its name and description, and parse it.`,
and the form disables its type, content, project and source path. The save
locks the inventory's row and decides in the same transaction, so a rule
that an admin assigns at the same moment counts.

Deleting a gated inventory is for admins as well: a custom role that holds
`inventory.delete` without `approval-rule.update` gets `403`
`This inventory has an approval rule: only admins may delete it (approval-rule.update).`,
and the inventory's page offers it no Delete. Giving a job template a gated
inventory, when it is created or changed, needs `approval-rule.update` too:
`403`
`The selected inventory has an approval rule: only admins may give a job template an inventory with an approval rule (approval-rule.update).`
in the web UI and from `POST` and `PUT /api/v1/job-templates`. The edit
form of a job template does not offer users without it gated inventories,
and says
`Inventories with an approval rule are not listed: only admins may give a job template such an inventory.`
An inventory the user may not see answers
`The selected inventory does not exist.`, gated or not.

For a file or dynamic inventory the rule locks the source path and the
project, not the file. Its edit form says so to admins, and to everyone
once the inventory is gated, and the page of a gated one says so too:
`The hosts of a file or dynamic inventory come from its project's repository when a runner claims the job, after the approval: the approval rule locks the source path and the project, not the file. Whoever may change that project (its repository URL or branch) or push to its repository changes these hosts without an admin.`
This is a limit, see its item under **What an approval rule does not
stop**. A dynamic inventory with a rule needs a source path: without one,
its jobs would use the default inventory of Ansible or of the repository's
`ansible.cfg`, which no rule gates.

**Job templates on a gated inventory are gated too.** A job template whose
inventory has an approval rule is changed only by admins, as one with a
rule of its own: every field but its name and description, its inventory
included, so that moving it to an inventory without a rule is refused as
well. Everyone else gets `403`
`The inventory of this job template has an approval rule: only admins may change what it runs (approval-rule.update). You may change its name and description.`,
in the web UI and from `PUT /api/v1/job-templates/{id}`, and the
template's page and edit form say
`The inventory of this job template has an approval rule: only admins may change what it runs (approval-rule.update). You may still change its name and description, launch it and manage its trigger token.`
A template with a rule of its own keeps the messages it had (see
[After updating from 2.9.0 or older](#after-updating-from-290-or-older-approvals-and-workflows)).
Everyone else still launches it, manages its trigger token and clones it;
a clone keeps the inventory, and with it the lock. The assignment of a
vault password to several job templates reports such a template as failed
with the refusal above, and assigns the others (see
[credentials.md](credentials.md#assigning-a-vault-password-to-several-job-templates)).
`GET /api/v1/job-templates` and `GET /api/v1/job-templates/{id}` answer the
rule a template's launches wait for as `approval_gate` (see **API contract
change**).

**Gated job steps.** A job step whose job template's inventory has an
approval rule is a gated job step, as one whose job template has a rule of
its own: adding it, or giving a job step such a job template, and every
change of the steps of a workflow that has one, need `approval-rule.update`.
Everyone else gets `403`
`Only admins may add a job step whose job template's inventory has an approval rule: that needs approval-rule.update.`
or
`This workflow has a job step whose job template's inventory has an approval rule: only admins may change its steps (approval-rule.update).`,
in the web UI and from the step endpoints and the `steps` of
`POST` and `PUT /api/v1/workflow-templates`. The Add Step form offers them
neither kind of gated job template, and says
`Job templates with an approval rule, or on an inventory with one, are not listed: only admins may add a job step for them.`
The steps table marks such a step `needs approval`, titled
`Its job template's inventory has the approval rule "deploy-prod": the job waits for an approval before it runs.`,
and its routes say where a refused approval leads, as for a job template's
own rule. The help of the step form reads
`success = exit code 0. Failure = any non-zero exit, timeout, or unreachable host. Always overrides both. If the job needs approval (an approval rule of its job template or of its inventory) and the approval is rejected, times out or is canceled, the job does not run: then only On Failure is followed (left empty, the run ends as failed), and Always is not.`
A workflow is refused before its run exists when the approval of such a
step could never be granted, with the messages of a job template's own rule
(see [workflows.md](workflows.md#who-may-do-what)).

**Runners start only approved jobs.** When a runner claims a job, the
server checks, before it decrypts any credential, whether the job needs an
approval: its job template's own rule, the rule of the inventory the job
was launched with, which gives the runner its hosts, or the rule of the
inventory the template uses now. A job that needs one runs only when its
approval request was approved, or timed out with the rule's `approve`
action. A job that needs one but was never approved fails before it runs:
one queued before its job template or inventory got its rule, one put back
in the queue after that (`JOB_RECLAIM_MODE=requeue`), one whose job
template moved to a gated inventory after the launch, or one queued by
hand. Its log says
`Job aborted before execution: inventory #3 requires an approval (approval rule #5), and this job was never approved. Launch it again (Re-launch on the job page): the new job waits for approval. The job did not run: no credentials were decrypted or sent to the runner.`,
or `its job template #7` in place of `inventory #3`. The job ends as
`failed`, with its webhooks and notifications, and a workflow job step
with it goes on as after a failed job. What the audit log shows for such a
job: `job.started`, written when the runner claimed it, which names the
runner and the job's credentials as they were launched, and then
`job.finished` with `reason: pre_execution_failure` and `claim_refusal`
(`not_approved`), the rule (`approval_rule_id`), what required it
(`required_by`), the job template (`job_template_id`), the inventory whose
rule required the approval (`inventory_id`), and the job's request
(`approval_request_id`, `approval_request_status`) where it has one. No
credential was decrypted or sent to the runner. The claim payload a runner
receives stays the same, so runners of every version are covered; the
checks run on the server.

**A job whose inventory is missing or empty fails.** Up to 2.11.1 the claim
gave a job the inventory `localhost` when its inventory was gone, its
launch record named none, or its static inventory had no content, so the
job ran against the runner itself; a file inventory without a source path
gave the job the default inventory of Ansible or of the repository's
`ansible.cfg`. Now such a job fails before it runs, with one of:

- `Job aborted before execution: inventory #3, which the job was launched with, no longer exists, so its hosts are unknown. Launch the job template again. The job did not run: no credentials were decrypted or sent to the runner.`
- `Job aborted before execution: its launch record names no inventory, so its hosts are unknown. Launch the job template again. The job did not run: no credentials were decrypted or sent to the runner.`
- `Job aborted before execution: static inventory #3 "web-prod" has no content, so it names no hosts. Add its hosts, then launch the job template again. The job did not run: no credentials were decrypted or sent to the runner.`
- `Job aborted before execution: file inventory #3 "web-prod" names no source path, so its hosts are unknown. Set its source path, then launch the job template again. The job did not run: no credentials were decrypted or sent to the runner.`

Its `job.finished` entry records `claim_refusal` (`inventory_missing`,
`inventory_not_recorded`, `inventory_empty` or `inventory_no_source`) and
the inventory's ID where the launch record names one. A dynamic inventory
without a source path still runs, with the default inventory of Ansible
or of the repository's `ansible.cfg`, as before. The second query under
**Check before the update** lists the jobs that would meet this, and the
seeded selftest and demo inventories name their hosts, so they keep
running.

**Deleting an inventory that job templates use is refused.** Deleting an
inventory that live job templates use, or deleted ones still refer to,
ended in a server error (`500`): the database refused it. Now it is
refused with
`Inventory "web-prod" is in use by 2 job template(s) and 1 deleted job template(s). Point its job templates at another inventory first. A deleted job template keeps its inventory for the history of its jobs until its project is deleted, so deleting the template does not free it.`,
as a danger flash on the inventory's page, which lists them in its card
**Job templates**, and as `409` from `DELETE /api/v1/inventories/{id}`,
with the job templates in `error.used_by` (see **API contract change**).
Nothing is deleted. `GET /api/v1/inventories/{id}` lists the job
templates that use the inventory as `used_by`, as its card does.

**Approval requests say what required them.** Each approval request
records what required it (`required_by`): `job_template` for the job
template's own rule, also when its inventory has the same rule, `inventory`
for the rule of its inventory, and `approval_step` for a workflow approval
step. The pages show it:

- the page of a request names under **Required by**, after **Rule**,
  `Job template`, `Inventory` or `Workflow approval step` (`—` only while
  the migration has not run), and under **Inventory**, after **Job**, the
  inventory the job was launched with, by its name at launch, with a link
  while it exists;
- the list of approval requests and the dashboard's Pending Approvals name
  the rule of a request that an inventory required as
  `deploy-prod (of inventory web-prod)`;
- the page of a job names under **Inventory**, after **Template**, the
  inventory it was launched with, by its name at launch, also after a
  rename: `web-prod (deleted)` once the inventory is gone, and `—` for the
  job of a workflow approval step;
- a re-launch whose job waits for approval says
  `Re-launched as Job #43, which is waiting for approval.`, where it said
  `Re-launched as Job #43.` as for a queued job.

The API answers the same (see **API contract change**). In the audit log,
`approval.requested` records `required_by` and `inventory_id`, the
inventory the job was launched with (`null` for the job of a workflow
approval step), after `job_id`, `rule_id` and `rule_name`.
`inventory.created` records the `name`, `type` and `project_id` of the
new inventory, and the fields that have a value; `inventory.updated`
records the `name`, and the fields that changed. Both name these fields
as `changed_fields` (from `name`, `description`, `inventory_type`,
`content`, `source_path` and `project_id`, never their values).
`inventory.deleted` records the `name` and `type`, and no
`changed_fields`. All three record a change of the rule as `approval_rule`
`{"from": ..., "to": ...}` with each rule's `id` and `name`, the rule a new
inventory gets and the rule a deleted one had included, and where the
change came from (`source`: `web` or `api`). Up to 2.11.1 they recorded
the name, and the type, only.
The notifications of `approval.requested`, `approval.approved` and
`approval.rejected` carry `{{ approval.required_by }}`,
`{{ job.inventory_id }}` and `{{ job.inventory_name }}`, the inventory the
job was launched with by its name at launch, each empty where there is
none; the form of a notification template lists `{{ job.inventory_name }}`
and `{{ approval.required_by }}` among its variables. **Send Test** of a
notification template, on its page and with
`POST /api/v1/notification-templates/{id}/test`, fills them with the sample
values `inventory`, `0` and `Production hosts`. The migration records
`job_template` for every request of before the update, and marks those of
workflow approval steps as `approval_step` (see **Database and
deployment**); a request of an approval step whose step record an older
release deleted stays `job_template`.

**Approval rules list the inventories they gate.** The page of an approval
rule lists in its card **Used by** first the inventories that use the
rule, with their project, and counts those in projects the user may not
see: `+ 2 inventory(ies) in projects you cannot see`.
`GET /api/v1/approval-rules/{id}` answers them as `used_by.inventories` and
`used_by.hidden_inventory_count`. A rule that an inventory uses is in use:
its page shows Delete disabled with
`In use: remove it from the inventories, job templates and workflow steps below, and let its pending requests be decided or their jobs canceled, before deleting it.`,
and deleting it is refused, as `409` from
`DELETE /api/v1/approval-rules/{id}`, with
`Approval rule "deploy-prod" is in use by 1 inventory(ies), 2 job template(s) and 1 workflow step(s). Remove it from them, and let pending requests be decided or their jobs canceled, before deleting it.`
A rule that nothing uses says
`Not used by any inventory, job template, workflow step or pending approval request.`
To take a rule off an inventory, an admin chooses `— None —` under
**Approval** on the inventory's edit form, or sends
`"approval_rule_id": null` (see **Giving an inventory a rule**). A delete
that the database refuses although the card lists nothing answers
`Approval rule "deploy-prod" was not deleted: the database still refers to it. Nothing was changed.`

**API contract change.**

- Inventories: the items of `GET /api/v1/inventories` have
  `approval_rule_id` and `approval_rule_name`. `GET /api/v1/inventories/{id}`
  and the answers of `POST` and `PUT` have `content` and `source_path` too
  (`InventoryDetail` in the spec), and `GET /api/v1/inventories/{id}`
  answers the users who may see the inventory's page: `inventory.view` and
  view access to its project. `GET /api/v1/inventories/{id}` also has
  `used_by`, the job templates that use the inventory, as the card **Job
  templates** of its page lists them (`in_use`, `job_templates`,
  `hidden_job_template_count`, `deleted_job_template_count`;
  `InventoryView` in the spec); the answers of `POST` and `PUT` do not.
  The response `InventoryResponse` of the spec is now
  `InventoryDetailResponse`, the answer of `POST` and `PUT`, and
  `GET /api/v1/inventories/{id}` answers `InventoryViewResponse`: a
  reference to `#/components/responses/InventoryResponse` needs the new
  name. `POST` and `PUT` take `approval_rule_id`,
  which needs `approval-rule.update` (`403` otherwise). For users without
  it, `PUT` of a gated inventory answers `403` unless it changes only its
  `name` and `description`, and `DELETE` of one `403` (see **Only admins
  change a gated inventory**); `DELETE`
  of an inventory in use answers `409` with `error.used_by` (`in_use`,
  `job_templates`, `hidden_job_template_count`,
  `deleted_job_template_count`), where it answered `500`; a field of the
  body that holds a list or an object answers `422`, such as
  `project_id must be a single value, not a list or an object.`, where it
  answered `500`. A `created_by` in the body is ignored, as before.
- Job templates: a read-only `approval_gate` after `approval_rule_name`,
  the rule every launch waits for, such as
  `{"approval_rule_id": 3, "approval_rule_name": "deploy-prod", "required_by": "inventory"}`,
  or `null` when launches wait for none; `approval_rule_id` and
  `approval_rule_name` stay the template's own rule. `POST` and `PUT`
  answer `403` for a gated inventory, `PUT` `403` for a change of a
  template on a gated inventory (see **Only admins change a gated
  inventory** and **Job templates on a gated inventory are gated too**),
  `422` for two different rules (see **One approval rule per launch**),
  and `422` `The selected inventory does not exist.` for an inventory the
  user may not see.
- Jobs: every job of `GET /api/v1/jobs`, `GET /api/v1/jobs/{id}` and the
  answers of `POST /api/v1/jobs` and of a cancel has `inventory_id` and
  `inventory_name` after `template_name`: the inventory the job was
  launched with, by its name at launch, `null` for the job of a workflow
  approval step.
- Approvals: every approval request has `required_by` (`job_template`,
  `inventory` or `approval_step`, `null` only while the migration has not
  run), `inventory_id` and `inventory_name`, after `approval_rule_id`.
- Approval rules: `used_by` has `inventories` and
  `hidden_inventory_count`, before `job_templates`; the `409` of
  `DELETE /api/v1/approval-rules/{id}` counts inventories.
- The trigger of a job template: `POST /trigger/fire` answers `201` with
  `job_id` and `status`, such as
  `{"job_id": 42, "status": "pending_approval"}`, `status` being `queued`
  or `pending_approval`; it answered `{"job_id": 42}`.
- Launches: `POST /api/v1/jobs` and the trigger of a job template answer
  `422`, and nothing is written, with
  `Job template #7 and its inventory #3 have different approval rules, and a launch waits for one rule only. An admin can remove the template's own rule or give it the inventory's rule.`,
  `The approval rule of inventory #3, which job template #7 uses, no longer exists. An admin can choose another rule.`,
  `Inventory #3 of job template #7 no longer exists. Choose another inventory for the template.`,
  `The inventory of job template #7 changed while the job was being launched. Launch it again.`
  and
  `The approval rule of inventory #3, which job template #7 uses, changed while the job was being launched. Launch it again.`;
  the launch of a workflow and its trigger answer `422` with
  `Step "Deploy": its job template and its inventory have different approval rules, and a launch waits for one rule only. An admin can remove the template's own rule or give it the inventory's rule.`
- Workflow steps: `cannot_run` may be `approval_rules_differ`,
  `routes.closed_gate` is set for a job step whose job template's
  inventory has a rule, and changes of steps answer `403` with the texts
  under **Gated job steps**.

**Fixes that change behaviour:**

- A job whose inventory is gone, whose launch record names none, or whose
  static inventory has no content no longer runs against the runner
  itself, and a job whose file inventory has no source path no longer
  gets the default inventory: it fails before it runs (see **A job whose
  inventory is missing or empty fails**). Whoever relied on a static
  inventory without content gives it hosts of its own. The inventory form
  and the API take new or changed content of a static inventory only as a
  YAML mapping: `all: {hosts: {localhost: }}` names the host `localhost`
  that the claim gave such a job, and
  `all: {hosts: {localhost: {ansible_connection: local}}}` runs on the
  runner itself as the seeded selftest inventory does.
- Deleting an inventory that job templates use answers `409`, or a danger
  flash on its page, where it ended in a server error (see **Deleting an
  inventory that job templates use is refused**).
- The creator of an inventory (`created_by`) is the user who creates it.
  Up to 2.11.1 the edit form took a `created_by` that a crafted request
  sent, so an inventory could name another user as its creator; the API
  never took it. This read-only query lists the inventories whose creator
  differs from the user of their `inventory.created` audit entry:

```sql
-- Inventories whose creator differs from the user of their inventory.created entry
SELECT i.id AS inventory_id, i.name AS inventory, i.created_by, a.user_id AS created_by_audit
FROM inventory i
JOIN audit_log a
  ON a.object_type = 'inventory' AND a.object_id = i.id AND a.action = 'inventory.created'
WHERE a.user_id IS NOT NULL AND a.user_id <> i.created_by
ORDER BY i.id;
```

- The content of a static inventory is stored as MEDIUMTEXT, so the
  262,144 characters that the form and the API take fit. The column was
  TEXT, which holds 65,535 bytes: a longer content ended in a server error
  on a database in strict mode, as the stock one is, and was cut off at
  65,535 bytes, without a message, on one that is not. This read-only
  query lists the static inventories whose content has exactly that
  length, which may have been cut off; compare them with their source:

```sql
-- Static inventories whose content may have been cut off at 65,535 bytes
SELECT id AS inventory_id, name AS inventory, LENGTH(content) AS bytes
FROM inventory
WHERE inventory_type = 'static' AND LENGTH(content) = 65535
ORDER BY id;
```

- The parsed hosts that **Parse Inventory** keeps for the page of an
  inventory (`inventory.parsed_hosts`) are stored as MEDIUMTEXT too. The
  column was TEXT, which holds 65,535 bytes: a parse whose hosts and
  groups took more as JSON, as that of a large inventory can, or of a
  smaller one whose group variables Ansible copies to every host, ended
  in a server error on a database in strict mode, as the stock one is. A
  parse longer than MEDIUMTEXT holds, 16,777,215 bytes, is shown to
  whoever runs **Parse Inventory**, but not kept: until the next parse,
  the page of the inventory says
  `The parsed hosts and groups are too large to keep (17000000 bytes): parse the inventory again to see them.`
- A static inventory whose content is INI can be saved with a new name, a
  new description or an approval rule, where every save of it was refused
  as invalid YAML; content that changes must still be a YAML mapping (see
  **Giving an inventory a rule**).
- A field of the body of `POST` or `PUT /api/v1/inventories` that holds a
  list or an object answers `422`
  (`project_id must be a single value, not a list or an object.`), where
  it answered `500`; the inventory form shows such a field empty, with
  the form again, where it answered `500`.
- The approval rule form counts, of the role, the team or the users
  chosen, only the approvers who may decide: active users who hold
  `approval.decide` or are superadmins. It counted every member of a team,
  also inactive ones, and every active user assigned a role, also those
  without `approval.decide`. When none of them may decide, it warns
  `Warning: none of these approvers can approve: none of them is an active user who holds approval.decide or is a superadmin, so every launch this rule gates would be refused.`
  The counts are the most a launch can find: the form knows neither who
  launches nor the job template's project, which count at the launch too.
- The trigger of a job template says whether the job waits for approval
  (`status`, see **API contract change**).
- Saving a job template is refused where its own rule would differ from
  its inventory's (see **One approval rule per launch**); a job template
  whose rules differ already still saves a new name or description.
- Queued jobs of job templates with an approval rule that were never
  approved fail before they run (see **Runners start only approved
  jobs**).

**Known limits.** These stay as they are in this release:

- An inventory that only deleted job templates use cannot be deleted
  until their project is deleted: a deleted job template keeps its
  inventory, for the history of its jobs, until deleting its project
  removes it.
- Re-launch is in the web UI only; the API has no endpoint for it.
- The page of an inventory shows the hosts of its last **Parse
  Inventory**, also after its content, source path or repository changed,
  until it is parsed again.
- A queued job that the claim refuses stays queued until a runner of its
  runner group asks for work; only then it fails.
- Deleting a project clears the project of the inventories that belong to
  it, gated ones included, without an admin. This changes nothing that
  runs: a job reads a file or dynamic inventory in the checkout of its job
  template's project, and a project with live job templates is not
  deleted.
- A workflow job step that a user adds at the very moment an admin gives
  the inventory of its job template a rule can be added without
  `approval-rule.update`, as for the rule of a job template since 2.10.0.
  Afterwards only admins change the steps of that workflow, and the step's
  jobs wait for the rule.
- An approval rule or a project deleted at the very moment an inventory
  save names it: the database refuses the save, or the save meets a lock
  conflict, and it is made once more. It then ends with
  `The selected approval rule does not exist.`, or
  `The selected project does not exist.`, with nothing written. A second
  refusal or conflict in a row ends the save in a server error with
  nothing written, and saving again works.
- An approval rule or a project deleted at the very moment a job template
  save names it ends the save in a server error with nothing written, as
  before 2.12.0, and saving again shows
  `The selected approval rule does not exist.` or
  `The selected project does not exist.`. An inventory deleted at that
  moment is reported as `The selected inventory does not exist.` at once.

**What an approval rule does not stop.** An approval rule on an inventory
gates the launches of the job templates that use it. Each item below is a
limit to weigh when you decide who may do what:

- A rule gates an inventory record, not hosts: inventories and job
  templates without a rule can reach the same hosts. Whoever may create
  inventories and job templates in a project, as operators may, can create
  ones without a rule and launch them without an approval; team scoping
  limits this to the projects they may operate.
- Which hosts a job reaches follows from its playbook and the extra vars
  of its launch as well as from its inventory. Read them on the job's page
  before you approve.
- Credentials have no team scope, so against a user determined to get
  around it, an approval rule is a procedural control rather than a
  barrier.
- The content of the repository is read after the approval: a runner gets
  the playbook from the project's repository when it claims the job, so
  whoever may push to the repository changes what an approved job does.
- The hosts of a gated file or dynamic inventory come from its project's
  repository when a runner claims the job, as its pages say:
  `The hosts of a file or dynamic inventory come from its project's repository when a runner claims the job, after the approval: the approval rule locks the source path and the project, not the file. Whoever may change that project (its repository URL or branch) or push to its repository changes these hosts without an admin.`
  Such a user is not the launcher of these jobs, so may approve them.
- The project and the credentials of gated work keep their own
  permissions, and so does the inventory of a job template with a rule of
  its own while the inventory has none. Whoever changes them is not the
  launcher of the jobs they affect, and may approve them. Whoever may
  create or change a project (`project.create`, `project.update`) can make
  its sync present any token or username and password credential to a
  server of their choosing, as credentials have no team scope. A later
  release locks these. Until then grant `project.create`,
  `project.update` and `credential.update` only to users you would let
  launch the gated work, choose approvers who may change neither the
  projects nor the credentials of that work, and check what changed
  before you approve. This read-only query lists the
  changes of the last 30 days to the job templates gated by their own rule
  or their inventory's, and to the inventories, projects and credentials
  they use, newest first, with the user who made them:

```sql
-- Changes of the last 30 days to job templates gated by their own rule or their inventory's,
-- and to the inventories, projects and credentials they use, newest first
SELECT a.id, FROM_UNIXTIME(a.created_at) AS changed_at, a.user_id,
  a.action, a.object_type, a.object_id, t.id AS job_template_id, t.name AS job_template
FROM audit_log a
JOIN job_template t
  ON t.deleted_at IS NULL
  AND (t.approval_rule_id IS NOT NULL
    OR EXISTS (SELECT 1 FROM inventory gi
               WHERE gi.id = t.inventory_id AND gi.approval_rule_id IS NOT NULL))
  AND ((a.object_type = 'job_template' AND a.object_id = t.id)
    OR (a.object_type = 'project' AND a.object_id = t.project_id)
    OR (a.object_type = 'inventory' AND a.object_id = t.inventory_id)
    OR (a.object_type = 'credential' AND (a.object_id = t.credential_id
      OR a.object_id IN (SELECT c.credential_id
                           FROM job_template_credential c
                          WHERE c.job_template_id = t.id))))
WHERE a.action IN ('job-template.updated', 'project.updated',
                   'inventory.updated', 'credential.updated')
  AND a.created_at >= UNIX_TIMESTAMP() - 30 * 86400
ORDER BY a.id DESC;
```

- An admin's change between the approval and the claim reaches the job,
  another rule included: a runner checks that the job was approved, not
  under which rule, so a job approved under one rule runs when its job
  template or inventory got another rule meanwhile.
- What was set up before the rule keeps its user: the schedules, trigger
  tokens and workflow job steps of a job template keep launching as the
  users they run as when its inventory gets a rule. These users never
  approve the jobs, but chose them before the rule. The query under
  **Check before you give an inventory a rule** lists them.
- Who may approve is judged by the job template's project, for the rule of
  its inventory too: an approver who may see the template's project may
  approve, also when the inventory belongs to a project they may not see;
  and who may approve follows roles, team memberships and the teams'
  projects (see **Known limits** under
  [After updating from 2.10.1 or older](#after-updating-from-2101-or-older-workflow-steps-and-waiting-runs)).
- A rule whose timeout action is `approve` approves a job without a
  decision when nobody decides in time, for an inventory as for a job
  template.
- A re-launch runs as the user who re-launches, who never approves it; the
  user who launched the original job, and chose what it runs with, may
  approve the re-launch.
- The name and the description of a gated inventory or job template stay
  open to everyone who may change it, so a name says little: the request
  and the job name the inventory as it was named at the launch, and link
  it.
- **Parse Inventory** is no launch: everyone who may see an inventory, a
  gated one too, parses it on the server without an approval, and the
  result shows the hosts of that moment, not those a job gets.
- A launch waits for one rule: a job template on a gated inventory cannot
  add a sign-off of its own. Two sign-offs need a workflow with an
  approval step before the job step.
- A rule changes nothing for jobs that already run; queued jobs that were
  never approved fail when a runner claims them.
- Whoever registers a runner or holds a runner's token receives the
  approved jobs of its runner group, with their credentials and hosts (see
  [Who manages runners](runners.md#who-manages-runners)).

**Database and deployment.** One migration runs when the app container
starts, `m000088_000000_add_inventory_approval_rules`. It stores the
content of static inventories, and the parsed hosts of **Parse Inventory**
(`inventory.parsed_hosts`), as MEDIUMTEXT, where they were TEXT; gives
inventories their approval rule (`inventory.approval_rule_id`, with an
index and a foreign key, so that a rule an inventory uses cannot be
deleted); and records what required each approval request
(`approval_request.required_by`, `job_template` for every request it
finds). It marks the requests of workflow approval steps as
`approval_step`, and prints to the output of the app container
(`docker compose logs app`)
`> Marked 12 approval request(s) of workflow approval steps as required by an approval step.`
After a failed earlier run it clears the rule of an inventory that names
no rule, with
`> Cleared approval rule #9, which does not exist, from inventory #3.`
Running it again changes and prints nothing.

- No new setting is needed in `.env`, and runners need no update: the
  checks run on the server, and the claim payload a runner receives keeps
  its fields.
- Until the app container has run the migration, launches work as in
  2.11.1, also those of the schedule-runner, which may start first. A
  launch refused again and again right after the update with
  `The approval rule of inventory #3, which job template #7 uses, changed while the job was being launched. Launch it again.`
  means that the database schema the containers keep in their cache is
  from before the migration; it ends when the cached schema expires,
  within an hour, or at once with
  `docker compose exec -u www-data app php yii cache/flush-schema db --interactive=0`,
  which clears the schema cache only. Do not run
  `php yii cache/flush cache` instead: the cache shares its Redis database
  with the sessions and the queue, so that logs every user out and drops
  queued work.
- Prebuilt images and quickstart: `docker compose pull && docker compose
  up -d`, or quickstart `--update`.
- Git checkout: right after `git pull`, run
  `docker compose up -d --build --force-recreate`.
- Ansible deploy role: run the playbook again.

To roll back to 2.11.1, deploy it as [Rollback](#rollback) describes.
2.11.1 and older ignore the approval rules of inventories: job templates
gated only through their inventory launch without approval, runners start
every queued job, and the locks of gated inventories, and of the job
templates and job steps on them, are gone. Give such job templates a rule
of their own first; this read-only query lists them:

```sql
-- Job templates that wait for approval only through their inventory
SELECT t.id AS job_template_id, t.name AS job_template, i.id AS inventory_id,
       i.name AS inventory, r.id AS approval_rule_id, r.name AS approval_rule
FROM job_template t
JOIN inventory i ON i.id = t.inventory_id
JOIN approval_rule r ON r.id = i.approval_rule_id
WHERE t.deleted_at IS NULL AND t.approval_rule_id IS NULL
ORDER BY t.id;
```

2.11.1 runs on the schema this release leaves, and records `job_template`
for the requests of workflow approval steps, as before. But 2.11.1 cannot
delete an approval rule that an inventory still names: the database
refuses the delete, and 2.11.1, which does not count inventories, says
that the rule is not in use. Nor can 2.11.1 take a rule off an inventory.
So before you deploy 2.11.1, once such job templates have rules of their
own, either remove the rules of the inventories in 2.12.0 (`— None —`
under **Approval** on their edit forms, or `"approval_rule_id": null`), or
revert the migration. To revert the migration, before you deploy 2.11.1:
`docker compose exec -u www-data app php yii migrate/down 1 --interactive=0`. It
removes the approval rules of inventories and their foreign key, naming
the inventories, such as
`> Removed the approval rule of 1 inventory(ies): #3 (rule #5). Their job templates launch without approval unless they have a rule of their own.`,
keeps MEDIUMTEXT where content is longer than TEXT holds:
`> Kept inventory.content as MEDIUMTEXT: inventory(ies) #3 hold more than 65535 bytes, which TEXT cannot store; 2.11.1 works with MEDIUMTEXT.`,
and clears the parsed hosts of **Parse Inventory** where they are longer
than TEXT holds:
`> Cleared the parsed hosts of inventory(ies) #3: they hold more than 65535 bytes, which TEXT cannot store.`
Once 2.11.1 runs, its `migrate/down` cannot revert this migration, which
2.11.1 does not have: deploy 2.12.0 again to revert it.

## After updating from 2.11.0 or older: only admins manage runners

Only admins register runners, regenerate runner tokens, move and delete
runners, and create or change runner groups: the operator role no longer
holds `runner-group.create` and `runner-group.update` (see **Only admins
manage runners**). A runner receives the decrypted credentials, the
inventory and the extra vars of every job of its runner group, whatever
the team, approved jobs included, so whoever registers a runner or holds
its token can take over the jobs of its group (see **Why runners are for
admins**). Operators still see runner groups and their runners, custom
roles keep what they hold, and existing runners keep running with their
tokens (see **Existing runners keep running**). The update has one
migration, which changes only the roles; runners need no update (see
**Database and deployment**). What to do:

1. Before or after the update, run the read-only query under **Who loses
   runner management**. Give the users it lists who should keep managing
   runners the admin role, or a custom role with `runner-group.create` and
   `runner-group.update`, with which they can take over the jobs of every
   runner group.
2. After the update, read what the migration printed (see **Database and
   deployment**). Where a line says that operators or every signed-in user
   still hold a permission through a role, take the permission from that
   role in the role editor (**Roles** → the role → **Edit**) unless its
   users should take over the jobs of every runner group: viewer is the
   role of every signed-in user. A line that names a permission comes from
   a change made outside the role editor, which does not change what a
   permission includes: undo that change.
3. Run the read-only queries under **Check who managed runners**. As an
   admin, regenerate the token of every runner whose current token a user
   who is neither an admin nor a superadmin received, and give the new
   token to the runner, or delete the runner.
4. Before you delete a runner you do not trust, list the job templates
   whose jobs it ran, and rotate their credentials (see **A runner you do
   not trust**).
5. Run the read-only query under **Roles that still manage runners**, and
   take `runner-group.create` and `runner-group.update` from every role it
   lists whose users should not take over the jobs of every runner group.
6. Tell the operators who added runners that an admin adds them now and
   hands out their tokens.

**Who loses runner management.** Run the read-only queries of this section
with the database client of the `db` container, or with your own client
for an external database:

```bash
docker compose exec db sh -c 'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'
```

This one lists the users who register runners, regenerate runner tokens,
move runners or create and change runner groups only as operators: through
the operator role, or a custom role that includes it, without the admin
role, the superadmin flag or another role that holds `runner-group.create`
or `runner-group.update`. They lose this with the update. The query reads
the roles assigned to the users, so it lists the same users after the
update:

```sql
-- Users who manage runners only as operators
SELECT u.id, u.username, a.item_name AS role
FROM user u
JOIN auth_assignment a ON a.user_id = u.id
WHERE (a.item_name = 'operator'
       OR a.item_name IN (SELECT c.parent FROM auth_item_child c
                          WHERE c.child = 'operator'))
  AND u.is_superadmin = 0
  AND NOT EXISTS (
    SELECT 1 FROM auth_assignment x
    WHERE x.user_id = u.id
      AND (x.item_name = 'admin' OR x.item_name IN (
        SELECT g.parent FROM auth_item_child g
        WHERE g.parent <> 'operator'
          AND g.child IN ('runner-group.create', 'runner-group.update'))))
ORDER BY u.id;
```

**Only admins manage runners.** Migration
`m000087_000000_restrict_runner_management` takes `runner-group.create` and
`runner-group.update` from the operator role, and so from custom roles that
include it. Admins keep both: the migration grants them to the admin role
directly where it held them only through operator. For users without these
permissions, operators included:

- the page of a runner group offers neither the **Add Runner** form, nor
  **Regen Token**, **Move** and **Delete** beside its runners, nor **Edit
  Group**, and says
  `Only admins register, move and delete runners and regenerate their tokens: that needs runner-group.update.`
  where the form was; the list of runner groups offers **Edit** only with
  `runner-group.update` and **New Group** only with `runner-group.create`;
- registering a runner, regenerating its token, moving or deleting it, and
  creating or changing a runner group answer `403` in the web UI and change
  nothing;
- `POST /api/v1/runner-groups`, `PUT /api/v1/runner-groups/{id}`,
  `POST /api/v1/runners/{id}/move`, `DELETE /api/v1/runners/{id}` and
  `POST /api/v1/runners/{id}/regenerate-token` answer `403`
  `{"error":{"message":"Forbidden."}}`, change nothing and return no token.

Deleting runner groups (`runner-group.delete`) was for admins already.
Operators and viewers keep `runner-group.view`: they see the runner groups,
and on a group's page its runners with their status, version, transport,
last contact and address, and `GET /api/v1/runner-groups` and
`GET /api/v1/runners` answer them as before, without tokens. Operators
still choose the runner group of the job templates they may change, which
decides which of the runners that admins registered run their jobs. Custom
roles keep what they hold. The role editor and `GET /api/v1/permissions`
call `runner-group.update`
`Update runner groups and manage their runners: register, move, delete, regenerate tokens`.
To let other users manage runners, give them a custom role with
`runner-group.view`, `runner-group.create` and `runner-group.update`; with
it they can take over the jobs of every runner group (see
[Who manages runners](runners.md#who-manages-runners)).

**Why runners are for admins.** A runner claims every queued job of its
runner group, and with each job it receives the decrypted credentials of
the job template and the SCM credential of its project, the inventory, the
extra vars and the password survey answers. Runner groups have no team
scope: the jobs of every team whose job templates use a group go to its
runners, approved jobs included. Registering a runner shows its token once,
and regenerating a runner's token returns a new token and revokes the old
one, on the group's page or in the answer of
`POST /api/v1/runners/{id}/regenerate-token`. Whoever holds a runner's
token can therefore take over the jobs of its group. Up to 2.11.0 the
operator role could register runners in every runner group, regenerate the
token of every runner and move runners between groups.

**Existing runners keep running.** The update changes no runner: their
tokens, names and groups stay, runners need neither an update nor a
restart, and self-registration with `RUNNER_BOOTSTRAP_SECRET` works as
before (see [Who manages runners](runners.md#who-manages-runners) for what
the secret allows). A token that an operator received before the update
keeps working as well, until an admin regenerates it or deletes the
runner; the queries under **Check who managed runners** list such tokens.

**Check who managed runners.** The audit log records each change of a
runner or a runner group with the user who made it. This read-only query
lists the changes made by users who are neither admins nor superadmins:
registering a runner (`runner.created`), regenerating its token
(`runner.token.regenerated`), moving it (`runner.updated`), deleting it
(`runner.deleted`), and creating or changing a runner group
(`runner-group.created`, `runner-group.updated`). A user who no longer
exists shows without a username; runners that registered themselves with
the bootstrap secret record no user and are left out:

```sql
-- Runner and runner group changes by users who are neither admins nor superadmins
SELECT l.id, FROM_UNIXTIME(l.created_at) AS changed_at, l.action,
       l.object_type, l.object_id, l.user_id, u.username, l.metadata
FROM audit_log l
LEFT JOIN user u ON u.id = l.user_id
WHERE l.action IN ('runner.created', 'runner.token.regenerated', 'runner.updated',
                   'runner.deleted', 'runner-group.created', 'runner-group.updated')
  AND l.user_id IS NOT NULL
  AND COALESCE(u.is_superadmin, 0) = 0
  AND NOT EXISTS (SELECT 1 FROM auth_assignment x
                  WHERE x.user_id = l.user_id AND x.item_name = 'admin')
ORDER BY l.id;
```

`metadata` names the runner or the group, with `group_id` for a runner that
was registered or deleted, and `from_group_id` and `to_group_id` for a
move; an entry made through the API adds `"source":"api"`. The next
read-only query lists the runners whose current token such a user
received, by registering the runner or regenerating its token, and that
got no token since:

```sql
-- Runners whose current token a user who is neither an admin nor a superadmin received
SELECT r.id AS runner_id, r.name AS runner, g.name AS runner_group, l.action,
       FROM_UNIXTIME(l.created_at) AS received_at, l.user_id, u.username
FROM runner r
JOIN runner_group g ON g.id = r.runner_group_id
JOIN audit_log l ON l.object_type = 'runner' AND l.object_id = r.id
     AND l.action IN ('runner.created', 'runner.token.regenerated')
LEFT JOIN user u ON u.id = l.user_id
WHERE l.user_id IS NOT NULL
  AND COALESCE(u.is_superadmin, 0) = 0
  AND NOT EXISTS (SELECT 1 FROM auth_assignment x
                  WHERE x.user_id = l.user_id AND x.item_name = 'admin')
  AND NOT EXISTS (SELECT 1 FROM audit_log later
                  WHERE later.object_type = 'runner' AND later.object_id = r.id
                    AND later.action IN ('runner.token.regenerated', 'runner.reregistered')
                    AND later.id > l.id)
ORDER BY r.id;
```

As an admin, regenerate the token of each runner it lists, with **Regen
Token** on its group's page or `POST /api/v1/runners/{id}/regenerate-token`,
and give the new token to the runner, or delete the runner: either way its
old token stops working at once.

**A runner you do not trust.** Whoever holds the token of a runner that the
query above lists may have run the jobs of its group since `received_at`.
Before you delete such a runner, list the job templates whose jobs it ran,
with its ID in place of `<runner id>`: deleting a runner clears the runner
of its jobs (`job.runner_id`), so the query finds none of them afterwards.

```sql
-- Job templates whose jobs runner <runner id> ran
SELECT j.job_template_id, t.name AS job_template, t.project_id,
       COUNT(*) AS jobs, FROM_UNIXTIME(MIN(j.started_at)) AS first_started,
       FROM_UNIXTIME(MAX(j.started_at)) AS last_started
FROM job j
LEFT JOIN job_template t ON t.id = j.job_template_id
WHERE j.runner_id = <runner id>
GROUP BY j.job_template_id, t.name, t.project_id
ORDER BY j.job_template_id;
```

Rotate the credentials of these job templates, for a runner that the query
above lists those whose `last_started` comes after its `received_at`, and
the SCM credentials of their projects, and change the secrets that their
inventories, extra vars and password survey answers carry. Each job's page
lists the credentials the job got, and the `job.started` entry of each job
in the audit log names the runner (`runner_id`, `runner_name`) and these
credentials (`credentials`), also after the runner is deleted.

**Roles that still manage runners.** After the update, this read-only
query lists the roles besides admin that hold `runner-group.create` or
`runner-group.update`, one row for each user the role is assigned to; a
role that is assigned to nobody shows once, without a user. On a default
installation it lists nothing. Each role it lists lets its users take over
the jobs of every runner group (see
[Who manages runners](runners.md#who-manages-runners)): take the
permissions from it unless its users should do that. If it lists viewer,
every signed-in user holds them, as viewer is the default role; if it
lists operator, someone gave them back after the update. The query lists
the roles that hold the permissions themselves. The users of a role that
includes a listed one hold them too: the lines the migration printed name
what viewer and operator include (see **Database and deployment**).

```sql
-- Roles besides admin that hold runner-group.create or runner-group.update, with their users
SELECT r.role, r.permissions, u.id AS user_id, u.username
FROM (SELECT c.parent AS role,
             GROUP_CONCAT(c.child ORDER BY c.child) AS permissions
      FROM auth_item_child c
      WHERE c.child IN ('runner-group.create', 'runner-group.update')
        AND c.parent <> 'admin'
      GROUP BY c.parent) r
LEFT JOIN auth_assignment a ON a.item_name = r.role
LEFT JOIN user u ON u.id = a.user_id
ORDER BY r.role, u.id;
```

**Database and deployment.** One migration runs when the app container
starts, `m000087_000000_restrict_runner_management`. It changes only the
roles: it takes `runner-group.create` and `runner-group.update` from the
operator role, grants a permission to the admin role directly where admin
held it only through operator, and changes no runner, runner group, custom
role or user. It prints what it changed to the output of the app container
(`docker compose logs app`); on a default installation:

```
> Removed runner-group.create from the operator role.
> Removed runner-group.update from the operator role.
> Operators no longer register, move or delete runners, regenerate runner tokens, or create and change runner groups. To let other users do so, give them a custom role with runner-group.create and runner-group.update; with it they can take over the jobs of every runner group.
```

Where the admin role held a permission only through operator,
`> Granted runner-group.update to the admin role directly.` comes before
the line that removes it. On an installation without the operator role the
migration prints `> Role operator does not exist: nothing to change for it.`
and changes nothing; without the admin role it prints
`> Role admin does not exist: nothing to change for it.` and still takes
both permissions from operator. A permission that does not exist is
reported, such as
`> Permission runner-group.create does not exist: nothing to change.`, and
skipped.

The migration takes the two permissions from the operator role itself, not
from the roles and permissions that operator includes: viewer, whose
permissions admins can change in the role editor, keeps what it holds. For
each of them that still grants one of the two permissions, the migration
prints a line that names it, in place of the last line of the block above,
as operators still manage runners then. For viewer, the default role of
every signed-in user, and for what viewer includes, the line reads
`> Every signed-in user still holds runner-group.update through the viewer role: take it from that role to leave runner management to admins.`
For what only operator includes, such as a role `runner-admins` that a
change outside the role editor put below operator, it reads
`> Operators still hold runner-group.update through the runner-admins role: take it from that role to leave runner management to admins.`
A permission that includes one of the two is named the same way, as
`the <name> permission`. No new setting is needed in `.env`, and runners
need no update:

- Prebuilt images and quickstart: `docker compose pull && docker compose
  up -d`, or quickstart `--update`.
- Git checkout: right after `git pull`, run
  `docker compose up -d --build --force-recreate`.
- Ansible deploy role: run the playbook again.

To roll back to 2.11.0, deploy it as [Rollback](#rollback) describes.
2.11.0 runs with the roles as the migration left them, so operators do not
manage runners there either. To give the operator role
`runner-group.create` and `runner-group.update` back, revert the migration
before you deploy 2.11.0, which does not have it:
`docker compose exec -u www-data app php yii migrate/down 1 --interactive=0` reverts
`m000087_000000_restrict_runner_management`. The direct grants it gave the
admin role stay.

## After updating from 2.10.1 or older: workflow steps and waiting runs

Workflow steps are placed by position instead of a Step Order, can be
edited where they are, and every branch on a workflow's page names where it
leads; the API adds, edits, moves and removes single steps as well. A run
that waits says what it waits for: an approval, a resume or a runner, and
approval requests name the workflow run they belong to. Visitors who are
not signed in no longer see what a viewer sees (see **Security: signed-out
visitors**), pages and the API no longer show the secrets of notification
channels and the credentials of repository URLs (see **Security: secrets
on pages and in the API**), nor do syncs write those credentials into
their output, errors and logs, and a sync uses the project's current
repository URL (see **Security: repository URLs in syncs and logs**). Git
no longer reads a project's branch as one of its options, and for git
projects the project form and the API refuse a branch that starts with `-`
or contains whitespace (see **Security: a project's branch read as an
option of git**). Only a superadmin gives the superadmin flag, and only
superadmins and admins give the admin role (see **Security: who may give
roles and the superadmin flag**). A user who is no superadmin no longer
changes the account of a superadmin, nor that of a user whose roles or
teams give that user more than they have themselves (see **Security: who
may change other users' accounts**), nor gives a role a permission they do
not hold, nor changes or deletes a role that grants more than they hold
(see **Security: who may change roles**). `php yii setup/admin` creates a
superadmin whenever no active superadmin exists, so that one can sign in
again (see **Security: who may change other users' accounts**). Saving a
user's account no longer makes an operator or an admin a viewer, nor drops
the other roles of a user who has several (see **Roles of edited users**).
`php yii ldap/sync` no longer deactivates an LDAP account whose lookup
fails, only one that the directory no longer has, and ends with a non-zero
exit code when a lookup fails (see **ldap/sync and a directory that cannot
be read**). An LDAP account deactivated in Ansilume stays inactive: the
user's LDAP sign-in and `php yii ldap/sync` activate again only an account
that `ldap/sync` deactivated because the directory no longer had the user
(see **Security: LDAP accounts deactivated in Ansilume**). LDAP works with
the prebuilt images for the first time: their app image has PHP's `ldap`
extension now (see **Fixes that change behaviour**). The update has one
migration, which adds `user.ldap_sync_disabled` and fills it from the
audit log (see **Security: LDAP accounts deactivated in Ansilume**); runs
of workflows whose steps share a step order now take those steps in the
order of their IDs, and runners need the update too (see **Database and
deployment**). What to do:

1. Run the read-only query under **Steps that share a step order**, before
   or after the update, and check the order of the workflows it lists.
2. Tell the users who build workflows that steps have positions and can be
   edited, and that a job step added on a workflow's page now ends the run
   when it fails unless they choose otherwise (see **Steps have
   positions**, **Steps can be edited** and **New job steps end the run
   when they fail**).
3. Give `workflow-template.update` to the custom roles that should still add
   or remove workflow steps (see **Changing steps needs
   workflow-template.update**).
4. Tell the systems that use the API about the step endpoints and the new
   fields, that `?status=` now filters runs and approval requests, that the
   `role` of a user names the role assigned to them, where a role the
   instance does not have answers `422`, that every user carries
   `ldap_sync_disabled`, and that the users and roles endpoints answer
   `403` for a change the caller may not make (see **API contract
   change**).
5. Tell approvers about the banner of a waiting run and its **Review &
   decide** button (see **Runs say what they wait for**).
6. Check the Role column of the Users page after the update, and assign the
   right role again to everyone who became a viewer because their account
   was saved with 2.10.1 or older (see **Roles of edited users**). Saves
   made with 2.10.1 or older are recorded as `user.updated` without the
   role, so the log cannot tell which of them changed one; from 2.11.0 on,
   `user.created` and `user.updated` record `roles` and `is_superadmin` as
   `{from, to}` when they change.
7. Rotate the secrets of your notification channels, and the credentials in
   repository URLs, if the instance was reachable from untrusted networks
   before the update, or if users who should not hold these secrets had
   accounts on it: a new bot token, new incoming-webhook URLs, a new routing
   key, new tokens in webhook headers and new repository credentials, then
   enter them in the notification templates and projects (see **Security:
   signed-out visitors** and **Security: secrets on pages and in the
   API**). The credentials in repository URLs also reached the log of the
   queue-worker, and could reach the error of a failed sync and its
   `project.sync_failed` notifications: rotate them where these should not
   hold them, and keep the new ones in an SCM credential of the project;
   saving the project syncs it, and each checkout takes the new URL at its
   next sync, except on runners older than 2.11.0 (see **Security:
   repository URLs in syncs and logs**).
8. Check who is a superadmin or an admin with the read-only query under
   **Security: who may give roles and the superadmin flag**, and take the
   flag or the role from whoever should not hold it. If no superadmin it
   lists is active (`status` 10), create one with `php yii setup/admin`
   (see **Security: who may change other users' accounts**): from 2.11.0
   on, only superadmins change superadmins, so an admin can no longer
   activate one.
9. Check the changes that users who are no superadmin made to the accounts
   of superadmins and admins, and those that users who are neither a
   superadmin nor an admin made to the accounts of team members with more
   access to a project than they had (the `user.updated` and
   `user.status_changed` entries of the audit log), with the two read-only
   queries under **Security: who may change other users' accounts**. For
   each change you did not expect, set a new password for that account,
   check its API tokens and its TOTP, and check in the audit log what the
   account did after the change.
10. Check the roles that users who are no superadmin created, changed or
    deleted (the `role.created`, `role.updated` and `role.deleted` entries
    of the audit log) with the read-only query under **Security: who may
    change roles**, and on the Roles page the permissions of your custom
    roles and of viewer, which every signed-in user holds. Take from a role
    what its holders should not hold, and `role.create`, `role.update` and
    `role.delete` from whoever should not change roles.
11. Run the read-only query under **Security: a project's branch read as an
    option of git**, and give each project it lists the branch it should
    check out: from 2.11.0 on, every save of such a project as a git
    project that keeps that branch is refused, and every sync of one whose
    branch starts with `-` fails.
12. Update every runner, also those that run apart from the server (see
    **Database and deployment**): a runner older than 2.11.0 still fetches
    from the URL its checkout was cloned with, and still hands a project's
    branch to git where git reads it as an option.
13. If LDAP is enabled, check which accounts `ldap/sync` deactivated with
    the read-only query under **ldap/sync and a directory that cannot be
    read**, and make a non-zero exit of `ldap/sync` alert someone. An entry
    whose `reason` is not `User not found in directory.` was written while
    the lookup failed; up to 2.10.1 a failed user search recorded that
    reason too, so check with `php yii ldap/test-user <username>` whether
    the directory still has such a user. The next `ldap/sync` that can read
    the directory activates again every account that `ldap/sync`
    deactivated and that it finds there (`ldap.user.reenabled`), and so
    does each such user's next sign-in for their own account, with exactly
    the roles their groups map to (`LDAP_ROLE_MAPPING`, else
    `LDAP_DEFAULT_ROLE`, else no assigned role: every signed-in user still
    holds viewer); an account that was changed in Ansilume after `ldap/sync`
    had deactivated it stays inactive until an admin activates it (see
    **Security: LDAP accounts deactivated in Ansilume**). Their sessions
    ended, and the API tokens deleted then are gone: create new ones and
    hand them to the systems that used them.
14. If LDAP is enabled, run the read-only query under **Security: LDAP
    accounts deactivated in Ansilume**, and deactivate again every account
    it lists that should stay inactive. Then open the page of each inactive
    LDAP account from the Users page: an account whose page says
    `Deactivated in Ansilume: the directory does not activate the account again, neither an LDAP sign-in nor ldap/sync.`
    stays inactive whatever the directory says, so activate it where the
    user should sign in again.

**Steps that share a step order.** Runs take a workflow's steps by their
step order, and steps that share one by their IDs, which is how the
workflow's page lists them. Before the update, an empty branch skipped a
step that shared its step order with the step it left, and which of such
steps a run started with was up to the database. Steps share a step order
when an older version or a database edit stored them so: every step added,
moved or removed on a workflow's page, or through the step endpoints of the
API, renumbers its steps. This read-only query lists them, with the steps of
each group in the order runs now take them. The update changes no steps, so
it lists the same before and after it:

```sql
-- Steps that share a step order, in the order runs now take them
SELECT w.id AS workflow_id, w.name AS workflow, s.step_order, COUNT(*) AS steps,
  GROUP_CONCAT(CONCAT('ID ', s.id, ' ', s.name) ORDER BY s.id SEPARATOR ', ') AS steps_in_run_order
FROM workflow_step s JOIN workflow_template w ON w.id = s.workflow_template_id
WHERE w.deleted_at IS NULL GROUP BY w.id, w.name, s.step_order HAVING COUNT(*) > 1 ORDER BY w.id, s.step_order;
```

Open each listed workflow and read its steps table: the list is the run
order now, and the success path above it shows the steps a run passes when
every step succeeds. Where that is not the order the steps should run in,
move them (see **Steps have positions**). A step added, moved or removed
renumbers the workflow's steps 10, 20, 30… in their run order, and the
query no longer lists the workflow.

**Steps have positions.** The Step Order field of the Add Step form, and its
hint, are gone. The `#` column of the steps table shows each step's
position, 1 to the number of steps, in the order runs take them, and
`Start` marks step 1. The Add Step form has a **Position** field:
`At the end (after 3. Deploy)`, the default, `At the start (runs will start with this step)`
or `After 2. Test`. A line below it says where the step will run, and it
follows the branches: where a success of the step above leads elsewhere,
it says so, such as
`Listed after "Build", but a successful "Build" goes on with "Deploy", skipping this step.`
A warning shows when the choice changes the start step, when runs would
reach a job step, the new one included, without passing the approval step,
or, for an approval step, when no success would lead to the place:
`This approval step will not be on the success path: runs whose steps all succeed will not wait for it.`
**+ Insert below** in a row adds a step right after that row. ▲ / ▼ move a
step one place, and **Move to…** to the start, the end or after another
step in one click, each choice with the same warnings first, and with
`The approval step "Release approval" will not be on the success path: runs whose steps all succeed will not wait for it.`
for a move that takes an approval step off the success path. On a workflow
of more than 20 steps, **Move to…** opens the page of the step at its
Position field instead. After a change the page shows the step's row,
highlighted, and the flash says where the step went and how the empty
branches of the other steps now lead, for example
`Step "Deploy" moved to position 1 of 3, at the start. "Deploy" now continues with "Build" (was the end of the run). "Release approval" now ends the run (was "Deploy").`,
followed by one warning flash per effect, such as
`Runs now start with "Deploy" (was "Build").` and
`Job step "Deploy" now runs before the approval step "Release approval": runs start it without waiting for that approval.`
An approval step that is off the success path after a change that added,
moved or edited it, or that a change takes off the success path, adds
`The approval step "Release approval" is not on the success path: runs whose steps all succeed do not wait for it.`
Labels, flashes and refusals name steps by position, `3. Deploy` or
`step 3 "Deploy"`, and a step's ID as `step ID 43`. See
[workflows.md](workflows.md#positions-and-the-run-order).

**Steps can be edited.** **Edit** in a step's row opens its own page, titled
like `Edit step 2 "Test"`, where the step's name, its job template or
approval rule, its branches and its position change; **Save Step** saves
them. Branches can lead to any step, also one added later. The step keeps
its ID, so the branches that lead to it and the history of its runs stay.
Its type cannot change:
`A step's type cannot change: add a new step and remove this one.`
The page lists, under `Steps that route here`, exactly the steps whose
branches keep it from being removed, with a note under one whose branch no
run takes, such as `Not used: its Always branch is taken instead.`, and
shows its variable mapping, if it has one, read-only (a mapping that an
earlier version stored as `[]` or `{}` is none). A refused save keeps what
was typed and says why, after `Step not saved: `;
a save that changes nothing reads `Step "Test" is unchanged.` Each edit is
audited as `workflow-template.step.updated`, with the fields that changed;
a variable mapping is recorded as changed, never with its values. Where the
notes of earlier releases advise removing a step and adding it again to
change its target or its branches, edit it instead. See
[workflows.md](workflows.md#editing-a-step).

**Every branch names where it leads.** The steps table names the step each
branch leads to, by position, also where the branch is empty:

| Before 2.11.0 | Now |
|---|---|
| `#` showed the step order: 10, 20, 30… | `#` shows the position: 1, 2, 3…; `Start` marks step 1 |
| `#20 Test` in the branch lists of the form | `2. Test` |
| `→ next step` | `→ 3. Deploy (next)`; after the last step `end · run succeeds` or `end · run fails` |
| `→ next step` as a job step's On Failure | `→ 3. Deploy (next), also after a failure` |
| `end workflow` | `end · run succeeds` after a success, `end · run fails` after a failure, `end · run succeeds or fails with this step` as Always |
| `end workflow (failed)` | `end · run fails` |
| `→ next step; end workflow (failed) after a refused approval` | `→ 3. Deploy (next), also after a failed job; end · run fails after a refused approval` |
| `#7`, a branch to a removed step | `missing step (ID 7) · run fails` |
| a branch to the step itself or an earlier one | `↺ 1. Build` |
| On Success and On Failure of a step with an Always branch | `—` |
| On Failure of a pause step | `—` |

New are the badges `needs approval` on a gated job step and `unreachable`
on a step that no branch a run takes leads to
(`No branch that a run takes leads to this step, so runs never start it.`),
also one that only a step that cannot run leads to, as a run fails at
that step; the success path above the table, such as
`Success path: 1. Build → 2. Release approval (approval step) → 3. Deploy → end · run succeeds`,
and the legend below it:
`A run starts with step 1. An empty branch goes on with the next step in the list, marked (next), and changes when steps move. ↺ marks a branch back to the same or an earlier step.`
The choices of the form changed alike: `— next step (default) —` reads
`Next in the list: "Deploy"` (`Next in the list: none, the run succeeds`
after the last step), `— end workflow —` reads
`End the workflow: the run succeeds` or `End the workflow: the run fails`,
`— end workflow as failed (default) —` reads
`End the workflow: the run fails`, `— use success/failure above —` reads
`Not set: On Success or On Failure decides`, and a pause step's
`Next step →` reads `After Resume → go to`. See
[workflows.md](workflows.md#branches-where-a-run-goes-next).

**New job steps end the run when they fail.** For a job step, the Add Step
form preselects `End the workflow: the run fails` under On Failure and says
`A new job step ends the workflow when it fails. Choose "Next in the list" to go on instead.`
Before, a job step added with the form's defaults went on with the next
step after a failure. Steps that exist keep their branches, and a step
added through the API keeps an empty On Failure unless one is sent; the
table now labels such a branch `→ 3. Deploy (next), also after a failure`.

**Changing steps needs workflow-template.update.** Adding and removing a
step on a workflow's page was allowed with `workflow-template.create`
alone. Now every change of the steps, adding, editing, moving and removing
one, needs `workflow-template.update`, in the web UI and in the API, and
operator access to the project of every job step as before. The built-in
operator and admin roles hold both permissions, so only custom roles that
have `workflow-template.create` without `workflow-template.update` lose
adding and removing steps. Rule 12 counts editing as a change of the
steps: only admins (`approval-rule.update`) edit a step of a workflow with
an approval step or a gated job step, and only they give a job step a job
template with an approval rule, whether they add the step or edit it.

**What the step forms no longer read.** These web changes show no message.
A Step Order sent with the Add Step form is ignored: the step goes where
its Position puts it. A variable mapping (`extra_vars_template`) sent with
the form is ignored too, where 2.10.1 stored it; it changes only through the
API now. A step type sent as JSON `true` answers
`Step not added: Step Type is invalid.`, which read
`Step not added: Step Type must be a string.` before.

**Runs say what they wait for.** A run that waits, and its step, are stored
as `running` as before; the pages show what it waits for instead:
`Awaiting Approval`, `Paused` or `Queued` (see
[workflows.md](workflows.md#what-a-run-waits-for)). The run's page has a
banner with the approval request, its rule, the approvals so far, how many
approvers can still decide, since when the run waits and when the request
expires, never with the approvers' names; one line for the reader, such as
`You launched this run, so another approver must decide.`; and the button
`Review & decide` for those who may decide. When too few approvers can still
decide, it warns
`Too few of the rule's approvers can still decide, so this request can no longer be approved. An admin can add approvers to the rule, or cancel the run.`
The page follows the run without a reload: **Resume** appears when the run
pauses, and **Cancel** and **Resume** go away when it ends. A step that a
cancel of its run, or the deletion of its workflow template, ended reads
`Canceled` instead of `Failed`. Waiting runs show on the list of workflow
jobs, with a Current Step column and the filter All, Awaiting Approval,
Paused and Queued; on the workflow's page under `Active runs`, for everyone
who may see runs; and on the dashboard, with **Review** for a run that
waits for an approval. The launch flash names a start step that waits, such
as
`Workflow "Hotfix" launched. Step "Release approval" waits for approval (Approval Request #18).`
The run page's status poll (`/workflow-job/status`) keeps `status`,
`status_label` and `status_css` as stored, and adds `state`, `state_label`,
`state_css`, `waiting_for`, `banner` and `actions`.

**Approval requests name their workflow run.** The list of approval
requests, a request's page and the dashboard's Pending Approvals have a For
column, such as `Release web › Release approval (Workflow Job #12)`; a
request outside a workflow, or of a workflow the reader may not view, names
its job template, such as `Deploy web (job template)`. The list has an
Expires column and a filter by status, and the dashboard's button
`All pending` opens it filtered. The launcher of a workflow run reads
`You launched this workflow run; another approver must decide.` on the
request's page, and the API refuses their vote with it (`403`); both said
`You launched this job; another approver must decide.` before. A job that
waits for approval says `This job waits for Approval Request #18.` on its
page, and the job of an approval step, which only holds its request, says
so instead of showing an empty log.

**Renamed labels.** The sidebar's **Executions** is **Workflow Jobs**, the
list of approvals is titled `Approval Requests`, the run page's **Child
Job** column is `Job / Request`, and the dashboard's **All Executions** and
**All Approvals** buttons read `All Workflow Jobs` and `All pending`. An
empty list of runs reads `No workflow jobs yet.` instead of
`No workflow executions yet.` The step flashes say more than before:
`Step "Deploy" added.` reads like
`Step "Deploy" added at position 3 of 3, after "Release approval". "Release approval" now continues with "Deploy" (was the end of the run).`,
`Step "Deploy" moved up.` like
`Step "Deploy" moved to position 2 of 3, after "Build".` with the branches
that now lead elsewhere, and `Step removed.` like
`Step "Deploy" removed; it was at position 3 of 3. "Release approval" now ends the run (was "Deploy").`
`Invalid move direction.` reads
`Step not moved: direction must be "up" or "down".`, and the confirmation
`Remove this step?` names the step: `Remove step 3 "Deploy"?`

**Two messages read differently.** A branch to a removed step adds
`The step this branch leads to no longer exists (step ID 7).` to the error
of its step; steps that ran before 2.11.0 keep
`The next step #7 of this workflow no longer exists.` A step that other
steps route to is not removed:
`Step "Build" was not removed: other steps route to it (step 3 "Retry"). Edit those steps to lead elsewhere first, then remove it.`
Up to 2.10.1 it named the steps by their step order and advised to remove
them: `Step "Build" was not removed: other steps route to it (#10 "Retry"). Remove those steps first, and add them again with other routes if you still need them.`

**Security: signed-out visitors.** Up to 2.10.1, a visitor who was not
signed in counted as holding the role `viewer`, the default role of every
signed-in user, and could open the pages of that role that team scoping
does not filter: the lists and the single pages of credentials, runner
groups, approval rules and notification templates, and the analytics.
They showed:

- notification templates: the name, channel and events of each, and on a
  template's page its channel configuration as stored, with its secrets:
  the bot token of a Telegram channel, the incoming-webhook URL of a Slack
  or Teams channel, the URL and the header values of a webhook channel and
  the routing key of a PagerDuty channel, and the recipients of an email
  channel;
- credentials: the name, type, user name and creator of each, and on a
  credential's page the SSH public key with its algorithm and size, the
  environment variable of a token and whether a secret is stored, never
  the secret itself;
- runner groups: their names, and on a group's page its runners with their
  status, version, transport, last contact and address;
- approval rules: their names and settings, and on a rule's page its
  approvers by role, team or user names, and who created it;
- the analytics: the names of all users and runners, without counts.

Lists that team scoping filters, such as those of projects, jobs and
approval requests, stayed empty for such a visitor. The API was not
affected: it answers `401` without a valid token. From 2.11.0 on, the
default role applies to signed-in users only. Signed-out visitors reach
only the login page with its two-factor step, the password-reset and error
pages, the trigger endpoint, and the health and metrics endpoints for
monitoring; every other page sends them to the login page. An instance that
was reachable from untrusted networks rotates the secrets of its
notification channels (step 7 above), as anyone could read them there, and
should assume that the other names and settings were readable too.

**Security: secrets on pages and in the API.** Up to 2.10.1, every
signed-in user, a viewer of any team too, read the channel secrets of every
notification template on its page and through
`GET /api/v1/notification-templates` and
`GET /api/v1/notification-templates/{id}`: the bot token of a Telegram
channel, the incoming-webhook URL of a Slack or Teams channel, the URL and
the header values of a webhook channel, and the routing key of a PagerDuty
channel. Everyone who could see a project read the credentials in its
repository URL (`https://user:token@host/...`) on its page, in its sync
output and through the API, and the edit form of an outbound webhook
carried its signing secret in the page source. From 2.11.0 on, the page of
a notification template, its edit form and the API show every channel
secret as `$encrypted$`, to admins too; the page of a template with a
secret says `Channel secrets show as $encrypted$.`, and the edit form
`Secrets show as $encrypted$: leave it to keep the stored value, or replace it to change it.`
Saving the form, or a `PUT`, with `$encrypted$` keeps the stored value,
except where nothing is stored, after a change of the channel, and for a
header once the URL changed (see
[troubleshooting.md](troubleshooting.md#saving-a-notification-template-or-a-webhook-a-secret-has-no-stored-value)).
The page of a project shows its repository URL, and the sync output and
error the page loads with, with `***@` in place of the credentials, such as
`https://***@git.example.com/org/repo.git`, to everyone; the API does so for
callers who may not update the project. So do the sync output that the page
receives while a sync runs, the errors of a sync and the logs (see
**Security: repository URLs in syncs and logs**). The
edit form of an outbound webhook shows `$encrypted$` for a stored signing
secret and says
`A secret is stored: leave the field as it is to keep it, clear it to send deliveries unsigned, or enter a new one.`
Where users who should not hold these secrets had accounts, rotate them
(step 7 above). The channel secrets and the webhook signing secret are
still stored as entered, without encryption: `$encrypted$` only stands in
for them on the pages and in the API.

**Security: repository URLs in syncs and logs.** A repository URL can carry
credentials, as in `https://user:token@host/...`. Up to 2.10.1 they
reached:

- the sync output of the project, which everyone who could see the project
  read on its page while a sync ran: the command that clones the
  repository, with its URL;
- the log of the queue-worker, which writes the level info: the same
  command, as `ProjectService: git clone … https://user:token@host/…`;
- the error of a clone that ran too long, which named that command: the
  project's last sync error, which its page shows and `project.sync_failed`
  sends, and which the queue-worker logs;
- for a password with a raw `@`, the part after it: git's own messages name
  it as the user, also in the job log of a runner's sync.

From 2.11.0 on, all of these show the URL as
`https://***@git.example.com/org/repo.git`, also the rows and errors stored
before the update when the page shows them, and a password with a raw `@`
is hidden whole. A clone that runs too long fails with, for example,
`git command timed out after 300 seconds: git clone --progress --branch main --depth 1 -- https://***@git.example.com/org/repo.git /var/www/runtime/projects/5`.
A webhook notification that its endpoint took was logged with the URL of
the webhook, which can carry a token, as
`WebhookChannel: sent to <url> — 204`; it is logged as
`WebhookChannel: sent the notification of template #12 to its webhook — 204`
now. The application log of the queue-worker and the schedule-runner
(`runtime/logs/app.log`) keeps the lines it wrote before the update: a git
checkout keeps the file in its install directory, so truncate it as
**Purge old logs** in
[the notes of 2.8.1](#after-updating-from-281-or-older-encrypted-password-answers-trigger-tokens-in-a-header-logs-without-secrets)
describes, and purge its copies in log shippers and backups; the prebuilt
images start the new containers with new log files. Rotate the
credentials in repository URLs where the readers of these pages, logs and
notifications should not hold them (step 7 above), and keep the new ones
in an SCM credential of the project rather than in its URL: git gets them
at each sync, and no page, log or checkout holds them.
A checkout keeps the URL it was cloned with, credentials included, in its
`.git/config`. Up to 2.10.1 later syncs and jobs fetched from that URL even
after the project's URL changed, so a rotated token or a moved repository
was used only once the checkout was removed, and the old credentials
stayed on the disk. From 2.11.0 on, the sync of an existing checkout first
points its origin at the project's current URL: on the server at every
sync (saving a git project queues one), shown in the sync output as
`$ git -C /var/www/runtime/projects/5 remote set-url -- origin https://***@git.example.com/org/repo.git`,
and on a runner before every job of the project. The old credentials leave
a checkout at its next sync. Runners older than 2.11.0 keep fetching from
the URL their checkout was cloned with until they are updated (see
**Database and deployment**); until then, remove the project's checkout on
such a runner (`/var/www/runtime/projects/<project ID>`, in its container
if it runs in one) after a change of the URL or of the credentials in it.

A runner only fast-forwards its checkout, so a URL that names a repository
with another history fails the job, with git's
`fatal: refusing to merge unrelated histories` or
`fatal: Not possible to fast-forward, aborting.`, as a force push of the
branch did before: remove the project's checkout on that runner, and its
next job clones the repository again. Up to 2.10.1 such a runner kept
running the repository its checkout was cloned from. The server resets its
checkout to what it fetched and needs nothing.

**Security: a project's branch read as an option of git.** Up to 2.10.1 the
branch of a project went to git after `origin`, in
`git fetch … origin <branch>` on the server and
`git pull --ff-only origin <branch>` on runners, where git read a branch
that starts with `-` as one of its options. Whoever could change a project,
as operators can by default, could so make git run a command of their
choice when it fetched: over ssh on the git server, as the account the sync
signs in with, where that account may run commands; over https git does
not run it. From 2.11.0 on,
git gets the branch after `--`, which ends its options, and takes it for a
branch name: a sync with a branch that starts with `-` fails, as git finds
no such branch or refuses it, such as
`git command failed (exit 128): fatal: couldn't find remote ref -x` on the
server, and a runner fails the job with `Git sync failed (exit 128, …)` and
the same message of git. Runners update a checkout with `git fetch` and
`git merge --ff-only FETCH_HEAD`, because `git pull` hands the branch on to
its fetch without `--`. Runners older than 2.11.0 still hand the branch to
`git pull`: update them (see **Database and deployment**). From 2.11.0 on,
for git projects, the project form and the API refuse such a branch, and
any branch with whitespace: the form shows
`The branch cannot start with "-" or contain whitespace.` under the Branch
field, and `POST /api/v1/projects` and `PUT /api/v1/projects/{id}` answer
`422` with it; nothing is saved and no sync is queued. The branch of a
manual project is not checked: no sync reads it, and the form hides the
Branch field while Manual (no SCM) is chosen; saving the project as a git
project checks it. A git project saved with such a branch before keeps it
until it is changed: saving it as a git project, in its Edit form or with
a `PUT` that sends no other branch, is refused with the same text. This
read-only query lists the git projects whose branch starts with `-` or
contains whitespace:

```sql
-- Git projects whose branch starts with "-" (which git read as one of its options) or contains whitespace
SELECT p.id, p.name, p.scm_branch, FROM_UNIXTIME(p.updated_at) AS updated_at
FROM project p
WHERE p.scm_type = 'git' AND (p.scm_branch LIKE '-%' OR p.scm_branch REGEXP '[[:space:]]')
ORDER BY p.id;
```

Give each project it lists the branch it should check out. The
`project.created` and `project.updated` entries of the audit log name who
saved a project, not its branch.

**Security: who may give roles and the superadmin flag.** Up to 2.10.1,
whoever held `user.update` or `user.create` could make any user, themselves
included, an admin or a superadmin. Of the built-in roles only admin holds
these permissions, but a custom role, such as one for a help desk, could
hold them too. The Edit User form hid the Superadmin field from users who
are no superadmin but took it when it was sent, and `POST` and
`PUT /api/v1/users` set both. The audit entries `user.created` and
`user.updated` recorded neither. From 2.11.0 on, only a superadmin sets or
clears the superadmin flag: the form ignores the field for anyone else, and
the API answers `403`
`Only a superadmin can set or clear is_superadmin.`; a body that repeats
the current value is accepted. A role is assigned only by a superadmin, or
by a user who holds every permission the role grants, through its child
roles and the default role too. The `admin` role gives every
team-restricted project on top of its permissions, so it, and a role that
contains it, is assigned only by a superadmin or by a user who holds the
`admin` role; a user who holds every permission of it through another role
gets
`You cannot assign the role "admin": it is or contains the admin role, which only superadmins and admins may assign.`,
as an error of the field and as a `403` of the API, and nothing is written.
The Role field offers only those roles and the user's current role;
another role is refused with
`You cannot assign the role "admin": it grants permissions you do not hold.`,
as an error of the field and as a `403` of the API, and nothing is written.
Admins hold every permission, so for them only the superadmin flag
changes here, besides that they no longer change the accounts of
superadmins (see **Security: who may change other users' accounts**).
`user.created` and `user.updated` record `roles` and
`is_superadmin` as `{from, to}` when they change. This read-only query lists
the users who hold the superadmin flag or the role admin assigned to them;
a custom role can grant the same permissions, so check the roles on the
Roles page as well:

```sql
-- Superadmins and admins, to check after the update
SELECT u.id, u.username, u.is_superadmin, u.status
FROM user u
WHERE u.is_superadmin = 1
   OR EXISTS (SELECT 1 FROM auth_assignment a WHERE a.user_id = u.id AND a.item_name = 'admin')
ORDER BY u.id;
```

**Security: who may change other users' accounts.** Up to 2.10.1, whoever
held `user.update` could set the password and the email of any user, a
superadmin included, through the Edit User form and
`PUT /api/v1/users/{id}`, and so sign in as them; whoever held
`user.delete` could deactivate or delete any user. Of the built-in roles
only admin holds these permissions, so this concerned custom roles, such as
one for a help desk, and admins who are no superadmins, who could take over
the account of a superadmin. From 2.11.0 on, a user who is no superadmin
changes or deletes another user only when that user is no superadmin and
every role assigned to them is one the first may assign, that is, one that
grants no permission they do not hold, and, for the `admin` role or a role
that contains it, only when they hold the `admin` role (see **Security: who
may give roles and the superadmin flag**). A user without an assigned role
who is no superadmin may be changed by everyone who holds `user.update`.
Superadmins change everyone, and admins who are no superadmins everyone
but superadmins. Anyone else gets `403`
`You cannot change or delete this user: they are a superadmin, or a role assigned to them grants permissions you do not hold.`
for the Edit User form, opened or saved, for **Deactivate**, **Activate**
and **Delete**, and for `PUT` and `DELETE /api/v1/users/{id}`; nothing is
written, and the users list and the user page no longer offer **Edit**,
**Deactivate**, **Activate** and **Delete** for such a user. A user who
holds every permission that the user's roles grant, but is neither a
superadmin nor holds the `admin` role, gets `403`
`You cannot change or delete this user: a role assigned to them is or contains the admin role, which only a superadmin or an admin may assign.`
instead, in the same places, for a user who is no superadmin and holds the
`admin` role or a role that contains it, whatever the user's teams, as the
`admin` role also gives every team-restricted project.

Teams give access to team-restricted projects beyond any role, so a user
who is neither a superadmin nor holds the `admin` role changes a user only
when, for every project the user's teams give the user, their own teams
give them that project with at least the same role (operator over viewer;
the highest role of their teams counts): otherwise a help desk in no team
could set the password of a team member and sign in as them to read the
team's projects. Such a change, where the roles allow it, answers `403`
`You cannot change or delete this user: their teams give them more access to a project than you have.`
in the same places, and the pages offer no **Edit**, **Deactivate**,
**Activate** or **Delete** for that user.

The only active superadmin now opens and saves their own Edit User form;
up to 2.10.1 opening it answered `403`
`Cannot remove or demote the only superadmin account.` A save that would
clear their superadmin flag or deactivate them answers `403`
`Cannot remove, demote or deactivate the only active superadmin account.`,
and `PUT /api/v1/users/{id}` answers `422`
`Cannot demote the only active superadmin.` or, new,
`Cannot deactivate the only active superadmin.`: up to 2.10.1 the API let
anyone who held `user.update` deactivate the only superadmin, that
superadmin included. Only active superadmins count: up to 2.10.1 an
inactive superadmin counted as another superadmin, so the last active
superadmin could deactivate or demote themselves while the only other
superadmin was inactive, and then nobody could sign in as a superadmin.
**Delete** of the only active superadmin answers the same `403`, and
`DELETE /api/v1/users/{id}` answers `422`
`Cannot delete the only active superadmin.`; an inactive superadmin may be
demoted, deactivated or deleted. `php yii setup/admin` creates a
superadmin whenever no active superadmin exists, the way back in when no
superadmin can sign in (see
[troubleshooting.md](troubleshooting.md#no-superadmin-can-sign-in-any-more));
while one exists it answers `An active superadmin already exists. Aborting.`
(up to 2.10.1: `A superadmin already exists. Aborting.`, for an inactive
superadmin too).

This read-only query lists the changes that users who are no superadmin
made to the accounts of superadmins, and those that users who are neither a
superadmin nor assigned the role admin made to the accounts of admins, as
the roles and flags stand now. A deleted account is not listed: check the
`user.deleted` entries of the audit log as well.

```sql
-- Changes to the accounts of superadmins and admins by users who may no longer make them
SELECT l.id, FROM_UNIXTIME(l.created_at) AS changed_at, l.action,
       l.user_id AS changed_by, l.object_id AS changed_user
FROM audit_log l
JOIN user t ON t.id = l.object_id
WHERE l.object_type = 'user'
  AND l.action IN ('user.updated', 'user.status_changed')
  AND l.user_id <> l.object_id
  AND NOT EXISTS (SELECT 1 FROM user c WHERE c.id = l.user_id AND c.is_superadmin = 1)
  AND (t.is_superadmin = 1
       OR (EXISTS (SELECT 1 FROM auth_assignment a WHERE a.user_id = t.id AND a.item_name = 'admin')
           AND NOT EXISTS (SELECT 1 FROM auth_assignment b WHERE b.user_id = l.user_id AND b.item_name = 'admin')))
ORDER BY l.id;
```

This read-only query lists the changes that users who are neither a
superadmin nor assigned the role admin made to the accounts of team members
whose teams give them a project that the changer's teams do not give them,
or only with a lower role, as teams and roles stand now:

```sql
-- Changes to the accounts of team members by users without the same access to the team's projects
SELECT l.id, FROM_UNIXTIME(l.created_at) AS changed_at, l.action,
       l.user_id AS changed_by, l.object_id AS changed_user
FROM audit_log l
WHERE l.object_type = 'user'
  AND l.action IN ('user.updated', 'user.status_changed')
  AND l.user_id <> l.object_id
  AND NOT EXISTS (SELECT 1 FROM user c WHERE c.id = l.user_id AND c.is_superadmin = 1)
  AND NOT EXISTS (SELECT 1 FROM auth_assignment b WHERE b.user_id = l.user_id AND b.item_name = 'admin')
  AND EXISTS (
      SELECT 1 FROM team_member tm JOIN team_project tp ON tp.team_id = tm.team_id
      WHERE tm.user_id = l.object_id
        AND NOT EXISTS (
            SELECT 1 FROM team_member cm JOIN team_project cp ON cp.team_id = cm.team_id
            WHERE cm.user_id = l.user_id AND cp.project_id = tp.project_id
              AND (cp.role = 'operator' OR tp.role <> 'operator')))
ORDER BY l.id;
```

**Security: who may change roles.** Up to 2.10.1, whoever held
`role.update` could give any role, their own and the default role viewer
included, any permission, and so take `user.update` or
`approval-rule.update`; whoever held `role.create` could create a role with
any permission, and whoever held `role.delete` could delete any custom
role. Of the built-in roles only admin holds these permissions, so this
concerned custom roles. From 2.11.0 on, a user who is no superadmin creates
a role only with permissions they hold, through their roles or the default
role, and changes or deletes a role only when they may assign it (see
**Security: who may give roles and the superadmin flag**), adding to it
only permissions they hold; removing permissions needs no more. The New
Role and Edit Role forms disable the permissions they do not hold and say
`Permissions you do not hold are disabled: you can grant only what you hold.`;
one sent anyway is refused with
`You cannot grant the permission "user.update": you do not hold it.`, as
an error of the Permissions field and as a `403` of `POST /api/v1/roles`
and `PUT /api/v1/roles/{name}`. The Edit Role form of a role they may not
assign, opened or saved, **Delete**, and `PUT` and
`DELETE /api/v1/roles/{name}` answer `403`
`You cannot change or delete this role: you may not assign it, as it grants more than you hold.`,
after the `404` of a role that does not exist; the role page no longer
offers **Edit** and **Delete** for such a role. Nothing is written.
Superadmins change every role, and so do admins, who hold every permission
and the admin role. This read-only query lists the roles that users who are
no superadmin created, changed or deleted:

```sql
-- Roles created, changed or deleted by users who are no superadmin
SELECT l.id, FROM_UNIXTIME(l.created_at) AS changed_at, l.action,
       l.user_id AS changed_by, JSON_UNQUOTE(JSON_EXTRACT(l.metadata, '$.name')) AS role_name,
       l.metadata
FROM audit_log l
WHERE l.action IN ('role.created', 'role.updated', 'role.deleted')
  AND NOT EXISTS (SELECT 1 FROM user c WHERE c.id = l.user_id AND c.is_superadmin = 1)
ORDER BY l.id;
```

The `metadata` of `role.created` lists the permissions of the role, and
that of `role.updated` the permissions it `added` and `removed`. Check each
change you did not expect, and on the Roles page the permissions of your
custom roles and of viewer, which every signed-in user holds; take from
them what their holders should not hold (step 10 above).

**Roles of edited users.** Every signed-in user holds the role `viewer` by
default, and up to 2.10.1 the user pages and the API took that default role
for the user's role. The Edit User form preselected Viewer for every user,
so saving the account of an operator or an admin, even unchanged, for
example to change their email, made them a viewer. The users list and the
user page showed `viewer` beside every user's role, and the `role` the API
answers for a user said `viewer` for every user, so a client that sent it
back with `PUT /api/v1/users/{id}` made the user a viewer too. From 2.11.0
on, the form, the users list, the user page and the API read the roles
assigned to the user: the form preselects the assigned role, the pages show
only the assigned roles, and the API answers the assigned role, the first
by name when a user has several, and `null` when none is assigned. A user
without an assigned role holds `viewer` as before, and the pages show no
role for them. The update changes no role: whoever became a viewer that way
stays one until an admin assigns their role again. A user with several
assigned roles, as an LDAP group mapping gives them, keeps all of them when
the Edit User form is saved with the role it shows, the first by name, and
the Role field says so, such as
`Assigned roles: approvers, operator. Saving with the role shown keeps all of them; another role replaces them all.`
Through the API, a `role` the user already has keeps every role assigned to
them, so a `role` read with `GET` and sent back keeps them all. Another role
replaces them all, in the form and in the API. A user without an assigned
role is shown Viewer, and saving that choice assigns viewer.

**ldap/sync and a directory that cannot be read.** Up to 2.10.1,
`php yii ldap/sync` deactivated every LDAP account whose lookup failed, as
if the directory no longer had it: every one while the service bind failed
or LDAP was enabled without a host or base DN, and each one whose user
search failed, was answered with a referral or a size limit, or matched
more than one entry. It signed them out, revoked their roles, deleted their
API tokens, kept their superadmin flag, recorded `ldap.user.disabled` with
a reason and counted no error, so a directory outage during a scheduled run
deactivated every LDAP account, superadmins included. From 2.11.0 on, only
a user search that runs and finds no entry deactivates an account (see
**Fixes that change behaviour**). This read-only query lists the accounts
that `ldap/sync` deactivated, with the reason it recorded:

```sql
-- Accounts that ldap/sync disabled, with the reason it recorded
SELECT l.id, FROM_UNIXTIME(l.created_at) AS disabled_at, l.object_id AS user_id,
       JSON_UNQUOTE(JSON_EXTRACT(l.metadata, '$.username')) AS username,
       JSON_UNQUOTE(JSON_EXTRACT(l.metadata, '$.reason')) AS reason,
       u.status, u.is_superadmin
FROM audit_log l
LEFT JOIN user u ON u.id = l.object_id
WHERE l.action = 'ldap.user.disabled'
ORDER BY l.id;
```

Up to 2.10.1 the reason was
`LDAP is not enabled or not fully configured.` while LDAP was enabled
without a host or base DN, the error of the service bind while that bind
failed, such as
`Service account bind failed: Can't contact LDAP server` or
`Service account bind failed: Invalid credentials`, and
`User not found in directory.` both for a user search that found no entry
and for one that failed, was answered with a referral or matched more than
one entry. From 2.11.0 on it is always `User not found in directory.` A
`status` of 0 means that the account is still inactive, and a deleted
account has no `status` (step 13 above).

**Security: LDAP accounts deactivated in Ansilume.** Up to 2.10.1,
`php yii ldap/sync` activated again every inactive LDAP account that it
found in the directory (`ldap.user.reenabled`), and so did each user's
LDAP sign-in for their own account, also an account that an admin had
deactivated with **Deactivate**, the Edit User form or
`PUT /api/v1/users/{id}`: an admin could not lock out an LDAP user who was
still in the directory. From 2.11.0 on, a sign-in or `ldap/sync` activates
again only an account that `ldap/sync` deactivated because the directory
no longer had the user. The new column `user.ldap_sync_disabled` marks
such an account, and every other change of an account's status clears the
mark. The sign-in of an account deactivated in Ansilume is refused with
`Incorrect username or password.`, as every refused sign-in is; once the
directory accepts the password, it is recorded as `ldap.login.failed` with
the reason `Account deactivated in Ansilume.`, and nothing of the account
changes. `ldap/sync` takes the account's DN, email and roles from the
directory, as for every user it finds, but leaves it inactive, prints
`- <username>: deactivated in Ansilume, not by ldap/sync → left inactive`
(also with `--dry-run`) and counts it under `updated`, not `re-enabled`.
The page of an inactive LDAP account says under its status which of the
two it is,
`Deactivated by ldap/sync because the directory no longer had this user: an LDAP sign-in, or an ldap/sync that finds them in the directory, activates the account again.`
or
`Deactivated in Ansilume: the directory does not activate the account again, neither an LDAP sign-in nor ldap/sync.`,
and the users API answers the mark as `ldap_sync_disabled` (see **API
contract change**).

The migration decides the mark of every account from the audit log, and
leaves it unset wherever the log does not show that `ldap/sync`
deactivated the account: it marks an inactive LDAP account whose latest
entry, by ID, among `ldap.user.disabled`, `ldap.user.reenabled`,
`ldap.user.provisioned`, `user.created`, `user.updated` and
`user.status_changed` is `ldap.user.disabled`, and no other account. An
inactive LDAP account that was changed in Ansilume after `ldap/sync`
deactivated it, even without a change of its status, or that has none of
these entries, stays inactive until an admin activates it. The migration
prints what it decided to the output of the app container
(`docker compose logs app`), for example:

```
    > Marked 2 inactive LDAP account(s) that ldap/sync deactivated: an LDAP sign-in or ldap/sync that finds the user activates them again.
    > Left 1 other inactive LDAP account(s) unmarked: they stay inactive until an admin activates them.
```

This read-only query lists every time a sign-in or `ldap/sync` activated
an account again whose status entry before was not `ldap/sync`
deactivating it, such as an account that an admin had deactivated, with
that entry (`NULL` when there is none) and the account as it is now; a
deleted account has no `status`. Deactivate again each account it lists
that should stay inactive (step 14 above):

```sql
-- LDAP accounts that a sign-in or ldap/sync activated again after something other than ldap/sync deactivated them
SELECT r.id, FROM_UNIXTIME(r.created_at) AS reenabled_at, r.object_id AS user_id,
       JSON_UNQUOTE(JSON_EXTRACT(r.metadata, '$.username')) AS username,
       p.action AS status_entry_before, FROM_UNIXTIME(p.created_at) AS entry_at,
       u.status, u.ldap_sync_disabled
FROM audit_log r
LEFT JOIN audit_log p ON p.id = (
    SELECT MAX(x.id) FROM audit_log x
    WHERE x.object_type = 'user' AND x.object_id = r.object_id AND x.id < r.id
      AND x.action IN ('ldap.user.disabled', 'ldap.user.reenabled', 'ldap.user.provisioned',
                       'user.created', 'user.updated', 'user.status_changed'))
LEFT JOIN user u ON u.id = r.object_id
WHERE r.action = 'ldap.user.reenabled' AND r.object_type = 'user'
  AND (p.action IS NULL OR p.action <> 'ldap.user.disabled')
ORDER BY r.id;
```

**Known limits.** These stay as they are in this release:

- Loops are allowed and not capped: a branch back to the same or an earlier
  step repeats steps until a branch leads elsewhere or the run is canceled.
- Steps move with ▲ / ▼ and **Move to…**; there is no drag and drop.
- The web forms change neither a step's type nor its variable mapping: add
  a new step for another type, and change the mapping through the API.
- `PUT /api/v1/workflow-templates/{id}` with a `steps` list still replaces
  every step: the steps get new IDs and no branches. Use the step
  endpoints to change single steps.
- There is no `GET` of a single step: `GET /api/v1/workflow-templates/{id}`
  lists the steps.
- A request that too few approvers can still approve is flagged on the run
  page, not ended: an admin adds approvers to the rule, or someone cancels
  the run.
- A run's page asks for every step the run executed at each poll. A loop
  that runs thousands of times, such as a job step that retries itself
  while its hosts are down, makes each poll send megabytes (about 1 MB for
  2,000 executed steps), every 3 seconds while the run goes on, to each
  open page of the run. Close such a page, or cancel the run.
- The credentials of a repository URL are hidden up to the last `@` before
  the URL's path or the next space. A password with a raw `/` or a space is
  not recognised, so such a URL shows in full wherever the URL is shown; it
  does not work either. Percent-encode such characters (`%2F`, `%20`, and
  `%40` for `@`), or give the project an SCM credential. Sync output that
  2.10.1 or older stored with a URL split across two of its rows shows as
  stored until the next sync of the project replaces it.
- Who may approve follows the users' roles, their team memberships and the
  projects of their teams, which an approval rule does not lock: whoever
  may assign roles, change what a role grants, or manage teams, their
  members and their projects, by default only admins, changes who may
  approve a request without `approval-rule.update`. With LDAP, the
  directory groups of a user give their roles.
- Whoever may change a role changes what every user who holds it may do.
  Every signed-in user holds viewer, the default role, so whoever holds
  `role.update` may change viewer and give every user the permissions they
  hold themselves. Grant `role.update` only to users who may give their own
  permissions to everyone.
- Team management is administrative: whoever may change a team's members
  or its projects, which takes the admin role or the superadmin flag,
  decides who reaches which team-restricted project, and reaches every
  project themselves. The rule of **Security: who may change other users'
  accounts** takes team memberships as they stand. A project that no team
  has is open: every signed-in user reaches it, as far as their roles
  allow, so removing a project from its last team, or deleting that team,
  opens the project to everyone.
- With `YII_ENV=dev`, as `.env.example` sets it for a git checkout, the
  debug toolbar and gii answer everyone who reaches the stack, signed in or
  not; the rule for signed-out visitors above does not cover them. The
  request panel of the debug module no longer keeps the passwords,
  secrets, cookies and bodies of the requests it records, nor the values
  of `.env`, but the module still shows every URL requested, with the
  token of a trigger URL or a password-reset link in it, and its other
  panels the configuration with every value of `.env`, the stored record
  of the signed-in user, the mails sent and every SQL statement with its
  values. A dev stack must never be reachable by others; production runs
  with `YII_ENV=prod`.
- An inactive LDAP account that `ldap/sync` deactivated keeps its mark when
  it is saved without a change of its status (the Edit User form,
  `PUT /api/v1/users/{id}`), so the directory still activates it again. To
  keep such an account inactive whatever the directory says, **Activate**
  it and **Deactivate** it again; it is active in between.
- Only changes of an account's status made through Ansilume clear the
  mark: a status changed directly in the database keeps it.

**Fixes that change behaviour:**

- An empty branch went past a step that shared its step order with the step
  it left; it leads to that step now (see **Steps that share a step order**).
- ▲ and ▼ on a step that shared its step order with its neighbour wrote the
  same order back and flashed `Step "Deploy" moved up.` without moving the
  step; they move it now. Every ▲ and ▼ was named `Move step up` or
  `Move step down` for screen readers; each names its step now, such as
  `Move step 3 "Deploy" up`.
- The status in the details of a job's page follows the job: it kept
  `Awaiting Approval` after an approval until the page was loaded again.
- Durations read in their two largest units, `45s`, `1m 15s`, `2h 13m` or
  `3d 4h`, on the run's page and the dashboard (Running for, Duration and
  the Time Until of upcoming schedules); a step's duration was given in
  minutes only, and the dashboard's Running for started over after 24
  hours. Started on the dashboard and the times on the run's page add the
  date for another day.
- A superadmin without a role sees **Resume** and **Cancel** on a run's
  page; both worked for them already.
- The steps table, the lists of workflow jobs and approval requests and
  the steps of a run's page no longer overflow the page at phone width:
  each scrolls in its own box.
- What the dark theme hid is readable: the badges of a canceled approval
  request, of an unreachable task on a job's page, of unreachable hosts in
  the job list and the `No` badge of the webhook list, and the bars of
  unreachable hosts on the dashboard, used colours that the dark theme
  draws like its background.
- A deleted workflow is named `Release web (deleted)`, without a link,
  where runs, approval requests and jobs name it; the link led to a page
  that answers `404`.
- The team scope of a workflow's job steps is checked again while its steps
  are locked for a change, so a change no longer goes through when someone
  else adds a step of a project the user may not operate at the same
  moment. The API answers `403` `Forbidden.`, the template page
  `You do not have permission to modify this resource.`, the answers of
  their own checks before the change.
- `GET /api/v1/jobs` counts the artifacts of its jobs without a query per
  job, and `GET /api/v1/approvals` counts the votes with one query per
  page.
- The example of `PUT /api/v1/schedules/{id}` in the OpenAPI spec names the
  required `name` and `job_template_id`.
- The line below the Position field, its warnings, the warnings of
  **Move to…** and the warning flashes of a change looked at the positions
  only. They follow the branches now: a place after a step whose success
  leads elsewhere reads, for example,
  `Listed after "Build", but a successful "Build" goes on with "Deploy", skipping this step.`
  instead of `Runs after "Build", before "Deploy".`; a job step that a
  branch past the approval step lets runs reach without it is warned
  about; and an approval step that is not on the success path is flagged,
  on Add Step before the add too (see **Steps have positions**).
- `Steps that route here` on the page of a step left out the steps whose
  branch to it no run takes, such as an On Success that an Always branch
  overrides, and said `No other step routes here.` while the removal of the
  step was refused because of them. It lists exactly the steps that keep
  the step from being removed now, with a note under such a branch.
- A step that only a step that cannot run leads to, such as the step after
  a job step whose job template was deleted, was not marked `unreachable`,
  and the API answered `reachable: true` for it, though runs fail at the
  step that cannot run and never get there. Both say so now.
- The page of a workflow grew with the square of its steps, as each row
  carried a **Move to…** menu with every place: 50 steps made a page of
  1.25 MB, and 450 exhausted the memory of the request. Above 20 steps,
  **Move to…** opens the page of the step, whose Position field offers
  every place; 50 steps make a page of about 260 KB.
- A step sent back to `PUT /api/v1/workflow-templates/{id}/steps/{stepId}`
  as `GET` answers it, with `extra_vars_template: []` for no mapping or the
  stored mapping without its spaces, answered
  `Step "Build" saved: variable mapping changed.`, rewrote the mapping and
  added a `workflow-template.step.updated` entry. The mapping is compared
  by its JSON value now: spaces and the order of keys do not count, and
  `null`, `{}` and `[]` all mean none, which is stored as no mapping. Such a
  request answers `Step "Build" is unchanged.` and writes nothing.
- A job step whose variable mapping was a list, such as
  `["build_version"]`, gave its jobs the extra vars `["1.2.3"]`, a JSON list
  instead of an object of variables. Runs ignore every entry of a mapping
  that does not map an extra var name to the name of an output variable
  now.
- Giving a job step a job template with an approval rule, by Add Step, Edit
  Step, the step endpoints or a `steps` list of `POST` and
  `PUT /api/v1/workflow-templates`, is checked again in the transaction
  that writes the change, with the steps of an existing workflow locked: an
  approval rule that an admin assigns to that job template at the same
  moment refuses the change (`403`
  `Only admins may add a job step whose job template has an approval rule: that needs approval-rule.update.`,
  the same text on the template page), and nothing is written.
- On the Add Step form, an On Failure chosen while the type was Approval is
  kept when the type goes back to Job, also through Pause; it became
  `End the workflow: the run fails` again. The end chosen for an approval
  step stays the end for a job step; it became the step chosen before.
- A run's page asks for news 3 seconds after something changed, and up to
  30 seconds apart while nothing does; it does not ask while its tab is
  hidden, and asks at once when the tab is shown again. It asked every 3
  seconds for as long as the run waited, also in hidden tabs.
- A job's page asks for news 2.5 seconds after each answer while the job
  runs, so its output keeps up. While the job waits for an approval, to be
  queued or for a runner, it asks up to 30 seconds apart while nothing
  changes (after 2.5, 5, 10 and 20 seconds, then every 30), and 2.5
  seconds after something changed. It does not ask while its tab is
  hidden, and asks at once when the tab is shown again. After a poll that
  failed it asks twice as late each time, at most 30 seconds apart. It
  asked every 2.5 seconds for as long as the job waited, also in hidden
  tabs, and every 5 seconds while its polls failed.
- A run's or a job's page whose poll is refused, because the user signed
  out or lost access, or the run or job was deleted, stops asking: the Live
  badge gives way to
  `Live updates stopped. Reload the page to keep following the run.`
  (`Live updates stopped. Reload the page to keep following the job.` on
  the page of a job). They asked again every 3 or 5 seconds for as long as
  the page stayed open, and each refused poll of a run's page wrote an
  error with its stack trace to the application log. The sync output of a
  project's page stops the same way and says below the output
  `Live updates stopped. Reload the page to keep following the sync.`; it
  asked again every 2 seconds for as long as the page stayed open.
- Signed in again after a sign-out, a user whose job page had stayed open
  landed on the job's poll (`/job/log-poll`, JSON) instead of the
  dashboard, and so did a user whose project page asked for its sync output
  (`/project/sync-status`), whose dashboard asked for its charts
  (`/site/chart-data`), or who opened the preview of a text artifact on a
  job's page (`/job/<id>/artifact/<artifact_id>/content`), while they were
  signed out. These requests ask for JSON now, and are answered `403`
  instead of being sent to the login page. So do the requests of two
  buttons, which were answered with a redirect to the login page while
  the user was signed out: **Generate Ed25519 Key Pair** on the credential
  form said `Request failed: SyntaxError: …`, and **Parse Inventory** (or
  **Refresh**) on an inventory's page said `Server response was not JSON`
  with `HTTP 302`. Both now say
  `The server refused the request (HTTP 403): your session may have ended, or you are not allowed to do this; reload the page and sign in.`
  (`HTTP 401` for a `401`), and keep their messages for other failures.
- A dashboard whose request for its charts is refused or fails keeps its
  charts as they are; it read every answer as JSON, which ended in an
  error that the page did not catch.
- The preview of a text artifact on a job's page says
  `Failed to load preview.` when the server refuses it (signed out, or no
  access any more) or cannot find the artifact or its file; it showed an
  empty preview for such an answer. Opened again, the preview is fetched
  again.
- The page of an approval request lists its votes in the order they were
  cast, as `decisions` in the API does; it listed them in the order the
  database returned them, which can be by user ID.
- `POST /api/v1/roles`, and a New Role form sent by hand, with a permission
  listed twice answered `500` and left the role half created, without an
  audit entry; the permission is granted once now.
- `php yii setup/admin` ran the seed migrations of the Selftest and Demo
  content (m000020, m000035, m000036) again on every run that created a
  superadmin; only the first setup, run while no user exists, runs them
  now. A later run no longer recreates a removed Selftest template or Demo
  project, queues no clone of the demo repository, and gives no seeded
  template without a runner group the `default` group.
- A runner updates an existing checkout with `git remote set-url`,
  `git fetch` and `git merge --ff-only FETCH_HEAD` instead of
  `git pull --ff-only`, and a failed sync names the command that failed in
  the job log, such as
  `command: git -C /var/www/runtime/projects/5 merge --ff-only FETCH_HEAD`.
  Its clone passes the URL after `--`
  (`git clone --depth 1 --branch main -- https://***@git.example.com/org/repo.git /var/www/runtime/projects/5`).
  The server's sync output gains the row of `git remote set-url` and shows
  the fetch as
  `$ git -C /var/www/runtime/projects/5 fetch --progress --depth 1 -- origin main`.
- `php yii ldap/sync` deactivated every LDAP account whose lookup failed,
  not only those the directory no longer has (see **ldap/sync and a
  directory that cannot be read**), and took a failed group search for no
  group, so it took the roles a user's groups map to and left them only
  `LDAP_DEFAULT_ROLE`, if one is set. Only a user search that runs and
  finds no entry deactivates an account now. A lookup that fails leaves the
  account, its roles and its API tokens as they are and counts as an error
  (`- jdoe: lookup failed → left unchanged (User search failed: No such object)`),
  a failed service bind stops the run
  (`[ldap] Service bind failed (Service account bind failed: Can't contact LDAP server): sync stopped, 12 user(s) left unchanged.`),
  and LDAP enabled without a host or base DN stops it before the first user
  (`[ldap] LDAP is enabled but not fully configured (host or base DN missing): sync stopped, no user changed.`,
  exit code 78). The command exits with 1 whenever it counted an error; it
  exited with 0 and counted no error for all of these.
  `php yii ldap/test-user` names the failure, such as
  `[ldap] Lookup failed: User search failed: No such object`, instead of
  `[ldap] Lookup failed: User not found in directory.`, and exits with 1
  for a failed group search, where it showed the user without groups and
  exited with 0.
- An LDAP account deactivated in Ansilume was activated again by the
  user's next LDAP sign-in or by the next `ldap/sync` that found them; only
  an account that `ldap/sync` deactivated is activated again now (see
  **Security: LDAP accounts deactivated in Ansilume**).
- While LDAP was enabled, the sign-in form took the right password of an
  inactive local user, though the session ended with the next request; it
  answers `Incorrect username or password.` now, as without LDAP.
- The prebuilt app image `ghcr.io/ansilume/ansilume` had no PHP `ldap`
  extension in any release since LDAP came in 2.1.11. With
  `LDAP_ENABLED=true` and a host and base DN set, the sign-in of an LDAP
  user, or of a username that is no local account, showed the error page
  (`500`), `php yii ldap/test-connection`, `ldap/test-user` and
  `ldap/sync` stopped with `Error: PHP ldap extension is not loaded.`, and
  `/api/v1/admin/ldap/test` answered `500`; local accounts signed in as
  before. The image has the extension now
  (`docker compose exec app php -m | grep -x ldap` prints `ldap`), so LDAP
  works for the first time with `docker-compose.prebuilt.yml`, the
  quickstart and the deploy role's prebuilt mode. A git checkout and the
  deploy role's default build mode had it already (see
  [ldap.md](ldap.md#container-images)).
- `GET /health` counts under `checks.users.superadmins` only the
  superadmins who can sign in, those with an active account; it counted
  inactive superadmins too, so it could show superadmins while none could
  sign in. `ok` and `total` are unchanged.
- On the approval rule form, the count of a role rule's approvers, which
  the warning `Warning: Required approvals (3) exceeds eligible approvers (2).`
  and the note
  `The user who launches a job never approves it: a launch is refused unless enough other approvers may decide.`
  compare with the required approvals, takes only the active users assigned
  the role directly; it took inactive users too, so a rule that needed more
  approvals than the role has active users could get no warning.
- A manual project is saved with the URL, branch and credential it was
  given under Git: the type of its credential is checked against its URL
  for git projects only, as its branch is. A New Project with an SSH URL
  and a Token credential chosen under Git, then switched to Manual (no
  SCM), was refused with `SSH URLs require an SSH Key credential.` under
  the hidden Credential field (Scm Credential Id): the form showed no error
  and saved nothing, and so did the Edit form of such a project
  (`HTTPS URLs require a Token or Username/Password credential.` for an
  HTTPS URL with an SSH Key credential). A git project is checked as
  before, also when a save makes a manual project a git project. The
  browser checks the URL, Branch and Credential fields only while Git is
  chosen. An error that the server still finds in them while the form
  hides them, such as a credential deleted while the form was open, is
  shown above the form:
  `Not saved: the hidden Git fields have errors. Choose Git under Scm Type to see and correct them, then switch back and save.`,
  followed by the errors. The browser counts an emoji, and every other
  character outside the Basic Multilingual Plane, as two against the
  length of a field, so the Edit form of a manual project whose stored URL
  or branch was within its length for the server but over it for the
  browser was not sent, and showed no error.

**API contract change:**

- New: `POST /api/v1/workflow-templates/{id}/steps` (`201`),
  `PUT /api/v1/workflow-templates/{id}/steps/{stepId}`,
  `POST /api/v1/workflow-templates/{id}/steps/{stepId}/move` and
  `DELETE /api/v1/workflow-templates/{id}/steps/{stepId}` (`200`) add,
  edit, move and remove one step; each answers the step and the change
  (`change.message`, `change.warnings`). See
  [workflows.md](workflows.md#steps).
- Every step in the answers of `/api/v1/workflow-templates` gains
  `position`, `is_start`, `reachable`, `cannot_run` and `routes`; a
  workflow's detail gains `start_step_id` and `success_path`, and lists the
  steps by position. `step_order` is an internal sort key, which every add,
  move and remove of a step renumbers. `reachable` is `false` for a step
  that only a step that cannot run (`cannot_run`) leads to.
- The `change.warnings` of the step endpoints follow the branches, as the
  warning flashes do: a job step is named when runs now reach it without
  passing the approval step they passed before, and so is an added job step
  that runs reach without passing one; an approval step that is not on the
  success path adds
  `The approval step "Release approval" is not on the success path: runs whose steps all succeed do not wait for it.`
- A step's `extra_vars_template` must be none (`null`, `{}` or `[]`, or the
  same as JSON text) or a JSON object that maps extra var names (text that
  is not empty) to the names of output variables (text). Any other JSON
  answers `422`
  `extra_vars_template must be null or a JSON object that maps extra var names to the names of output variables, such as {"app_version": "build_version"}.`
  on `POST` and `PUT` of the step endpoints, and `steps[<n>]: ` with the
  same text for the `steps` list of `POST` and `PUT /api/v1/workflow-templates`.
  It was stored, and answered in a shape the schema does not have, such as
  `[1,2]` or `{"a": 1}`, or as `[]` for `5`. None is stored as no mapping;
  it was stored as the text `[]`. A mapping of another shape that an
  earlier version stored stays until it is changed, and runs ignore its
  entries that do not map a name to a name.
- The launch of a workflow answers `workflow_job_id`, `waiting_for` and
  `approval_request_id`.
- Every run gains `waiting_for` and `current_step`, and every step of a
  run's detail `waiting_for`, `job_status`, `approval_request_id` and
  `approval`. `GET /api/v1/workflow-jobs` takes `?waiting_for=`,
  `?workflow_template_id=` and `?status=`.
- Every approval request gains `workflow_job_id`, `workflow_job_step_id`,
  `workflow_template_id` and `workflow_step_name`, and a job's detail
  `approval_request_id`, `workflow_job_id` and `workflow_job_step_id`.
- Every approval request gains `decisions`: every vote on it, in the order
  cast, with `user_id`, `username`, `decision`, `comment` (`null` without
  one) and `created_at`, the launcher's earlier vote too, which counts for
  nothing; `null` for a caller without `approval.view`, whom only the
  answers of approve and reject reach. The votes were shown only on the
  page of the request and, as a step's decision note, on the run's page.
- `?status=` on `GET /api/v1/approvals` and `GET /api/v1/workflow-jobs` was
  ignored and filters now. A value the list does not know, such as
  `?status=PENDING` (the values are compared exactly, in lower case),
  answers `422`, such as
  `status must be one of: pending, approved, rejected, timed_out, canceled.`,
  instead of listing everything.
- `POST /api/v1/approvals/{id}/approve` and `/reject` answer `403`
  `You launched this workflow run; another approver must decide.` for the
  launcher of a workflow run.
- The `role` of a user in the answers of `/api/v1/users` is the role
  assigned to the user, the first by name when several are, and `null` when
  none is; it was `viewer` for every user (see **Roles of edited users**).
- Every user that `GET /api/v1/users`, `GET /api/v1/users/{id}`,
  `POST /api/v1/users` and `PUT /api/v1/users/{id}` return has
  `ldap_sync_disabled` (boolean, read-only): `true` for an inactive LDAP
  account that `ldap/sync` deactivated because the directory no longer had
  the user, which the user's LDAP sign-in or an `ldap/sync` that finds them
  activates again; `false` for every other account. `POST` and `PUT` ignore
  it in the body; a `PUT` that changes `status` clears it (see **Security:
  LDAP accounts deactivated in Ansilume**).
- `POST /api/v1/users` and `PUT /api/v1/users/{id}` answer `422` for a
  `role` the instance does not have, with the roles it has, such as
  `role must be one of: admin, operator, viewer.`, and write nothing. They
  saved the user without any role: an update removed every role the user
  had. A `role` that is not a string, such as `5` or `true`, answers the
  same `422`; it was ignored. Role names are compared exactly, so `Admin`
  answers `422` too, where it assigned `admin`. Without a `role`, or with
  `null` or an empty one, the roles stay as they are.
- `POST /api/v1/users` and `PUT /api/v1/users/{id}` answer `403`
  `Only a superadmin can set or clear is_superadmin.` when the body would
  change `is_superadmin` and the caller is no superadmin, and `403`
  `You cannot assign the role "admin": it grants permissions you do not hold.`
  for a role the caller may not assign; nothing is written. Both were taken
  from anyone with `user.create` or `user.update` (see **Security: who may
  give roles and the superadmin flag**).
- `PUT` and `DELETE /api/v1/users/{id}` answer `403`
  `You cannot change or delete this user: they are a superadmin, or a role assigned to them grants permissions you do not hold.`
  when the caller is no superadmin and the user is a superadmin or holds a
  role the caller may not assign. The answer comes after the `403` of a
  missing permission and the `404` of an unknown user, and before every
  other answer, and nothing is written. Up to 2.10.1, both changed any user
  for anyone with `user.update` or `user.delete` (see **Security: who may
  change other users' accounts**).
- `PUT` and `DELETE /api/v1/users/{id}` answer `403`
  `You cannot change or delete this user: a role assigned to them is or contains the admin role, which only a superadmin or an admin may assign.`
  in place of that answer when the caller holds every permission of the
  user's roles but neither is a superadmin nor holds the `admin` role, and
  the user is no superadmin and holds the `admin` role or a role that
  contains it, whatever the user's teams; nothing is written.
- `PUT` and `DELETE /api/v1/users/{id}` answer `403`
  `You cannot change or delete this user: their teams give them more access to a project than you have.`
  where neither of those answers comes, when the caller is neither a
  superadmin nor holds the `admin` role and the user's teams give the user
  a project that the caller's teams do not give the caller, or only with a
  lower role. The answer comes where the other refusal of a user comes,
  after the `404` and before every other answer, and nothing is written.
- `POST /api/v1/users` and `PUT /api/v1/users/{id}` answer `403`
  `You cannot assign the role "admin": it is or contains the admin role, which only superadmins and admins may assign.`
  for the `admin` role, or a role that contains it, from a caller who holds
  every permission it grants but not the `admin` role; nothing is written.
- `PUT /api/v1/users/{id}` answers `422`
  `Cannot deactivate the only active superadmin.` when the only active
  superadmin sends a `status` other than 10 for their own account, and
  nothing is written; anyone else gets the `403` of a user they may not
  change. Up to 2.10.1 anyone who held `user.update` could deactivate the
  only superadmin.
- The other two answers about the only superadmin name the only active
  superadmin: `PUT /api/v1/users/{id}` with `is_superadmin: false` answers
  `422` `Cannot demote the only active superadmin.` (was
  `Cannot demote the only superadmin.`), and `DELETE /api/v1/users/{id}`
  answers `422` `Cannot delete the only active superadmin.` (was
  `Cannot delete the only superadmin.`). An inactive superadmin no longer
  counts as another superadmin for these three answers, and may be
  demoted, deactivated or deleted.
- For git projects, `POST /api/v1/projects` and `PUT /api/v1/projects/{id}`
  answer `422` `The branch cannot start with "-" or contain whitespace.`
  for a `scm_branch` that starts with `-` or contains whitespace, also for a
  `PUT` of a project whose stored branch is such a branch and that sends no
  other branch, and for a `PUT` that makes a manual project with such a
  branch a git project; nothing is written. They saved such a branch
  before. The branch of a manual project is not checked.
- `POST /api/v1/projects` and `PUT /api/v1/projects/{id}` check the type
  of `scm_credential_id` against `scm_url` for git projects only
  (`scm_type` `git` once the request is applied). A manual project with an
  SSH URL and a credential that is no SSH Key credential, or with an HTTPS
  URL and one that is neither a Token nor a Username/Password credential,
  is saved (`201`, `200`) and queues no sync; it was refused with `422`
  `SSH URLs require an SSH Key credential.` or
  `HTTPS URLs require a Token or Username/Password credential.` A git
  project, and a `PUT` that makes such a manual project a git project,
  still get that `422`, and nothing is saved. A credential that does not
  exist is refused for every project, as before.
- `POST /api/v1/roles` and `PUT /api/v1/roles/{name}` answer `403`
  `You cannot grant the permission "user.update": you do not hold it.` for
  a permission the caller does not hold, which `PUT` checks for the
  permissions it adds, after the `422` of a body that does not validate;
  `PUT` and `DELETE /api/v1/roles/{name}` answer `403`
  `You cannot change or delete this role: you may not assign it, as it grants more than you hold.`
  for a role the caller may not assign, after the `404` of an unknown role
  and before every other answer. Nothing is written. Both apply to callers
  who are no superadmin; up to 2.10.1 the three accepted any permission and
  any role from anyone with `role.create`, `role.update` or `role.delete`
  (see **Security: who may change roles**).
- A `role` the user already has keeps every role assigned to them; it
  replaced them all, so a `PUT` with the `role` read from `GET` dropped
  every role but the first by name.
- The audit entries `user.created` and `user.updated` add `roles` and
  `is_superadmin` as `{from, to}`: on create both, from `null`; on update
  each when it changed.
- `GET /api/v1/notification-templates` and
  `GET /api/v1/notification-templates/{id}` answer every channel secret of
  `config` as `$encrypted$`, to every caller: the `bot_token` of a Telegram
  channel, the `webhook_url` of a Slack or Teams channel, the `url` and the
  value of every header of a webhook channel, and the `routing_key` of a
  PagerDuty channel. A `PUT` that sends `$encrypted$` back keeps the stored
  value, so a `GET` and `PUT` round trip changes no secret; where nothing is
  stored, after a change of the channel, and for a header once the `url`
  changed, it answers `422`, such as
  `bot_token has no stored value; enter the real value.`, and writes
  nothing.
- `GET /api/v1/projects` and `GET /api/v1/projects/{id}` answer the
  `scm_url` of a project with `***@` in place of the credentials of the URL,
  such as `https://***@git.example.com/org/repo.git`, to callers who may not
  update the project (`project.update` and operator access to it).
- `PUT /api/v1/webhooks/{id}` with `secret` `$encrypted$` keeps the stored
  signing secret; `POST /api/v1/webhooks` with it answers `422`
  `The secret has no stored value; enter the real value.`
- `GET /api/v1/webhooks` and `GET /api/v1/webhooks/{id}`, and the answers of
  `POST` and `PUT`, gain `has_secret`: whether the webhook has a signing
  secret, so that its deliveries are signed, as the webhook pages say. The
  secret itself is never answered.
- `POST /api/v1/admin/ldap/test` with a `username` and no `password`
  answers a failed group search as
  `user: {found: false, error: "Group search failed: …"}`, where it
  answered the user as found, with `groups: []` and, as `mapped_roles`,
  only `LDAP_DEFAULT_ROLE`, if one is set, and its `ldap.test.performed`
  entry records `user_found: false`. For a user search that failed, was
  answered with a referral or a size limit, or matched more than one entry,
  `user.error` names that failure, such as
  `User search failed: No such object`, instead of
  `User not found in directory.` A user the directory does not have still
  answers `found: false` with `User not found in directory.`; the shape is
  unchanged.
- The statuses and their enums are unchanged: a waiting run is `running`.
  Three things differ from the web UI on purpose. A step that a cancel of
  its run, or the deletion of its workflow template, ended keeps the status
  `failed`, with the `error`
  `Not finished: the run was canceled.` or
  `Not finished: the run was canceled because its workflow template was deleted.`
  A run's detail says nothing about the caller's own relation to a
  request, nor whether they may resume or cancel; the
  `approval_request_id` and `approval` of a step are `null` where the
  caller may not see the request. The items of `GET /api/v1/jobs` carry no
  link fields: read them from `GET /api/v1/jobs/{id}`.

**Database and deployment.** One migration runs,
`m000086_000000_add_user_ldap_sync_disabled`: it adds
`user.ldap_sync_disabled` (boolean, default 0) and fills it from the audit
log (see **Security: LDAP accounts deactivated in Ansilume**); no setting
is new. Both update paths recreate every container, so every process runs
the new code, the bundled runners included: `docker compose pull && docker
compose up -d`, or quickstart `--update`, for the prebuilt images, and
`docker compose up -d --build --force-recreate` right after `git pull` for
a git checkout. The pages load their new scripts and style sheet under
URLs that change with their content, so no browser keeps an old copy.
Runners older than 2.11.0 keep running jobs, but only runners of 2.11.0
point a checkout at the project's current repository URL before they
fetch, and give git the project's branch after `--` (see **Security:
repository URLs in syncs and logs** and **Security: a project's branch
read as an option of git**). Update the other runners too:

- Ansible deploy role: running the role for the new version updates its
  runners.
- External runners: deploy the new `ghcr.io/ansilume/ansilume-runner`
  image.
- Runners installed without Docker: `git pull && composer install --no-dev
  --optimize-autoloader`, then restart the process
  (`sudo systemctl restart ansilume-runner`).

To roll back to 2.10.1, first drop the new column with
`docker compose exec -u www-data app php yii migrate/down 1 --interactive=0`, which
reverts `m000086_000000_add_user_ldap_sync_disabled`, so that the next
update fills it from the audit log again (2.10.1 ignores the column but
does not keep its mark up to date), then deploy 2.10.1:

- Prebuilt images: set the images in `docker-compose.yml` to
  `ghcr.io/ansilume/ansilume:2.10.1`, `ghcr.io/ansilume/ansilume-nginx:2.10.1`
  and `ghcr.io/ansilume/ansilume-runner:2.10.1` (the image tags have no
  leading `v`), then run `docker compose pull && docker compose up -d`.
  This takes the `ldap` extension away again: the sign-in of LDAP users
  shows the error page, and `php yii ldap/*` stops with
  `Error: PHP ldap extension is not loaded.`
- Git checkout: `git checkout v2.10.1 && docker compose up -d --build --force-recreate`.

2.10.1 can neither edit branches nor remove steps whose branches lead to
each other, such as a Deploy whose On Failure leads to Rollback and a
Rollback whose On Success leads back to Deploy, which **Edit** can build in
2.11.0: it refuses to remove a step that a branch of another step leads
to. Clear such branches with **Edit** before rolling back, or replace the
steps with `PUT /api/v1/workflow-templates/{id}` afterwards, which drops
every branch.

## After updating from 2.10.0 or older: new workflow steps go to the end

A step added on a workflow's page without a Step Order now goes to the end
of the workflow. From 2.3.15 to 2.10.0, a step added with the Step Order
that the Add Step form filled in went to the top instead, and the
workflow's runs started with it; in a workflow with an approval step, such
a job step ran before the approval. The update changes no steps. What to
do:

1. Run the read-only query under **Check your workflows**, before or after
   the update, and fix the order of the workflows it lists (see **Fix the
   order**).
2. Review the step order of every other workflow on its page as well: the
   query finds only job steps in front of an approval step (see **New
   steps went to the top**).
3. Tell the users who add workflow steps that an empty Step Order now adds
   the step at the end (see **New steps go to the end**).

**New steps went to the top.** From 2.3.15 on, every step added or moved on
a workflow's page renumbers the workflow's steps 10, 20, 30…, but the Add
Step form kept filling Step Order with the number of steps the workflow
had: 1 when it had one step, 2 when it had two. That number sorts before
10, so a step added without changing Step Order became the first step of
the workflow; in a workflow with ten steps or more, it landed near the
top, never at the end. Build, Test and Deploy, added one after the other
this way, ran as Deploy, Test, Build. Steps whose Step Order was typed in
went where the number put them, and steps created or replaced through the
API take their order from their list. The first step added on the page to
a workflow whose steps are numbered 0, 1, 2…, as the API numbers them,
went to the end; the steps added after it went to the top again.

**What it changed.** The step that went to the top became the step the
workflow's runs start with, and an empty On Success branch goes on with the
next step in the order, so after Deploy came Test, then Build. Branches
that name a step kept their target. A job step that landed in front of an
approval step this way ran before it: its job ran without that approval,
whatever the decision.

**Check your workflows.** This read-only query lists the job steps that
come before the first approval step of their workflow in the step order. A
run reaches them before it asks for the approval, unless a branch that
names a step leads past them. `added_after_approval_step` is 1 for a job
step that was added after that approval step and still comes before it:
through the form's Step Order, or because someone typed a lower number or
moved a step. Check each listed workflow on its page, those steps first.
The update changes no steps, so the query lists the same before and after
it:

```sql
-- Job steps that come before the first approval step of their workflow
SELECT w.id AS workflow_id, w.name AS workflow, s.id AS step_id,
  s.step_order, s.name AS step, a.step_order AS approval_step_order,
  a.name AS approval_step, s.id > a.id AS added_after_approval_step
FROM workflow_template w
JOIN workflow_step a ON a.workflow_template_id = w.id
  AND CAST(a.step_type AS BINARY) = 'approval'
JOIN workflow_step s ON s.workflow_template_id = w.id
  AND CAST(s.step_type AS BINARY) = 'job'
  AND (s.step_order, s.id) < (a.step_order, a.id)
WHERE w.deleted_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM workflow_step b
    WHERE b.workflow_template_id = w.id
      AND CAST(b.step_type AS BINARY) = 'approval'
      AND (b.step_order, b.id) < (a.step_order, a.id))
ORDER BY w.id, s.step_order, s.id;
```

The query cannot find the other cases of the wrong order, such as Build,
Test and Deploy in reverse, or a pause step at the top. On a workflow's
page, the steps table lists the steps by `#`: a run starts with the step at
the top and, where On Success is empty, goes on with the next one down.

**Fix the order.** On the workflow's page, move a step with ▲ / ▼, one
place per click; each move is audited as `workflow-template.step.moved`.
Only admins (`approval-rule.update`) change the steps of a workflow with an
approval step, or with a job step whose job template has an approval rule,
and no step moves while a run of the workflow is active (see
[troubleshooting.md](troubleshooting.md#changing-workflow-steps-is-refused)).
The page of each run of the workflow lists its steps in the order they
ran, with their jobs: check what a job that ran before its approval step
did.

**New steps go to the end.** The Step Order field of the Add Step form is
empty now, with the placeholder `At the end`, and takes no number below 0.
Left empty, it adds the step after the last step of the workflow. A number
puts the step where it did before: after the steps with the same number or
a lower one, in front of those with a higher one. A step removed and added
again, to change its target or its branches, goes to the end as well
unless a number is typed: type the number of the step it should follow,
or move it with ▲ / ▼ afterwards. The hint below the
steps reads
`Leave Step Order empty to add the step at the end. To put a step between two others, enter the number of the step it should follow: steps are renumbered 10, 20, 30… after every add and move. Use ▲ / ▼ to move a step.`
An emptied Step Order field, and a number above 2147483647, ended in a
server error (`500`) before; such a number is refused now. The API is
unchanged: it takes the order of the steps from their list.

**Prebuilt installations serve the API spec.** The nginx image
`ghcr.io/ansilume/ansilume-nginx` now contains `web/openapi.yaml`. Before,
`/openapi.yaml` answered `404` on installations from the prebuilt images,
and the Swagger UI container could not load the spec; git checkouts served
it all along. Pull the new images to get it.

## After updating from 2.9.0 or older: approvals and workflows

Approval rules are managed by admins, and nobody approves their own
launch, admins included: a schedule now runs as the user who last changed
what or when it runs, and only admins change what a job template with an
approval rule runs, and the steps of a workflow with an approval step or a
job step whose job template has an approval rule.
Approval timeouts are applied on every installation now, every minute. A
workflow whose approval is rejected ends as failed unless the step has an
On Failure branch, runs keep their history when the steps change, and the
extra vars a run is launched with reach every job step. Deleting a job or workflow template cancels what waits for it,
canceling a job closes its approval request, no job of a canceled workflow
run starts any more, and an approval rule that is in use can no longer be
deleted. What to do:

1. Before the update, run the read-only queries under **Check before the
   update** and act on what they list: the first maintenance run after the
   update applies the timeouts of expired approval requests, launches of
   templates whose rule has too few approvers besides the launcher are
   refused, and workflow runs follow new routes.
2. After the update, restart the queue-worker and the schedule-runner once
   the app container has run the migrations, and read what the migrations
   printed (see **Database and deployment**).
3. Give users who are not admins and should keep managing approval rules a
   custom role with `approval-rule.create` and `approval-rule.update` (see
   **Approval rules are managed by admins**).
4. Add approvers to rules that have no approver besides the users who
   launch their jobs (see **Nobody approves their own launch**).
5. Give approval steps, and job steps whose job template has an approval
   rule, an On Failure branch where the workflow should go on after a
   rejection; their Always branch is no longer taken then (see **A closed
   approval gate ends the run as failed**).
6. Tell the systems that launch workflows through a trigger or the API that
   their extra vars now reach every job step, and that a refused launch
   answers `422` (see **Launch extra vars reach every job step**).
7. Check the schedules that the query under **Schedules run as the user who
   last changed what or when they run** lists, and tell the users who
   change other users' schedules that a schedule runs as them afterwards,
   so they no longer approve its jobs.
8. Tell the users who are not admins that only admins change the steps of
   a workflow with a job step whose job template has an approval rule (see
   **Gated job steps are for admins too**).
9. Tell them that only admins change what a job template with an approval
   rule runs, every field but its name and description; review what other
   users set on these templates before they got their rule, and the
   workflows that use them, and decide who may change the inventories,
   projects and credentials they use, and who may delete credentials (see
   **Only admins change what a gated job template runs** and **What an
   approval rule does not stop**).

**Check before the update.** Run these read-only queries with the database
client of the `db` container, or with your own client for an external
database, before you update:

```bash
docker compose exec db sh -c 'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'
```

The first lists the pending approval requests whose timeout has passed.
Earlier releases never applied timeouts on the stock deployments; the first
maintenance run after the update applies them all, and `after_the_update`
says what that does. A rule whose timeout action is `approve` approves a
job only within 60 minutes after its request expired, so such a job runs
without a review; cancel the jobs that must not run before you update.

```sql
-- Pending approval requests whose timeout has passed
SELECT r.id, r.job_id, j.status AS job_status, ru.name AS rule,
  ru.timeout_action, FROM_UNIXTIME(r.expires_at) AS expired_at,
  CASE
    WHEN j.status IS NULL OR j.status <> 'pending_approval' THEN 'closed as canceled'
    WHEN ru.timeout_action = 'approve' AND UNIX_TIMESTAMP() - r.expires_at <= 3600 THEN 'approved: the job runs'
    ELSE 'rejected'
  END AS after_the_update
FROM approval_request r
LEFT JOIN job j ON j.id = r.job_id
LEFT JOIN approval_rule ru ON ru.id = r.approval_rule_id
WHERE r.status = 'pending' AND r.expires_at IS NOT NULL
  AND r.expires_at <= UNIX_TIMESTAMP()
ORDER BY r.expires_at, r.id;
```

The second lists the pending requests whose job no longer waits for
approval, mostly of jobs and workflow runs that were canceled. The update
closes them as canceled (see **Canceling closes the approval request**):

```sql
-- Pending approval requests whose job no longer waits for approval
SELECT r.id, r.job_id, j.status AS job_status
FROM approval_request r
JOIN job j ON j.id = r.job_id
WHERE r.status = 'pending' AND j.status <> 'pending_approval'
ORDER BY r.id;
```

The third lists every approval rule with the number of active users on its
approver list and what uses it. Where `active_approvers` is not higher than
`required_approvals`, a launch by one of these approvers is refused, and
where it is lower, every launch is (see **Nobody approves their own
launch**); such a rule's `pending_requests` may never be decided. The query
cannot check `approval.decide` or team access, which count too, so a rule
can have fewer eligible approvers than it shows. A rule with
`job_templates`, `workflow_steps` or `pending_requests` above 0 is in use
and cannot be deleted after the update. A rule whose approver list is
empty or no valid JSON counts no approvers; the query reads such a list as
`{}`, so that MySQL 8 does not stop at it with an error:

```sql
-- Approval rules: active approvers and what uses them
SELECT r.id, r.name, r.approver_type, r.required_approvals,
  (SELECT COUNT(*) FROM user u
    WHERE u.status = 10 AND (
      (r.approver_type = 'users'
        AND (JSON_CONTAINS(JSON_EXTRACT(r.config, '$.user_ids'), CAST(u.id AS CHAR))
          OR JSON_CONTAINS(JSON_EXTRACT(r.config, '$.user_ids'), JSON_QUOTE(CAST(u.id AS CHAR)))))
      OR (r.approver_type = 'role' AND EXISTS (
        SELECT 1 FROM auth_assignment a
        WHERE a.user_id = u.id
          AND a.item_name = JSON_UNQUOTE(JSON_EXTRACT(r.config, '$.role'))))
      OR (r.approver_type = 'team' AND EXISTS (
        SELECT 1 FROM team_member m
        WHERE m.user_id = u.id
          AND m.team_id = JSON_UNQUOTE(JSON_EXTRACT(r.config, '$.team_id'))))
    )) AS active_approvers,
  (SELECT COUNT(*) FROM job_template t
    WHERE t.approval_rule_id = r.id AND t.deleted_at IS NULL) AS job_templates,
  (SELECT COUNT(*) FROM workflow_step s
    JOIN workflow_template w ON w.id = s.workflow_template_id
    WHERE s.approval_rule_id = r.id AND w.deleted_at IS NULL) AS workflow_steps,
  (SELECT COUNT(*) FROM approval_request q
    JOIN job j ON j.id = q.job_id
    WHERE q.approval_rule_id = r.id AND q.status = 'pending'
      AND j.status = 'pending_approval') AS pending_requests
FROM (SELECT x.*,
    IF(JSON_VALID(x.approver_config), x.approver_config, '{}') AS config
  FROM approval_rule x) r
ORDER BY r.id;
```

The fourth lists the users who create or change approval rules only as
operators today: through the operator role, or a custom role that includes
it. They lose that with the update (see **Approval rules are managed by
admins**):

```sql
-- Users who create or change approval rules only as operators
SELECT u.id, u.username, a.item_name AS role
FROM user u
JOIN auth_assignment a ON a.user_id = u.id
WHERE (a.item_name = 'operator'
       OR a.item_name IN (SELECT c.parent FROM auth_item_child c
                          WHERE c.child = 'operator'))
  AND u.is_superadmin = 0
  AND NOT EXISTS (
    SELECT 1 FROM auth_assignment x
    WHERE x.user_id = u.id
      AND (x.item_name = 'admin' OR x.item_name IN (
        SELECT g.parent FROM auth_item_child g
        WHERE g.parent <> 'operator'
          AND g.child IN ('approval-rule.create', 'approval-rule.update'))))
ORDER BY u.id;
```

The fifth lists the workflow steps whose route changes: approval steps,
and job steps whose job template has an approval rule, without an On
Failure branch or with an Always branch. After a rejection, a timeout or a
cancel, such a step no longer takes its Always branch, and without an On
Failure branch it ends the run as failed instead of going on (see **A
closed approval gate ends the run as failed**):

```sql
-- Approval gates without an On Failure branch or with an Always branch
SELECT w.id AS workflow_id, w.name AS workflow, s.id AS step_id,
  s.step_order, s.name AS step, s.step_type,
  s.on_failure_step_id, s.on_always_step_id
FROM workflow_step s
JOIN workflow_template w ON w.id = s.workflow_template_id
LEFT JOIN job_template t ON t.id = s.job_template_id
WHERE w.deleted_at IS NULL
  AND (CAST(s.step_type AS BINARY) = 'approval'
    OR (CAST(s.step_type AS BINARY) = 'job' AND t.approval_rule_id IS NOT NULL))
  AND (s.on_failure_step_id IS NULL OR s.on_always_step_id IS NOT NULL)
ORDER BY w.id, s.step_order, s.id;
```

The sixth lists the branches to steps that no longer exist, which used to
end a run as succeeded and fail it now (see **Branches to removed steps
fail the run**). Remove such a step and add it again with its routes, or,
from 2.11.0 on, edit the step and choose another target for the branch:

```sql
-- Branches to steps that no longer exist
SELECT w.id AS workflow_id, w.name AS workflow, s.id AS step_id,
  s.name AS step, s.on_success_step_id, s.on_failure_step_id,
  s.on_always_step_id
FROM workflow_step s
JOIN workflow_template w ON w.id = s.workflow_template_id
WHERE w.deleted_at IS NULL AND (
  (s.on_success_step_id IS NOT NULL AND s.on_success_step_id <> 0
    AND NOT EXISTS (SELECT 1 FROM workflow_step x
      WHERE x.id = s.on_success_step_id
        AND x.workflow_template_id = s.workflow_template_id))
  OR (s.on_failure_step_id IS NOT NULL AND s.on_failure_step_id <> 0
    AND NOT EXISTS (SELECT 1 FROM workflow_step x
      WHERE x.id = s.on_failure_step_id
        AND x.workflow_template_id = s.workflow_template_id))
  OR (s.on_always_step_id IS NOT NULL AND s.on_always_step_id <> 0
    AND NOT EXISTS (SELECT 1 FROM workflow_step x
      WHERE x.id = s.on_always_step_id
        AND x.workflow_template_id = s.workflow_template_id))
)
ORDER BY w.id, s.step_order, s.id;
```

The seventh lists the enabled schedules and the waiting jobs of job
templates that were deleted, and the waiting jobs whose job template is
gone, as deleting a project removes its deleted job templates for good
(`job without template`; the job of a workflow approval step has no job
template and is not listed). The update disables the schedules, and the
maintenance run starts canceling the jobs within ten minutes, with a
`job.canceled` notification for each (see **Deleting a job template cancels
its waiting jobs and disables its schedules**):

```sql
-- Enabled schedules and waiting jobs of deleted job templates
SELECT 'schedule' AS kind, s.id, s.name AS detail, s.job_template_id
FROM schedule s
JOIN job_template t ON t.id = s.job_template_id
WHERE s.enabled <> 0 AND t.deleted_at IS NOT NULL
UNION ALL
SELECT 'job', j.id, j.status, j.job_template_id
FROM job j
JOIN job_template t ON t.id = j.job_template_id
WHERE t.deleted_at IS NOT NULL
  AND j.status IN ('pending', 'queued', 'pending_approval')
UNION ALL
SELECT 'job without template', j.id, j.status, j.job_template_id
FROM job j
WHERE j.job_template_id IS NULL
  AND j.status IN ('pending', 'queued', 'pending_approval')
  AND NOT EXISTS (SELECT 1 FROM workflow_job_step e
    JOIN workflow_step ws ON ws.id = e.workflow_step_id
    WHERE e.job_id = j.id AND CAST(ws.step_type AS BINARY) = 'approval')
ORDER BY kind, id;
```

The eighth lists the running workflow runs. The steps of a workflow cannot
change while a run of it is running (see **Workflow steps keep their
history and wait for active runs**). A run with `stranded` 1 has no running
step and will never finish, for example because an earlier release deleted
its step records when the steps changed: cancel it on its page.

```sql
-- Running workflow runs; stranded: no step is running
SELECT r.id, r.workflow_template_id, w.name AS workflow,
  FROM_UNIXTIME(r.started_at) AS started,
  NOT EXISTS (SELECT 1 FROM workflow_job_step e
    WHERE e.workflow_job_id = r.id AND e.status = 'running') AS stranded
FROM workflow_job r
JOIN workflow_template w ON w.id = r.workflow_template_id
WHERE r.status = 'running'
ORDER BY r.id;
```

The ninth lists the approval steps without an approval rule that exists:
earlier releases saved approval steps without a rule, and deleting a rule
left its steps pointing to nothing. Such a workflow ran its first steps and
failed at that step; after the update its launch is refused before the run
exists, by the launch form, the API and its trigger (`422`, see
**Database and deployment**). An admin removes the step and adds it again
with a rule:

```sql
-- Approval steps without an approval rule that exists
SELECT w.id AS workflow_id, w.name AS workflow, s.id AS step_id,
  s.step_order, s.name AS step, s.approval_rule_id
FROM workflow_step s
JOIN workflow_template w ON w.id = s.workflow_template_id
WHERE w.deleted_at IS NULL
  AND CAST(s.step_type AS BINARY) = 'approval'
  AND NOT EXISTS (SELECT 1 FROM approval_rule r WHERE r.id = s.approval_rule_id)
ORDER BY w.id, s.step_order, s.id;
```

The tenth lists the jobs that wait for approval without an approval
request. Earlier releases left them when a rule was deleted while it had
pending requests, which deleted the requests, or when the request was not
created after the job had been saved. Nobody can decide them and they never
time out; the maintenance run cancels them after the update (see **Jobs of
ended workflow runs never start**). `workflow_run` is the workflow run that
waits for such a job:

```sql
-- Jobs that wait for approval without an approval request
SELECT j.id, j.job_template_id, j.launched_by,
  FROM_UNIXTIME(j.created_at) AS launched,
  (SELECT e.workflow_job_id FROM workflow_job_step e
    WHERE e.job_id = j.id LIMIT 1) AS workflow_run
FROM job j
WHERE j.status = 'pending_approval'
  AND NOT EXISTS (SELECT 1 FROM approval_request r WHERE r.job_id = j.id)
ORDER BY j.id;
```

The eleventh lists the approval rules whose approver list an older version
stored as a JSON list or a single value instead of an object. Such a rule
names no approvers, so every launch it gates is refused after the update,
and the API returns its `approver_config` as `{}`. Until it gets a JSON
object, `PUT /api/v1/approval-rules/{id}` answers `422`
`Approver Config must be a JSON object.` for it, also when the body leaves
`approver_config` out. An admin saves the rule in its web form, which
stores the approvers the form shows, or sends an `approver_config` object
with `PUT`:

```sql
-- Approval rules whose approver list is no JSON object
SELECT id, name, approver_type, approver_config
FROM approval_rule
WHERE CASE WHEN JSON_VALID(approver_config)
  THEN JSON_TYPE(approver_config) <> 'OBJECT' ELSE 0 END
ORDER BY id;
```

**Approval rules are managed by admins.** Whoever may change a rule's
approvers can open every gate that uses it, so creating and changing rules
is for admins now: migration `m000082_000000_restrict_approval_rule_management`
takes `approval-rule.create` and `approval-rule.update` from the operator
role, and so from custom roles that include it. Deleting rules was for
admins already. Operators keep viewing rules and deciding requests. To let
other users manage rules, give them a custom role with both permissions.
Choosing which rule gates what is for the same admins, users with
`approval-rule.update` (and superadmins):

- Setting, changing or removing the approval rule of a job template. The
  job template form offers the rule only to them; everyone else sees it as
  text with `Only admins may assign or remove an approval rule: that needs approval-rule.update.`,
  and a forged form or `POST`/`PUT /api/v1/job-templates` with another
  `approval_rule_id` is refused with that message (`403`) and saves
  nothing. Sending the stored rule again, or leaving the field out, is
  allowed. A clone keeps the rule of the template it copies, for everyone:
  copying is no assigning, and a clone without the rule would be an ungated
  twin. The template page shows the rule to everyone who may see the
  template, and `job-template.created`, `job-template.updated` and the
  clone's audit entry record `approval_rule` with `from` and `to` when the
  rule changes.
- Adding an approval step to a workflow, and adding, removing, moving or
  replacing any step of a workflow that has one (see **Approval steps are
  for admins**).
- Changing what a job template with an approval rule runs, which would
  change what its rule gates: every field but its name and description
  (see **Only admins change what a gated job template runs**).

Rule audit entries now record the source (`web` or `api`) and the settings;
`approval-rule.updated` records each changed field as `from` and `to` under
`changes`, and `approval-rule.deleted` the job templates and workflow steps
the delete detached. A rule's creator cannot be changed by a form any more.

**Nobody approves their own launch.** The user who launched a job never
decides on its approval request, admins and superadmins included: their
votes are refused with
`You launched this job; another approver must decide.` (`403`), the request
page shows them why instead of Approve and Reject, and votes they cast
before the update count neither as approvals nor as rejections (the page
marks them `launcher, not counted`; `approval_count` and `rejection_count`
of the API leave them out). The launcher is the user the job was launched
as: whoever launched it in the web UI or the API, the user a schedule runs
as (see **Schedules run as the user who last changed what or when they
run**), the user a trigger runs as, the user who started a workflow run
(for its approval steps and job steps), and the user who re-launched a job.
A trigger runs as the user who generated its token; a token generated
before Ansilume recorded that user runs as the template's creator, who
therefore counts as the launcher of its jobs, and never approves them,
until the token is generated again (see
[Review trigger tokens, schedules and workflow steps](#after-updating-from-280-or-older-team-scoping-for-workflows-approvals-and-triggers)
in the notes of 2.8.1).

An eligible approver is on the rule's approver list (a role rule counts the
users assigned that role directly), has an active account, is a superadmin
or holds `approval.decide`, may see the request (team scoping), and is not
the launcher. Disabled users, users without `approval.decide`, such as
viewers, and users who may not see the request used to count toward a
rule's threshold; they no longer do. Console commands, which apply the
timeouts, now give every user the RBAC default role `viewer`, as the web UI
always did, so both count the same users.

Requests that are pending at the update are decided by the same rules. One
whose remaining approvers are only its launcher, disabled users, users
without `approval.decide` or users who may not see it can no longer be
decided: it holds its job, and a workflow run that waits for it, whose
steps cannot change meanwhile. Add an approver to its rule, as who may
decide is checked at every vote, or cancel its job; a rule's timeout still
resolves it. The third query under **Check before the update** shows the
rules with such requests.

A launch is refused before anything is written when fewer eligible
approvers than the rule requires remain besides the launcher, as such a
request could never be approved:
`Approval rule "deploy-prod" needs 1 approval(s) from users other than the one who launches, but only 0 of its approvers may decide on this job. An admin can add approvers to the rule.`
The launch form shows it after `Launch failed: `, `POST /api/v1/jobs` and
job triggers answer `422`, a scheduled run fails to launch with it, and a
workflow job step fails with it. A workflow launch checks every approval
step and every job step whose job template has a rule, in step order, and
is refused (launch form, `422` from the API and triggers) with
`Step "Release approval": approval rule "deploy-prod" needs 1 approval(s) from users other than the one who launches, but only 0 of its approvers may decide. An admin can add approvers to the rule.`,
or for an approval step whose rule no longer exists with
`Step "Release approval": its approval rule no longer exists. An admin can choose another rule.`
An approval step that a run reaches with too few eligible approvers, for
example because one was disabled meanwhile, fails without a request:
`Not run: approval rule "deploy-prod" needs 1 approval(s) from users other than user #7, who launched this workflow, but only 0 of its approvers may decide.`
The approval rule form notes that the launcher never approves when a rule
requires as many approvals as it has approvers. A rule's timeout is no
vote: a rule whose timeout action is `approve` still runs the launcher's
job when nobody decides in time.

**Schedules run as the user who last changed what or when they run.** A
schedule launches its jobs as one user, the launcher of these jobs, who
never approves them. Until now that was always the schedule's creator,
also after other users had changed the schedule: an operator could point
an admin's schedule at a job template with an approval rule, with extra
vars and a time of the operator's choosing, and then approve alone the job
that the schedule launched as the admin. Now a schedule runs as the user
who last saved a change of what or when it runs, or enabled it:

- a change of its job template, cron expression, timezone or extra vars,
  in the schedule form or with `PUT /api/v1/schedules/{id}`; a password
  answer entered anew or removed counts, `$encrypted$` sent back for a
  stored answer does not, and neither do extra vars that write the same
  values differently, such as with other spaces or line breaks;
- enabling a disabled schedule, with **Enable** on the schedule list or
  page, with the form's Enabled box, with `PUT` and `"enabled": true`, or
  with `POST /api/v1/schedules/{id}/toggle`.

Renaming a schedule, disabling it, and a save that changes none of these
keep the user it runs as. The schedule page and the schedule list show
that user as **Runs as**, the page with the note
`Scheduled jobs run as this user, and only while they may launch the job template. Whoever saves a change to the job template, cron expression, timezone or extra vars, or enables the schedule, becomes the user it runs as.`,
and the edit form of a schedule that runs as someone else says
`Saving a change to the job template, cron expression, timezone or extra vars, or enabling the schedule, makes it run as you.`;
the API keeps the field `created_by` for it. The `schedule.updated` and
`schedule.toggled` audit entries record `run_as` with `from` and `to` when
the user changes. This replaces the rule of 2.8.1 that editing a schedule
keeps its creator (see
[After updating from 2.8.0 or older](#after-updating-from-280-or-older-team-scoping-for-workflows-approvals-and-triggers)):
a schedule whose user may no longer launch its job template starts again
once a user who may launch it saves such a change, or disables and enables
it; it no longer has to be recreated. After someone else changed your
schedule, its jobs are theirs: they can no longer approve them, and you
can.

The update changes no schedule's user. A schedule that another user
changed before the update still runs as the user it ran as, so the user
who changed it may still approve its jobs, until someone saves such a
change or enables it again. This read-only query, before or after the
update, lists the schedules of job templates with an approval rule that
users other than the one they run as changed or toggled, with these users
(`changed_by`). Check the job template, extra vars and times of each on its
page; whoever changes one of them, or disables and enables the schedule,
becomes the user it runs as:

```sql
-- Schedules of gated job templates that users other than the one they
-- run as changed or toggled
SELECT * FROM (
  SELECT s.id, s.name, s.enabled, s.job_template_id,
    s.created_by AS runs_as,
    (SELECT GROUP_CONCAT(DISTINCT a.user_id ORDER BY a.user_id)
       FROM audit_log a
      WHERE a.action IN ('schedule.updated', 'schedule.toggled')
        AND a.object_type = 'schedule' AND a.object_id = s.id
        AND a.user_id <> s.created_by) AS changed_by
  FROM schedule s
  JOIN job_template t ON t.id = s.job_template_id
  WHERE t.approval_rule_id IS NOT NULL AND t.deleted_at IS NULL
) r
WHERE r.changed_by IS NOT NULL
ORDER BY r.id;
```

**Only admins change what a gated job template runs.** A gated job
template is a job template with an approval rule. A schedule, a trigger or
a workflow launches its jobs as the user it runs as, who never approves
them. So a user who changed another user's gated job template, its
playbook or extra vars for example, chose what that user's schedule,
trigger or workflow launched next, and could approve it alone. Now only
users with `approval-rule.update` (admins and superadmins) change what a
gated job template runs: every field but its name and description, that
is its project, inventory, playbook, credentials and their order, extra
vars, survey, runner group, timeout and Ansible settings such as limit,
tags, verbosity, forks and become. Everyone else gets `403` with
`This job template has an approval rule: only admins may change what it runs (approval-rule.update). You may change its name and description.`,
in the web UI and from `PUT /api/v1/job-templates/{id}`, and nothing is
saved. A field sent with the value it has is no change. Values are
compared as their field's type (`"5"` and `5` are the same), the extra vars
and the survey as JSON, where spacing does not count, but another order of
keys does, and the credentials as the list in its order. So a client that
sends back what `GET /api/v1/job-templates/{id}` returned, with a new name,
is not refused. A request that also changes the approval rule is refused
for that first, with the message under **Approval rules are managed by
admins**. The save locks the template and decides in the same transaction,
so a rule that an admin assigns at the same moment counts. The template
page and its edit form show users who may change the template, but not
what it runs,
`This job template has an approval rule: only admins may change what it runs (approval-rule.update). You may still change its name and description, launch it and manage its trigger token.`,
and the form disables every field but the name and the description, the
credentials, the extra vars and the survey editor included; saving it
changes only these two. They still launch the template, generate and
revoke its trigger token and clone it, and delete it where they hold
`job-template.delete`, which the operator role does not grant. A clone
keeps the rule, so they may rename the clone, but not change what it runs.
Admins see no notice and change everything as before.

Assigning a rule leaves alone what was set before. When an admin gives a
job template an approval rule, its playbook, extra vars, survey, inventory
and credentials stay as whoever changed them last left them, and so do the
job steps that workflows got for the template while it had no rule. From
then on, users without `approval-rule.update` change neither the template
nor the steps of these workflows (see **Gated job steps are for admins
too**), but the job of such a step runs as the user who starts the run, or
as the user its trigger runs as, and the user who added the step may
approve it. So review the template and its workflows when you assign a
rule. Who changed the template is in its `job-template.updated` audit
entries (see the query under **What an approval rule does not stop**).
This read-only query, before or after the update, lists the job steps of
live workflows whose job template has an approval rule, with the user the
workflow's trigger runs as (`trigger_runs_as`, empty without a token) and
the users of the workflow's `workflow-template.created`,
`workflow-template.updated` and `workflow-template.step.added` entries
(`changed_by`), among them whoever added the step. Remove a step that
should not be there:

```sql
-- Job steps of live workflows whose job template has an approval rule
SELECT w.id AS workflow_id, w.name AS workflow, s.id AS step_id,
  s.name AS step, t.id AS job_template_id, t.name AS job_template,
  t.approval_rule_id,
  IF(w.trigger_token IS NULL, NULL,
    COALESCE(w.trigger_token_created_by, w.created_by)) AS trigger_runs_as,
  (SELECT GROUP_CONCAT(DISTINCT a.user_id ORDER BY a.user_id)
     FROM audit_log a
    WHERE a.action IN ('workflow-template.created',
                       'workflow-template.updated',
                       'workflow-template.step.added')
      AND a.object_type = 'workflow_template'
      AND a.object_id = w.id) AS changed_by
FROM workflow_step s
JOIN workflow_template w ON w.id = s.workflow_template_id
JOIN job_template t ON t.id = s.job_template_id
WHERE w.deleted_at IS NULL AND t.deleted_at IS NULL
  AND t.approval_rule_id IS NOT NULL
  AND CAST(s.step_type AS BINARY) = 'job'
ORDER BY w.id, s.step_order, s.id;
```

**What an approval rule does not stop.** An approval rule gates a job
template, not a playbook or an inventory. A user who may create job
templates in a project, as operators may, can create a template without a
rule that runs the same playbook on the same inventory, and launch it
without an approval; team scoping limits this to the projects the user may
operate. Only admins assign and remove rules, but they cannot stop such a
twin. An approval step gates the runs of its workflow, not the job
templates in it: users who may launch those templates can launch them
directly, or from another workflow without the step. To gate a job template
wherever it runs, give the template an approval rule. An approval approves
a launch, not what the job reads later: a runner gets the playbook from the
project's repository, and the job's inventory, when it claims the job,
after the approval, so whoever may change the inventory, or push to the
repository, can change what an approved job does. Since 2.12.0 a rule can
gate an inventory as well, see **What an approval rule does not stop**
under
[After updating from 2.11.1 or older](#after-updating-from-2111-or-older-approval-rules-for-inventories).

Only admins change a gated job template itself (see **Only admins change
what a gated job template runs**), but not what it refers to: its
inventory, its project and its credentials keep their own permissions. By
default every operator holds them: `inventory.update` and `project.update`
for the projects they may operate and their inventories (with teams, those
where they have operator access; an inventory without a project for all of
them), and `credential.update` for every credential. Users who may change
these change what the template's next jobs run, such as the hosts, the
repository and branch, or a secret, and so do users who may push to the
repository, and users who delete a credential that the template uses:
deleting a credential that is in use, with **Delete anyway** on its page or
`DELETE /api/v1/credentials/{id}?force=1`, detaches it from every job
template that uses it, gated ones included, whose next jobs then run
without it; that needs `credential.delete`, which only admins hold by
default. Such a change does not make them the launcher of these jobs,
so they may approve them when they are on the rule's approver list. Since
2.12.0, an approval rule on the inventory of the template leaves the
inventory to admins (see
[After updating from 2.11.1 or older](#after-updating-from-2111-or-older-approval-rules-for-inventories));
the project and the credentials keep their own permissions. So
choose the approvers of a rule among admins and users who may not change
the inventory, project and credentials of its templates, such as users of
a custom role that holds `approval.decide` but no update permission; keep
`credential.delete` with the admins; keep the projects of gated job
templates in teams with few operators; and check what changed before you
approve. This read-only query lists the changes of the last 30 days to job
templates with an approval rule and to the inventories, projects and
credentials they use, newest first, with the user who made them. A forced
delete of a credential is not among them: its
`credential.deleted` audit entry records `forced` and the number of job
templates it was detached from (`job_templates`), not which. Pushes to a
repository happen outside Ansilume and are not in its audit log:

```sql
-- Changes of the last 30 days to gated job templates and to the
-- inventories, projects and credentials they use, newest first
SELECT a.id, FROM_UNIXTIME(a.created_at) AS changed_at, a.user_id,
  a.action, a.object_id, t.id AS job_template_id, t.name AS job_template
FROM audit_log a
JOIN job_template t
  ON t.approval_rule_id IS NOT NULL AND t.deleted_at IS NULL
  AND ((a.object_type = 'job_template' AND a.object_id = t.id)
    OR (a.object_type = 'project' AND a.object_id = t.project_id)
    OR (a.object_type = 'inventory' AND a.object_id = t.inventory_id)
    OR (a.object_type = 'credential' AND (a.object_id = t.credential_id
      OR a.object_id IN (SELECT c.credential_id
                           FROM job_template_credential c
                          WHERE c.job_template_id = t.id))))
WHERE a.action IN ('job-template.updated', 'project.updated',
                   'inventory.updated', 'credential.updated')
  AND a.created_at >= UNIX_TIMESTAMP() - 30 * 86400
ORDER BY a.id DESC;
```

**Votes are checked under a lock.** A vote locks its request and checks, in
this order, that the request is still pending, that it has not expired,
that its job still waits for approval, that the voter did not launch the
job, that the voter is an eligible approver, and that the voter has not
voted yet. Votes and timeouts of one request run one after the other, and
the first that decides it wins, so a request is decided exactly once. A
vote that loses a race, or comes late, is refused and records nothing:

- `Approval request #12 is already resolved: approved.` (or `rejected`,
  `timed out`, `canceled`): `409` with `error.status`;
- `Approval request #12 has expired and takes no more votes; its timeout is applied by the next maintenance run.`:
  `409`; a vote at or after `expires_at` no longer counts;
- `Approval request #12 can no longer be decided: its job #34 no longer waits for approval.`:
  `409`, and the request is closed as canceled; also when the job still
  waits but can never run: its workflow step no longer runs, or its run has
  ended, for example because canceling the run failed part way, or its job
  template was deleted. Then the job is canceled too (see **Canceling
  closes the approval request**);
- `You launched this job; another approver must decide.`: `403`;
- `You are not eligible to decide on this request.`: `403`, no longer for
  a resolved request;
- `User has already voted on this request.`: `422`, also for a second vote
  sent at the same moment;
- `The decision cannot be recorded: Comment should contain at most 1,000 characters.`:
  `422`, which replaces `Failed to save approval decision: ...`; a comment
  that is not a string, which answered `500` before, gets
  `The decision cannot be recorded: Comment must be a string.`

The web UI shows a refused vote as a warning (`409`), as an error page
(`403`), or as `Your decision was not recorded: ...` (`422`). A vote that
was recorded is answered as recorded, also when an effect after it, such as
a notification or the next workflow step, fails; the application log then
has `Approval request #12: the audit entry, notification or workflow advance after the vote of user #7 failed: ...`,
without values. The
request page names the user who launched the job (**Launched by**), says
when the request was resolved, explains why it offers no Approve or Reject
to a user who holds `approval.decide`, takes a comment with a rejection,
and shows a deleted rule as `deleted rule`.

**Approval timeouts run every minute.** The maintenance run of the
schedule-runner (`php yii maintenance/run`) now applies the timeouts of
expired approval requests, at most 100 per minute, the longest expired
first, and prints `[maintenance] ran: approval-timeouts (resolved=N)` when it
resolved some. It waits while database migrations are pending. The
timeouts and the sweep of deleted templates below share a time budget of
45 seconds per run: once it is used up, for example because a notification
endpoint answers slowly, the run starts no further timeout or cancel, so
that it does not hold up the schedules, and the rest follows at the next
run. Until now nothing ran `php yii approval/check-timeouts` on the stock
deployments, so no timeout ever applied; that command stays for
installations with their own cron setup, applies every expired request at
once, and prints
`Approval timeouts not applied: N database migration(s) pending; they are applied once the update has finished.`
during an update. A timeout whose action is `approve` approves only within
60 minutes after the request expired, counted when the timeout is applied;
a timeout applied later rejects, so that nothing runs that nobody reviewed
in time. The `approval.timed_out` audit entry records `applied_action`, and
`reason: grace_period_exceeded` when an approve came too late and rejected
instead.

When applying a timeout fails, nothing of it is kept: the application log
has `Approval timeout of request #12 failed: ...` with the class of the
error, and the next run tries again, before the other requests. When the
timeout was applied but what follows it failed, such as its audit entry, a
notification or the next step of a workflow, the log has
`Approval request #12 was settled by its timeout, but the audit entry, notification or workflow advance after it failed: ...`
instead. That is not tried again: a workflow run that waited for the
request stays at its step; cancel it and launch it again (see
[Approval timeouts or the deleted-template sweep keep failing](troubleshooting.md#approval-timeouts-or-the-deleted-template-sweep-keep-failing)).

**Canceling closes the approval request.** Approval requests have a new
status, `canceled` ("Canceled"). Canceling a job that waits for approval,
canceling a workflow run that waits at an approval step or at a job step
whose job waits for approval, and deleting the job template or the workflow
template of such a job, cancel its pending request in the same transaction;
it takes no more votes. Until now the request stayed pending, could still
be decided, and stayed on the dashboard and in the pending list. Each such
request gets an `approval.canceled` audit entry with `job_id`, `rule_id`
and `reason`: `operator`, `template_deleted`, `workflow_canceled` or
`workflow_template_deleted`, as the `job.canceled` entry of its job. A vote
or timeout that finds a pending request whose job no longer waits closes it
the same way, with `reason: job_not_waiting`, and the voter, or nobody for a
timeout, as the user. One whose job still waits for approval but can never
run is closed, and the job canceled, with the same user, as the cancel the
vote or timeout stands in for would have done it:

- the job's workflow step no longer runs, or its run has ended, whatever
  became of its job template: the request gets
  `reason: workflow_step_ended`, and the job a `job.canceled` entry with
  `workflow_job_id` and the reason the run was canceled for (see **Jobs of
  ended workflow runs never start**);
- the job's job template was deleted, and the vote or timeout came before
  the delete's own cancel of the job, or that cancel failed: the request
  and the job get `reason: template_deleted`, the job its `job.canceled`
  notification, and a workflow step that waits for the job fails with it.
  The same holds for a job whose job template is gone, removed with its
  project, unless it is the job of a workflow approval step, which has no
  job template by design.

Migration `m000085_000000_close_orphaned_approval_requests` closes the
pending requests whose job no longer waits for approval that earlier
releases left. The Approvals tab of Analytics counts canceled requests in
their own card. The average decision time leaves them out, and
counts a timed-out request until it expired, also when its timeout was
applied later, as the first maintenance runs after the update do for the
requests that expired before.

A cancel changes a job only while it has not finished. When the job
finished between the click and the cancel, the web UI shows the warning
`Job #42 was not canceled: it is already succeeded.` (with the status in
words) and `POST /api/v1/jobs/{id}/cancel` answers `409` with that message
and the job's status in `error.status`; before, the cancel overwrote the
outcome.

**Deleting a job template cancels its waiting jobs and disables its
schedules.** A deleted template can never run them: its queued jobs used to
stay queued for good, and its schedules failed at every due time. Deleting a
template now disables its enabled schedules and cancels its jobs that wait:
`pending`, `queued` and `pending_approval`, each with a `job.canceled` audit
entry (`reason: template_deleted`) and notification, and with its pending
approval request. A workflow step that waits for such a job fails with it.
Running jobs finish. The confirmation says so, the web UI reports
`Template "Deploy web" deleted: 2 waiting job(s) canceled, 1 schedule(s) disabled.`,
`DELETE /api/v1/job-templates/{id}` answers with `canceled_jobs` and
`disabled_schedules`, and the `job-template.deleted` audit entry records
both counts and the source. Each schedule it disables gets a
`schedule.toggled` entry with `reason: template_deleted`, with no user when
the system disabled it. A job whose cancel fails, for example on a database
error, keeps waiting and is not counted in `canceled_jobs`: the application
log names it, and the maintenance run cancels it (see
[Approval timeouts or the deleted-template sweep keep failing](troubleshooting.md#approval-timeouts-or-the-deleted-template-sweep-keep-failing)).
No runner claims it meanwhile, as runners never claim jobs of deleted
templates, and a vote or a timeout on its approval request cancels it (see
**Canceling closes the approval request**).

- Enabling a schedule whose job template was deleted is refused:
  `Schedule "Nightly deploy" was not enabled: its job template #15 was deleted. Edit the schedule to choose another job template, or delete it.`
  (`422` from `POST /api/v1/schedules/{id}/toggle`).
- A due schedule of a deleted template disables itself and reports once
  `Job template #15 was deleted; the schedule was disabled.` in the
  `schedule.failed_to_launch` notification, instead of
  `Job template not found for schedule #N` at every due time.
- A launch of the template at the moment it is deleted is refused with
  `Job template #15 was deleted.`
- Deleting a project removes its deleted job templates for good, which
  took their jobs off them: such a job stayed queued or waiting for
  approval, no runner took it, and an approval could still be granted that
  never ran it. Now the project's delete first cancels these waiting jobs
  as the delete of their template does, with `reason: template_deleted`
  and their pending approval requests; running jobs finish. A waiting job
  that an earlier release left without its job template can never run: a
  vote or a timeout on its approval request cancels it (see **Canceling
  closes the approval request**), and the sweep below cancels it once it
  is five minutes old. The job of a workflow approval step has no job
  template by design and is not one of them.
- The maintenance run sweeps deleted job and workflow templates every ten
  minutes, for templates deleted before the update, or by a delete that
  stopped half way: it disables their schedules, cancels up to 100 of their
  waiting jobs and up to 100 of their running workflow runs per run, the
  oldest first, and, in the same sweep, up to 100 jobs that ended workflow
  runs left waiting (see **Jobs of ended workflow runs never start**) or
  that lost their job template with its project. It goes on at the next
  run while some remain, also when the run's time budget was used up (see
  **Approval timeouts run every minute**). It prints
  `[maintenance] ran: deleted-template-sweep (canceled_jobs=N, disabled_schedules=N, remaining_jobs=N, canceled_runs=N, failed_runs=N, remaining_runs=N, stranded_jobs_canceled=N, stranded_jobs_failed=N, stranded_jobs_remaining=N)`.
  When the approval timeouts used up the time budget, a sweep that is due
  starts no cancel, and its line shows zero cancels next to what remains,
  for example `canceled_jobs=0` and `remaining_jobs=3`; the next run goes
  on.
  The first runs after the update can cancel old jobs that waited for good,
  and send their notifications (see **Check before the update**). A job or
  run whose cancel failed is tried again at the next run; an error that
  stops the whole sweep, such as a lost database connection, waits for its
  next turn, ten minutes later.

**Deleting a workflow template cancels its running runs.** Their running
steps fail with
`Not finished: the run was canceled because its workflow template was deleted.`,
the jobs of these steps are canceled together with their pending approval
requests, and each run gets one `workflow.canceled` audit entry and
notification. The confirmation names the running runs, the web UI reports
`Workflow template "Release web" deleted. 1 running run(s) were canceled.`,
and `DELETE /api/v1/workflow-templates/{id}` answers with `canceled_runs`
and `failed_runs`. A run whose cancel fails does not stop the others: the
web UI warns
`Workflow template "Release web" deleted. 1 running run(s) were canceled; 1 could not be canceled, the maintenance run retries them (see the application log).`,
and the maintenance run cancels it later, or, when it shows canceled
already, the jobs it left (see **Jobs of ended workflow runs never
start**). The `workflow-template.deleted` audit entry now has the user who
deleted it and records `canceled_runs`, `failed_runs` and the source.

**Jobs of ended workflow runs never start.** Canceling a workflow run, or
deleting its workflow template, cancels the jobs of its running steps one
after the other. When one of these cancels failed, for example on a
database error, the run was canceled all the same, but its job stayed
queued, and a runner ran it, or stayed waiting for approval, and an
approval queued it. Now:

- the cancel goes on with the other steps, and the run gets its
  `workflow.canceled` audit entry and notification all the same; the
  application log names the step whose job was not canceled;
- runners never claim a job of a workflow run that is no longer running;
- a vote or timeout on the approval request of such a job closes the
  request and cancels the job (see **Votes are checked under a lock**);
- the maintenance run cancels such jobs with the sweep of deleted templates
  (`stranded_jobs_canceled`), each with a `job.canceled` audit entry with
  the reason the run was canceled for, and with no user:
  `workflow_template_deleted` when the run was canceled because its
  workflow template was deleted (its newest `workflow.canceled` entry says
  so, or, without such an entry, the template is deleted), otherwise
  `workflow_canceled`. A run that a user canceled before its template was
  deleted keeps `workflow_canceled`. The sweep also ends the steps that
  still show as running in ended runs, with the message of the run's
  cancel, or `Not finished: the run had ended.` for a run that was not
  canceled.

The same sweep cancels the jobs that have waited for approval for five
minutes or more without an approval request, which earlier releases left
(the tenth query under **Check before the update**): `job.canceled` with
`reason: approval_request_missing`, and its notification. A workflow step
that waits for such a job fails as after a rejection, with
`Not run: the approval request of its job no longer exists.`, or
`Not approved: the approval request of this step no longer exists.` for an
approval step: only an On Failure branch that names a step continues the
run (see **A closed approval gate ends the run as failed**).

A step that starts at the moment its run is canceled is canceled with the
reason and the user of that cancel: after a template delete, its error is
`Not finished: the run was canceled because its workflow template was deleted.`,
and its job's `job.canceled` entry names the user who deleted the
template. A database error while a job step launches its job fails the step
with `The job could not be launched; see the application log.`, and one
while a step's record is written ends the run as failed: the run no longer
stays running for good, which locked the steps of its workflow.

**Approval rules in use cannot be deleted.** A rule is in use while live
job templates, steps of live workflows, or pending requests whose job still
waits for approval refer to it. Deleting such a rule silently removed it
from its job templates, which then ran without an approval, deleted its
requests with their votes, and left its workflow steps to fail. Now the
delete is refused, in the web UI and with `409` from
`DELETE /api/v1/approval-rules/{id}`, which names the uses in
`error.used_by`:
`Approval rule "deploy-prod" is in use by 2 job template(s) and 1 workflow step(s). Remove it from them, and let pending requests be decided or their jobs canceled, before deleting it.`
There is no force option. The rule page has a **Used by** card and offers
Delete only for an unused rule. Deleting an unused rule removes it from
deleted job templates and from steps of deleted workflows, and keeps the
history of its resolved requests. Migration
`m000083_000000_protect_approval_rule_references` lets the database refuse
such deletes too, and makes `approval_rule_id` of approval requests
nullable (see **Database and deployment**). A rule's name is not unique,
and a change to a rule in use applies to its pending requests at their
next vote or timeout.

**A closed approval gate ends the run as failed.** An approval step that is
rejected, times out with a rejection or is canceled, and a job step whose
job is rejected or canceled while it waits for approval, used to go on with
the next step when its On Failure branch was empty, as if nothing had
happened, and the Always branch of an approval step, or of such a job step,
was followed after a rejection, a timeout or a cancel. Now an empty On
Failure branch ends the run as failed there, the Always branch is not taken
(a job step still takes it after a job that ran), and only an On Failure
branch that names a step continues the run, as the old flow did. The fifth
query under **Check before the update** lists the steps this changes. The
step's error says why:
`Approval request #12 was rejected.`, `Approval request #12 timed out.` or
`Approval request #12 was canceled.` for an approval step, and
`Not run: approval request #12 was rejected.`, `... timed out.` or
`... was canceled.` for a job step. Approval steps cannot have an Always
branch any more: saving one is refused with
`An approval step cannot have an Always branch: a rejection would continue past it.`;
on an approval step saved before, it is followed only after an approval,
and the workflow page marks it `(only on approval)`. Steps written through
`POST` and `PUT /api/v1/workflow-templates` have no branches, so a
rejected approval step written there, or a job step there whose job's
approval is refused, now ends its run as failed. To keep a workflow going
after a rejection, set the step's On Failure branch to the step that should
follow. Other failed steps follow their branches as before. A closed gate
reached by a vote or a timeout now writes the `workflow.step.completed`
audit entry and sends the `workflow.step_failed` notification, as one
reached by a cancel did, and an approval step that is approved writes
`workflow.step.completed` with `status: succeeded`; neither wrote an entry
before.

**A job step whose template needs approval waits for its job.** When the
job template of a workflow job step has an approval rule, the step waits
for the approval and then for its job: an approval queues the job, and the
step ends with the job's outcome. Until now an approval, or a timeout that
approved, marked the step and its job succeeded at once: the job never ran,
and the run went on. These jobs still show Succeeded. This read-only query
lists them, before or after the update; `workflow_job_id` is empty where an
earlier release deleted the step's record when the steps changed:

```sql
-- Jobs of gated workflow job steps that were marked succeeded without running
SELECT j.id AS job_id, j.job_template_id, e.workflow_job_id,
  r.id AS request_id, r.status AS request_status,
  FROM_UNIXTIME(j.finished_at) AS marked_succeeded
FROM job j
JOIN approval_request r ON r.job_id = j.id
  AND r.status IN ('approved', 'timed_out')
LEFT JOIN workflow_job_step e ON e.job_id = j.id
WHERE j.status = 'succeeded' AND j.job_template_id IS NOT NULL
  AND j.started_at IS NULL
ORDER BY j.id;
```

**Workflow steps keep their history and wait for active runs.** Replacing
the steps of a workflow (`PUT /api/v1/workflow-templates/{id}` with
`steps`), or removing a step on its page, deleted the step records of every
earlier and running run, and a running run then stopped for good. Migration
`m000084_000000_keep_workflow_run_history` keeps these records: each one
keeps the name and type the step had when it ran, also after the step is
removed. The run page, its live status and the API show them, the run page
has a Type column, and the API returns `step_name` and `step_type` with a
`workflow_step_id` that is null once the step is gone.

- The steps of a workflow cannot change while a run of it is running: adding,
  removing, moving and replacing steps is refused with
  `Steps cannot change while run(s) #12 of this workflow are active: wait for them to finish or cancel them.`
  (`409` from the API, with every such run in `error.workflow_job_ids`;
  the web UI shows it, after `Step not added: ` for a new step). The
  workflow page names the running runs and hides the step controls while
  there are any. A run reads the steps at every step it reaches, so a
  change could send it elsewhere than it started, or strand it. To find the
  runs that block a workflow, use the eighth query above with
  `AND r.workflow_template_id = <id>`, and cancel a stranded run on its page.
- Removing a step that other steps route to is refused:
  `Step "Build" was not removed: other steps route to it (#10 "Retry"). Remove those steps first, and add them again with other routes if you still need them.`
- Name and description of a workflow can change at any time, and so can its
  trigger token; `PUT` without `steps`, or with `steps: null`, changes no
  steps.

**Approval steps are for admins.** Adding an approval step needs
`approval-rule.update`, and so does every change of the steps of a workflow
that has one: adding, removing, moving or replacing any step. Others get
`403` with `Only admins may add approval steps: that needs approval-rule.update.`
or
`This workflow has an approval step: only admins may change its steps (approval-rule.update).`,
in the web UI and from `POST`/`PUT /api/v1/workflow-templates`, for any
`steps` list on such a workflow, the same steps included. The workflow page
offers the Approval type only to them, and shows everyone else a notice
instead of the step controls of a workflow with an approval step; they may
still rename it, launch it and manage its trigger token. An approval step
gates the runs of its workflow, not the job templates in it (see **What an
approval rule does not stop**). A step's On Failure branch on an approval
step offers "end workflow as failed" as its default. The steps table shows
each step's Always branch in a column of its own,
`end workflow (failed)` for an approval step without an On Failure branch,
and `→ next step; end workflow (failed) after a refused approval` for a job
step whose job template has an approval rule and no On Failure branch: a
job that ran and failed goes on with the next step, and a job that never
ran because its approval was refused ends the run as failed. The Always
branch of such a job step is marked
`(not after a rejected, timed-out or canceled approval)`, and the routing
help of job steps says that only On Failure is followed after one.
The add-step form no longer sends a
branch that the chosen step type hides, such as the Always branch of an
approval step, and it
refuses with `Step not added: ` and
`An approval step needs an approval rule.`,
`The selected approval rule does not exist.`, the Always message above, or
`The selected step is not part of this workflow.` for a branch to a step of
another workflow.

**Gated job steps are for admins too.** A gated job step is a job step whose
job template has an approval rule. A workflow run launches its jobs as the
user who started it, or as the user its trigger runs as, and that user never
approves them. So a user who added a gated job step to another user's
workflow chose a job that ran as that user, through the workflow's trigger
or its next run, and could approve it alone. Now a gated job step counts
like an approval step: adding one needs `approval-rule.update`, and so does
every change of the steps of a workflow that has one: adding, removing,
moving or replacing any step. Others get `403` with
`Only admins may add a job step whose job template has an approval rule: that needs approval-rule.update.`
or
`This workflow has a job step whose job template has an approval rule: only admins may change its steps (approval-rule.update).`,
in the web UI and from `POST`/`PUT /api/v1/workflow-templates`, for any
`steps` list on such a workflow, the same steps included. The add-step form
offers them only job templates without an approval rule, and a workflow
with a gated job step shows them the notice instead of the step controls;
they may still rename it, launch it and manage its trigger token. Whether a
job step is gated is read from its job template whenever the steps change:
a job template that gets an approval rule later locks the steps of the
workflows that use it.

**The add-step form adds pause and approval steps again.** Since 2.8.1 the
add-step form could not add a pause or an approval step: the browser checked
the hidden job template field, which those steps leave empty, and Add Step
did nothing, without an error you could see. The fields of the step types
you did not choose are now disabled as well as hidden, so the browser
neither checks nor sends them. The API was not affected.

**Branches to removed steps fail the run.** A branch (On Success, On
Failure or Always) to a step that no longer exists ended the run as
succeeded, as if the workflow were done. Now it fails the run, and the step
whose branch it was gets `The next step #7 of this workflow no longer exists.`
added to its error, also when the step itself succeeded. The sixth query
above lists such branches.

**Launch extra vars reach every job step.** The extra vars a workflow run
is launched with, by a trigger (`/trigger/fire-workflow`) or by
`POST /api/v1/workflow-templates/{id}/launch`, which takes `extra_vars`
now, are stored on the run and reach every job step of it, not only the
start step. A job step gets its job template's extra vars, then the run's
launch extra vars over them, then its own mapping of the previous step's
output over both. A value whose key is a password field of the job template
of any job step is a password answer: the run stores it only encrypted and
shows `$encrypted$` (the run page and `extra_vars` of
`GET /api/v1/workflow-jobs/{id}`), and every step's job gets it encrypted,
also a job of a template without that field; its `job.launched` audit entry
names the run (`workflow_job_id`) and the keys of these answers
(`carried_secret_keys`), never their values. This changes what a playbook of
a later step receives: callers that relied on the vars reaching the start
step only must check their workflows.

A workflow launch is now checked before its run exists, and refused with
`422` (web UI: `Launch failed: ...`) instead of a run that fails at its
start step:

- extra vars that are not a JSON object:
  `The extra vars must be a JSON object, such as {"env": "prod"}.`; `null`,
  an empty text and `{}` mean none;
- extra vars that JSON cannot hold, as for jobs (`The extra vars cannot be stored: ...`,
  `The password answers cannot be stored: ...`), or more than a run stores:
  `The extra vars are too large: a run stores at most 65535 bytes of them as JSON.`;
- `$encrypted$` as a password answer of any job step's template:
  `The value of "db_password" is the placeholder $encrypted$; send the real value.`;
- a workflow without steps: `Workflow template #5 has no steps.`, which a
  trigger answered with `500` `Launch failed.` before;
- a workflow deleted while it was being launched:
  `Workflow template #5 was deleted.`;
- an approval that could never be granted (see **Nobody approves their own
  launch**).

`/trigger/fire-workflow` used to answer `201` for most of these and start
the run anyway.

**Runner reports after a cancel are ignored.** A report that arrives after
the job finished, such as a completion for a job that was canceled while
the runner ran it, no longer overwrites the job, also when the cancel or a
reclaim committed while the runner's report was on its way. The job keeps
its status, its log gets
`Runner reported completion (exit_code=0) after job was already in terminal status "canceled" — ignored.`
or `Runner reported timeout after job was already in terminal status "canceled" — ignored.`,
and no `job.finished` audit entry, webhook, notification or workflow
advance follows. A failure before execution writes nothing then.
`POST /api/runner/v1/jobs/{id}/complete` answers with the status the job
has after the report, `canceled` in this case. Runners need no update.

**Known limits.** These stay as they are in this release:

- The runner is not told about a cancel: it runs the playbook of a canceled
  job to its end, and its report is ignored.
- A job that `php yii job/reclaim-stale` marks failed because its runner
  stopped reporting does not move its workflow run on; cancel the run.
- Re-launch is in the web UI only; the API has no endpoint for it.
- A request whose timeout keeps failing is retried first at every
  maintenance run, and logged each time.
- A workflow run whose next step could not start after a vote or a
  timeout, because what follows the decision failed (logged), stays at its
  step: nothing tries again. Cancel the run and launch it again.
- Saving a schedule checks its job template without waiting for a delete of
  the template that runs at the same moment; such a schedule never launches
  and is disabled at its next due time or by the next sweep.
- Deleting a job template cancels all of its waiting jobs during the
  request; with very many, the request can run into the web server's
  timeout, and the maintenance run cancels the rest.
- `POST /api/v1/workflow-jobs/{id}/cancel` of a run that has finished,
  also while it was being canceled, answers `422`
  `Workflow is already finished.`, and the web UI shows it as an error.
- Users who may change the inventory, the project or the credentials of a
  gated job template, or push to its repository, change what its next jobs
  run without becoming their launcher, and may approve them (see **What an
  approval rule does not stop**). So may users who delete one of its
  credentials with force (`credential.delete`, admins by default), which
  detaches it from the template. Since 2.12.0, an approval rule on the
  inventory of the template leaves the inventory to admins (see
  [After updating from 2.11.1 or older](#after-updating-from-2111-or-older-approval-rules-for-inventories)).
- A job step that a workflow got for a job template before the template
  got its approval rule stays: its job runs as the user who starts the
  run, and the user who added the step may approve it (see **Only admins
  change what a gated job template runs**).
- A migration that fails can print its database error with the message,
  and so with the SQL statement and its values, and its stack trace to
  the output of the app container (`docker compose logs app`): the
  framework's migration runner prints it there, not to the application
  log, which leaves such a message out. Read that output before you share
  it, also as part of what `bin/diagnose` prints, which includes the last
  lines of each container's output; recreating the container drops its
  Docker log, as **Purge old logs** in
  [the notes of 2.8.1](#after-updating-from-281-or-older-encrypted-password-answers-trigger-tokens-in-a-header-logs-without-secrets)
  describes.

**Fixes that change behaviour:**

- A launch of a job template whose approval rule no longer exists is
  refused rather than run without the approval:
  `The approval rule of job template #7 no longer exists. An admin can choose another rule.`
  A launch whose template's rule changed while the job was being launched
  is refused with
  `The approval rule of job template #7 changed while the job was being launched. Launch it again.`
- A launch with an approval writes the job and its approval request in one
  transaction, so a job never waits for a request that was not created.
- A launch whose audit entry, approval request announcement or
  notification fails after the job was saved is answered as launched, as
  the job runs or waits for approval all the same; the application log has
  `Job #42 was launched, but its audit entry, approval request announcement or notification failed: ...`.
  Before, such a launch was answered with an error although its job had
  been saved, and a workflow step could fail next to a job that ran. An
  approval step whose request was written, but whose announcement failed,
  likewise waits for the decision (logged as
  `Workflow job #12: approval request #34 of step #31 was created, but its audit entry or notification failed: ...`).
- A runner's report can no longer overwrite a cancel (see **Runner reports
  after a cancel are ignored**), and a cancel can no longer overwrite a
  finished job or run a workflow route twice.
- A job completion that arrives twice, a second decision or a second resume
  moves a workflow step on only once.
- A workflow cancel writes one `workflow.canceled` audit entry with the
  reason, instead of `workflow.failed` and `workflow.canceled`.
- The `approval.requested` audit entry names the user who launched the job.
  It named whoever's request opened the approval, such as the approver
  whose vote started the next step of a workflow, or nobody for schedules
  and triggers.
- The live status of a job page shows every status in words and colours,
  as the page does when it loads: `Awaiting Approval`, `Timed Out` and
  `Rejected` turned into `Pending_approval`, `Timed_out` and a grey
  `Rejected` as soon as the page updated itself.
- `approval_rule.created_by` can no longer be changed by a form, and
  `approval_rule.job_template_id`, which never gated anything, no longer by
  a form or the API.
- A database error while a workflow run is canceled or resumed no longer
  answers a bare server error. The web UI shows
  `Canceling workflow run #12 failed with a database error; see the application log. ...`
  or `Resuming workflow run #12 failed with a database error; see the application log. ...`
  as an error, with what to do, `POST /api/v1/workflow-jobs/{id}/cancel`
  and `/resume` answer `500` with that message, and the application log has
  `Workflow run #12: the cancel failed with a database error: ...` (see
  [Canceling or resuming a workflow run fails with a database error](troubleshooting.md#canceling-or-resuming-a-workflow-run-fails-with-a-database-error)).
- Workflow notifications are sent after the run's state is written, and one
  that fails, for example on a database error while its notification
  templates are read, no longer stops the run: the application log has
  `Workflow job #12: the workflow.step_failed notification failed: ...`.
- A database error is no longer written with its message, which carries the
  SQL statement with its values, but as its class, SQLSTATE and driver
  error code, also by older code: in the `error` of a `notification.failed`
  audit entry and in the log line of a failing notification channel
  (`NotificationDispatcher: failed to send notification #3 (webhook) for job.failed: ...`),
  in the log line of a failing audit target
  (`AuditService: target ... failed: ...`), and in the log lines and the
  `schedule.failed_to_launch` notification of a schedule that could not be
  checked or launched
  (`Schedule #12 (Nightly deploy) skipped: yii\db\Exception (SQLSTATE 40001, driver error 1213)`).
  The same holds for the sync error of a project, which its page and the
  `project.sync_failed` notification show, and the log lines of project
  syncs, vault checks and vault scans, for the output of
  `php yii health/check` (except for Redis, whose error keeps its message),
  for the message of a job or workflow launch that failed on such an error,
  such as `Launch failed: PDOException (SQLSTATE HY000, driver error 2006)`
  on the page of a workflow, and for the answer to **Send Test** of a
  notification template.
  Other errors, such as the status a webhook endpoint answered, keep their
  message (see [A notification was not sent](troubleshooting.md#a-notification-was-not-sent)).
- A database error that escaped Yii's wrapping (`PDOException`), such as a
  failed `BEGIN` or `COMMIT`, now shows its SQLSTATE and driver error code
  wherever a database error is named, for example
  `PDOException (SQLSTATE HY000, driver error 2006)`; it read
  `PDOException (SQLSTATE -, driver error -)` before. One that PDO raised
  itself, such as a transaction that is already active, has no codes and
  still reads so.
- Errors that nothing in Ansilume catches are written to the application
  log by the framework: by its error handler in the web UI, the API and the
  console commands, and by the queue-worker for a queue job that failed,
  such as a project sync. A database error among them, also as the previous
  error of another, was written with its message, and so with the SQL
  statement and its values. Now an error whose chain holds a database error
  is written innermost first, then each error that wraps it after `Next`,
  each with its file, line and stack trace, without the arguments of the
  calls: the database error by
  its class, SQLSTATE and driver error code, such as
  `yii\db\Exception (SQLSTATE 40001, driver error 1213)`, and for a
  connection that failed or was lost also by the driver's text, such as
  `yii\db\Exception (SQLSTATE HY000, driver error 2002): Connection refused`;
  an error that wraps it by its class and
  `(message withheld: it wraps a database error)`; any other error with its
  message. Errors of Redis, which the framework reports as database errors
  too, are written by their class, with no codes, such as
  `yii\redis\SocketException (SQLSTATE -, driver error -)`: the command and
  its values are left out. Without debug mode (`YII_DEBUG`), the console
  commands print such an error as `Error: ` and one line, for example
  `Error: RuntimeException (message withheld: it wraps a database error); caused by yii\db\Exception (SQLSTATE 40001, driver error 1213)`,
  which ends up in `docker compose logs` of the container that ran the
  command, such as the schedule-runner; with debug mode they print the
  whole error as before, its message with the statement and its values
  included, while the application log leaves the message out in both
  modes. Errors without
  a database error are written as before, and without debug mode the
  error page and the API's answer show no message of
  such an error, as before. Log files written before the update can still
  hold such statements; to remove them, truncate the files as
  [the notes of 2.8.1](#after-updating-from-281-or-older-encrypted-password-answers-trigger-tokens-in-a-header-logs-without-secrets)
  describe under **Purge old logs** (see
  [A page or an API call fails with a server error](troubleshooting.md#a-page-or-an-api-call-fails-with-a-server-error)).
- An error that the framework writes to the application log itself, such
  as a rollback that failed while another error was handled, is written
  the same way when its chain holds a database error: by the error's
  class, SQLSTATE and driver error code, never with a message that can
  hold a statement or a Redis command with its values. Such an entry had
  the error's message, for a failed rollback the `ROLLBACK` statement or
  the driver's text. Every other entry is written as before.
- **Send Test** on the page of a notification template reports a channel
  that did not take the test message: the page shows
  `Test notification failed: ` and the channel's error as an error, and
  `POST /api/v1/notification-templates/{id}/test` answers `502` with
  `Test failed: ` and the error. Both said the test was sent whatever the
  channel answered (`Test notification sent successfully.`,
  `{"data": {"sent": true}}`), as the error went only to the audit entry and
  the log.
- Deleting a runner group in the web UI is refused while runners belong to
  it or job templates use it, as `DELETE /api/v1/runner-groups/{id}`
  refused it already:
  `Cannot delete "eu-west": 2 runner(s) still belong to this group.` or
  `Cannot delete "eu-west": 3 job template(s) reference this group.`,
  shown as an error, and the group stays. The web UI deleted such a group
  with its runners, and took it off every job template that used it, those
  with an approval rule included, whose jobs then waited for good, as no
  runner claims the jobs of a template without a runner group. Move the
  runners or delete them, and give the templates another runner group,
  first (see
  [Deleting a runner group is refused](troubleshooting.md#deleting-a-runner-group-is-refused)).
- A job template created in a project, or moved into it, while the project
  was being deleted was deleted together with the project. Now the delete
  is refused as when the template existed before, with the templates
  counted again:
  `Cannot delete "web": 1 job template(s) still reference this project. Remove or reassign them first.`
  (an error in the web UI, `422` from `DELETE /api/v1/projects/{id}`), and
  the project and its templates stay (see
  [Deleting a project is refused](troubleshooting.md#deleting-a-project-is-refused)).
- A launch with a `limit` longer than 255 characters or a `verbosity`
  below 0 or above 5 is refused before anything is written, with the job
  record's message, such as `Verbosity must be no greater than 5.` or
  `Limit should contain at most 255 characters.`: the launch form shows it
  after `Launch failed: `, and `POST /api/v1/jobs` and job triggers answer
  `422` with it, also for a list or an object as either (see
  [Launch refused: the limit or the verbosity](troubleshooting.md#launch-refused-the-limit-or-the-verbosity)).
  Such a launch failed with a server error: `POST /api/v1/jobs` and job
  triggers answered `500`, and the launch form showed the record's errors
  as JSON; a list or an object as the verbosity was taken for a number.
- The message of a job launch that failed names the failure once: the
  launch form shows, for example,
  `Launch failed: the job could not be saved.`, a re-launch
  `Re-launch failed: the job could not be saved.`, and the application log
  has `Job launch failed: the job could not be saved.` for
  `POST /api/v1/jobs` and
  `Trigger for template #7 failed: the job could not be saved.` for a job
  trigger. They said `Launch failed: Job launch failed: ...`,
  `Re-launch failed: Job launch failed: ...`,
  `Job launch failed: Job launch failed: ...` and
  `Trigger for template #7 failed: Job launch failed: ...`. A due schedule
  whose launch failed so logs
  `Schedule #12 (Nightly deploy) failed to launch: the job could not be saved.`,
  and its `schedule.failed_to_launch` notification carries
  `the job could not be saved.` as the error; both said
  `Job launch failed: the job could not be saved.` there.
- A raw token shows once now, in its card. The token of a runner added on
  its runner group's page, or regenerated with **Regen Token**, and a new
  token on **API Tokens** appeared a second time on that page, in unstyled
  boxes at its top (for a runner: its ID, its name and the token). The top
  of a page shows only alerts now. On installations that run with
  `YII_ENV=dev`, the debug toolbar's data in `runtime/debug/` kept these
  tokens and the TOTP secret of a two-factor setup in clear; it stores
  `****` for them now. Drop the data it kept as **Purge old logs** in
  [the notes of 2.8.1](#after-updating-from-281-or-older-encrypted-password-answers-trigger-tokens-in-a-header-logs-without-secrets)
  describes; where others could read it, regenerate the runner tokens,
  replace the API tokens and set up two-factor authentication again.

**API contract change:**

- `approval-rule.create` and `approval-rule.update` are admin permissions:
  `POST` and `PUT /api/v1/approval-rules` answer `403` `Forbidden.` for
  operators. `GET /api/v1/approval-rules/{id}` has `used_by`;
  `DELETE` answers `409` with `error.used_by` for a rule in use. `POST` and
  `PUT` answer `422` for a `job_template_id` other than null
  (`job_template_id is not used by approval rules: set approval_rule_id on the job template (admins only).`)
  and for invalid fields, for example `Approver Config cannot be blank.`,
  `Approver Config must be valid JSON.`,
  `Approver Config must be a JSON object.` for a list or a single value,
  or `Name must be a string.`, and return the
  rule as stored. `approver_config` is always a JSON object: `{}` for a rule
  without approvers, which the API returned as the list `[]`, and for a
  rule whose approver list an older version stored as a list or a single
  value. A `PUT` of such a rule answers `422`
  `Approver Config must be a JSON object.` until it sends an
  `approver_config` object, also when it leaves the field out (see the
  eleventh query under **Check before the update**). The spec documents
  approval rules with named schemas now.
- Job templates return `approval_rule_id` and `approval_rule_name`.
  `POST` and `PUT /api/v1/job-templates` answer `403` for an
  `approval_rule_id` the caller may not set (see **Approval rules are
  managed by admins**). `PUT /api/v1/job-templates/{id}` of a job template
  with an approval rule answers `403` for a change of any field but `name`
  and `description` without `approval-rule.update` (see **Only admins
  change what a gated job template runs**).
  `DELETE /api/v1/job-templates/{id}` answers
  `{"data": {"deleted": true, "canceled_jobs": 2, "disabled_schedules": 1}}`;
  a job whose cancel failed is not counted, and the maintenance run cancels
  it.
- Approval requests return `launched_by`, the status `canceled`, and an
  `approval_rule_id` that is null once its rule was deleted;
  `approval_count` and `rejection_count` leave out the launcher's votes.
  `POST /api/v1/approvals/{id}/approve` and `/reject` answer `409` with
  `error.status` for a request that is resolved, expired or whose job no
  longer waits, `403` for the launcher, and `404` for a request deleted
  during the vote (see **Votes are checked under a lock**).
- `GET /api/v1/analytics/approval-summary` returns `canceled`, also as a CSV
  column after `timed_out`; `avg_decision_seconds` leaves canceled requests
  out, and counts a timed-out request until its `expires_at`.
- `POST /api/v1/jobs` and job triggers answer `422` for the new launch
  refusals. `POST /api/v1/jobs/{id}/cancel` answers `409` with
  `error.status` when the job finished while it was being canceled.
- `POST /api/v1/jobs` answers `422` for a `limit` or a `verbosity` that
  the job record does not take, with its messages in `error.message` and
  each such field with its message in `error.fields`, for example
  `{"error": {"message": "Verbosity must be no greater than 5.", "fields": {"verbosity": "Verbosity must be no greater than 5."}}}`;
  job triggers answer `422` with the message. Both answered `500`, or
  took a list or an object as the verbosity for a number (see **Fixes that
  change behaviour**).
- `POST /api/v1/schedules/{id}/toggle` answers `422` for a schedule whose
  job template was deleted. Enabling a schedule with the toggle, or a
  `PUT /api/v1/schedules/{id}` that changes `job_template_id`,
  `cron_expression`, `timezone` or `extra_vars`, or sends `enabled: true`
  for a disabled schedule, makes the caller its `created_by`, the user its
  jobs run as (see **Schedules run as the user who last changed what or
  when they run**).
- `POST` and `PUT /api/v1/workflow-templates` answer `403` for approval
  steps and gated job steps without `approval-rule.update` (see **Gated job
  steps are for admins too**), and `PUT` answers `409` with
  `error.workflow_job_ids` while a run is active. `DELETE` answers
  `{"data": {"deleted": true, "canceled_runs": 1, "failed_runs": 0}}`.
  `POST /api/v1/workflow-templates/{id}/launch` takes `extra_vars` and
  answers `422` for a refused launch, as `/trigger/fire-workflow` does now.
  A database error is no refusal: the launch answers it with `500` and the
  error's class, SQLSTATE and driver error code, such as
  `yii\db\Exception (SQLSTATE 40001, driver error 1213)`, and the
  application log has
  `Launch of workflow template #5 failed: yii\db\Exception (SQLSTATE 40001, driver error 1213)`.
  It answered `422` with the error's message for one that escaped Yii's
  wrapping, and a bare server error for any other. No run was created,
  unless the error struck while the run's first step started: then the run
  exists and has ended as failed. Launch again.
- `GET /api/v1/workflow-jobs/{id}` returns `extra_vars`, and
  `steps[].step_name` and `steps[].step_type`; `steps[].workflow_step_id`
  can be null. `POST /api/v1/workflow-jobs/{id}/cancel` and `/resume`
  answer `500` with a message that says what to do for a database error.
- A superadmin without any role is now treated as holding every permission
  by every endpoint, as the spec said; some endpoints answered `403`.
- `POST /api/v1/notification-templates/{id}/test` answers `502` with
  `Test failed: ` and the channel's error when the channel did not take the
  test message, and `500` with `Test failed: ` and the error when something
  else failed; it answered `{"data": {"sent": true}}` for a failed delivery
  before.
- Audit: the new action `approval.canceled`, whose `reason` can also be
  `workflow_step_ended`; the reason `approval_request_missing` in
  `job.canceled`; the launcher as the user of `approval.requested`;
  `applied_action` and `reason` in `approval.timed_out`; `source`,
  `canceled_jobs` and
  `disabled_schedules` in `job-template.deleted`; `approval_rule` in the job
  template entries; `reason` and `job_template_id` in `schedule.toggled`
  when a delete disabled the schedule; `canceled_runs`, `failed_runs` and
  `source` in `workflow-template.deleted`; `approval_rule_id` in
  `workflow-template.step.added`, `.removed` and `.moved`, and
  `approval_rule_ids` in `workflow-template.created` and `.updated` from
  the API when steps are given; `reason` in `workflow.canceled`;
  `workflow_job_id` and `carried_secret_keys` in `job.launched` of workflow
  job steps; `run_as` with `from` and `to` in `schedule.updated` and
  `schedule.toggled` when the user a schedule runs as changes; the `error`
  of `notification.failed` without the message of a database error.
- For code that calls Ansilume's services: `JobCompletionService::cancel()`
  and `WorkflowExecutionService::completeWorkflow()` return whether they
  changed anything, and the third parameter of
  `WorkflowExecutionService::executeStep()` is the step's mapping of the
  previous step's output.

**Database and deployment.** Four migrations run when the app container
starts. Each checks what is there first and does only what is missing, so a
run that failed half way finishes at the next start.

- `m000082_000000_restrict_approval_rule_management` takes
  `approval-rule.create` and `approval-rule.update` from the operator role,
  and grants them to the admin role directly where it held them only
  through operator. It prints what it changed, for example
  `> Removed approval-rule.create from the operator role.` and
  `> Operators no longer create or change approval rules. To let other users manage them, grant approval-rule.create and approval-rule.update to a custom role.`
- `m000083_000000_protect_approval_rule_references` lets the database refuse
  to delete a rule that job templates or workflow steps use, and keeps the
  approval requests of a deleted rule with `approval_rule_id` null instead of
  deleting them with their votes. Rule IDs of workflow steps that point to
  no rule are cleared first, one line each, for example
  `> Cleared approval rule #9, which does not exist, from workflow step #31.`;
  a workflow with such an approval step is refused at launch with
  `Step "Release approval": its approval rule no longer exists. An admin can choose another rule.`,
  and a run that reaches it fails with
  `The approval rule of this step no longer exists.` An admin removes the
  step and adds it again with a rule.
- `m000084_000000_keep_workflow_run_history` keeps the step records of runs
  when steps are removed (`workflow_job_step.workflow_step_id` becomes
  nullable), copies the name and type of each step into its records
  (`step_name`, `step_type`), and adds `extra_vars` and `secret_extra_vars`
  to `workflow_job`, for the launch extra vars of a run.
- `m000085_000000_close_orphaned_approval_requests` closes the pending
  approval requests whose job no longer waits for approval, and disables
  the enabled schedules of deleted job templates. It prints
  `> Closed N pending approval request(s) whose job no longer waits for approval.`
  and `> Disabled N schedule(s) of deleted job templates.`

Code of this release that runs before the migrations works with the old
tables: the maintenance run and `php yii approval/check-timeouts` apply no
timeouts and sweep nothing while migrations are pending, and a workflow
launch with extra vars fails (the web UI and the API show
`The database update has not finished; run the migrations.`). The queue-worker
runs as one long process and keeps the table schema it read when it
started: once the app container has run the migrations, restart it and the
schedule-runner with `docker compose restart queue-worker schedule-runner`.
No new setting is needed in `.env`, and runners need no update.

- Prebuilt images and quickstart: `docker compose pull && docker compose
  up -d`, or quickstart `--update`, then the restart above.
- Git checkout: right after `git pull`, run
  `docker compose up -d --build --force-recreate`, as for 2.9.0, then the
  restart above.
- Ansible deploy role: run the playbook again, then the restart above.

To roll back to 2.9.0, restore the database backup taken before the update
(see [Rollback](#rollback)). Running these migrations down instead gives the
operator role its rule permissions back, but deletes the step records of
removed workflow steps and the approval requests of deleted rules, which the
old schema cannot hold, and prints how many.

## After updating from 2.8.1 or older: encrypted password answers, trigger tokens in a header, logs without secrets

Answers to password fields of job template surveys are now stored only
encrypted, and `$encrypted$` stands in their place on pages, in the API and
in the stored command line. Trigger tokens go in a request header, and nginx
no longer writes tokens from URLs to its access log. The application log no
longer records every SQL statement with its values, session IDs, or trigger
URLs that hold a token. The update encrypts the answers that earlier
versions stored in plaintext. What to do:

1. Now, whether you update or not: look for users that an end-to-end test
   seed left on the installation (see **End-to-end test commands are
   locked**).
2. Before the update, if job templates have password survey fields, check
   `APP_SECRET_KEY` (see **Before you update: APP_SECRET_KEY**).
3. Update the runners (see **Update the runners**).
4. Git checkout: recreate the containers right after `git pull` (see
   **Database and deployment**).
5. Read what the update printed and fix the job templates it lists (see
   **The update encrypts the stored answers**). Change the passwords that
   were given as survey answers before the update where that matters (see
   **What the update cannot encrypt**).
6. Move the callers of triggers to the header, then generate new tokens for
   those that sent the token in the URL (see **Send trigger tokens in a
   header**).
7. Purge old log files (see **Purge old logs**).
8. Give custom roles that should re-launch jobs `job.launch` (see
   **Re-launch needs job.launch**).

**Before you update: APP_SECRET_KEY.** Password answers are encrypted with
`APP_SECRET_KEY`, like credentials. When any job template has a password
field, the update checks first that the key can encrypt, which needs at
least 16 characters. If it cannot, the update changes nothing, prints

```
APP_SECRET_KEY is not set or shorter than 16 characters, so the stored survey password answers cannot be encrypted. Set APP_SECRET_KEY in .env to the value your credentials were encrypted with, then start the containers again. Nothing was changed.
```

and stops, and the app container does not start until the key is fixed.
Check the key in the install directory before the update. This prints `1`
when the key has at least 16 characters, and never prints the key:

```bash
grep -c '^APP_SECRET_KEY=.\{16,\}' .env
```

A shorter key never encrypted anything, because credentials need the same
16 characters. If credentials were stored with an earlier value, put that
value back; otherwise generate a new one with `openssl rand -hex 32`. Then
start the containers again: `docker compose up -d` (git checkout:
`docker compose up -d --build --force-recreate`, see **Database and
deployment**). Installations without password fields do not need the key
for the update. Afterwards, keep `APP_SECRET_KEY` as it is:
changing it makes the stored answers unreadable, as it does with
credentials.

**Password answers are stored encrypted.** A password field in a survey
used to change only the input of the launch form. Its answer was stored in
plaintext with the job's extra vars, shown on the job page and returned by
the jobs API to everyone who could see the job, viewers included, copied by
re-launch, and passed to `ansible-playbook` on its command line. Now the
value of an extra var whose top-level key is the name of a password field of
the job's template is a password answer, wherever it comes from: the survey,
the advanced overrides of the launch form, `POST /api/v1/jobs`, a trigger, a
schedule, a re-launch, or the template's own extra vars. Ansilume stores it
only encrypted (`job.secret_extra_vars`, `schedule.secret_extra_vars`) and
decrypts it only on the server, when a runner claims the job. Everywhere
else the value is `$encrypted$`: the extra vars and the execution command of
the job page, of its live log view and of the jobs API, the runner payload
stored with the job, the schedule page, form and API, and the template page.
Audit entries name the keys of carried answers, never their values.

- Some launches that 2.8.1 ran are refused now, with the reason: the launch
  form shows it, `POST /api/v1/jobs` and job triggers answer `422`, a
  workflow step fails with it as its error (a workflow trigger still answers
  `201`), and a scheduled run fails to launch with it. These are:
  - `$encrypted$` sent as a password answer, which happens when the extra
    vars of an earlier job are copied into a new launch; 2.8.1 used the
    placeholder as the password:
    `The value of "db_password" is the placeholder $encrypted$; send the real value.`
  - a job template with a password field whose name cannot carry an answer
    (see **The update encrypts the stored answers**);
  - extra vars or answers that JSON cannot hold: a number such as `1e999`,
    which PHP reads as infinity, or text that is not UTF-8 in a form field,
    such as a survey answer. 2.8.1 dropped the extra vars and survey answers
    of such a launch and ran the job with the template's extra vars only:
    `The extra vars cannot be stored: they contain a number too large for JSON.`,
    or `The password answers cannot be stored: ...` for a password answer.
    Extra vars sent as JSON text that is not valid JSON, text that is not
    UTF-8 included, are still ignored, as in 2.8.1, and so is a trigger body
    that is not valid JSON.
- Job output is whatever the playbook prints. Runners of this release
  replace known answers with `********` in it, as far as they can (see
  **Update the runners**); older runners do not.
- If `APP_SECRET_KEY` changes, stored answers cannot be decrypted any more.
  Jobs that wait in the queue then fail before they start with
  `The job's encrypted survey answers cannot be decrypted (was APP_SECRET_KEY changed?). Launch the job template again and enter the password answers.`,
  and re-launches and schedules need the answers entered again.
- Anyone who may change a job template, or push to the repository of its
  project, can make the stored answers of its jobs and schedules reach a
  playbook of their choosing, as with credentials. Stored answers never
  follow a schedule to another job template, nor a re-launch to another
  project or inventory.

**The update encrypts the stored answers.** Migration
`m000081_000000_encrypt_survey_password_answers` runs when the app container
starts. It removes the default value of every password field (launches never
used it), encrypts the answers of schedules and of unfinished jobs (pending,
queued, waiting for approval, running), where the extra vars, the runner
payload and the stored command now hold `$encrypted$`, and lists the job
templates that need an operator. An answer is the value under the exact name
of a password field of the job's template, also of a field whose name cannot
carry an answer (see below); the first line of the output counts the
templates of such fields among those with password fields. It works only on
job templates, schedules and unfinished jobs, so it usually takes well
under a second (about 7,500 rows a second were measured). Watch it with
`docker compose logs -f app`, and if `docker compose up -d` gave up waiting
for the app container, run it again once the migration is done. An
interrupted run keeps what it committed, and the next start finishes the
rest. The output has counts and IDs only, for example:

```
    > Survey password answers: 14 job templates checked, 2 of them with password fields.
    > Job templates whose password fields lost their default value: 1 (#7).
    > Job templates with a password field whose name cannot carry an answer; they cannot be launched until the field is renamed in the survey editor: 1 (#9).
    > Schedules that launch those job templates: 2 (#3, #4).
    > Job templates whose Extra Vars hold a password field's name, a stored default of the password; remove the key from the Extra Vars: 1 (#5).
    > Schedules: 3 checked, 2 encrypted.
    > Unfinished jobs: 40 checked, 12 encrypted.
    > Finished jobs of these job templates: 1234. Their stored answers are encrypted in the background by maintenance/run in the schedule-runner container, a few seconds per minute; it logs its progress as "survey-secret-scrub".
```

Act on what it lists:

- **A password field whose name cannot carry an answer** (empty, a number,
  with `[` or `]` in it, with a space at its start or end, or with a
  character anywhere in it that is not printable ASCII: a control character
  such as a line break or a tab, or a character outside ASCII such as a
  non-breaking space, a byte order mark, a zero-width space or a letter like
  `ä`): its template refuses every launch with
  `Survey field "db[pw]" has a name that cannot be used for a password answer; rename it in the survey before launching.`
  The message shows characters that are not printable ASCII escaped as in
  JSON, such as `"db_password\u00a0"` for a trailing non-breaking space.
  Answers stored under the field's exact name are encrypted all the same
  and show as `$encrypted$`. Rename the field in the survey editor and
  change the playbook and the schedules that use the old name: in each
  schedule, enter the password under the new name and remove the old key,
  whose answer stays encrypted under the old name. The editor removes
  spaces, line breaks, tabs, non-breaking spaces and byte order marks around
  a name when it saves; retype a name that holds any other such character.
- **Extra Vars that hold a password field's name**: the template keeps a
  plaintext default of that password. The template page shows it as
  `$encrypted$`, but the edit form shows it to everyone who may edit the
  template. Remove the key from the Extra Vars and enter the value at launch,
  or as a schedule's answer.
- **Job templates skipped because their survey is not valid JSON**: fix the
  survey in the editor or with `PUT /api/v1/job-templates/{id}`.
- **Rows left unchanged** (stored encrypted answers that cannot be
  decrypted, a value that would not fit its column, an error): they keep
  their plaintext, see **What the update cannot encrypt**.
- **Stored commands that were cleared**: the job's stored command did not
  contain its extra vars as stored, so it was emptied instead of keeping an
  answer.

**Finished jobs are encrypted in the background.** The history can be long,
so `maintenance/run`, which the schedule-runner runs every minute, encrypts
the answers of finished jobs in the same way, 5 seconds a minute, from where
the previous minute stopped. About 35,000 jobs a minute were measured, so a
million finished jobs take about half an hour. Until it has reached a job,
the job page and the jobs API still show that job's answers in plaintext.
Re-launching such a job works: the new job stores the answers encrypted.
Follow the progress with `docker compose logs -f schedule-runner`, one line
a minute while it works:

```
[maintenance] ran: survey-secret-scrub (checked=35000, encrypted=1200, undecryptable=0, too_long=0, failed=0, command_cleared=0, done=0)
```

It is finished at `done=1` and quiet afterwards. The IDs of rows it left
unchanged are in the schedule-runner's application log, as
`survey-secret-scrub:` lines (git checkout: `runtime/logs/app.log`;
prebuilt: `docker compose exec schedule-runner grep survey-secret-scrub /var/www/runtime/logs/app.log`).
It waits while migrations are pending or `APP_SECRET_KEY` cannot encrypt.
Its position and its done mark are kept in Redis; if Redis loses them, it
starts over, which is safe. Restoring a database backup from before the
update runs `m000081` again, which starts it over as well. A backup taken
after `m000081` ran does not: the jobs it had not encrypted yet when the
backup was taken would keep their plaintext answers, as Redis still holds
the position and done mark from before the restore. Restore such a backup
in this order:

```bash
docker compose stop schedule-runner
# restore the database, see Rollback below
docker compose exec -u www-data app php yii maintenance/reset-survey-secret-scrub
docker compose start schedule-runner
```

The command prints `The survey password scrub starts over at the next maintenance run.`
It deletes only the position and the done mark, and jobs already encrypted
are skipped, so it is safe to run at any time. With the schedule-runner
stopped, a pass that is under way cannot store its old position again, and
no schedule launches a job meanwhile. Do not flush the cache instead
(`php yii cache/flush cache`): the cache shares its Redis database with the
sessions and the queue, so that logs every user out and drops queued work.

**What the update cannot encrypt.** It recognizes answers by the names the
password fields have now. These keep their plaintext:

- jobs whose job template was purged, as no survey says which of their keys
  are passwords;
- answers of fields that were renamed, removed, or changed to another type
  since the job ran;
- answers of fields whose name cannot carry an answer that were stored
  under another key than the exact name: the name a caller sent instead
  (such as `db_password` for a field named `db_password` with a trailing
  space), or a name PHP made of it (from the launch form, such as `db[pw`
  for `db[pw]`); answers under the exact name are encrypted;
- the rows the update listed as left unchanged;
- job output in which a playbook printed an answer;
- database backups and binary logs from before the update, and old log
  files (see **Purge old logs**).

Until now every user who could see a job, the viewer role included, could
read its password answers, and the console log recorded the answers of
scheduled jobs. Treat the passwords given as survey answers before the
update as known to those users, and change them where that matters.

To find rows that keep a plaintext answer, use these read-only queries with
the database client of the `db` container
(`docker compose exec db sh -c 'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'`).
They select IDs only. Replace `<template id>` and `<field name>`, for
example with a field's old name after a rename:

```sql
-- Jobs of a job template whose extra vars hold a value for <field name>
-- that is not the placeholder. For jobs of purged job templates, use
-- "job_template_id IS NULL" instead.
SELECT id FROM job
WHERE job_template_id = <template id>
  AND JSON_VALID(extra_vars)
  AND JSON_CONTAINS_PATH(extra_vars, 'one', '$."<field name>"')
  AND CAST(JSON_UNQUOTE(JSON_EXTRACT(extra_vars, '$."<field name>"')) AS BINARY) <> CAST('$encrypted$' AS BINARY);

-- The same for schedules
SELECT id FROM schedule
WHERE job_template_id = <template id>
  AND JSON_VALID(extra_vars)
  AND JSON_CONTAINS_PATH(extra_vars, 'one', '$."<field name>"')
  AND CAST(JSON_UNQUOTE(JSON_EXTRACT(extra_vars, '$."<field name>"')) AS BINARY) <> CAST('$encrypted$' AS BINARY);

-- Job templates whose own extra vars hold <field name>
SELECT id FROM job_template
WHERE JSON_VALID(extra_vars)
  AND JSON_CONTAINS_PATH(extra_vars, 'one', '$."<field name>"');
```

Keep the `CAST(JSON_UNQUOTE(...) AS BINARY)` form: it compares the answer
with the placeholder byte for byte, as Ansilume does, so `$ENCRYPTED$` or
the placeholder with a trailing space count as answers, and on MariaDB,
comparing `JSON_EXTRACT(...)` with `JSON_QUOTE('$encrypted$')` also matches
rows that hold the placeholder. Earlier versions of these notes used the
`BINARY` operator, which lists the same rows but which MySQL 8 reports as
deprecated.

**Update the runners.** Runners of this release report the capability
`secret_extra_vars`. They get the password answers of a job apart from its
command and pass them to `ansible-playbook` in a file of the job's private
directory (`--extra-vars @<file>`, mode 0600, removed after the job), so the
answers show neither in the process list of the runner host nor in the
command line that `ansible-playbook` prints at `-vvvv`. They also replace
known answers with `********` in the job output and in task names before
sending them; answers shorter than 4 characters and values that Ansible
prints in another form stay visible (see
[runners.md](runners.md#password-survey-answers)). If such a runner cannot
create the job's directory or write the file (temp directory missing,
read-only or full), the job fails and does not run, with
`The runner could not create the job's private directory or files in its temp directory.`
or, when only the file could not be written,
`The runner could not write the survey answers file.` Updated runners also
bring the two runner fixes listed under **Fixes that change behaviour**: a
private directory for the files of each job, and job output without gaps.

Older runners keep working. The server decides per claim, so a runner group
can mix old and new runners. Old runners get the answers inline in the
command, as before, protected as far as possible: the `-v` flags are capped
at `-vvv`, and the command starts with `/usr/bin/env ANSIBLE_VERBOSITY=0`,
which also overrides a `verbosity` in the repository's `ansible.cfg` and an
`ANSIBLE_VERBOSITY` from a Token credential, because ansible-core prints
every command-line argument above verbosity 3. The answers still show in the
process list of the runner host while the job runs. When the job asked for
verbosity 4 or 5, the job log ends with

```
[ansilume] Verbosity was lowered from 4 to 3: this runner does not support encrypted survey answers and would print them at higher verbosity. Update the runner image.
```

and the `job.started` audit entry has `verbosity_capped_from`. Jobs without
password answers run as before on every runner. Runners older than 1.0 build
the command themselves: they get the capped verbosity but not
`ANSIBLE_VERBOSITY=0`, so update them.

- Prebuilt images: `docker compose pull && docker compose up -d` updates the
  bundled runners.
- Ansible deploy role: running the role for the new version updates its
  runners.
- External runners: deploy the new `ghcr.io/ansilume/ansilume-runner` image.
- Runners installed without Docker: `git pull && composer install --no-dev
  --optimize-autoloader`, then restart the process
  (`sudo systemctl restart ansilume-runner`). Before the restart:
  - add `PrivateTmp=true` to the `[Service]` section of the systemd unit
    and run `sudo systemctl daemon-reload`, so that the files the runner
    keeps in its temp directory are its own; until a runner is updated,
    this is what keeps its job files away from other users of the host (see
    [runners.md](runners.md#running-without-docker));
  - check that PHP has the `posix` extension: `php -m | grep -x posix`
    prints `posix`. Without it, the runner removes no job directory that a
    killed runner process left behind, and names them at every start
    instead;
  - set `zend.exception_ignore_args = On` in the runner's php.ini, as the
    images do (see **Purge old logs**).

  Once every runner on the host runs this release, remove the files that
  runners of 2.8.1 or older left in their temp directory, as their owner or
  root: `sudo rm -f -- /tmp/ansilume_inv_*.yml /tmp/ansilume_tasks_*.ndjson`
  (in a runner's `TMPDIR` instead, if it has one), and the inventories that
  runners older than 1.0 wrote without `.yml` (`ansilume_inv_<unique>`).
  They are static inventories, which can hold host passwords, and task
  records, whose task names can carry answers, and those runners left them
  readable by every local user. Updated runners do not remove them, as a
  runner of 2.8.1 or older on the host may still be using one. A runner
  that shares their temp directory names those that the command removes at
  start (see [runners.md](runners.md#password-survey-answers)); one with
  `PrivateTmp=true` does not see the host's `/tmp`.
- Git checkout: the runners keep the old code in memory until they restart;
  recreating the containers restarts them (see **Database and deployment**).

`GET /api/v1/runners` lists `secret_extra_vars` in `capabilities` of a
runner once it runs the new code, and the `job.started` audit entry of each
job says `runner_supports_secret_extra_vars`.

**Re-launch reuses the encrypted answers.** Re-launching a job with password
answers reuses them encrypted: nobody enters or sees them. This holds only
while the job template still uses the project and the inventory the job ran
with; otherwise the re-launch is refused with
`The template's project or inventory changed since this job ran; launch the template and enter the password answers.`
Answers that cannot be decrypted give
`The original job's encrypted survey answers cannot be decrypted; launch the template and enter the password answers.`
A finished job from before the update that the background encryption has
not reached yet re-launches with the plaintext it holds, which the new job
stores encrypted. The `job.launched` audit entry of a re-launch names the
job it repeats (`relaunch_of`) and the keys of the answers it carried
(`carried_secret_keys`).

**Re-launch needs job.launch.** It needed `job.cancel` before, while the
button checked `job.launch`. The default roles have both or neither; give
`job.launch` to custom roles that should re-launch. Only a finished job whose
job template still exists can be re-launched, as the button always showed: a
crafted request could re-launch a queued or running job, or a job of a
deleted template, which then stayed queued for good. Such requests now get
`Job #N cannot be re-launched in status "queued".` or
`Original template no longer exists.`

**Schedules keep their answers encrypted.** The schedule page, the edit
form and the schedules API show password answers as `$encrypted$`: every
schedule response of the API now has `extra_vars`, the text the edit form
shows, or `null`. Send that text back, in the form or in a `PUT`, to keep
every answer: leave a placeholder to keep its answer, replace it to change
the answer, remove the key to drop it, and empty the extra vars to clear
them all. A `PUT` without `extra_vars` keeps them. Changing the job template
of a schedule needs the answers entered again, as stored answers never move
to another template. All of this holds for the answers of every password
field, also of one whose name cannot carry an answer; the schedules of its
job template fail to launch until the field is renamed. A value whose key
became a password field after the schedule was saved shows as `$encrypted$`
at once; it is stored encrypted at the schedule's next run, or at the next
save that sends the extra vars, as the form always does. Such a run writes
a `schedule.updated` audit entry with `secret_keys_sealed` (names only). A
scheduled run fails and logs, with the usual `schedule.failed_to_launch`
notification:

- `Schedule #12 (Nightly deploy) failed to launch: Its stored password answers cannot be decrypted (was APP_SECRET_KEY changed?); edit the schedule and enter them again.`
  Every run fails until the answers are entered again.
- `Schedule #12 (Nightly deploy) failed to launch: The schedule changed while its run was being launched; it runs again at its next time.`
  The schedule held such a value and was moved to another job template, or
  deleted, while the run was being launched. Nothing was launched; the next
  run uses the schedule as it was saved.

The `schedule.created` and `schedule.updated` audit entries now record
`job_template_id`, on updates `previous_job_template_id`, and the names of
the answers kept, replaced, added and dropped.

**Scheduled runs wait for the update.** While migrations are pending,
`schedule/run` launches nothing and prints
`Schedules not run: 1 database migration(s) pending; they run once the update has finished.`
Runs that fall due meanwhile launch once after the update. This covers the
schedule-runner of prebuilt installations, which can start before the app
container has migrated, and git checkouts, whose schedule-runner runs the new
code as soon as `git pull` brings it.

**Survey definitions are checked when they change.** Saving a job template
whose survey changed, in the survey editor or with the API, now checks the
survey: new and renamed fields need a variable name (letters, digits and
underscores, not starting with a digit), names must be unique, types must be
known, and a password field cannot have a default. Names are compared as
stored: `db_password` with a space after it is another name than
`db_password`. A password field whose name is not printable ASCII without a
space at its start or end (see **Act on what it lists**) cannot keep that
name once the survey changes, and a field with such a name cannot become a
password field. Messages show the characters of a name that are not
printable ASCII escaped as in JSON, such as `\u00a0` for a non-breaking
space, so that invisible ones can be found. Templates saved before keep
saving and cloning while their survey stays as it is. The survey editor
shows these errors, which were invisible before, removes whitespace around
names, offers no default for password fields, and clears the default when a
field becomes a password field. A field of a type Ansilume does not know
shows as Text in the editor, as the launch form already treated it, and is
saved so.

A job template's Extra Vars may not hold a top-level key that is the name of
one of its password fields, as its value would be a plaintext default of the
password: `Remove "db_password" from Extra Vars: a password survey field cannot have a default; enter it at launch.`
This is checked when a save changes the Extra Vars or the names of the
password fields (one added, renamed, removed, or retyped to or from
password); other survey edits, such as defaults, labels or options, do not
count. The Extra Vars change when their JSON value does:

- A key, or a value with its type, counts: `"1"` and `1` differ, and so do a
  list and an object, and a whole number beyond the 64-bit range and the
  same digits as text, such as `12345678901234567890` and
  `"12345678901234567890"`.
- Spacing, line breaks and the order of the keys do not count. A key written
  twice counts with its last value, as at a launch.
- A number written another way that PHP reads as the same number within the
  64-bit range (`-9223372036854775808` to `9223372036854775807`) does not
  count, such as `1.0` for `1`, `1e2` for `100` or `9007199254740994.0` for
  `9007199254740994`. Two numbers written with a fraction or an exponent are
  the same when PHP reads them as the same floating-point number, such as
  `0.50` for `0.5`. Such a whole number counts as unchanged, but a launch
  passes the form with a fraction or an exponent as PHP writes the
  floating-point number, in the fewest digits that read back as it. Without
  the sign, from 2^54 (`18014398509481984`) on, that can be another whole
  number, such as `18014398509481990` for `18014398509481992.0`, and from
  10^17 on it has an exponent and reaches the playbook as a floating-point
  number, such as `1.0e+18` for `1e18`.
- Beyond the 64-bit range, a whole number written without a fraction or an
  exponent is the same only as the same digits: `1e20` for
  `100000000000000000000` is a change.
- A whole number that a client rounded counts, such as `9007199254740993`
  sent back as `9007199254740992`. So does a number written with a fraction
  or an exponent that PHP reads as another whole number: PHP reads it as the
  nearest floating-point number, which above 2^53 (`9007199254740992`) can
  be another whole number, so `9007199254740993.0` for `9007199254740993` is
  a change.

Templates saved before the rule keep saving such edits with the key in
place; to change their Extra Vars, remove the key and enter the value at
launch.

**The Extra Vars editor keeps the text as typed.** The Extra Vars editor of
the job template form, the schedule form and the Advanced Overrides of the
launch page rewrote the Extra Vars as soon as the page opened, so every save
from the web UI, and every launch of a template without a survey, sent them
rewritten: whole numbers beyond 2^53 rounded (`9007199254740993` became
`9007199254740992`), a number too large for JSON (`1e999`) became `null`,
`1.0` became `1`, and keys that look like whole numbers moved first. While
the text did not parse, the form sent the last version that did. Now a form
sends the Extra Vars as stored until they are edited, and in JSON mode as
typed; only line breaks arrive as CRLF, as browsers send them, which leaves
the JSON value as it is. A form whose Extra Vars do not parse is not
submitted, and the editor says why. YAML mode and the switch between JSON
and YAML still go through JavaScript numbers: they refuse a number that
JavaScript cannot hold exactly instead of changing it (see
[troubleshooting.md](troubleshooting.md#extra-vars-editor-the-form-is-not-submitted-or-yaml-is-not-converted)),
and YAML mode still writes `1.0` as `1`; edit in JSON mode to keep a number
as written. YAML mode reads YAML 1.2, while Ansible reads its own YAML files
as YAML 1.1, so some plain values are sent with another meaning than Ansible
gives them there, without a message: `0644` as the number `644`, which
Ansible reads as octal (`420`), `yes`, `no`, `on` and `off` as text, which
Ansible reads as booleans, and `1:30` as text, which Ansible reads as `90`.
A date such as `2026-10-11` is sent as the text `2026-10-11T00:00:00.000Z`.
Quote such values, write booleans as `true` and `false`, or use JSON mode.
Browsers load the new editor at once, as the address of its script now
changes with its content.

**Send trigger tokens in a header.** Triggers take the token in the
`X-Trigger-Token` header, or as `Authorization: Bearer <token>`:

```bash
curl -X POST -H "X-Trigger-Token: <token>" -H "Content-Type: application/json" \
  -d "{}" https://ansilume.example.com/trigger/fire
```

The template pages show only this form. The URL forms,
`/trigger/fire?token=<token>`, `/trigger/fire-workflow?token=<token>` and,
for job templates only, `POST /trigger/<token>`, keep working but are
deprecated: URLs end up in access logs, in proxies in front of Ansilume and
in the logs of the systems that call the trigger. A header wins over a token
in the URL, and a token in the URL wins over Bearer, so a caller that sends
an unrelated `Authorization` header keeps working.

Every launch through a trigger is now audited as `trigger.fired`, with how
the token was sent (`transport`: `header`, `bearer` or `url`) and the job or
workflow run it launched; refusals (`trigger.denied`, and
`workflow.launch.denied` with source `trigger`) record the transport too.
This lists the templates whose callers still send the token in the URL:

```sql
-- Templates whose trigger was called with the token in the URL
SELECT object_type, object_id, COUNT(*) AS calls,
  FROM_UNIXTIME(MAX(created_at)) AS last_call
FROM audit_log
WHERE action IN ('trigger.fired', 'trigger.denied', 'workflow.launch.denied')
  AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.transport')) = 'url'
GROUP BY object_type, object_id
ORDER BY object_type, object_id;
```

Without database access, look at `GET /api/v1/audit-logs?action=trigger.fired`
(needs `user.view`; 25 entries a page).

Once a caller sends the header, generate a new token for its template, on
the template page or with `POST /api/v1/job-templates/{id}/trigger-token`
(`/api/v1/workflow-templates/{id}/trigger-token` for workflows), and give
the caller the new token: the old one stops working at once. A token that
was sent in a URL is in the access logs of nginx and of any proxy in front
of it, in log shippers, possibly in the application log, and in the logs of
the calling system. Generating rebinds the trigger: it runs as the user who
generates the token, so generate it as the user the trigger should run as
(see **Triggers run as the user who generated the token** in the 2.8.0
section below).

**nginx no longer logs tokens from URLs.** The access log of the bundled
nginx uses the new format `ansilume_masked`, with the fields of nginx's
`combined` format. From the first `token=` query parameter on, the rest of
the URL becomes `token=[REDACTED]`, which also covers password-reset links,
and the path of `/trigger/<token>` becomes `/trigger/[REDACTED]`, in the
request and in the referrer. Lines written before the update stay as they
are (see **Purge old logs**). The error log of nginx cannot be masked: it
repeats the request line on request errors, so only the header keeps a token
out of it, and out of proxies in front of nginx (see
[deployment.md](deployment.md#https--tls)).

- Prebuilt images: the new `ghcr.io/ansilume/ansilume-nginx` image has the
  configuration; `docker compose pull && docker compose up -d` applies it.
- Git checkout: nginx reads `docker/nginx/default.conf` only when it starts,
  and `docker compose up -d --build` does not recreate it; recreate the
  containers after `git pull` (see **Database and deployment**).
- Ansible deploy role: running the role again renders the new configuration.
- Your own nginx configuration in place of `docker/nginx/default.conf`: copy
  the four `map` blocks and the `log_format` from the top of
  `docker/nginx/default.conf` into the `http` context, outside `server {}`,
  and end your `access_log` line with `ansilume_masked`.

**Other changes to triggers:**

- `GET`, and any method but `POST`, on `/trigger/<token>` answers `405`; it
  answered `404` before. Monitors that probe the URL may notice.
- A call without a usable token (no header, an empty `?token=`, or
  `token[]=…`) answers `400` `Missing trigger token.`; an empty `?token=`
  answered `404` and sent the `webhook.invalid_token` notification before.
- A job trigger whose launch is refused (see **Password answers are stored
  encrypted**) answers `422` with the reason, `{"error": "..."}`; such calls
  launched a job in 2.8.1. A workflow trigger answers `201` for them, and
  its run fails at the start step with the reason.
- A workflow trigger whose user may not launch now answers `403` and is
  audited for a workflow without steps too; it answered `500`.
- Every other path under `/trigger/` answers `404` without writing the path,
  which could hold a token, to the application log.
- The trigger card shows a new token once; the page used to print it a
  second time, at the top.
- Revoking a template that has no token no longer writes a
  `*.trigger-token.revoked` audit entry.
- `bin/diagnose` also masks `trigger/<token>` in the log lines it prints.

**Purge old logs.** Earlier versions wrote secrets into logs that stay after
the update:

- The console log (`runtime/logs/app.log` of the app, queue-worker and
  schedule-runner containers) recorded every SQL statement with its values,
  among them the extra vars and password answers of the jobs that schedules
  launched, runner payloads, and the statements of migrations. It no longer
  records these statements (`yii\db\Command`); errors, warnings and
  Ansilume's own lines stay, and the message of a database error can still
  quote its statement.
- Every line of the web application log carried the session ID
  (`[IP][user ID][session ID]`), so anyone who could read `app.log` could
  take over those sessions. The prefix is `[IP][user ID]` now; log parsers
  that expect three fields must expect two.
- A launch that failed with a database error logged the SQL statement with
  every value; it logs the SQLSTATE and the driver's error code now.
- The stack traces of errors in `app.log` showed the first 15 characters of
  every text argument of the calls in them, and the error pages of debug
  mode all of it: passwords of users and of LDAP, password-reset and API
  tokens, TOTP and recovery codes, the runner token and
  `RUNNER_BOOTSTRAP_SECRET`, credential secrets, vault passwords and the
  Redis password could be among them. Ansilume's own methods now leave such
  values out (`Object(SensitiveParameterValue)`), and the images set
  `zend.exception_ignore_args = On`, so that traces show no arguments at
  all, not even those of PHP's own functions and of Yii. Servers and
  runners that run without these images: set it in their php.ini. A git
  checkout gets it from `docker/php/php.ini` once its containers are
  recreated (see **Database and deployment**).
- The access log of nginx, which goes to Docker's log of the nginx
  container, holds trigger tokens and password-reset tokens from URLs.
- On installations that run with `YII_ENV=dev`, as git checkouts set up
  from `.env.example` do, the data of the debug toolbar in `runtime/debug/`
  holds request headers, among them `X-Trigger-Token` and `Authorization`,
  and new trigger tokens. It stores `****` for them now. It still keeps
  cookies, URLs, form posts and the server environment with the `.env`
  secrets, so never expose such an installation.

Prebuilt images: the update recreates the app, queue-worker, schedule-runner
and nginx containers from the new images, which removes their old log files
and Docker logs; nothing is left to purge in them. Git checkout, and the
deploy role installed from source: the containers share `runtime/` with the
install directory, so truncate the old files once and drop the debug data:

```bash
docker compose exec -T app sh -c 'for f in /var/www/runtime/logs/app.log*; do if [ -f "$f" ]; then : > "$f"; fi; done; rm -rf /var/www/runtime/debug/*'
```

This also clears the IDs the background encryption has logged so far; the
queries under **What the update cannot encrypt** find those rows again.
Recreating the containers (see **Database and deployment**) drops the Docker
log of nginx and PHP's error log `/var/log/php_errors.log` in the PHP
containers, whose stack traces showed text arguments as those in `app.log`
did. In every installation, purge copies elsewhere yourself: log shippers
and Docker logging drivers (journald, syslog, Loki, …), central log stores,
backups of the hosts, reverse proxies in front of Ansilume, the CI logs of
systems that call triggers, and PHP's error log on servers and runners that
run without these images.

**End-to-end test commands are locked.** `php yii e2e/seed`,
`php yii e2e/teardown` and every other `e2e/*` command now refuse to run
unless `YII_ENV` is `dev` or `test`, with exit code 78 and

```
Refused: the e2e commands run only with YII_ENV dev or test, and YII_ENV is "prod" here.
```

The seed creates users whose passwords are public in the Ansilume
repository, among them `e2e-admin`, a superadmin, and the teardown deletes
every record named `e2e-*`. Earlier versions ran both anywhere. Check now,
whether you update or not, that no seed ran on your installation:

```sql
SELECT id, username, is_superadmin, status FROM user WHERE username LIKE 'e2e-%';
```

Disable or delete every user it lists, `e2e-admin` first (status `10` is
active), on the Users page or with the API, and look in the audit log for
what they did. Do not run `e2e/teardown` to clean up: it deletes every record
whose name starts with `e2e-`. Installations that run with `YII_ENV=dev`, as
git checkouts set up from `.env.example` do, are not protected; production
must run with `YII_ENV=prod`.

**YII_DEBUG is read strictly.** `1`, `true`, `on` and `yes`, in any case,
turn debug mode on; anything else turns it off. Before, every value but an
empty one and `0` turned it on, so `YII_DEBUG=false`, `off` or `no` showed
error pages with stack traces and opened the test-only web endpoints under
`/e2e/`. The shipped configurations use `0` and `1` and behave as before;
check `.env` for other values.

**Fixes that change behaviour:**

- The survey editor ran a survey field's text that contained `</script>` as
  script code in the browser of everyone who opened the template's edit form
  (stored cross-site scripting). It now escapes it, as every inline script
  of the web UI does now.
- Job output with `<!--<script` in it no longer hides the rest of the job
  page.
- A launch that failed with a database error showed the SQL statement with
  every value, password answers included. It now shows
  `Job launch failed: the job could not be saved.`
- The launch form accepts only its own fields: extra vars, limit, verbosity,
  check mode and survey answers. Anything else in a crafted request is
  ignored, and a list where a single value belongs is ignored instead of
  causing a server error.
- Re-launching a job that is not finished, or whose job template was
  deleted, is refused (see **Re-launch needs job.launch**).
- Runners of this release give every job a new directory in their temp
  directory that only the runner's user can open (mode `0700`), and keep
  the job's own files there, each readable by that user only: a static
  inventory, which can hold host passwords, the callback plugin's task
  records, whose task names can carry answers, and the survey answers file.
  The runner removes the directory with everything in it when the job ends.
  Before, the static inventory and the task records were written straight
  into the temp directory and were `0644`, so where a runner shares its
  temp directory with other users of the host, as a runner without Docker
  can, those users could read them while the job ran and could interfere
  with jobs that use a static inventory; and the inventory stayed behind
  when a credential could not be set up. Updated runners name such files
  that they find in their temp directory at start, but do not remove them
  (see **Update the runners**). Playbooks now see the job's
  directory as `inventory_dir` of a static inventory. If a runner cannot
  create the directory or these files, the job fails before it runs with
  `The runner could not create the job's private directory or files in its temp directory.`
  Until a runner without Docker is updated, `PrivateTmp=true` (see
  **Update the runners**) keeps these files away from other users.
- Saving a job template or a schedule, in the web UI or with the API,
  refuses extra vars that hold a number too large for JSON, such as `1e999`:
  `The extra vars cannot be stored: they contain a number too large for JSON.`
  So does `POST` or `PUT /api/v1/workflow-templates` for a step's
  `extra_vars_template`, given as JSON text or as an object, as
  `steps[<n>]: ...`. 2.8.1 stored such extra vars, and launches with them
  are refused now (see **Password answers are stored encrypted**), except
  that it stored a step given such an object without its extra vars. A job
  template or schedule that already holds such a number gets the error at
  its next save, whatever else changes, and cloning such a template fails:
  write the value as a string or as a smaller number.
- Runners of this release no longer lose job output: a log chunk that ended
  inside a multi-byte character, such as `ü` at an 8 KB boundary, was
  dropped together with the next chunk, and a chunk with bytes that are not
  UTF-8 was dropped whole. Such bytes now arrive as `�` (U+FFFD).

**API contract change:**

- `GET /api/v1/jobs`, `GET /api/v1/jobs/{id}`, `POST /api/v1/jobs` and
  `POST /api/v1/jobs/{id}/cancel` show password answers as `$encrypted$` in
  `extra_vars` and `execution_command`. The `execution_command` of a job
  with password answers that a runner without `secret_extra_vars` claimed
  starts with `/usr/bin/env ANSIBLE_VERBOSITY=0` and has at most `-vvv`.
- `POST /api/v1/jobs` answers `422` with the reason for the launches it
  refuses now (see **Password answers are stored encrypted**); in 2.8.1 it
  answered `201` for them. A number too large for JSON is refused with
  `extra_vars` as an object or as JSON text. Text that is not UTF-8, which
  only a form-encoded body can carry, is refused in `extra_vars[<key>]`
  fields, while `extra_vars` as JSON text that is not valid JSON, such text
  included, is ignored, as before, and the job runs with the template's
  extra vars. Other launch failures still answer `500`.
- Every response of the schedules API has the new field `extra_vars`, the
  text the edit form shows, password answers as `$encrypted$`, or `null`;
  clients that refuse unknown fields must accept it. `POST` and
  `PUT /api/v1/schedules` store password answers in `extra_vars` encrypted.
  `$encrypted$` keeps a stored answer, and new `422` answers name the
  problem, for example `"db_password" has no stored value; enter the real value.`
  A `PUT` without `extra_vars` keeps the answers, unless it changes
  `job_template_id`; then it answers `422` until `extra_vars` comes with the
  answers.
- `POST` and `PUT /api/v1/job-templates` answer `422` for survey definitions
  and extra vars that break the rules above, when the request changes what
  a rule checks. The spec now documents `survey_fields`, a list of
  `SurveyField` or the same list as JSON text.
- `POST` and `PUT /api/v1/job-templates` and `/api/v1/schedules` answer
  `422` `The extra vars cannot be stored: they contain a number too large for JSON.`
  for extra vars that hold such a number, a `PUT` also when it leaves stored
  extra vars that hold one as they are. `POST` and
  `PUT /api/v1/workflow-templates` answer `422` `steps[<n>]: ...` for a
  step's `extra_vars_template` with such a number, given as JSON text or as
  an object; for the object, 2.8.1 answered `201` or `200` and stored the
  step without its extra vars.
- New: `POST` and `DELETE /api/v1/job-templates/{id}/trigger-token` and
  `/api/v1/workflow-templates/{id}/trigger-token`. `POST` generates a token
  and answers `201` with `{"data": {"token": "...", "trigger_user_id": 7}}`
  and `Cache-Control: no-store`; it is the only response with the token.
  `DELETE` revokes it and answers `200` with `{"data": {"revoked": true}}`,
  also when there was none. They need the permissions of the web UI and are
  audited the same way, with source `api`.
- Triggers take the token in `X-Trigger-Token` or `Authorization: Bearer`;
  the `token` query parameter and `/trigger/{token}` are deprecated. An empty
  `?token=` answers `400` instead of `404`, methods other than `POST` on
  `/trigger/{token}` answer `405` instead of `404`, and refused job launches
  answer `422` (see **Other changes to triggers**).
- Runners report the capability `secret_extra_vars`.
- Audit: the new action `trigger.fired`; `transport` in `trigger.denied` and
  in `workflow.launch.denied` with source `trigger`;
  `runner_supports_secret_extra_vars`, and `verbosity_capped_from` when
  capped, in `job.started`; `relaunch_of` (re-launch) or `schedule_id`
  (schedule) with `carried_secret_keys` in `job.launched`.

**Database and deployment.** Two migrations run when the app container
starts. `m000080_000000_add_secret_extra_vars` adds `secret_extra_vars` to
`job` and `schedule`, a column at the end of the table, which MariaDB 10.11
and MySQL 8 add instantly. `m000081_000000_encrypt_survey_password_answers`
encrypts the stored answers, see above. Code of this release that runs
before them works with the old tables: launches without password answers
work, and a launch with one fails with
`The database update has not finished; run the migrations.` instead of
storing the answer in plaintext. No new setting is needed in `.env`.

- Prebuilt images and quickstart: `docker compose pull && docker compose
  up -d`, or quickstart `--update`, is all.
- Git checkout: right after `git pull`, run
  `docker compose up -d --build --force-recreate`. The containers serve the
  new code from the bind mount at once, but `app` runs the migrations only
  when it starts, the queue worker and the runners keep the old code until
  they restart, and nginx reads its configuration only at start, while
  `docker compose up -d --build` alone does not recreate it. The app,
  queue-worker, schedule-runner and runner containers mount the single file
  `docker/php/php.ini`, which now sets `zend.exception_ignore_args = On`,
  and such a mount keeps showing the old file after `git pull` replaces it,
  until the container restarts. `--force-recreate` recreates all of them.
  A restart is not enough: it keeps each container's own files, which
  recreating drops: the Docker log of nginx, PHP's error log
  `/var/log/php_errors.log` in the PHP containers, whose stack traces from
  before the update can show arguments (see **Purge old logs**), and what
  runners of 2.8.1 left in their `/tmp` (see **Files of older runners** in
  [runners.md](runners.md)).
- Ansible deploy role: run the playbook again; it renders the new nginx
  configuration and recreates the containers.

## After updating from 2.8.0 or older: team scoping for workflows, approvals and triggers

Team scoping now covers workflows, approval requests, analytics and the
dashboard, and schedules, triggers and workflow steps check the user they run
as. Admins, superadmins and installations whose projects are not assigned to
any team see the same workflows, approvals and reports as before. Two changes
apply to every installation: the checks of the user that schedules, triggers
and workflow steps run as (see **Schedules and triggers of users who may not
launch stop**), and dashboard panels that stay empty for users without the
matching permission. Every installation should also review its trigger
tokens, schedules and workflow steps (see **Review trigger tokens, schedules
and workflow steps**).

**Workflows belong to the projects of their job steps.** A workflow template
has no project of its own. Seeing a workflow and its runs now needs view
access to the project of every job step; changing, deleting, launching,
resuming and canceling it, and generating or revoking its trigger token, need
operator access to every one. Only job steps count: workflows with only
approval and pause steps stay visible to everyone with the permission. Older
versions could store a job template on approval and pause steps too; it
counts for nothing, and the update removes it, as well as approval rules
stored on job and pause steps; steps of another type keep both (see **Review
trigger tokens, schedules and workflow steps**). A deleted job template keeps
counting with its
project, but a job step whose job template was purged, as happens when its
project is deleted, fails closed: only admins see that workflow until one of
them removes the step. A workflow that combines projects of different teams
is therefore hidden from members who cannot see all of them; split it, or
give the team access to every project it uses, after checking that each of
its steps belongs there (see **Review trigger tokens, schedules and workflow
steps**). Users who may see but not
change a workflow get a notice on its page instead of the edit and launch
buttons, and new job steps offer only the job templates the user may operate.

**Workflow runs check every job step when it starts.** A run's job steps run
as the user who launched it; for a trigger, the user the trigger runs as.
When a job step is about to start, that user must still be active, hold
`workflow.launch` and have operator access to the step's project. Otherwise
the step fails without a job, the run's page says why (`steps[].error` in the
API), the refusal is audited as `workflow.step.denied`, and the workflow fails
without following its branches. This also applies to runs that were in flight
during the update: a run launched by someone who may not operate every step's
project fails at the next such step. Launches are refused up front for the
same reasons (`403`, audited as `workflow.launch.denied` with the job
templates concerned); the refusal names those job templates only to users who
may see the workflow. A step whose job template or approval rule no longer
exists fails the workflow as well; a missing approval rule used to leave the
run running for good.

**Approvals follow the job.** An approval request is visible to users who may
view the job's project; the request of a workflow approval step follows its
workflow. Deciding needs `approval.decide`, a place on the rule's approver
list, and that view access. Approvers without it no longer count toward the
rule's threshold, so check the approver lists of your approval rules: a
request whose rule has fewer approvers with access than it requires is
rejected at the first vote, and one with none stays pending until an approver
with access is added to the rule and decides it. A rule timeout does not end
it either, because the stock deployments do not run the timeout check
(`php yii approval/check-timeouts`). In the web UI, deciding on a request
that is already resolved, or voting twice, shows a message instead of an
error page.

**Analytics and the dashboard are scoped.** Analytics reports, their CSV
export and the analytics API count only the jobs, workflow runs and approval
requests the user may see; the project and template filters of the analytics
page offer only visible ones. Every list and counter of the dashboard is
scoped the same way, quick launch offers only templates and workflows the
user may launch, and panels for a permission the user lacks stay empty, for
example upcoming schedules without `job.launch`. Runner counts stay global.

**Triggers run as the user who generated the token.** Until now a trigger
launched as the template's creator, whoever had generated the token. A token
generated now runs as the user who generates it, and every call checks that
this user is active, holds `job.launch` (`workflow.launch` for workflows) and
may operate the template's project (the project of every job step for
workflows). Otherwise the call answers `403 {"error": "Launch refused."}` and
is audited as `trigger.denied` (job templates) or `workflow.launch.denied`
with source `trigger` (workflows). Tokens generated before the update keep
running as the template's creator; review them as described below. The
trigger card on the template page names the user a trigger runs as and says
when the token predates the update; the API returns that user as
`trigger_user_id` of the job or workflow template, next to
`has_trigger_token`. Only users who may change the template see the card and
get these two fields: `job-template.update` (`workflow-template.update` for
workflows) and operator access to the template's project (the project of
every job step), as generating a token needs. Team members whose team only
views the project no longer see the card.

**Schedules and triggers of users who may not launch stop.** These checks
apply to installations without teams as well. A schedule launches only while
its creator is active, holds `job.launch` and may operate the project of its
job template. Otherwise it does not launch when it is due: every time,
`schedule.launch.denied` is audited and the `schedule.failed_to_launch`
notification is sent. Triggers check the same for the user they run as, and
workflow runs for the user who launched them (with `workflow.launch`).
Schedules and trigger tokens of disabled users, or of users moved to a role
without `job.launch`, therefore stop launching after the update. A schedule's
creator cannot be changed, not even by editing the schedule: re-enable the
user, restore the permission, or recreate the schedule as a user who may
launch the template. For a trigger, generate a new token as such a user. After
the update, look in the audit log for `schedule.launch.denied`,
`trigger.denied`, `workflow.launch.denied` with source `trigger` (refused
workflow triggers) and `workflow.step.denied` (workflow runs that stopped at
a job step).

**Schedules use templates the user may operate.** Creating or editing a
schedule needs operator access to the project of its job template, and the
template dropdown lists only those templates. A template the user sees but
may not operate is refused (`403`); an unknown, deleted or invisible one is
reported as "The selected job template does not exist." (`422` in the API).
The schedule page names the creator its jobs run as; the API returns it as
`created_by`.

**Review trigger tokens, schedules and workflow steps.** A token generated
before the update by someone other than the template's creator still runs
with the creator's rights, for example a team operator's token on a template
an admin created. Until this release, web forms could also set a template's
trigger token and creator and a schedule's creator (see **Fixes that change
behaviour**). Such tokens and schedules can keep launching after the update,
and neither the trigger card nor the schedule page can show how they got
there; the audit log can. After the update, run the following read-only
queries with the database client of the `db` container, or with your own
client for an external database:

```bash
docker compose exec db sh -c 'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'
```

The first two list every job template and workflow template whose trigger
token predates the update:

```sql
-- Trigger tokens generated before the update, job templates
SELECT t.id, t.name, t.created_by AS runs_as,
  (SELECT c.user_id FROM audit_log c
    WHERE c.action = 'job-template.created' AND c.object_type = 'job_template'
      AND c.object_id = t.id
    ORDER BY c.id LIMIT 1) AS created_entry_by,
  (SELECT IF(g.action = 'job-template.trigger-token.generated', g.user_id, NULL)
     FROM audit_log g
    WHERE g.id = (SELECT MAX(h.id) FROM audit_log h
      WHERE h.action IN ('job-template.trigger-token.generated',
                         'job-template.trigger-token.revoked')
        AND h.object_type = 'job_template' AND h.object_id = t.id)) AS token_generated_by,
  (SELECT COUNT(*) FROM audit_log u
    WHERE u.action = 'job-template.updated' AND u.object_type = 'job_template'
      AND u.object_id = t.id AND u.user_id <> t.created_by) AS edits_by_others
FROM job_template t
WHERE t.trigger_token IS NOT NULL AND t.trigger_token_created_by IS NULL
  AND t.deleted_at IS NULL
ORDER BY t.id;

-- The same for workflow templates
SELECT t.id, t.name, t.created_by AS runs_as,
  (SELECT c.user_id FROM audit_log c
    WHERE c.action = 'workflow-template.created'
      AND c.object_type = 'workflow_template' AND c.object_id = t.id
    ORDER BY c.id LIMIT 1) AS created_entry_by,
  (SELECT IF(g.action = 'workflow-template.trigger-token.generated', g.user_id, NULL)
     FROM audit_log g
    WHERE g.id = (SELECT MAX(h.id) FROM audit_log h
      WHERE h.action IN ('workflow-template.trigger-token.generated',
                         'workflow-template.trigger-token.revoked')
        AND h.object_type = 'workflow_template' AND h.object_id = t.id)) AS token_generated_by,
  (SELECT COUNT(*) FROM audit_log u
    WHERE u.action = 'workflow-template.updated'
      AND u.object_type = 'workflow_template'
      AND u.object_id = t.id AND u.user_id <> t.created_by) AS edits_by_others
FROM workflow_template t
WHERE t.trigger_token IS NOT NULL AND t.trigger_token_created_by IS NULL
  AND t.deleted_at IS NULL
ORDER BY t.id;
```

- `runs_as`: the template's creator, whom the trigger runs as.
- `created_entry_by`: who created the template, from its
  `job-template.created` or `workflow-template.created` entry. Empty for
  templates without one, such as the selftest and demo templates that
  Ansilume seeds itself.
- `token_generated_by`: who generated the current token, from the newest
  `job-template.trigger-token.generated` or
  `workflow-template.trigger-token.generated` entry, unless a
  `*.trigger-token.revoked` entry follows it. Empty when there is no such
  entry: the token was not generated on the template page. The query finds
  the newest entry with `MAX(h.id)` because MariaDB can answer the earlier
  form of these notes, `ORDER BY g.id DESC LIMIT 1`, with an empty value
  although the entry exists, which made such a token look like one to
  revoke.
- `edits_by_others`: the number of `job-template.updated` or
  `workflow-template.updated` entries by users other than `runs_as`.

Revoke every token in these lists on the template page, generate a new one as
the user the trigger should run as, and give the new URL to the system that
calls the trigger; the old URL stops working. A new token runs as the user who
generated it and is checked on every call. If you keep a token, keep only one
whose `created_entry_by` and `token_generated_by` both equal `runs_as` and
whose `edits_by_others` is 0: only then does the audit log show that the
template's creator generated it and nobody else changed the template.

Schedules run as their creator. The third query lists the schedules whose
creator is not the user of their `schedule.created` entry (or that have
none), and those that other users edited (`schedule.updated` entries by users
other than `runs_as`):

```sql
-- Schedules whose creator differs from their created entry, or that
-- someone other than their creator edited
SELECT * FROM (
  SELECT s.id, s.name, s.enabled, s.created_by AS runs_as,
    (SELECT c.user_id FROM audit_log c
      WHERE c.action = 'schedule.created' AND c.object_type = 'schedule'
        AND c.object_id = s.id
      ORDER BY c.id LIMIT 1) AS created_entry_by,
    (SELECT COUNT(*) FROM audit_log u
      WHERE u.action = 'schedule.updated' AND u.object_type = 'schedule'
        AND u.object_id = s.id AND u.user_id <> s.created_by) AS edits_by_others
  FROM schedule s
) r
WHERE r.created_entry_by IS NULL OR r.created_entry_by <> r.runs_as
   OR r.edits_by_others > 0
ORDER BY r.id;
```

Recreate the schedules in this list as a user who may launch their job
template, and delete the old ones; a schedule's creator cannot be changed.
The audit entries do not say what an edit changed, so a schedule that only
other users edited (`created_entry_by` equals `runs_as`) may stay if its job
template and extra vars on the schedule page are what its creator would run.

Until this release, the add-step form could also add a step to another
workflow (see **Fixes that change behaviour**), and steps added on a
workflow's page before the update have no audit entry (this release adds
`workflow-template.step.added`). The fourth query lists the steps of every
workflow with their job template, the template's project and when the step
was created. Look closely at workflows that have a trigger token
(`has_trigger` is 1) or that admins launch, and remove the steps nobody
expects from their workflow:

```sql
-- Steps of every workflow, with their job template and its project
SELECT w.id AS workflow_id, w.name AS workflow,
  w.trigger_token IS NOT NULL AS has_trigger,
  s.id AS step_id, s.step_order, s.name AS step, s.step_type,
  s.job_template_id, j.name AS job_template,
  j.project_id, p.name AS project,
  s.approval_rule_id,
  FROM_UNIXTIME(s.created_at) AS step_created
FROM workflow_template w
JOIN workflow_step s ON s.workflow_template_id = w.id
LEFT JOIN job_template j ON j.id = s.job_template_id
LEFT JOIN project p ON p.id = j.project_id
WHERE w.deleted_at IS NULL
ORDER BY w.id, s.step_order, s.id;
```

A `step_type` other than `job`, `approval` and `pause`, such as `1`, was
stored by an older version, and runs now fail at that step (see **Fixes that
change behaviour**). The type must match exactly: `JOB` or `job ` with a
trailing space count as unknown too, although the database compares them as
equal to `job`, so a plain `NOT IN` misses them. Such a step keeps its job
template and approval rule, which tell what it was meant to be: remove it and
add it again with that type and target. To list only such steps, add this
condition to the query's `WHERE`; the cast compares the type exactly, as runs
do:

```sql
  AND CAST(s.step_type AS BINARY) NOT IN ('job', 'approval', 'pause')
```

Without database access, revoke and regenerate every trigger token
(`has_trigger_token` of the job and workflow templates in the API, which
only callers who may change the template get, such as admins), compare the
schedules' `created_by` with their `schedule.created` and `schedule.updated`
entries on the Audit Log page or at
`GET /api/v1/audit-logs?action=schedule.created` (needs `user.view`; 25
entries a page, add `&page=2` and so on), where `user_id` is who acted and
`object_id` the schedule, and check the steps of every workflow in `steps` of
`GET /api/v1/workflow-templates/{id}`, where `step_type` must be exactly
`job`, `approval` or `pause` (the workflow page shows a stored `Job` like
`job`).

**Fixes that change behaviour:**

- Web forms no longer accept `created_by`, `trigger_token` or
  `trigger_token_created_by` for job and workflow templates,
  `workflow_template_id` for workflow steps, or `created_by` for schedules;
  the API ignores them too. A crafted form could set them before, choosing
  whom a template's trigger or a schedule ran as, or adding a step to another
  workflow.
- Jobs without a job template were visible to everyone. The placeholder job of
  a workflow approval step now follows its workflow, and a job whose template
  was purged with its project is visible only to admins.
- `POST` and `PUT /api/v1/workflow-templates` stored steps without
  validating them, with any job template ID, and a failure while writing
  could leave a workflow without its steps. Steps are now validated first,
  and the template and its steps are written in one transaction.
- Older versions could store a workflow step whose type is none of job,
  approval and pause: the API did not validate steps, and the add-step form
  stored `true` from a JSON request as `1`. A run that reached such a step
  stayed running until it was canceled. The add-step form now refuses such
  types, and a run that reaches a step stored that way fails there with
  `Not run: unknown step type "1".` (with the stored type). The steps query
  above finds these steps; runs that reached one before the update stay
  running until they are canceled.
- `PUT /api/v1/schedules/{id}` stores the next run of a changed cron
  expression; before, the schedule ran once more at the old time.
- A cron expression with a negative step, such as `*/-5 * * * *`, is refused.
  Older versions accepted it from the API, and evaluating it stopped the
  scheduler at that schedule on every run, so the schedules after it did not
  launch. The scheduler now skips such a schedule, and any schedule whose
  values it cannot evaluate, and runs the others. To find them:
  `SELECT id, name, cron_expression FROM schedule WHERE cron_expression LIKE '%/-%';`
  and correct their expression on the schedule page.
- Canceling a job that waits for approval, or a workflow run at an approval
  step, leaves the approval request pending. Deciding it later changed the
  canceled job: approving queued the job again, so it ran, and a workflow
  took the approval step's success route after its failure route. A decision
  now changes only a job that still waits for approval; the request itself
  stays pending until someone decides it.
- Deleting a user whom other records still refer to (jobs they launched, rows
  they created, a trigger token they generated) ended in a server error, and
  `DELETE /api/v1/users/{id}` removed the user's roles before it failed. The
  web UI now shows a message instead, and the API answers `409`; the user and
  their roles are kept. Disable such users instead of deleting them. Users
  whose deletion through the API failed this way before the update lost their
  roles, so their schedules and triggers stop launching after the update; give
  them their role back, or replace their schedules and tokens. Deleting a user
  in the web UI now also removes their role assignments, which used to stay
  behind in the database; the update removes those left behind by earlier
  deletions.

**API contract change:**

- `POST` and `PUT /api/v1/workflow-templates`: every step needs a `name`
  (`422` instead of a generated "Step N"). A job step needs `job_template_id`,
  an approval step `approval_rule_id`; `job_template_id` is ignored on approval
  and pause steps. Job templates that do not exist for the caller answer
  `422`, visible ones the caller may not operate `403`, both naming them in
  `error.job_template_ids`. `steps` must be a list; `steps: []` removes all
  steps, a missing or null `steps` keeps them. As before, replacing the steps
  also deletes the step records of every earlier and running run of the
  workflow, and a running run then stops advancing until it is canceled;
  removing a step on the workflow page does the same for that step. Let runs
  finish, or cancel them, before changing the steps.
- Workflow templates, workflow jobs and approvals are team-scoped: lists and
  `meta.total` leave out what the caller may not see, single resources answer
  `403`. `POST /api/v1/workflow-templates/{id}/launch`,
  `POST /api/v1/workflow-jobs/{id}/cancel` and `/resume` answer `403` without
  operator access to the project of every job step, checked before the run's
  state. A refused launch names the job templates in
  `error.job_template_ids` only to callers who may see the workflow; others
  get `You may not launch this workflow.` without them.
- `GET /api/v1/workflow-jobs/{id}` adds `steps[].error`.
- `POST /api/v1/approvals/{id}/approve` and `/reject` answer `403` for a
  request the caller may not see, before checking the approver list. A
  caller who is not an eligible approver, or who decides on a request that is
  already resolved, now gets the usual error shape,
  `403 {"error": {"message": "You are not eligible to decide on this request."}}`,
  instead of `{"name": "Forbidden", "message": "...", "code": 0, "status": 403}`.
  Clients that read the top-level `message` must read `error.message`.
- The analytics endpoints count only what the caller may see.
- `POST /api/v1/jobs/{id}/cancel` checks access before the job's state: a
  caller without operator access gets `403`, not `409`, for a finished job.
- `POST` and `PUT /api/v1/schedules`: `403` for a job template the caller sees
  but may not operate, `422` "The selected job template does not exist." for
  an unknown, deleted or invisible one; `PUT` also checks a new
  `job_template_id`. `created_by` is ignored.
- Schedules return `created_by`, the user they run as, and job templates
  `created_by`. Job and workflow templates return `has_trigger_token` and
  `trigger_user_id`, the user a trigger runs as (`null` without a token), only
  to callers who may change the template: `job-template.update`
  (`workflow-template.update`) and operator access to its project (the
  project of every job step). For everyone else both keys are absent. The
  token itself is never returned.
- `DELETE /api/v1/users/{id}` answers `409` instead of `500` when other
  records still refer to the user, and keeps the user's roles.
- `PUT /api/v1/users/{id}` with `is_superadmin: false` on the only superadmin
  answers `422` "Cannot demote the only superadmin." and changes nothing. The
  web UI already refused this, and `DELETE` refuses to delete the only
  superadmin.
- `/trigger/fire`, `/trigger/{token}` and `/trigger/fire-workflow` answer
  `403 {"error": "Launch refused."}` when the user the trigger runs as may not
  launch. `extra_vars` of `/trigger/fire-workflow` reach the start step only,
  as before; the documentation used to say every job step.
- The OpenAPI spec now describes workflow templates, workflow jobs, approvals
  and triggers with named schemas, and documents `POST /trigger/{token}`.

**Database and runners.** Three migrations run when the app container starts.
`m000077_000000_add_workflow_team_scoping` adds
`workflow_job_step.error_message` and `trigger_token_created_by` to
`job_template` and `workflow_template`.
`m000078_000000_clear_step_targets_of_other_types` removes the job template
of approval and pause steps and the approval rule of job and pause steps,
comparing the type exactly; steps of another type keep both.
`m000079_000000_remove_orphaned_role_assignments` removes the role
assignments of users who no longer exist, which the web UI left behind when
it deleted a user; they counted as users of the role and as approvers of
role-based approval rules. It prints how many it removed, and nothing else
needs to be done. Like `created_by`, `trigger_token_created_by` keeps a user
from being deleted while a template's current trigger token is theirs;
disable the user instead, or revoke the token first. Deleting a job or
workflow template revokes its token. No runner update is needed. Dev
checkout: after `git pull`, run `docker compose up -d --force-recreate` (or
`docker compose restart app queue-worker`) so that `app` runs the migrations
and the long-lived queue worker loads the new code.

## After updating from 2.7.x or older: vault scan, vault passwords on runners

**Vault files are scanned.** Every sync now scans the project checkout for
ansible-vault content without decrypting it, and checks whether each job
template's vault password opens the encrypted files the template probably
loads. Existing projects get their first scan at the next sync; manual
projects, which never sync, at their next save or with **Rescan** on the
project page (or `POST /api/v1/projects/{id}/vault/scan`). The project page
shows a **Vault files** card; templates whose vault password does not fit,
that load damaged vault files, or whose check could not cover everything get
a warning on their page, on the launch page and in the API. Warnings never
block a job. The checks of one sync, rescan or save share a time budget of
30 seconds. See [credentials.md](credentials.md#vault-files-in-your-repository).

**Vault passwords on runners.** Each project now has a setting for the vault
settings of the repository's `ansible.cfg`. Existing projects keep "Ansilume
and repository", the behaviour so far; new projects start with "Ansilume
only", where runners ignore the repository's `vault_password_file`,
`vault_identity_list`, `ask_vault_pass` and `vault_id_match`. Before
switching a project, check its vault card: templates that relied on a
password file or script in the repository need their vault password attached
in Ansilume. Every switch is audited.

**Update the runners.** "Ansilume only" needs runners of 2.8 or newer; older
runners keep applying the repository's settings, and the vault card names
them.

- Prebuilt images: `docker compose pull && docker compose up -d` updates the
  bundled runner.
- External runners: deploy the new `ghcr.io/ansilume/ansilume-runner` image.
- Runners installed without Docker: `git pull && composer install --no-dev
  --optimize-autoloader`, then restart the process
  (`sudo systemctl restart ansilume-runner`).
- Dev checkout: after `git pull`, run `docker compose up -d --force-recreate`.
  The containers bind-mount the code, but `app` runs the migrations only when
  it starts, and `queue-worker` and the runners are long-lived processes that
  keep the old code until they restart; without the restart the queue worker
  never scans after a sync. `docker compose restart app queue-worker runner-1
  runner-2` does the same.

No Dockerfile or entrypoint change is needed.

**Fixes that change behaviour:**

- Moving an inventory into another project now needs operator access to the
  new project as well (403 otherwise), in the web UI and with
  `PUT /api/v1/inventories/{id}`.
- A git project without a repository URL fails its sync right away instead of
  staying on "syncing".
- Syncs no longer fail at random when the queue worker's heartbeat interrupts
  git output, and deleted job templates are no longer linted.
- "Parse Inventory" no longer accepts an inventory path that resolves into a
  sibling project directory with the same prefix (for example `projects/12`
  for project 1).
- An inventory with an unknown project id is rejected with a validation error
  (`422` in the API) instead of failing with a server error.
- Launches that skip the launch page (the dashboard's quick launch, relaunch)
  show the template's warnings as a notice on the job page.
- `PUT /api/v1/projects/{id}` with an empty `vault_password_source` is rejected
  (`422`) instead of switching the project to "Ansilume only".

**API contract change:** `Project` gains `vault_password_source` (writable)
and `vault_scanned_at`, and the documented schema now matches the response
(`status` and `last_synced_at`; there is no `updated_at`). New endpoints
`GET /api/v1/projects/{id}/vault` and `POST /api/v1/projects/{id}/vault/scan`.
`POST /api/v1/jobs` answers with the template's `warnings` next to `data`.
Job templates can carry the warnings `vault_password_mismatch`,
`vault_password_missing`, `vault_file_damaged` and `vault_check_incomplete`,
also as `?warning=` filters. Runners carry `capabilities`.

## After updating from 2.6.0 or older: vault passwords, inventories, runner transport

**One vault password per job template.** Ansible gets one vault password from
Ansilume, and the runner used to ignore any further vault credential without
a word. Saving or cloning a template with two is now rejected, in the form and
with `422` in the API. Templates that already have two keep running with the
one that takes precedence; their page says which one is ignored, and their
next save is rejected until one is removed. Changing a credential's type to
Vault Secret is rejected while a template using it already has another vault
password.

**Assigning a vault password to several job templates.** The page of a vault
password has **Assign to job templates**: it replaces another vault password
in place and fixes templates that have two. The API equivalent is
`POST /api/v1/credentials/{id}/job-templates`.

**File and dynamic inventories must come from the template's project.** The
runner checks out only the template's project, so such an inventory of
another project was never read; jobs used a same-named file of the wrong
project or none at all. Saving a new template with such an inventory, or
changing a template's project or inventory so that it ends up with one, is
rejected; existing templates keep running and show a warning. Changing an
inventory's type or project is rejected when templates of another project
would then use it.

**Runner transport is visible.** The runner group page, the Runners API and
`bin/diagnose` show whether each runner connects over HTTPS, over plain HTTP
from a trusted network, or over plain HTTP from outside, where credentials
travel in clear. Trusted networks default to loopback and the private ranges;
set `RUNNER_TRUSTED_NETWORKS` to change them (a value replaces the defaults).
A TLS reverse proxy in front of Ansilume should set `X-Forwarded-Proto` and
`X-Forwarded-For`. No runner image update is needed for any of this.

**Team scoping on job template saves.** Saving a job template now checks the
project it moves to, not only the one it comes from, and cloning needs operate
access to the template's project (view access was enough before). A new or
changed inventory must be one the user may see; an inventory of another team's
project is reported as not existing. Templates that already use such an
inventory keep saving as long as the inventory stays. Unknown projects, runner
groups and approval rules are validation errors instead of server errors.

**Find what needs fixing.** The job template list shows a banner per warning
with a link to the affected templates; the API offers
`GET /api/v1/job-templates?warning=multiple_vault_credentials` and
`?warning=inventory_other_project`, and every job template carries a `warnings`
list.

**API contract change:** `POST` and `PUT /api/v1/job-templates` answer `422`
in the cases above, also for a `PUT` that leaves `credential_ids` out on a
template with two vault passwords, and for unknown or hidden references. A
`PUT` that moves a template into a project the caller may not operate answers
`403`. `PUT /api/v1/credentials/{id}` and `PUT /api/v1/inventories/{id}` answer
`422` for the type changes described above.

## After updating from 2.5.2 or older: credentials

**Jobs no longer run without a credential they need.** A credential that
was deleted after a job was launched, or whose secret cannot be decrypted,
used to be skipped: the job ran without it, for example as the wrong user or
without its vault password. Such a job now fails before it starts. The job
log names the credential and what to do; see
[troubleshooting.md](troubleshooting.md#job-aborted-before-execution-credentials-could-not-be-used).

**The primary credential comes first.** Jobs applied a template's
credentials in the order the credentials were created, not primary first.
An additional SSH key, password or vault credential that was older than the
primary one took `--user`, `--private-key` or `--vault-password-file`. Jobs
now apply the primary credential first, then the additional ones as listed
on the template. Check templates that combine several credentials of the
same kind. Changing `credential_id` over the API also left the old primary
attached; it is now detached.

**SSH passwords reach Ansible.** Username/password credentials only set
`ANSIBLE_SSH_PASS`, which ansible-core never reads, so password logins
failed. The runner now hands the password over in a private file. The fix
runs on the runner, so update the runner image as well: `docker compose
pull` covers the bundled runners, and runners on other hosts need the new
`ansilume-runner` image.

**Credentials need their secret.** Creating a credential without the secret
of its type, or changing its type without entering the new type's secret,
is rejected in the form and the API with `422`. Existing credentials without
a secret keep working as before, and their page flags the secret as
"Missing". A credential whose secret cannot be decrypted, for example after
`APP_SECRET_KEY` changed, is flagged as well.

**Deleting a credential in use needs a second confirmation.** The
credential page lists where a credential is used. **API contract change:**
`DELETE /api/v1/credentials/{id}` answers `409` with `error.used_by` while a
job template, a project or a waiting job uses the credential. Add
`?force=1` to delete it anyway. Scripts that delete credentials must handle
the `409` or pass `force=1`.

Other API changes:

- `POST /api/v1/jobs` accepts `job_template_id`, as documented. `template_id`
  still works. Without either, the answer is now `422` instead of `404`.
- `GET /api/v1/jobs/{id}`, `POST /api/v1/jobs` and the cancel endpoint
  return the job's `credentials`. Job templates return `credential_ids`,
  `credentials` and `runner_group_id`, and accept `credential_ids`.
- Credentials return and accept `env_var_name`. `GET /api/v1/credentials/{id}`
  adds `secret_status` and `used_by`.
- `DELETE /api/v1/job-templates/{id}` is a soft delete, like in the web UI.
  Jobs keep their link to the template.

The audit log now records which runner started a job and with which
credentials, which fields of a credential changed and whether its secret
was replaced, and which credentials were attached to or detached from a
template. None of these entries contain secrets.

## After updating from 2.5.1 or older: vault content stays encrypted on the server

**"Parse Inventory" and lint no longer use a repository's vault settings.**
Until now both honoured the project's `ansible.cfg`. With
`vault_password_file` or `vault_identity_list` pointing at a script, the
server ran that script, which is repository code, inside the app or
queue-worker container. With a committed password file, it decrypted
vaulted `group_vars`, `host_vars` or inventory files and cached the
plaintext, which everyone who can open the inventory could read. Both now
run with a random decoy password; see
[troubleshooting.md](troubleshooting.md#parse-inventory-or-lint-mentions-vault-encrypted-content)
for what the inventory and lint pages show instead.

The update clears every cached parse result; click "Parse Inventory" again
to rebuild it. If a file or dynamic inventory had vaulted `group_vars`,
`host_vars` or an encrypted source whose password was reachable on the
server (a committed password file, a password script, or an
`ANSIBLE_VAULT_PASSWORD_FILE` set on the server), treat those values as
disclosed to everyone with view access and rotate them. If people you do
not fully trust could push to a project repository, also check its vault
password scripts: they ran on the server.

## After updating from 2.5.0 or older: API permissions, runner tokens

**The REST API enforces the same permissions as the web UI.** Until now
several endpoints checked no permission at all: workflow templates and
workflow jobs, notification templates, approval rules and approvals,
analytics, and the read endpoints of credentials, schedules, runners, runner
groups, projects, inventories, job templates and jobs. Every endpoint now
requires the permission of the matching web page and answers `403` without
it. What existing tokens notice:

- Viewer tokens can no longer list schedules (that needs `job.launch`, as in
  the web UI) or export analytics as CSV (`analytics.export`).
- Tokens of users with a custom role need that role's view permissions for
  reads, for example `project.view`.
- Tokens of disabled users are rejected with `401`. Before, their requests
  continued as a guest.

The default roles keep everything they can do in the web UI.

**Confirm dialogs no longer run names as code.** A runner name with a double
quote could inject HTML attributes into the runner group page (stored
cross-site scripting), and an apostrophe in a token, role or team name could
break out of a confirm dialog's JavaScript. Runner names come from
self-registration, so anyone with the bootstrap secret could plant one. If a
runner group lists runners with unusual names, delete them and rotate
`RUNNER_BOOTSTRAP_SECRET`.

**Runner token resets are audited and shown.** When a runner registers again
under an existing name, the server issues a new token and revokes the old
one. This is now logged as `runner.reregistered` and shown on the runner group
page and in the Runners API. The bundled runners of the prebuilt compose file
and the deploy role keep their token in a named volume, so recreating them no
longer re-registers them. Quickstart `--update` downloads the new compose
file; manual prebuilt updates must download it as well.

**The OpenAPI spec version follows the app version.** `info.version` in
`/openapi.yaml` is now the Ansilume version instead of a separate number.

## After updating from 2.4.6 or older: runner network, Redis password, maintenance

**Bundled runners get their own network.** Playbooks run on runners, and until
now the bundled runners shared one Docker network with every other service.
A playbook could reach php-fpm on `app:9000` (FastCGI has no authentication,
so that meant running PHP code inside the app container), the database, and
Redis. Runners now sit on a separate `runners` network that only nginx joins;
they still reach the server through `API_URL=http://nginx` and keep normal
outbound access for playbooks and git.

- Quickstart `--update` downloads the new compose file automatically.
- Manual prebuilt updates must download the new `docker-compose.prebuilt.yml`
  before `docker compose up -d`, otherwise the runners stay on the shared
  network.
- If a playbook or a git remote addressed another container on the old
  network (for example a Gitea container), attach that container to the
  `runners` network or reach it through a host name instead.
- The Ansible deploy role now runs its runners from the standalone runner
  image in build mode too, without mounting the install directory (for
  deployments from a git checkout or a release archive only since the
  update after 2.12.1, see
  [After updating from 2.12.1 or older](#after-updating-from-2121-or-older-base-images-the-deploy-role-nginx-130)). Until now
  they mounted it read-write, so playbooks could read `.env` and change the
  application code. The runners clone git projects themselves; a manual
  project whose path only exists on the server no longer runs on them. In
  prebuilt mode the role now shares the project and asset volumes like
  `docker-compose.prebuilt.yml`; before, nginx could not serve the published
  assets.
- In a git checkout, the dev-only ports (database, Redis, adminer, mailhog,
  swagger) now bind to `127.0.0.1`. Set `DEV_BIND_ADDRESS=0.0.0.0` in `.env`
  to reach them from another machine on a trusted network. The runners of a
  git checkout still mount the source tree, so playbooks there can read
  `.env` and change the code. Use that setup for development only.

**Redis can require a password.** Set `REDIS_PASSWORD` in `.env`; the bundled
Redis container then enforces it and every Ansilume connection authenticates.
Quickstart (`--update` and fresh installs) generates one for installations that
use the bundled Redis, after pulling the images and only once the pulled app
image supports it, so an older image never locks itself out. For an external
Redis it adds an empty value; set it to that server's password. For manual
updates, pull the new images first, then add a line like this to `.env` before
`docker compose up -d`:

```bash
echo "REDIS_PASSWORD=$(openssl rand -hex 32)" >> .env
```

Use a value without `$`, because docker compose interpolates it. In a git
checkout the containers read `.env` themselves, so after changing
`REDIS_PASSWORD` run `docker compose up -d --force-recreate` once; otherwise
the long-running queue-worker keeps connecting with the old setting. To roll back
to an older release, roll back the compose file together with the images, or
empty `REDIS_PASSWORD` first: older releases ignore it while the new Redis
service enforces it.

**Queue messages are allowlisted.** The queue-worker only accepts Ansilume's
own job messages. Anything else in the queue is logged and dropped instead of
being unserialized.

**Prebuilt installations run the maintenance tasks.** The schedule-runner of
the prebuilt compose file and of the Ansible deploy role now also runs
`php yii maintenance/run` every minute, as git checkouts always did. It
recovers project syncs stuck in `syncing` and applies the artifact retention
settings.

**`RUNNER_MODE` and `RUNNER_DOCKER_IMAGE` are gone.** They only applied to an
execution path inside the queue-worker that no longer ran any jobs. Leftover
values in `.env` are ignored.

## After updating from 2.4.5 or older: playbook environment and exposed secrets

**Playbooks no longer inherit the runner's environment.** They only see
`PATH`, locale, proxy and CA settings, `ANSIBLE_*` variables and the env vars
of attached Token credentials. If a playbook reads variables you set on the
runner (`lookup('env', ...)`, cloud SDK credentials), list their names in
`RUNNER_ENV_PASSTHROUGH` on the runner, or better, move secrets into Token
credentials. The runner logs at start which variables it does not forward.
See [runners.md](runners.md#what-playbooks-can-see).

Lint and inventory parsing on the server now see the same restricted set:
`PATH`, locale, proxy and CA settings and `ANSIBLE_*` variables. (Since the
release after 2.5.1 they never get a vault password at all, see above.)

Update **every runner image** as well. Old runner images keep passing their
full environment, including `RUNNER_BOOTSTRAP_SECRET`, to playbooks. Git
checkouts need `docker compose up -d --build` once, because the PHP images
gained the FFI extension.

**Check whether secrets were exposed.** Up to 2.4.5, `ansible-lint` ran with
the full server environment, and lint runs code from the project repository
(for example a vault password script referenced from the repo's
`ansible.cfg`). Lint runs automatically when a job template is saved and after
every project sync. If anyone you do not fully trust could change a repository
that Ansilume syncs, treat these as exposed and rotate them:

- `DB_PASSWORD` and `DB_ROOT_PASSWORD`
- `SMTP_PASSWORD` and `LDAP_BIND_PASSWORD`, if set
- `COOKIE_VALIDATION_KEY` (logs out all users)
- `RUNNER_BOOTSTRAP_SECRET` (update every runner afterwards)
- any other secret you put into `.env` or the server containers' environment
- `APP_SECRET_KEY`: changing it makes all stored credentials unreadable, and
  there is no re-encryption command yet, so every credential has to be entered
  again. Rotate it, and the secrets stored in your credentials, if the
  repositories were not under your control.

Playbook authors could also read `RUNNER_BOOTSTRAP_SECRET` on runners that have
it set, and on the official runner image they still can (see
[runners.md](runners.md#what-playbooks-can-see)). Rotating it does not help
against that; give such runners a `RUNNER_TOKEN` instead.

---

## After updating from 2.4.4 or older: clean up log files and rotate secrets

Releases up to and including **2.4.4** had Yii's default `logVars` enabled on
every log target. Whenever an error or warning was logged, Yii appended the
complete `$_SERVER` context to `runtime/logs/app.log` — including
`APP_SECRET_KEY`, `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `COOKIE_VALIDATION_KEY`
and `RUNNER_BOOTSTRAP_SECRET` from the container environment. This affected
both the prebuilt images and git checkouts.

The current release disables context dumping, but existing log files still
contain the old entries. After the update:

1. **Truncate the old logs** (inside the app container, or on the host for a
   git checkout where `runtime/` is bind-mounted):

   ```bash
   docker compose exec app sh -c 'for f in /var/www/runtime/logs/app.log*; do : > "$f"; done'
   ```

2. **Rotate the secrets** if those log files were ever copied, attached to a
   bug report, or shipped to a central log store: generate new values for
   `APP_SECRET_KEY`, `COOKIE_VALIDATION_KEY` and `RUNNER_BOOTSTRAP_SECRET` in
   `.env` (`openssl rand -hex 32`), change the database password, then
   `docker compose up -d`. Note that rotating `APP_SECRET_KEY` requires
   re-entering stored credentials, and rotating `RUNNER_BOOTSTRAP_SECRET`
   requires updating every external runner's configuration.

Diagnostics output produced by `bin/diagnose` was never affected — it
redacts secrets before printing.

---

## Rollback

If an update causes problems:

1. **Restore your `.env` backup** if it was modified.
2. **Pin a specific version**: set `ANSILUME_IMAGE_TAG=2.10.1` in `.env` when your `docker-compose.yml` tags the images with `${ANSILUME_IMAGE_TAG:-latest}`, or edit the image tags in `docker-compose.yml` (e.g., change `:latest` to `:2.10.1`; the image tags have no leading `v`, unlike the git tags such as `v2.10.1`). A git checkout runs `git checkout v2.10.1` instead. Remove the pin again to receive updates: while it is set, every update stays on that version.
3. **Restart** with `docker compose up -d`. An installation the quickstart made from source restarts with `docker compose -f docker-compose.prebuilt.yml up -d`: there a plain `docker compose up -d` starts the development stack of `docker-compose.yml`.
4. **Restore your database** if a migration caused issues:

```bash
docker compose exec -T db sh -c 'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' < backup.sql
```

A backup taken after the update to encrypted survey password answers
(migration `m000081`) had run needs the schedule-runner stopped during the
restore and `php yii maintenance/reset-survey-secret-scrub` afterwards, see
**Finished jobs are encrypted in the background** under
[After updating from 2.8.1 or older](#after-updating-from-281-or-older-encrypted-password-answers-trigger-tokens-in-a-header-logs-without-secrets).

To roll back from the update to approvals and workflows (migrations
`m000082` to `m000085`), restore the backup taken before it, see
**Database and deployment** under
[After updating from 2.9.0 or older](#after-updating-from-290-or-older-approvals-and-workflows).

To roll back from 2.11.0 (migration `m000086`), revert its migration
before you deploy the older version, see **Database and deployment** under
[After updating from 2.10.1 or older](#after-updating-from-2101-or-older-workflow-steps-and-waiting-runs).

To roll back from the update that leaves runner management to admins
(migration `m000087`), see **Database and deployment** under
[After updating from 2.11.0 or older](#after-updating-from-2110-or-older-only-admins-manage-runners):
the older version keeps the roles as the migration left them.

To roll back from 2.12.0 (migration `m000088`), see **Database and
deployment** under
[After updating from 2.11.1 or older](#after-updating-from-2111-or-older-approval-rules-for-inventories):
2.11.1 runs on the schema 2.12.0 leaves, but ignores the approval rules of
inventories, and cannot delete an approval rule that an inventory still
names. Remove the rules of the inventories, or revert the migration,
before you deploy 2.11.1: once it runs, its `migrate/down` cannot revert
`m000088`.

To roll back from the update after 2.12.2 (migration `m000089`, which
computes the next runs of schedules anew), see the end of
[After updating from 2.12.2 or older](#after-updating-from-2122-or-older-php-83-cron-expressions-unreadable-files):
2.12.2 needs nothing, but to go back further, revert `m000089` first, with
the release that has it; `migrate/down 2` there reverts `m000088` as well.

To roll back from the update after 2.13.1 (migration `m000090`, which
computes the next runs of schedules anew with the time zone data of PHP
8.5), see the end of
[After updating from 2.13.1 or older](#after-updating-from-2131-or-older-php-85-time-zone-data-csv-exports-whole-numbers):
2.13.1 needs nothing, but to go back further, revert `m000090` first, with
the release that has it; `migrate/down 2` there reverts `m000089` as well.
The images of 2.13.1 run PHP 8.3 and bring the brotli flaw back (see
**The images of 2.13.1 carry a brotli flaw** there): pin them only for as
long as you must. A runner installed without Docker that runs PHP 8.5
goes back as that section says.

To roll back from the update after 2.14.0 (Redis 8.10, and the migrations
`m000091` to `m000094`), revert its migrations with that release before you
start 2.14.0 (`migrate/down 4`: once 2.14.0 runs, it cannot revert them),
delete the Mattermost templates and those of channels of your own, keep the
compose file of the newer release with its notification-worker off, and pin
the images (a source installation started from `docker-compose.yml`, which
builds its images: `git checkout v2.14.0`, then
`git checkout main -- docker-compose.yml docker/mysql/my.cnf`, as the
compose file of `main` runs MariaDB 12.3 since the update after 2.17.2).
2.14.0 brings back the flaw of
its notification channels that the newer release fixes: pin it only for as
long as you must. See **Going back** at the end of
[After updating from 2.14.0 or older](#after-updating-from-2140-or-older-redis-810-outbound-http-workflow-notifications-mattermost-lint-in-the-background-recovered-failures).
The compose files of 2.14.0 and older run Redis 7.2, which cannot load the
data of Redis 8.10 in the volume `redis_data`: it exits with
`Can't handle RDB format version 15` until you remove its container and
that volume, which signs everyone out once more.

To roll back from the update after 2.15.1 (PHP 8.5.13, and the migration
`m000095`, which computes the next runs of the schedules in Cuba anew),
see **Going back** at the end of
[After updating from 2.15.1 or older](#after-updating-from-2151-or-older-php-8513-schedules-in-cuba):
2.15.1 needs nothing, but to go back further, revert `m000095` first, with
the release that has it; `migrate/down 5` there reverts `m000094` to
`m000091` as well, as going back to 2.14.0 needs, and `migrate/down 6`
`m000090` too, as going back to 2.13.1 or older needs. The prebuilt images of
2.15.1 run PHP 8.5.12, with the flaws that 8.5.13 fixes, and run the
schedules in Cuba an hour late until 2027-03-14: pin them only for as long
as you must.

To roll back from the update after 2.15.3 (the reader of project files, a
job's commit and the directories of manual projects; the migrations
`m000096` and `m000097`), revert its migrations with that release before
you start 2.15.3: `migrate/down 2` reverts `m000097` and `m000096`, which
2.15.3 cannot revert once it runs. See **Going back** at the end of
[After updating from 2.15.3 or older](#after-updating-from-2153-or-older-project-files-a-jobs-commit-manual-project-directories):
`migrate/down 7` there reverts `m000095` and the four migrations of 2.15.0
as well, as going back to 2.14.0 needs, and `migrate/down 8` `m000090`
too, as going back to 2.13.1 or older needs. 2.15.3 lets operators set the
directories of manual projects again: pin it only for as long as you must.

To roll back from the update after 2.16.0 (the rules for playbooks, the
source paths of inventories and limits; no migration), pin 2.16.0: it
needs nothing else. See **Going back** at the end of
[After updating from 2.16.0 or older](#after-updating-from-2160-or-older-playbooks-inventory-paths-and-limits-stay-inside-the-project).
2.16.0 runs the playbooks of other projects' checkouts and reads files of
the runners through the source path and the limit again: pin it only for
as long as you must.

To roll back from the update after 2.16.2 (MariaDB 10.11.20 of the
bundled database; no migration), pin 2.16.2: it needs nothing else, and
the database stays on 10.11.20. See **Going back** at the end of
[After updating from 2.16.2 or older](#after-updating-from-2162-or-older-mariadb-101120).

To roll back from the update after 2.18.0, which moves the framework to
yiisoft/yii2 2.0.56, pin 2.18.0: it needs nothing else for the framework,
but brings back the eleven advisories that 2.0.56 fixes. See **Going
back** at the end of
[After updating from 2.18.0 or older](#after-updating-from-2180-or-older-yii-2056-security-fixes-of-the-framework).

To roll back from the update after 2.18.0 (each two-factor code accepted
once, and the migration `m000099`, which adds the column
`user.totp_last_used_step`), pin 2.18.0: it ignores the column, so the
migration needs no revert. See **Going back** at the end of
[After updating from 2.18.0 or older](#after-updating-from-2180-or-older-a-two-factor-code-signs-in-once).

The same update moves the queue to yii2-queue 3.0. Going back to 2.18.0
needs nothing for it: the project syncs, lint runs and notification
deliveries queued in Redis run on either release. See **Going back** at
the end of
[After updating from 2.18.0 or older](#after-updating-from-2180-or-older-the-queue-runs-on-yii2-queue-3).

To roll back from the update after 2.17.2 (MariaDB 12.3, and the
migration `m000098`, which converts the tables to `utf8mb4_unicode_ci`),
pin 2.17.2 and keep the compose file of the newer release: it needs
nothing else, the migration needs no revert, and the database stays on
MariaDB 12.3 (a source installation started from `docker-compose.yml`,
which builds its images: `git checkout v2.17.2`, then
`git checkout main -- docker-compose.yml docker/mysql/my.cnf`). MariaDB
10.11, which the compose files of 2.17.2 and older run, cannot start on
the data of 12.3 (`FATAL ERROR: Upgrade failed`) and comes back only from
a backup. See **Going back** at the end of
[After updating from 2.17.2 or older](#after-updating-from-2172-or-older-mariadb-123).

To roll back from the update after 2.17.1 (Redis 8.12; no migration),
pin 2.17.1 and keep the compose file of the newer release: it needs
nothing else, and Redis stays on 8.12 (a source installation started from
`docker-compose.yml`, which builds its images: `git checkout v2.17.1`,
then `git checkout main -- docker-compose.yml docker/mysql/my.cnf`, as
the compose file of `main` runs MariaDB 12.3 since the update after
2.17.2). The compose files of 2.17.1 and
older run Redis 8.10, which cannot load the data of Redis 8.12 in the
volume `redis_data`: it exits with `Can't handle RDB format version 17`
until you remove its container and that volume, which signs everyone out.
See **Going back** at the end of
[After updating from 2.17.1 or older](#after-updating-from-2171-or-older-redis-812).

To roll back from the update after 2.17.0 (the tools of the development
stack; no migration), installations of the prebuilt images change nothing,
and a git checkout runs `git checkout v2.17.0`. See **Going back** at the
end of
[After updating from 2.17.0 or older](#after-updating-from-2170-or-older-the-tools-of-the-development-stack).

To roll back from the update after 2.17.0 (the database's health check
and backup; no migration), pin 2.17.0: it needs nothing else. See **Going
back** at the end of
[After updating from 2.17.0 or older](#after-updating-from-2170-or-older-the-databases-health-check-and-backup).

To roll back from the update to Ansible 15 on ansible-core 2.22 (no
migration), pin 2.16.5: it needs nothing else; runners without Docker go
back to the distribution's Ansible. See **Going back** at the end of
[After updating from 2.16.5 or older](#after-updating-from-2165-or-older-ansible-15-on-ansible-core-222).

To roll back from the update after 2.16.4 (Composer 2.11 and dependency
fixes; no migration), pin 2.16.4: it needs nothing else. See **Going back**
at the end of
[After updating from 2.16.4 or older](#after-updating-from-2164-or-older-composer-211-dependency-fixes-queue-jobs-of-a-worker-that-stopped).
2.16.4 brings back the dependencies with their advisories and drops the
queue jobs of a worker that stopped: pin it only for as long as you must.

---

## Automated updates

For automated or scheduled updates, use the `--update` flag in a cron job or CI pipeline:

```bash
# Example: update every night at 3 AM
0 3 * * * cd /opt/ansilume && curl -fsSL https://raw.githubusercontent.com/ansilume/ansilume/main/bin/quickstart | bash -s -- --update >> /var/log/ansilume-update.log 2>&1
```

Consider adding a health check after the update and alerting on failure.

---

## Production updates via Ansible

If you deployed with the Ansible role in `deploy/`, run the playbook again to update:

```bash
cd deploy
ansible-playbook site.yaml -i inventory/production.yaml --ask-vault-pass
```

The role pulls the latest images, restarts services, and waits for health checks. See [deployment.md](deployment.md) for details.

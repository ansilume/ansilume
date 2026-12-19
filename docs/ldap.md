# LDAP / Active Directory Integration

Ansilume can authenticate users against an external LDAP or Active Directory
server in addition to its built-in local accounts. This is an **optional addon**
— with `LDAP_ENABLED=false` (the default) Ansilume behaves exactly as before
and only the local password path is active.

When enabled, Ansilume:

- Looks up users in the directory by `sAMAccountName` (AD) or `uid` (OpenLDAP).
- Verifies passwords by attempting an LDAP bind as the user.
- Auto-provisions a local `user` row on first successful bind (configurable).
- Maps directory group membership to Ansilume RBAC roles, while
  `LDAP_ROLE_MAPPING` maps a group (see [Groups and roles](#groups-and-roles)).
- Re-syncs attributes and group membership on every login, plus an optional
  cron-driven full sync that disables users removed from the directory, and
  those Active Directory disabled or let expire.

Local accounts and LDAP accounts coexist. The `auth_source` column on each
user record decides which path is consulted, and it is **immutable once set**.

---

## Container images

LDAP needs PHP's `ldap` extension in the container that signs users in and
runs `php yii ldap/*`: the app container, whose image the queue-worker and
the schedule-runner share.

- The prebuilt app image `ghcr.io/ansilume/ansilume` has it from 2.11.0
  on. Up to 2.10.1 it had none: with `LDAP_ENABLED=true` and a host and
  base DN set, the sign-in of LDAP users showed the error page, and
  `ldap/test-connection`, `ldap/test-user` and `ldap/sync` stopped with
  `Error: PHP ldap extension is not loaded.` (see
  [troubleshooting.md](troubleshooting.md#ldap-fails-php-ldap-extension-is-not-loaded)).
  This concerns `docker-compose.prebuilt.yml`, both modes of the quickstart,
  which both run `docker-compose.prebuilt.yml`, and the Ansible deploy role
  with `ansilume_use_prebuilt_images: true`. Use 2.11.0 or later with LDAP.
- A git checkout (`docker-compose.yml`, built from `docker/php/Dockerfile`)
  and the deploy role's default build mode have had it since 2.1.11, the
  release that brought LDAP.
- The runner image `ghcr.io/ansilume/ansilume-runner` has no `ldap`
  extension and needs none: runners never contact the directory.

Check a running installation with
`docker compose exec app php -m | grep -x ldap`, which prints `ldap`.

---

## How it works

```
┌──────────┐   1. submit credentials   ┌──────────────┐
│  User    │ ────────────────────────► │   Ansilume   │
└──────────┘                           │  LoginForm   │
                                       └──────┬───────┘
                                              │ 2. local row?
                                ┌─────────────┴────────────┐
                                ▼                          ▼
                       auth_source=local          auth_source=ldap
                                │                          │
                                │                          │ 3. LdapService
                                ▼                          ▼
                         bcrypt verify              ┌──────────────┐
                                                    │  Directory   │
                                                    │ (AD/OpenLDAP)│
                                                    └──────┬───────┘
                                                           │ 4. service bind
                                                           │ 5. find user
                                                           │ 6. bind as user
                                                           │ 7. read groups
                                                           ▼
                                                    LdapUserProvisioner
                                                           │
                                                           │ 8. upsert user
                                                           │ 9. reconcile RBAC
                                                           ▼
                                                       Local DB
```

The directory password is **never stored** in Ansilume. The `password_hash`
column for an LDAP user contains the sentinel value `!ldap` against which
`password_verify()` always returns false, so the local bcrypt path can never
authenticate an LDAP account, regardless of how the row was tampered with.

---

## What it does not do

Know these limits before you plan an Active Directory sign-in with it:

- **No Kerberos, no single sign-on, no SASL.** Users type their password
  into Ansilume's sign-in form; Ansilume binds with it (a simple bind) and
  forgets it. There is no Integrated Windows Authentication, no SPNEGO, no
  SAML or OpenID Connect, and the service account binds the same way.
- **Simple bind over TLS only.** Use `ldaps` or `starttls`: a simple bind
  sends the password as it is, so `none` belongs on test directories only.
  A domain whose controllers require LDAP signing (**Domain controller:
  LDAP server signing requirements** = Require signing) refuses a simple
  bind without TLS (`Strong(er) authentication required`) and takes it over
  TLS. Every domain controller of
  `LDAP_HOST` then needs a certificate that your CA issued and that names
  it (see [TLS and the CA of your directory](#tls-and-the-ca-of-your-directory)).
- **Accounts that cannot use a password cannot sign in.** A member of
  **Protected Users** (refused with `52f`), an account that requires a smart
  card, and an account whose **Log On To** list does not name the domain
  controllers (`531`) are refused, as [What a refused sign-in
  records](#what-a-refused-sign-in-records) says. Sign such users in with a
  local account, or keep the accounts that use Ansilume out of those
  restrictions.
- **One domain.** The user and group searches run under one base DN on the
  domain controllers of `LDAP_HOST`. Users of other domains of the forest
  are found only through a Global Catalog, and then only with the limits
  of [Global Catalog and read-only domain controllers](#global-catalog-and-read-only-domain-controllers).
- **No trusts, no foreign security principals.** A user of a trusted
  domain or forest appears in a group of yours only as a foreign security
  principal (`CN=S-1-5-…,CN=ForeignSecurityPrincipals,…`), which the group
  filter does not match with the user's DN: such users cannot sign in, and
  their groups map no role. A search that the directory answers with a
  referral to another domain fails (`lookup failed`).

---

## Configuration

All LDAP settings are environment variables. See the `# LDAP / Active
Directory` block in [`.env.example`](../.env.example) and
[`.env.prod.example`](../.env.prod.example) for the full list; an
installation in the quickstart's download mode has neither file (its `.env`
holds no LDAP setting), so add the settings below to the end of its `.env`.

### Minimum viable config (Active Directory)

```env
LDAP_ENABLED=true
LDAP_HOST=dc01.corp.example.com
LDAP_PORT=636
LDAP_ENCRYPTION=ldaps
LDAP_BASE_DN=DC=corp,DC=example,DC=com
LDAP_BIND_DN='CN=svc-ansilume,OU=Service Accounts,DC=corp,DC=example,DC=com'
LDAP_BIND_PASSWORD=...
LDAP_USER_FILTER=(&(objectCategory=person)(objectClass=user)(sAMAccountName=%s))
LDAP_ATTR_USERNAME=sAMAccountName
LDAP_ATTR_EMAIL=mail
LDAP_ATTR_DISPLAY_NAME=displayName
LDAP_ATTR_UID=objectGUID
LDAP_GROUP_FILTER=(&(objectClass=group)(member:1.2.840.113556.1.4.1941:=%s))
LDAP_GROUP_NAME_ATTR=cn
LDAP_GROUP_BASE_DN=OU=Groups,DC=corp,DC=example,DC=com
LDAP_AUTO_PROVISION=true
LDAP_DEFAULT_ROLE=viewer
LDAP_ROLE_MAPPING='{"CN=Ansilume Admins,OU=Groups,DC=corp,DC=example,DC=com":"admin","CN=Ansilume Operators,OU=Groups,DC=corp,DC=example,DC=com":"operator"}'
```

Quote `LDAP_BIND_DN` and `LDAP_ROLE_MAPPING` in single quotes, as above,
and every other value with a blank: an unquoted value with a blank stops
the `.env` of a source installation from loading (`Failed to parse dotenv
file. Encountered unexpected whitespace`), while Docker Compose cuts an
unquoted value at ` #`. Single quotes keep a value as it is in both
(phpdotenv and Compose read `.env`; nothing sources it with a shell since
the update after 2.18.0, see docs/updating.md).

### Minimum viable config (OpenLDAP)

```env
LDAP_ENABLED=true
LDAP_HOST=ldap.corp.example.com
LDAP_PORT=389
LDAP_ENCRYPTION=starttls
LDAP_BASE_DN=ou=people,dc=corp,dc=example,dc=com
LDAP_BIND_DN=cn=svc-ansilume,ou=services,dc=corp,dc=example,dc=com
LDAP_BIND_PASSWORD=...
LDAP_USER_FILTER=(&(objectClass=inetOrgPerson)(uid=%s))
LDAP_ATTR_USERNAME=uid
LDAP_ATTR_EMAIL=mail
LDAP_ATTR_DISPLAY_NAME=cn
LDAP_ATTR_UID=entryUUID
LDAP_GROUP_FILTER=(&(objectClass=groupOfNames)(member=%s))
LDAP_GROUP_NAME_ATTR=cn
```

### Notes

- **`LDAP_ENCRYPTION`** must be one of `none`, `starttls`, or `ldaps`. Plain
  `none` is intended for local test directories only — never use it in
  production: every password crosses the network in clear text, and
  `ldap/test-connection` and `GET /api/v1/admin/ldap/test` warn of it.
  `starttls` upgrades a plaintext connection on port 389 before any bind;
  `ldaps` opens an SSL-wrapped connection on port 636. Unset or empty means
  `none`. Any other value (`ssl`, `tls`, `start_tls`, `LDAPS `…) stops every
  LDAP connection until it is fixed: a sign-in is refused with the reason
  `LDAP_ENCRYPTION is 'ssl', not none, starttls or ldaps. No connection to the directory is opened until it is fixed.`
  in `ldap.login.failed`, `ldap/sync` stops with exit code `78`, and the
  diagnostics report it. Up to 2.18.0 such a value connected in clear text
  and sent every password so, while the diagnostics showed `Encryption: ssl`.
- **`LDAP_VERIFY_PEER`** is `true` or `false` (also `1`/`0`, `yes`/`no`,
  `on`/`off`); unset or empty is `true`. Any other value (`ture`,
  `enabled`) keeps verification on and stops every LDAP connection until it
  is fixed, as `LDAP_ENCRYPTION` does. Keep it `true` and give the CA of
  your directory instead (see [TLS and the CA of your directory](#tls-and-the-ca-of-your-directory)).
  Up to 2.18.0 every value but `true`, `1`, `yes` and `on` turned
  verification off, and `false` turned it off for every LDAP connection of
  the process for good.
- **`LDAP_TIMEOUT`** (default `5`) bounds, in seconds, the connect, the TLS
  handshake, every bind and every search: a whole number from 1 to 120.
  Any other value (`5s`, `0`, `-1`, `abc`) stops every LDAP connection until
  it is fixed. A domain controller that accepts the connection but never
  answers costs a sign-in at most this long per operation and per entry of
  `LDAP_HOST`, and the sign-in of local accounts goes on meanwhile. Up to
  2.18.0 it bounded the connect only: such a domain controller held each
  LDAP sign-in, and the PHP worker serving it, without end, until the web UI
  answered no one, local admins included.
- **`LDAP_HOST`** takes one or more domain controllers, separated by blanks
  or commas (`'dc01.corp.example.com dc02.corp.example.com'`, quoted in
  `.env`): host names, IP addresses (IPv6 in brackets) or `ldap://` and
  `ldaps://` URIs, whose scheme must fit `LDAP_ENCRYPTION` (`ldaps://` only
  with `ldaps`). An entry without a port takes `LDAP_PORT`. Each connection
  tries them in turn: one that does not resolve, refuses the connection or
  does not accept it within `LDAP_TIMEOUT` (with `ldaps`, also one whose TLS
  handshake does not end within it) is skipped for the next. One that
  accepts the connection and then does not answer a bind or a search is not
  skipped: that operation fails after `LDAP_TIMEOUT`, and the next one
  starts again with the first entry, so take a domain controller that
  hangs out of the list. An entry that is none of these stops every LDAP
  connection until it is fixed (`LDAP_HOST holds '…', which is no host name, …`).
- **`LDAP_BIND_DN`** without a password stops every LDAP connection
  (`LDAP_BIND_DN is set but LDAP_BIND_PASSWORD (or LDAP_BIND_PASSWORD_FILE) is empty: …`):
  Active Directory takes a bind with a DN and no password for an anonymous
  one, and refuses the searches after it. Up to 2.18.0 every LDAP sign-in
  then failed with "Incorrect username or password" and nothing said why.
  `LDAP_BIND_PASSWORD_FILE` names a file that holds the password instead of
  `LDAP_BIND_PASSWORD` (such as a Docker secret, `/run/secrets/…`; one
  trailing line feed is dropped); set only one of them. In `.env`, quote a
  DN with blanks and a password with `$`, `#`, a quote or a blank in single
  quotes: Docker Compose replaces `$name` in an unquoted or double-quoted
  value and cuts an unquoted one at ` #`, and the `.env` of a source
  installation does not load with an unquoted blank. A password file needs
  no quoting at all.
- **`%s`** in the filter strings is replaced with the submitted username
  (`LDAP_USER_FILTER`) or the user's DN (`LDAP_GROUP_FILTER`), always
  escaped via `ldap_escape(LDAP_ESCAPE_FILTER)` to prevent filter
  injection. A filter may name it more than once, as `%s` or `%1$s`; `%%`
  is a literal `%`. Any other `%` sequence makes the filter invalid: every
  sign-in is refused (`ldap.login.failed` with the reason
  `LDAP_USER_FILTER is invalid: …`), `ldap/sync` changes nothing and counts
  an error, and `ldap/test-connection` and `GET /api/v1/admin/ldap/test`
  report it. Docker Compose replaces `$s` in an unquoted value of `.env`,
  so `%1$s` arrives as `%1`: write `%s`, or quote the value with single
  quotes. Up to 2.18.0 a filter with two `%s` (the user principal name
  example below) or with `%1` answered every LDAP sign-in with an error
  page (HTTP 500).
- **`LDAP_ATTR_UID`** should resolve to a stable, never-recycled
  identifier — Active Directory's `objectGUID` or OpenLDAP's `entryUUID`.
  This is what Ansilume uses to recognise the same user across renames:
  a sign-in and `ldap/sync` find the account by it, and a user renamed in
  the directory (a new `sAMAccountName`) keeps their account under the new
  name (see [Renamed directory users](#renamed-directory-users)). Changing
  `LDAP_ATTR_UID` later makes every account another entry's: see
  [Recreated directory users](#recreated-directory-users).
- **`LDAP_ROLE_MAPPING`** is a JSON object from directory groups to
  Ansilume role names; see [Groups and roles](#groups-and-roles). A value
  that is no such object refuses every LDAP sign-in until it is fixed.
- **Applying a change of `.env`**: `docker compose up -d` recreates the
  containers whose settings changed; in an installation the quickstart made
  from source, `docker compose -f docker-compose.prebuilt.yml -f docker-compose.override.yml up -d`
  once the override mounts the CA (step 2 of
  [TLS and the CA of your directory](#tls-and-the-ca-of-your-directory)
  says which command reads it): without the override the recreated
  containers lose the file `LDAP_CA_CERT` names, and every LDAP connection
  fails. Up to 2.18.0 nginx
  kept sending requests to the address the app container had before and
  answered `502 Bad Gateway` until `docker compose restart nginx`; it now
  looks the app up again (an installation that keeps its own nginx
  configuration restarts nginx after such a change).
- **`LDAP_AUTO_PROVISION=false`** disables on-the-fly creation. In that mode
  an admin must first create a user with `auth_source=ldap` before that
  account can log in. Useful when you want strict pre-registration.

### The service account

`LDAP_BIND_DN` names the account Ansilume searches the directory with.
Give it nothing but read access:

- **A plain domain user, read-only.** It reads users and groups under
  `LDAP_BASE_DN` and `LDAP_GROUP_BASE_DN` (any authenticated user may, by
  default); it needs no write right, no administrative group and no
  interactive logon. Deny it **Log on locally** and **Log on through Remote
  Desktop Services** by policy.
- **Not in Protected Users**, and no smart card requirement: both refuse
  the simple bind it uses (`52f`), and every sign-in fails with
  `Service account bind failed: …`. A **Log On To** list (`userWorkstations`)
  on it must name every domain controller of `LDAP_HOST`, or the bind is
  refused with `531`.
- **A wrong password locks it out.** Every LDAP sign-in binds the service
  account first, whoever signs in, and so do `ldap/sync`,
  `ldap/test-connection` and `GET /api/v1/admin/ldap/test`. With a wrong
  `LDAP_BIND_PASSWORD` each of them is one failed logon of the service
  account: as many sign-in attempts as the domain's lockout threshold
  within its counter reset time lock it out, and then every LDAP sign-in
  fails with `account locked out (AD data 775)` until the lockout ends or
  an administrator unlocks it. [Throttling](#throttling) counts by the name
  typed and the client address and does not protect the service account.
  Give it a long random password and a fine-grained password policy
  without a lockout threshold, check every change of the password with
  `php yii ldap/test-connection` before users sign in, and watch for
  `ldap.login.failed` entries whose reason starts with
  `Service account bind failed`.

**Rotating its password**, without a lockout:

1. Set the new password in the directory (`Set-ADAccountPassword`, or
   **Reset Password** in Active Directory Users and Computers).
2. At once, write it to `LDAP_BIND_PASSWORD` in `.env` (single-quoted), to
   the file `LDAP_BIND_PASSWORD_FILE` names, or, with the deploy role, to
   `ansilume_ldap_bind_password` (vault) and run the play.
3. Recreate the containers that read it: `docker compose up -d` (with the
   `-f` options of your installation, see step 2 of
   [TLS and the CA of your directory](#tls-and-the-ca-of-your-directory)).
   A file of `LDAP_BIND_PASSWORD_FILE` is read again by every request and
   every console command, so a new content needs no recreate.
4. Check with `php yii ldap/test-connection`: `Service bind: OK`.

Between steps 1 and 3 every sign-in fails its service bind and counts
toward the lockout: do them within minutes, at a quiet time, or rotate
through a second service account (create it, switch `LDAP_BIND_DN` and its
password, check, then disable the old one).

### TLS and the CA of your directory

With `starttls` and `ldaps` the certificate of the directory is checked
against the system CAs of the image, which do not know the CA of an Active
Directory Certificate Services or of another internal CA. Give that CA with
`LDAP_CA_CERT`, a PEM file inside the containers.

**1. Get the CA certificate.** The file holds the CA that issued the
domain controller's certificate and every CA above it up to the root, as
PEM, one after the other. The certificate of the domain controller itself
is no CA: with it as `LDAP_CA_CERT` every connection fails with
`unable to get local issuer certificate`. A domain controller sends only
its own certificate, often with its issuing CA, seldom the root, so
the root is not in what `openssl s_client -showcerts` prints. Take it from
one of these:

- **From Windows**, on a machine of the domain: `certutil -ca.cert ca.cer`
  (on the CA itself, or with `-config "<CA host>\<CA name>"`), then
  `certutil -encode ca.cer ldap-ca.pem`; or in **Manage computer
  certificates**, under **Trusted Root Certification Authorities** (and
  **Intermediate Certification Authorities** for an issuing CA), export
  each CA certificate as **Base-64 encoded X.509 (.CER)** and put them into
  one file.
- **From the certificate's own references**, with OpenSSL on any machine
  that reaches the domain controller and the web server of the CA.
  Read whom the domain controller's certificate names as its issuer and
  where that one's certificate is published:

  ```sh
  openssl s_client -connect dc01.corp.example.com:636 </dev/null 2>/dev/null \
    | openssl x509 -noout -subject -issuer -ext authorityInfoAccess
  ```

  The line `CA Issuers - URI:http://…/<CA>.crt` names the issuing CA's
  certificate, in DER. Fetch and convert it, then do the same with its
  own `CA Issuers` line, up to the root, whose subject and issuer are the
  same:

  ```sh
  curl -fsSo issuing.crt 'http://pki.corp.example.com/CertEnroll/issuing.crt'
  openssl x509 -inform DER -in issuing.crt -out issuing-ca.pem
  openssl x509 -in issuing-ca.pem -noout -subject -issuer -ext authorityInfoAccess
  curl -fsSo root.crt 'http://pki.corp.example.com/CertEnroll/root.crt'
  openssl x509 -inform DER -in root.crt -out root-ca.pem
  cat issuing-ca.pem root-ca.pem > ldap-ca.pem
  ```

  A certificate without `Authority Information Access` names no such
  place (a Samba domain controller's own CA, for one): take the CA from
  whoever issued it (on Samba, `/var/lib/samba/private/tls/ca.pem` of the
  domain controller). With only the root and a domain controller that does
  not send its issuing CA, every connection fails with
  `unable to get local issuer certificate`: the file needs both.

Check the file before Ansilume uses it, with the name `LDAP_HOST` will
name:

```sh
openssl s_client -connect dc01.corp.example.com:636 \
  -verify_hostname dc01.corp.example.com -verify_return_error \
  -CAfile ldap-ca.pem </dev/null 2>&1 | grep 'Verify return code'
```

`Verify return code: 0 (ok)` is right. `20 (unable to get local issuer
certificate)` means a CA is missing from the file (or the file holds the
domain controller's certificate); `62 (hostname mismatch)` means the
certificate does not name that host. For `starttls` check port 389 with
`-starttls ldap` added.

**2. Mount it read-only into every container that signs users in or runs
`php yii ldap/*`:** `app` and `queue-worker` (and the `schedule-runner` if
it runs `ldap/sync`). Compose reads a `docker-compose.override.yml` next to
the compose file only when no `-f` and no `COMPOSE_FILE` name the files,
so where it goes depends on how Ansilume was installed:

```yaml
services:
  app:
    volumes: ["./ldap-ca.pem:/etc/ssl/ldap/corp-ca.pem:ro"]
  queue-worker:
    volumes: ["./ldap-ca.pem:/etc/ssl/ldap/corp-ca.pem:ro"]
```

| Installation | Where the mount goes | The command that reads it |
|---|---|---|
| Quickstart, download mode (the install directory has a `docker-compose.yml` and no checkout), and a manual prebuilt installation from the downloaded `docker-compose.prebuilt.yml` saved as `docker-compose.yml` | the file above as `docker-compose.override.yml` next to `docker-compose.yml` | `docker compose up -d` |
| Quickstart, source mode (a git checkout started with `docker-compose.prebuilt.yml`) | the same `docker-compose.override.yml` in the checkout | `docker compose -f docker-compose.prebuilt.yml -f docker-compose.override.yml up -d`; `bin/quickstart --update` names the override itself since the update after 2.18.0. A plain `docker compose up -d` there starts the development stack instead |
| Any installation whose `.env` sets `COMPOSE_FILE` | the override, named in `COMPOSE_FILE` after the compose file: `COMPOSE_FILE=docker-compose.prebuilt.yml:docker-compose.override.yml` | `docker compose up -d` |
| Development checkout (`docker-compose.yml`) | none: the checkout is mounted at `/var/www`, so `ldap-ca.pem` in it is `/var/www/ldap-ca.pem` in every container; set `LDAP_CA_CERT=/var/www/ldap-ca.pem` (or use the override above, which Compose reads there) | `docker compose up -d` |
| The deploy role | none: set `ansilume_ldap_ca_cert_file` to the PEM on the controller; the role copies it, mounts it into `app`, `queue-worker`, `notification-worker` and `schedule-runner` at `/etc/ssl/ldap/ca.pem` and sets `LDAP_CA_CERT` ([Deploy role](#the-deploy-role)) | the role's run |

Check that the mount is there before you rely on it:
`docker compose <the same -f options> config | grep ldap-ca.pem` prints
the volume of each service; no line means Compose does not read the
override.

**3. Set `LDAP_CA_CERT=/etc/ssl/ldap/corp-ca.pem`** and recreate the
containers with the command of the table (`up -d`; a `restart` reads
neither a new mount nor, with the prebuilt images, a changed `.env`). A
development checkout reads `.env` from the checkout, and its services
name no `env_file`: there `up -d` adds a new mount, and
`docker compose restart app queue-worker` makes them read a changed `.env`.
Then run `php yii ldap/test-connection`: its `CA file:` line names the
file, and `Service bind:` reads `OK`.

A file the PHP processes cannot read stops every LDAP connection
(`LDAP_CA_CERT '…' cannot be read by the PHP processes: …`). They run as
`www-data`, so give the file on the host the mode 0644
(`chmod 644 ldap-ca.pem`): a CA certificate is no secret.
`OUTBOUND_CA_BUNDLE` does not apply to LDAP, and `LDAPTLS_CACERT` in
`.env` works only while `LDAP_CA_CERT` is empty; `ldap/test-connection`
then names it (`CA file: (LDAP_CA_CERT not set: LDAPTLS_CACERT '…'; set LDAP_CA_CERT instead)`). The name of `LDAP_HOST`
must be one the certificate names (its CN or a subjectAltName): connect by
the domain controller's DNS name, not its IP address.

A failed TLS connection says why, with a hint:
`Service account bind failed: Can't contact LDAP server (… certificate verify failed (unable to get local issuer certificate)); hint: the certificate of the directory is not trusted: give the CA that issued it with LDAP_CA_CERT …`,
or `…; hint: the certificate does not name the host LDAP_HOST connects to: …`.
Up to 2.18.0 every such failure said only `Can't contact LDAP server`.
Never set `LDAP_VERIFY_PEER=false` for it: whoever can intercept the
connection then reads every password, and the diagnostics warn of it.

**Known limit:** over TLS 1.3, a domain controller that completes the
handshake, sends session tickets and then never answers a bind or a
search holds that sign-in until it closes the connection, whatever
`LDAP_TIMEOUT` says: the LDAP library of the image then waits in a read
that its timeout does not bound (found against a test server; a domain
controller that does not accept the connection, does not complete the
handshake or does not answer StartTLS is bounded). Such a sign-in holds one
PHP worker; take that domain controller out of `LDAP_HOST`.

### The deploy role

The deploy role writes `.env` anew on every run, so set LDAP through its
variables, never by editing `.env` on the host: `ansilume_ldap_enabled`,
`ansilume_ldap_host` (a string, or a list of domain controllers),
`ansilume_ldap_port`, `ansilume_ldap_encryption`,
`ansilume_ldap_verify_peer`, `ansilume_ldap_timeout`,
`ansilume_ldap_base_dn`, `ansilume_ldap_bind_dn`,
`ansilume_ldap_bind_password` or `ansilume_ldap_bind_password_file`,
`ansilume_ldap_user_filter`, `ansilume_ldap_attr_username`,
`ansilume_ldap_attr_email`, `ansilume_ldap_attr_display_name`,
`ansilume_ldap_attr_uid`, `ansilume_ldap_group_filter`,
`ansilume_ldap_group_name_attr`, `ansilume_ldap_group_base_dn`,
`ansilume_ldap_role_mapping` (a mapping from groups to roles),
`ansilume_ldap_default_role`, `ansilume_ldap_auto_provision`,
`ansilume_ldap_sync_max_missing_percent` and
`ansilume_ldap_sync_max_role_removal_percent`, one for each `LDAP_*`
setting, with Ansilume's defaults (LDAP off), and
`ansilume_login_max_failures`, `ansilume_login_max_failures_per_ip`,
`ansilume_login_failure_window` and `ansilume_trusted_proxies` for
[Throttling](#throttling). `ansilume_ldap_ca_cert_file` names the CA file
on the controller: the role copies it into the install directory and
mounts it as `LDAP_CA_CERT` (`ansilume_ldap_ca_cert` names a path inside
the containers instead). Any other setting of `.env` goes into
`ansilume_extra_env`. Keep the bind password in Ansible Vault; the role
writes `.env` without showing its difference, and refuses before it
changes anything a value that `.env` cannot hold (a single quote, a line
break, a backslash at the end), a key of `ansilume_extra_env` that it
writes itself, and both of a pair of settings
([deployment.md](deployment.md#ldap-and-sign-in-settings)).

### Global Catalog and read-only domain controllers

**Global Catalog.** A domain controller that holds the Global Catalog
answers on ports 3268 (`starttls`) and 3269 (`ldaps`) for every domain of
the forest. With `LDAP_PORT=3269`, `LDAP_ENCRYPTION=ldaps` and the forest
root as `LDAP_BASE_DN`, users of every domain are found, with these limits:

- The Global Catalog holds a partial set of attributes. `sAMAccountName`,
  `userPrincipalName`, `mail`, `displayName`, `objectGUID`,
  `userAccountControl` and `member` of universal groups are in it;
  `accountExpires` is not (the schema marks it so), so an account that only
  expired is not seen as expired. Check an attribute you set in `LDAP_ATTR_*` with
  `ldap/test-user` against port 3269.
- It lists the members of **universal** groups only. Global and domain
  local groups appear in it without their members: mapped to a role, they
  give it to no one. Map universal groups.
- The in-chain rule of `LDAP_GROUP_FILTER` follows only the nestings the
  Global Catalog holds.
- The usernames of two domains can be the same (`CORP\jdoe` and
  `EMEA\jdoe`): the user search then matches two entries and refuses the
  sign-in. Sign users in by their `userPrincipalName` (see
  [Which name users type](#which-name-users-type)).

**Read-only domain controllers.** A read-only domain controller (RODC)
answers searches from its copy and passes a bind to a writable domain
controller unless the account's password is cached on it (Password
Replication Policy). A sign-in through it works while it reaches a
writable domain controller, and a user whose password it does not cache
is refused while it does not; a refused bind there also counts toward
the lockout on the writable one. Its copy can be behind: a user just
disabled or removed from a group may sign in with the old state until
replication reaches it. List writable domain controllers in `LDAP_HOST`,
and an RODC only after them.

---

## Sign-in

### Which name users type

Users sign in with the name `LDAP_USER_FILTER` searches for: with the
default filter, their `sAMAccountName` (`jdoe`). A user principal name
(`jdoe@corp.example.com`) and the down-level form `CORP\jdoe` find no
entry and are refused with the generic error. To accept both the account
name and the user principal name:

```env
LDAP_USER_FILTER=(&(objectCategory=person)(objectClass=user)(|(sAMAccountName=%s)(userPrincipalName=%s)))
```

`CORP\jdoe` is not supported. The account in Ansilume takes its username
from `LDAP_ATTR_USERNAME` of the entry, whichever name was typed, and
both names count against the one [throttle](#throttling) of the
directory account.

Usernames are the same when they differ only by their case (`JDoe` and
`jdoe`); `jürgen` and `jurgen`, or `strauß` and `strauss`, name different
accounts, although the database's collation takes them for one: up to
2.18.0 the directory user `jürgen` signed in to the account of `jurgen`,
with its roles, teams and API tokens. The typed username is trimmed, and
one longer than 255 characters is refused; a local account stored with
blanks around its name is found by the name as typed, else trimmed.

### Computer accounts

The default `LDAP_USER_FILTER` finds people only
(`(objectCategory=person)`). A computer account (`objectClass=computer`
or the `sAMAccountType` of a machine, 805306369) never signs in, whatever
the filter: it is refused before its password is tried
(`ldap.login.failed`: `Directory entry is a computer account, not a
person.`), and `ldap/sync` disables an account whose entry is one. Up to
2.18.0 the default filter `(&(objectClass=user)(sAMAccountName=%s))` let
every computer account sign in with the machine password, and every
domain user may create up to 10 of them (`ms-DS-MachineAccountQuota`).
A custom `LDAP_USER_FILTER` should keep `(objectCategory=person)`.

### Who may sign in

Every user that `LDAP_USER_FILTER` finds under `LDAP_BASE_DN` and whose
password the directory accepts signs in, whether a group maps them to a
role or not. Every signed-in user, local or LDAP, holds the role `viewer`
as Ansilume's default role, whatever `LDAP_DEFAULT_ROLE` says, and the
user page shows no role badge for it: an empty `LDAP_DEFAULT_ROLE` assigns
no role, but the user still sees what `viewer` sees: the projects of their
teams and every project that no team has, with their inventories,
credentials (never their secrets), job templates, jobs and job output.
To let only the members of some groups sign in, name the groups in
`LDAP_USER_FILTER`:

```env
LDAP_USER_FILTER='(&(objectCategory=person)(objectClass=user)(sAMAccountName=%s)(|(memberOf=CN=Ansilume Admins,OU=Groups,DC=corp,DC=example,DC=com)(memberOf=CN=Ansilume Operators,OU=Groups,DC=corp,DC=example,DC=com)))'
```

`memberOf` holds direct memberships only; for a member of a nested group
write `(memberOf:1.2.840.113556.1.4.1941:=CN=…)` instead. A user the
filter does not find is refused as `User not found in directory.`, and
`ldap/sync` disables their account. `LDAP_AUTO_PROVISION=false` lets only
the accounts an admin created sign in.

`ldap/test-user` names the default role under the mapped roles
(`[ldap] Also holds:   viewer (every signed-in user holds it, whatever the
directory groups map to: limit who may sign in with LDAP_USER_FILTER)`),
unless the mapped roles name it already, and a role that only
`LDAP_DEFAULT_ROLE` gives as such
(`[ldap] Mapped roles: (none: no group of the user is mapped); LDAP_DEFAULT_ROLE gives: viewer`);
`POST /api/v1/admin/ldap/test` answers the default role as
`default_roles`. Up to 2.18.0 both showed `Mapped roles: (none)` for such
a user and nothing else.

**Creating LDAP accounts in advance.** With `LDAP_AUTO_PROVISION=false`
an admin creates each LDAP account: **Users → New User** with
**Authentication source** `LDAP / Active Directory`, or
`POST /api/v1/users` with `"auth_source": "ldap"`. The account has no
password in Ansilume: the form hides the Password field for it, and a
password sent anyway is refused (`An LDAP account has no password in
Ansilume: the directory checks it at each sign-in. Leave the field
empty.`). Up to 2.18.0 the form refused an LDAP account without a
password and dropped a typed one without a word. Give the username the
directory knows (`sAMAccountName`); leave the LDAP UID empty, and the
first sign-in stores it.

### Groups and roles

**Which groups count.** `LDAP_GROUP_FILTER` finds the groups of a user
under `LDAP_GROUP_BASE_DN`, or under `LDAP_BASE_DN` when it is not set.
Set `LDAP_GROUP_BASE_DN` when the groups lie outside `LDAP_BASE_DN`, such
as a base DN of the users' OU: a user's groups outside it are not found,
and with a mapping every sign-in then takes the user's roles. The default
filter `(&(objectClass=group)(member=%s))` finds the groups the user is a
direct member of. For Active Directory's nested groups (a member of `Team
Ops`, which is a member of `Ansilume Operators`) use the in-chain rule:

```env
LDAP_GROUP_FILTER=(&(objectClass=group)(member:1.2.840.113556.1.4.1941:=%s))
```

The primary group of an account (`primaryGroupID`, `Domain Users` as a
rule) is never listed in `member` and is never found: do not map it. The
group search reads its answer page by page (500 groups a page), as Active
Directory answers at most `MaxPageSize` (1000) entries to a search; up to
2.18.0 a user in more groups than that could not sign in.

The in-chain rule costs the domain controller a walk of every nesting of
every group under the group base for each sign-in and for each account of
each `ldap/sync`. On a large directory (tens of thousands of groups, deep
nesting) one such search can take seconds: it must end within
`LDAP_TIMEOUT` (default `5`), or the sign-in is refused and `ldap/sync`
counts a failed lookup (`lookup failed → left unchanged`). Time it first:
`time docker compose exec -u www-data app php yii ldap/test-user <user>`
with the filter set. When it comes close to the timeout, narrow
`LDAP_GROUP_BASE_DN` to the OU of the groups Ansilume maps, or raise
`LDAP_TIMEOUT` (at most `120`; every sign-in that waits holds a PHP worker
that long).

**Mapping groups to roles.** `LDAP_ROLE_MAPPING` is a JSON object whose
keys are groups and whose values are Ansilume role names (`admin`,
`operator`, `viewer` or a custom role). A key is either a group's DN,
which names exactly one group, or a group's name (`LDAP_GROUP_NAME_ATTR`,
`cn` by default). Map DNs: a `cn` is unique only within its OU, so a key
`Ansilume Admins` gives `admin` to the members of every group of that name
under the group base, also one that someone who may create groups in
another OU made. `ldap/test-connection` and `GET /api/v1/admin/ldap/test`
warn of every name key, and `ldap/test-user` lists the DN of each of the
user's groups. Keys and role names compare without case and surrounding
blanks (`Ansilume Admins`, `ansilume admins`; `CN=Ä-Admins,…` and
`cn=ä-admins,…`); a user in several mapped groups gets every role they
map to. A character that a DN escapes (`\,`, `\2C`, `\=`, `\+`) stays part
of the group's name: the key `CN=Ansilume Admins,OU=Groups,OU=IT,…` never
matches a group named `Ansilume Admins,OU=Groups` that someone made in
`OU=IT` (`CN=Ansilume Admins\,OU\3DGroups,OU=IT,…`).

**A key that names no group.** A key with a typo, a DN key outside the
group search base, and the DN key of a group that was moved to another OU
or renamed in the directory (its DN changes with either) give their role
to nobody, and every sign-in and `ldap/sync` revoke that role from the
users who hold it. `ldap/test-connection` and
`GET /api/v1/admin/ldap/test` look every key up, after the service bind
and the read of the search bases: a DN key by a read of its entry (it
must lie under the group search base), a name key by a search of the
group search base for an entry of that `LDAP_GROUP_NAME_ATTR`. A key that
names no group fails the test (`Role mapping: 3 group(s), 1 NOT FOUND`,
exit code `1`, and `role_mapping.missing_keys` in the API) with
`<n> key(s) of LDAP_ROLE_MAPPING name no group of the directory: "<key>" (role "<role>"): the directory has no entry of this DN. …`;
up to the AD campaign's fixes it said `OK`. A DN key names a group where
it is, not the group itself: **before you move or rename a mapped group**,
add its new DN to `LDAP_ROLE_MAPPING` with the same role (two keys of one
role are allowed), move it, run `ldap/test-connection`, and remove the old
key; and run `ldap/test-connection` after every change of the groups'
OUs, as a nightly check besides `ldap/sync`. A user who signs in between
the move and the new key loses the role (the roles follow the directory)
and gets it back at the next sign-in or `ldap/sync` once the key is
right; `ldap/sync` itself stops before it revokes a role from most of its
holders (see [Console commands](#console-commands)). Ansilume maps no
`objectSid` or `objectGUID`, which would survive a move. The check finds
a name key's group by its name anywhere under the group search base, so a
second group of that name (another reason to map DNs) passes it, and it
does not try `LDAP_GROUP_FILTER`: `ldap/test-user <member>` shows whether
the filter finds a user's mapped groups.

A sign-in or `ldap/sync` that revokes roles of a user in whose groups the
group search found no mapped group records it in
`ldap.user.roles_changed` with `no_mapped_group`
(`The group search found no group of LDAP_ROLE_MAPPING for the user: the roles held through the directory were revoked. …`),
`groups_found` and the names of the first 20 groups the search found
(`groups`), and logs `LDAP user "<username>" is in no group of LDAP_ROLE_MAPPING: revoked <roles>.`
(category `ldap`, level warning): a user who left every mapped group, or a
group filter or key that matches nothing. The sign-in itself works as
before.

The mapping is invalid when it is no JSON object of group names and role
names (a trailing comma, a value Docker Compose cut at ` #`), when a key
or a role is empty, or when two keys name one group but map to different
roles (`{"admins":"viewer","Admins":"admin"}`). An invalid mapping
refuses every LDAP sign-in with the reason `LDAP_ROLE_MAPPING is invalid:
…` in `ldap.login.failed`, stops `ldap/sync` before the first user (exit
code `78`, nothing changed), and `ldap/test-connection` (exit code `1`,
`Role mapping: INVALID`) and `GET /api/v1/admin/ldap/test` say why. Up to
2.18.0 it became an empty mapping without a word, and every sign-in and
`ldap/sync` revoked the mapped roles of every LDAP user.

A mapped role that does not exist gives no role: it is skipped, logged
(`LDAP_ROLE_MAPPING or LDAP_DEFAULT_ROLE names the role "<role>", which
does not exist: skipped.`) and recorded as `unknown_roles` in `ldap.user.provisioned` and
`ldap.user.roles_changed`, whose `final` lists the roles the user holds.
`ldap/test-user` marks it `(no such role: gives none)`, and
`ldap/test-connection` warns of it.

**Who manages the roles.** While `LDAP_ROLE_MAPPING` maps a group, the
directory manages the roles of every LDAP user: each sign-in and
`ldap/sync` set them to the roles the user's groups map to, or to
`LDAP_DEFAULT_ROLE` when they map to none, and remove a role an admin
granted in Ansilume. The Edit User form of an LDAP account says so. It
shows the Role disabled then, and `PUT /api/v1/users/{id}` answers `422`
(`The roles of this LDAP account come from its directory groups
(LDAP_ROLE_MAPPING): change its groups in the directory, and the next
sign-in or ldap/sync brings the roles here.`) for a role the account does
not have; up to 2.18.0 both took the role, and the next sign-in took it
away again. A new LDAP account still takes the role it is created with
until its first sign-in. With
`LDAP_ROLE_MAPPING` empty the roles are managed in Ansilume: a new account
gets `LDAP_DEFAULT_ROLE`, if one is set, and sign-ins and `ldap/sync`
leave the roles of an account as they are. Up to 2.18.0 every sign-in
without a mapping revoked every role but `LDAP_DEFAULT_ROLE`.

A sign-in whose group search fails is refused (`ldap.login.failed`:
`Group search failed: …`) and changes nothing of the account, as such a
search says nothing about the user's groups; up to 2.18.0 the user was
signed in with the roles of no group. `ldap/sync` leaves such an account
as it is and counts an error.

**The superadmin flag is not the directory's.** Only a superadmin sets or
clears it, on the Edit User form or with `PUT /api/v1/users/{id}`. No
sign-in or `ldap/sync` sets or clears it: an LDAP user given the flag
keeps every right of a superadmin after leaving every mapped group, as
long as the directory still lets them sign in. Give LDAP users no
superadmin flag; give the admin role through a mapped group instead.
`ldap/sync` keeps the flag of an account it disables too, and a run that
disables the last active superadmin says so and exits with `1`.

### Recreated directory users

An account belongs to the directory entry whose `LDAP_ATTR_UID` it stores.
A user deleted in the directory and created again under the same name is
another entry, with another `objectGUID`: their sign-in is refused
(`ldap.login.failed`: `The Ansilume account of this username belongs to
another directory entry (another LDAP UID).`, and `ldap.user.uid_mismatch`
with the stored and the directory's UID), and `ldap/sync` disables the old
account as missing (`The directory entry of this username has another LDAP
UID: the entry of the account was deleted.`). Up to
2.18.0 the new entry took over the old account with its roles, teams, API
tokens and schedules. When the new entry is the same person, an admin
binds the account to it by clearing its UID, after which the next sign-in
stores the new one (audited in `ldap.user.synced` as `uid {from, to}`):

```bash
curl -X PUT -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
     -d '{"ldap_uid":""}' https://ansilume.example.com/api/v1/users/<id>
```

Or delete the old account, and the next sign-in creates a new one.

Ansilume stores `objectGUID` as the hexadecimal of its 16 bytes as the
directory sends them (`5b74be845633eb43925df7968b9ec0f6`), not in its
string form (`84be745b-3356-43eb-925d-f7968b9ec0f6`, as `Get-ADUser` shows
it). An LDAP UID entered in its string form, with or without braces,
through the Create or Edit User form or `POST`/`PUT /api/v1/users`, is
stored in the directory's form while `LDAP_ATTR_UID` is `objectGUID`; up
to 2.18.0 it was stored as typed and matched no entry. An account created
in advance with no UID, or with the entry's DN, is taken by the entry of
its name at its first sign-in.

While `LDAP_ATTR_UID` is `objectGUID`, an LDAP UID that is neither the 32
hex digits nor the string form is refused (`The LDAP UID is no objectGUID:
give the 32 hex digits Ansilume shows, or the GUID in its string form
(84be745b-3356-43eb-925d-f7968b9ec0f6).`), and so is one that another
account has (`This LDAP UID belongs to another account.`): a form error,
or `422` of the API. Up to 2.18.0 the second answered `500`. The UID
decides which directory entry signs in to an account, so `user.updated`
records a change of it, and of the DN, the username and the email
address, as `identity: {<field>: {from, to}}`.

### Renamed directory users

A user renamed in the directory (a new `sAMAccountName`, after a marriage,
say) keeps their entry and its `objectGUID`. Their next sign-in under the
new name, and the next `ldap/sync`, find the account by its LDAP UID and
give it the new username (`ldap.user.synced`: `username {from, to}`); its
roles, teams, API tokens and schedules stay. `ldap/sync` asks the
directory which name the entry of the account's UID has now, and then
looks that name up with `LDAP_USER_FILTER`, so the filter still decides
who may sign in. When another Ansilume account has the new name already,
the account keeps its old one (`username_refused` in `ldap.user.synced`).
Up to 2.18.0 the account kept the old name, `ldap/sync` looked it up by
that name, found no entry and disabled the account, deleting its API
tokens, every night until the user signed in again; a new user given the
freed name was then refused as another entry.

The username and the email address of an LDAP account that has signed in
(it stores an LDAP UID) are the directory's: the Edit User form shows them
read-only, and `PUT /api/v1/users/{id}` answers `422` for another value
(`The username of an LDAP account comes from the directory: change it
there, and the next sign-in or ldap/sync brings it here.`). Change them in
the directory. Up to 2.18.0 an admin could rename the account in
Ansilume, and the next `ldap/sync` disabled it. An account an admin
created in advance keeps both editable until its first sign-in.

### Email addresses

An account keeps the directory's `mail` when Ansilume can store it. A
`mail` that another account has, that is no valid address (a blank, a
non-ASCII character) or that is missing gives a new account an address of
its own: `<username>@ldap.local`, characters other than letters, digits,
`.`, `_` and `-` replaced by `-` (`jörg` → `j-rg@ldap.local`), with a
suffix of the UID's hash when that address is taken too. An existing
account keeps its address, and `ldap.user.synced` records `email_refused`
with why. Up to 2.18.0 such a user could not sign in at all
(`ldap.login.failed`: `Auto-provisioning disabled and no pre-created local
user.`, whatever the cause).

### What a refused sign-in records

Every refused sign-in shows the same `Incorrect username or password.`;
the audit log keeps why. `ldap.login.failed` and `user.login.failed` name
the account of the typed username as their object (`object_type` `user`,
`object_id`), when there is one. The reasons of `ldap.login.failed`:

| Reason | Cause |
|---|---|
| `LDAP_ENCRYPTION is '…', not none, starttls or ldaps. …`, `LDAP_VERIFY_PEER is '…', …`, `LDAP_TIMEOUT is '…', …`, `LDAP_HOST holds '…', …`, `LDAP_BIND_DN is set but LDAP_BIND_PASSWORD (or LDAP_BIND_PASSWORD_FILE) is empty: …`, `LDAP_CA_CERT '…' cannot be read …` | A setting that cannot be used; no connection was opened and no password sent (see the notes above). |
| `Service account bind failed: …` | The directory could not be reached, did not answer within `LDAP_TIMEOUT`, refused the TLS connection or the service account; the text names the reason and a hint. The application log has a warning `LDAP sign-in failed before the user was looked up: …` too. Up to 2.18.0 a failed TLS connection said only `Can't contact LDAP server`. |
| `User bind failed before the directory judged the password: …` | The connection broke or timed out during the user's bind: the password may be right. Up to 2.18.0 recorded as a wrong password. |
| `User not found in directory.` | The user search ran and found no entry. |
| `User search failed: …`, `User search answered more than one entry, or an entry that could not be read.` | The search failed or found several entries; up to 2.18.0 recorded as a user not found. |
| `User bind failed (invalid credentials).` | A wrong password, from a directory that names no reason; Active Directory's is `User bind failed (invalid credentials (AD data 52e)).` |
| `User bind failed (account disabled (AD data 533)).` | Active Directory's reason for the refusal (its sub-code): `525` user not found, `52e` invalid credentials, `52f` an account restriction, `530` logon hours, `531` workstation, `532` password expired, `533` account disabled, `701` account expired, `773` user must change password, `775` account locked out; any other sub-code as `refused by Active Directory (AD data <code>)`. Up to 2.18.0 every one was recorded as invalid credentials. `52f` comes for a member of **Protected Users**, which refuses the simple bind Ansilume signs in with: such a user cannot sign in to Ansilume, so keep the accounts that sign in to it out of that group. `531` comes when the account's **Log On To** list (`userWorkstations`) does not name the domain controllers: add them, or clear the list. A user whose account requires a smart card (`SMARTCARD_REQUIRED`) has no password Active Directory takes, and cannot sign in to Ansilume either; `ldap/sync` keeps such an account active with its roles. |
| `Directory entry is a computer account, not a person.` | See [Computer accounts](#computer-accounts). |
| `Account disabled in the directory (userAccountControl).`, `Account expired in the directory (accountExpires).` | The directory accepted the password of an account Active Directory disabled or let expire; Active Directory itself refuses that bind (`533`, `701`). |
| `User bind refused: the DN or password contains a NUL byte.` | Refused before the bind; up to 2.18.0 an error page (HTTP 500). |
| `LDAP_USER_FILTER is invalid: …` | See the notes on `%s` above. |
| `LDAP_ROLE_MAPPING is invalid: …` | See [Groups and roles](#groups-and-roles); up to 2.18.0 such a mapping became an empty one. |
| `Group search failed: …` | The password was right, but the user's groups could not be read; nothing of the account changed. Up to 2.18.0 the user was signed in with the roles of no group. |
| `The Ansilume account of this username belongs to another directory entry (another LDAP UID).` | See [Recreated directory users](#recreated-directory-users). |
| `The directory username is taken by another Ansilume account (usernames compare without case or accents).` | The account of the name is a local one, or its name differs by an accent (see above). |
| `Auto-provisioning disabled and no pre-created local user.` | `LDAP_AUTO_PROVISION=false` and no account of the name. |
| `The account could not be saved (<attributes>).` | Ansilume refused the account's attributes (their names, never their values). |
| `Account deactivated in Ansilume.` | See [Lifecycle](#lifecycle-enable-disable-re-enable). |

A user whose password has expired or must be changed (`532`, `773`)
changes it in the directory (Windows sign-in, the password self-service);
Ansilume tells them nothing more than the generic error.

A sign-in binds as the user once. Up to 2.18.0 every successful sign-in
bound twice, and a refused one used two bad-password attempts of the
domain's lockout counter. Every sign-in checks one bcrypt hash, also for
a name that is no local account: up to 2.18.0 a wrong password for a local
account answered about 0.3 s slower than for any other name, which told
the names of the local accounts (the break-glass admin's) apart. While
LDAP is enabled a refused sign-in of a local account also binds as the
service account and searches the directory for the name, as a directory
sign-in does, so that it does not answer faster than any other name; the
right password of a local account signs in without the directory, also
while the domain controller does not answer (a wrong one then waits up to
`LDAP_TIMEOUT`, as the sign-in of any other name does).

### Throttling

Password sign-ins, local and LDAP alike, are throttled before any
password is checked or the directory is asked:

| Setting | Default | |
|---|---|---|
| `LOGIN_MAX_FAILURES` | `5` | Attempts of one username per window (of a local account's name: per client address), and of one directory account whatever name was typed for it; a successful sign-in starts their windows again. |
| `LOGIN_MAX_FAILURES_PER_IP` | `100` | Failed sign-ins from one client IP address per window. |
| `LOGIN_FAILURE_WINDOW` | `900` | The window in seconds; every attempt starts it again (it slides from the last attempt). |
| `TRUSTED_PROXIES` | (empty) | The reverse proxies whose `X-Forwarded-For` names the client, see [Client addresses behind a proxy](#client-addresses-behind-a-proxy). |

`0` turns a limit off. A throttled sign-in is refused with the generic
error, the right password too, and audited as `user.login.throttled`.
Up to 2.18.0 nothing throttled sign-ins: one client locked a domain
account out within a second through Ansilume and could try about 1000
passwords a minute.

**Every name of a directory account shares its counter.** A directory
sign-in counts against the username as typed and, once the user search
found the entry, against the directory account (its LDAP UID, such as the
`objectGUID`, else its DN), before the user's bind. With the filter of
[Which name users type](#which-name-users-type) that takes the user
principal name too, `jdoe` and `jdoe@corp.example.com` have one budget:
before, each had its own, and 5 wrong passwords under each name locked an
account with Active Directory's default threshold of 10.
`user.login.throttled` records `"throttled": "directory account"` when the
account's counter refused the sign-in. A test of
`POST /api/v1/admin/ldap/test` with a password binds as the user too: it
counts against the account's counter, and while the account is throttled
it sends no bind and answers
`The sign-ins of the directory account are throttled.`

**Size it against the lowest lockout threshold.** Keep `LOGIN_MAX_FAILURES`
at most half of the **lowest** account lockout threshold that applies to
any user who signs in to Ansilume: the domain's, and that of every
fine-grained password policy (PSO), which is often stricter for exactly
the admin groups that map to Ansilume's admin role
(`Get-ADFineGrainedPasswordPolicy -Filter *` lists them). The other half
is left for the user's own typos at their workstation and in other
applications, which Active Directory counts too. Keep
`LOGIN_FAILURE_WINDOW` longer than the longest "Reset account lockout
counter after" (`LockoutObservationWindow`) of those policies: Active
Directory forgets the bad passwords only after that time without one, and
Ansilume's window must not end first. Up to the AD campaign's fixes the
window ran from the first attempt, and a burst just before it ended and
one right after it reached the directory with twice the limit.

**Control characters.** A username with a control character (C0, `DEL` or
C1, such as a NUL byte) is refused with
`Username must not contain control characters.` before any account is
looked up, and audited as `user.login.failed`: Samba cut such a name at
the NUL and bound as the user, so that `jdoe<NUL>a`, `jdoe<NUL>b` … each
had a throttle of their own.

**Who can throttle whom.** Whoever knows the name of a directory user can
keep its sign-in throttled for as long as they send one attempt per
`LOGIN_FAILURE_WINDOW`: its counter is the same for every address, so
that Ansilume never takes more than `LOGIN_MAX_FAILURES` bad passwords of
the account to the domain controller. The name of a local account counts
per client address: wrong passwords from one address throttle its sign-in
from that address only, and the local superadmin signs in from their own.
Up to the review of the AD campaign's fixes a local name counted for every
address too, and one wrong password per window from anywhere kept the only
superadmin of an installation without LDAP out until a shell cleared it.
Whoever reaches the sign-in page from
the same address as others uses up `LOGIN_MAX_FAILURES_PER_IP` for all of
them: with the default of 100, 100 wrong passwords throttle every sign-in
from that address, the local break-glass superadmin's included, for
`LOGIN_FAILURE_WINDOW` after the last one. Behind a reverse proxy, a NAT,
Docker's userland proxy (a port published on `127.0.0.1` or `::1`, or
rootless Docker) every client has the same address unless Ansilume is
told the client's: set `TRUSTED_PROXIES`, below. Where that is not
possible, raise `LOGIN_MAX_FAILURES_PER_IP` to well above the failed
sign-ins all users of that address make in a window (it only slows down
guessing over many usernames; `LOGIN_MAX_FAILURES` still protects each
account), or set it to `0`. `php yii login/unthrottle` clears a throttle
at once (below).

#### Client addresses behind a proxy

PHP gets the address that connected to the bundled nginx (nginx passes
its `$remote_addr` on as `REMOTE_ADDR`), and nginx passes the request's
`X-Forwarded-For` on unchanged. `TRUSTED_PROXIES` names, comma-separated,
the IP addresses or CIDR ranges of the proxies in front of the bundled
nginx whose `X-Forwarded-For` Ansilume believes, for the throttle, the
audit log and the log lines:

```dotenv
# Caddy, Traefik or nginx on the Docker host, which reaches the published
# port through the gateway of the stack's network
TRUSTED_PROXIES=172.18.0.1
```

- Only a request from one of these addresses has its `X-Forwarded-For`
  read, and from it the right-most address that is not one of them: the
  proxy must append the address it got the request from
  (`proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;` in
  nginx; Caddy, Traefik and HAProxy with `option forwardfor` do so), so
  that what a client puts in front of it is never believed. A client that
  connects to the bundled nginx directly, from an address that is not
  listed, cannot name another address with the header.
- Only `X-Forwarded-For` is believed: `X-Forwarded-Proto`,
  `X-Forwarded-Host` and `Forwarded` change nothing (`APP_URL` makes the
  links). The runner API's transport warning has its own list,
  `RUNNER_TRUSTED_NETWORKS` ([runners.md](runners.md#plain-http-warning)).
- List only addresses from which no one but the proxy connects. Where every
  client reaches nginx through the same address (Docker's userland proxy,
  rootless Docker, a NAT), listing it lets every client name any address:
  the per-IP limit no longer counts anything, and the audit log records
  what the clients say. Put the proxy in front instead, or leave
  `TRUSTED_PROXIES` empty and size `LOGIN_MAX_FAILURES_PER_IP` as above.
- An entry that is no IP address or CIDR range is ignored. Find the
  address the proxy connects from in the `ip_address` of the audit log, or
  in nginx's access log (`docker compose logs nginx`), before you set it.

#### Clearing a throttle

```bash
docker compose exec -u www-data app php yii login/unthrottle admin
docker compose exec -u www-data app php yii login/unthrottle --ip=198.51.100.7
docker compose exec -u www-data app php yii login/unthrottle --all
```

A username clears the counter of the name as typed, that of its
Ansilume account, and that of its directory account (from the LDAP UID
and DN the account stores and, while LDAP is enabled, from the
directory). Other names the user may type, such as the user principal
name, keep theirs: name them too, or use `--all`, which clears every
counter (it needs the bundled Redis cache). `--ip` takes the address as
the audit log records it. Each run is audited as `user.login.unthrottled`
with what it cleared. Clearing does not unlock an account Active
Directory locked: unlock it there (`Unlock-ADAccount`, or
`samba-tool user unlock`).

The throttle counts what users type and where they come from; it does not
protect the service account, which every LDAP sign-in binds first,
whoever signs in. A wrong `LDAP_BIND_PASSWORD` locks the service account
out after as many sign-in attempts as the domain's lockout threshold, and
then every LDAP sign-in fails: see [The service account](#the-service-account).

---

### Forgotten passwords

Ansilume keeps no password of an LDAP account and sends no reset link for
it: **Forgot password?** answers every address alike (`If an account with
that email exists, a password reset link has been sent.`), so that it
tells nobody which addresses have an account. While `LDAP_ENABLED=true`
the page says so to everyone: `Signing in with your directory (LDAP /
Active Directory) account? Ansilume does not keep its password and sends
no reset link for it: reset it in the directory, as your IT department
does.` Up to 2.18.0 a directory user waited for a mail that never came.

### Finding a user

A directory adds an account with every first sign-in, so the users list
soon has many pages. Its search box finds the users whose username or
email address holds the text, on every page, and **Source** lists the LDAP
or the local accounts only; the API takes the same as
`GET /api/v1/users?q=<text>&auth_source=ldap`. Up to 2.18.0 the box
filtered only the rows of the page shown, and the API had no search.

## Console commands

```bash
# Verify the directory is reachable, the service-account bind works and
# LDAP_BASE_DN (and LDAP_GROUP_BASE_DN) can be read. Shows the settings as
# they are used (port, URIs, encryption, verification, CA file, timeout),
# the group base DN, the role mapping and the default role, and warns of
# plain LDAP, of an unchecked certificate, of a missing service account and
# of name keys and roles that do not exist. Exits with 1 when the bind or
# the base DN search fails, or a key of LDAP_ROLE_MAPPING names no group.
docker compose exec -u www-data app php yii ldap/test-connection

# Look up a single user (no password needed). Shows DN, UID, email,
# group membership (name and DN), the resulting Ansilume role assignment
# and the default role every signed-in user holds on top ("Also holds").
docker compose exec -u www-data app php yii ldap/test-user jdoe

# Reconcile every LDAP-backed user with the directory. Updates attributes
# and roles, disables accounts whose user search finds no entry and
# accounts Active Directory disabled or let expire, and re-enables the ones
# it disabled once it finds them again; an account deactivated in Ansilume
# stays inactive. A lookup that fails changes nothing.
docker compose exec -u www-data app php yii ldap/sync

# Same as above but reports without making changes: for each user found
# what it would change (`roles +<added> -<removed>`, `email <old> → <new>`,
# `username <old> → <new>`) or `unchanged`, and the error of an account it
# could not save.
docker compose exec -u www-data app php yii ldap/sync --dry-run

# Disable the accounts the directory has no entry of even when they are
# more than LDAP_SYNC_MAX_MISSING_PERCENT allows, and revoke roles from
# more of their holders than LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT allows
# (see below).
docker compose exec -u www-data app php yii ldap/sync --force
```

The run lists each account it changed with what it changed
(`- <username>: updated: roles +<added> -<removed>`, `email <old> → <new>`,
`RE-ENABLED`, as `--dry-run` names them; up to 2.18.0 only the dry run
named them) and ends with
`[ldap] Done. updated=<n> unchanged=<n> disabled=<n> re-enabled=<n> errors=<n>`,
or, when a failed service bind stopped it, with
`[ldap] Stopped at the failed service bind. updated=<n> …`:
`updated` counts the accounts it changed (or, with `--dry-run`, would
change), `unchanged` those it found as they are. Up to 2.18.0 every user
found counted as updated, and the dry run named the roles of the user's
groups but never a role it would remove. An error while one account is
saved (`- <username>: update failed → counted as an error (<reason>)`,
a database error by its class and codes only) counts as an error and the run goes on with the next
user; up to 2.18.0 it ended the run there.

Run `ldap/sync` from cron (e.g. nightly) so accounts that have been removed
or disabled in the directory lose their Ansilume access in a timely fashion.
Between two runs, an offboarded user keeps the sessions, the remember-me
cookie (30 days, renewed on use) and the API tokens they had: run it as
often as offboarding needs (hourly, say), and deactivate the account in
Ansilume to end its access at once.

`ldap/sync` finds each account by the LDAP UID it stores, so a user
renamed in the directory keeps their account (see
[Renamed directory users](#renamed-directory-users)); an account without
one is looked up by its username. A user search that runs and finds no
entry disables an account
(`- <username>: missing in directory → DISABLE (User not found in directory.)`),
and so does an entry that Active Directory disabled (the bit
`ACCOUNTDISABLE` of `userAccountControl`) or let expire (`accountExpires`
in the past):
`- <username>: disabled in the directory → DISABLE (Account disabled in the directory (userAccountControl).)`.
Ansilume reads both attributes with every user search; a lockout and a
password that must be changed do not disable the account. Up to 2.18.0
an account disabled in Active Directory, the usual first step of an
offboarding, stayed active with its sessions, remember-me cookie, API
tokens and roles; only a `LDAP_USER_FILTER` with
`(!(userAccountControl:1.2.840.113556.1.4.803:=2))` made the sync disable
it, and nothing caught an expired account.

A user search that runs and finds no entry is also what a wrong
`LDAP_BASE_DN` or `LDAP_USER_FILTER`, a service account that lost its
read rights on the users' OU, users moved out of the base DN, or a changed
`LDAP_ATTR_UID` look like to the sync: as if everyone had left. So
`ldap/sync` looks every account up first, and stops before it changes any
when it would disable more than `LDAP_SYNC_MAX_MISSING_PERCENT` (default
`20`) of the active LDAP accounts as missing, and at least 2:
`[ldap] <n> of <n> active LDAP account(s) would be disabled because the directory has no entry of them, more than LDAP_SYNC_MAX_MISSING_PERCENT (20%) allows: sync stopped, no user changed. …`
It changes no account, records `ldap.sync.refused` and exits with `1`;
`--dry-run` prints what the run would do and the same line, and exits
with `1` too. Accounts Active Directory disabled or let expire do not
count. When those users did leave, run `ldap/sync --force`; `100` turns
the limit off. Up to 2.18.0 such a run disabled every LDAP account,
deleted all their API tokens for good, and exited with `0`.

A group filter that is valid but finds no group (`groupOfNames` where the
directory has `group`), a key of `LDAP_ROLE_MAPPING` with a typo, and a
mapped group moved to another OU or renamed (see
[Groups and roles](#groups-and-roles)) look to the sync as if every user
had left the group. So `ldap/sync` also stops before it changes any
account when it would revoke a role from more than
`LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT` (default `50`) of the LDAP accounts
that hold it, and from at least 2 of them:
`[ldap] This sync would revoke the role "admin" from 3 of 3 LDAP account(s), more than LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT (50%) of the LDAP accounts that hold a role allows: sync stopped, no user changed. …`
It counts the accounts the directory has and whose roles it manages (a
mapping is set); an account it disables loses every role, which the limit
above guards. It changes no account, records `ldap.sync.refused` (with
`roles`, `{role: {holders, revoked}}`, and `max_role_removal_percent`) and
exits with `1`; `--dry-run` prints each `roles +<added> -<removed>` and the
same line, and exits with `1` too. When those users did leave their
groups, run `ldap/sync --force`; `100` turns the limit off. One account
losing a role never stops a run, also when it is the role's only holder.
Up to the AD campaign's fixes such a run revoked admin from every LDAP
admin and exited with `0`, and only a local superadmin could repair it.

A lookup that fails says nothing about the user, so `ldap/sync` leaves that
account, its roles and its API tokens as they are, prints
`- <username>: lookup failed → left unchanged (<reason>)` and counts it
under `errors`: a user or group search that fails or does not run to the
end (a referral to another server, a size limit), and a user search that
matches more than one entry. A failed service bind stops the run, as every
further lookup would fail too:
`[ldap] Service bind failed (<reason>): sync stopped, <n> user(s) left unchanged.`
LDAP that is enabled without a host or base DN stops it before the first
user:
`[ldap] LDAP is enabled but not fully configured (host or base DN missing): sync stopped, no user changed.`
A connection the domain controller or the network drops during a run (a
restart, a failover, an idle timeout) is opened again once, with the
service account bound again, and the search repeated; up to 2.18.0 every
lookup after the drop failed. An account Ansilume cannot save (its
attributes refused) is counted as an error with the reason
(`- <username>: update failed → counted as an error (The account could not be saved (email).)`),
and its roles follow the directory all the same: a role of a group the
user left is revoked. Up to 2.18.0 such an account kept its roles,
the sync printed `provisionOrUpdate failed` without a reason, and the dry
run reported nothing.

The command exits with `0` when it counted no error, with `1` when it
counted one (a failed lookup or service bind, or an account it could not
update) or stopped or alerted (the limit above; a run that disabled the
last active superadmin prints
`[ldap] No active superadmin is left after this sync: sign in with a local superadmin, or run php yii setup/admin to create one.`),
and with `78` when LDAP is enabled but not fully configured; with
`LDAP_ENABLED=false` it prints `[ldap] LDAP is disabled — nothing to sync.`
and exits with `0`, unless active LDAP accounts exist: then it prints
`[ldap] LDAP is disabled, but <n> active LDAP account(s) keep their sessions and API tokens, and nothing disables those the directory no longer has: deactivate them in Ansilume, or enable LDAP again.`
and exits with `78` (see [Turning LDAP off](#turning-ldap-off)).
`--dry-run` takes the same paths and changes nothing.
Make a non-zero exit alert someone. Cron mails what a job prints to
`MAILTO`, and nothing when it prints nothing; a line that sends the output
to a log (`>> ldap-sync.log 2>&1`) never alerts. Save this script as
`/usr/local/bin/ansilume-ldap-sync` (mode 0755; set the directory and the
`-f` options of your installation, see step 2 of
[TLS and the CA of your directory](#tls-and-the-ca-of-your-directory)):

```sh
#!/bin/sh
# Runs ldap/sync, keeps its output in a log, and prints it, so that cron
# mails it, only when the run did not exit with 0.
cd /opt/ansilume || exit 1
log=/var/log/ansilume/ldap-sync.log
mkdir -p "${log%/*}" || exit 1
rc=0
out=$(docker compose exec -T -u www-data app php yii ldap/sync 2>&1) || rc=$?
printf '%s exit %s\n%s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$rc" "$out" >> "$log"
if [ "$rc" -ne 0 ]; then
    printf 'ldap/sync exited with %s:\n%s\n' "$rc" "$out"
fi
exit "$rc"
```

and run it from root's crontab, as often as offboarding needs:

```
MAILTO=ops@corp.example.com
15 * * * * /usr/local/bin/ansilume-ldap-sync
```

A sync that no longer runs at all (the crontab lost, the host replaced)
mails nothing. Every run with LDAP enabled that is no dry run records its
time and exit code (`ldap_sync_status`, since the update after 2.18.0):
`bin/diagnose` shows the last success in its section **LDAP Sync** and
warns when none succeeded, the last success is more than 25 hours old
(`The last successful ldap/sync ended <n> hour(s) ago (… UTC): check its cron line and its log …`)
or the last run failed, and `/metrics` gives
`ansilume_ldap_sync_last_success_timestamp` (`0` before the first
success), `ansilume_ldap_sync_last_run_timestamp` and
`ansilume_ldap_sync_last_exit_code` while LDAP is enabled, and
`GET /api/v1/admin/ldap/test` gives the same with the warning of
`bin/diagnose` as `sync`. Alert on
`time() - ansilume_ldap_sync_last_success_timestamp > 90000` (see
[monitoring.md](monitoring.md)). A run that cannot record itself (the
migrations did not run) prints
`[ldap] Could not record this run in ldap_sync_status (…)` and keeps its
exit code. Failures are explained in
[troubleshooting.md](troubleshooting.md#ldapsync-fails-a-lookup-or-the-service-bind-failed).

The entry runs the sync as `www-data`, the user of the web server, as
every console command of this guide does. Run as root, a sync that finds
no `runtime/logs/app.log` creates it as root's, so the errors of the web
UI are lost; one that rotates a full log leaves copies that root owns (see
[troubleshooting.md](troubleshooting.md#app-or-queue-worker-container-is-unhealthy-the-log-file-cannot-be-written)).

---

## REST API

| Method | Path | Description |
|--------|------|-------------|
| `GET`  | `/api/v1/admin/ldap/test` | Connection diagnostic (admin only). |
| `POST` | `/api/v1/admin/ldap/test` | Diagnostic + optional user lookup or full bind verification (admin only). |

Both answer `401` without a token and `403` to everyone but admins. The
diagnostic's `connection` has the fields of `ldap/test-connection`:
`uri`, `port`, `encryption`, `verify_peer`, `ca_cert`, `timeout`,
`service_bind`, `base_dn_search`, `error` and `warnings` (see
`web/openapi.yaml`, `LdapDiagnosticResult`). Up to 2.18.0 the endpoint
answered `404` to every request: its route never reached its controller.

A `POST` with a `password` binds as the user, as a sign-in does: a wrong
password counts toward Active Directory's lockout of the account
(`badPwdCount`), and the answer names why the test failed (`User bind
failed (invalid credentials).`, `User not found in directory.`), so an
admin learns which usernames exist. Test with your own account or a test
account. Every call is audited as `ldap.test.performed` with the
username, whether a password was sent, what the user's bind gave
(`user_bind`: `accepted`, `refused`, `no_verdict`, or null when no bind
was sent) and the reason of a failure (`error`). A `username` or
`password` that is no string answers `422` (up to 2.18.0: `500`).

Example: verify that user `jdoe` resolves and which roles they would be granted.

```bash
curl -X POST -H "Authorization: Bearer $TOKEN" \
     -H "Content-Type: application/json" \
     -d '{"username":"jdoe"}' \
     https://ansilume.example.com/api/v1/admin/ldap/test
```

The submitted password is **never** logged, persisted, or returned.

---

## Lifecycle: enable, disable, re-enable

| Directory event | Ansilume reaction |
|---|---|
| First successful bind | Creates local row (if `LDAP_AUTO_PROVISION=true`); maps roles; audited. |
| Subsequent successful bind | Updates username, DN and email (Ansilume stores no display name); reconciles roles; audited. |
| Group membership changes | While `LDAP_ROLE_MAPPING` maps a group: roles diffed and added/removed at next login or `ldap/sync` run. Without a mapping roles are managed in Ansilume. |
| Group search fails | The sign-in is refused and the account keeps its roles; `ldap/sync` counts an error. |
| User leaves every mapped group | Loses the mapped roles (keeps `LDAP_DEFAULT_ROLE`, if set, and `viewer`), but **not** a superadmin flag: see [Groups and roles](#groups-and-roles). |
| User removed from directory | `ldap/sync` (its user search runs and finds no entry) marks the account inactive, rotates `auth_key` (kills active sessions), deletes API tokens, revokes RBAC. Audited. |
| Account disabled or expired in Active Directory | The bind is refused; `ldap/sync` disables the account as for a user removed from the directory, with the reason `Account disabled in the directory (userAccountControl).` or `Account expired in the directory (accountExpires).` Enabled again in the directory: the next `ldap/sync` or bind re-activates it, without the deleted API tokens. |
| User renamed in directory | The account is found by its LDAP UID and takes the new username at the next bind or `ldap/sync`; nothing is disabled. See [Renamed directory users](#renamed-directory-users). |
| The directory has no entry of many users at once (a wrong `LDAP_BASE_DN` or `LDAP_USER_FILTER`, lost read rights) | `ldap/sync` stops before it changes anything when they are more than `LDAP_SYNC_MAX_MISSING_PERCENT` of the active LDAP accounts, records `ldap.sync.refused` and exits with `1`; `--force` disables them. |
| A mapped group moved or renamed, or a group filter or mapping key that matches nothing | `ldap/test-connection` fails and names the keys that name no group; `ldap/sync` stops before it changes anything when it would revoke a role from more than `LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT` of its holders, records `ldap.sync.refused` and exits with `1`; a sign-in revokes the user's mapped roles, recorded with `no_mapped_group`. |
| Directory cannot be read | `ldap/sync` changes nothing for a user whose lookup fails (service bind, user or group search) and counts an error; a failed service bind stops the run. Exit code `1`. |
| User deleted and created again under the same name | Another entry (another `LDAP_ATTR_UID`): its sign-in is refused (`ldap.user.uid_mismatch`), and `ldap/sync` disables the old account as missing. See [Recreated directory users](#recreated-directory-users). |
| Directory entry is a computer account | Never signs in; `ldap/sync` disables its account. |
| User restored in directory | Next successful bind, or the next `ldap/sync` that finds the user, re-activates an account that `ldap/sync` deactivated (`user.ldap_sync_disabled`), with the roles their groups map to. Audited. |
| Account deactivated in Ansilume (**Deactivate**, the Edit User form, `PUT /api/v1/users/{id}`) | Stays inactive whatever the directory says: a successful bind is refused with the generic error and audited as `ldap.login.failed` (`Account deactivated in Ansilume.`); `ldap/sync` updates its DN, email and roles and prints `- <username>: deactivated in Ansilume, not by ldap/sync → left inactive`. The user page says so under the status. |
| Account deactivated in Ansilume, local or LDAP | Its sessions and remember-me cookies end (a new `auth_key`) and its API tokens are deleted (`tokens_revoked` in the audit entry); activating it again brings neither back. |

All lifecycle events emit dedicated audit log entries:

Each `ldap.user.*` entry says what wrote it: `via: sign-in`, the user's
own sign-in, whose entry names the user as the actor (`user_id`), or
`via: sync`, `ldap/sync`, whose entry names no user (the system), as an
admin ran it. Up to 2.18.0 the entries of `ldap/sync` named the user it
disabled as the actor, so a filter of the audit log by that user listed
their own deactivation.

- `ldap.user.provisioned` — new account created
- `ldap.user.synced`      — attributes (`email`, `username`, `dn`, `uid`, each as `{from, to}`) or role assignments changed
- `ldap.user.disabled`    — disabled by `ldap/sync`
- `ldap.user.reenabled`   — an account `ldap/sync` disabled, activated again by a bind or `ldap/sync` once the directory has the user
- `ldap.user.roles_changed` — RBAC diff applied; `no_mapped_group` when the user's groups held no mapped group (see [Groups and roles](#groups-and-roles))
- `ldap.login.failed`     — directory rejected the bind, or the account was deactivated in Ansilume (separate from local failures); its reason says why, Ansilume's refusals of an account included (see [What a refused sign-in records](#what-a-refused-sign-in-records))
- `ldap.user.uid_mismatch` — a directory entry of another LDAP UID signed in with the name of an account
- `ldap.sync.refused`     — `ldap/sync` stopped before it changed anything: it would have disabled more accounts as missing than `LDAP_SYNC_MAX_MISSING_PERCENT` allows, or revoked a role from more of its holders than `LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT` allows (`roles`)
- `user.login.throttled`  — a sign-in refused by [throttling](#throttling), local or LDAP; `"throttled": "directory account"` when the counter of the directory account refused it
- `user.login.unthrottled` — `php yii login/unthrottle` cleared counters of the [throttle](#clearing-a-throttle)
- `ldap.test.performed`   — `/admin/ldap/test` was invoked

### Turning LDAP off

`LDAP_ENABLED=false` refuses every new LDAP sign-in, but the LDAP
accounts stay active: their open sessions, their remember-me cookies (up
to 30 days, renewed on use) and their API tokens go on working, and
nothing disables those the directory no longer has, as `ldap/sync` looks
nobody up. Before turning LDAP off for good, run a last
`php yii ldap/sync`, then deactivate the LDAP accounts that must not keep
their access (**Deactivate** ends their sessions and deletes their API
tokens). While active LDAP accounts exist, `ldap/sync` with LDAP turned
off exits with `78`, so that its cron alert says so.

---

## Security model

- The bind password is read from the environment, or from the file
  `LDAP_BIND_PASSWORD_FILE` names, and held only in memory.
- `LDAP_ENCRYPTION`, `LDAP_VERIFY_PEER`, `LDAP_TIMEOUT` and `LDAP_HOST` are
  read strictly: a value that is none of those they take stops every LDAP
  connection, so a typo never falls back to clear text or to an unchecked
  certificate. Every bind and search is bounded by `LDAP_TIMEOUT`.
- The user's submitted password is forwarded to the directory once per bind
  attempt and never echoed back, logged, or persisted.
- Empty DNs and empty passwords are rejected before they reach the wire,
  defending against RFC 4513 unauthenticated-bind exposure where a server
  treats `(dn, "")` as anonymous and replies success; so is a service
  account (`LDAP_BIND_DN`) without a password.
- All filter parameters are escaped with `ldap_escape(LDAP_ESCAPE_FILTER)`.
- Sign-ins are throttled per username and per client address (see
  [Throttling](#throttling)), computer accounts never sign in, and an
  account is never handed to another directory entry (see
  [Recreated directory users](#recreated-directory-users)).
- Failed logins always show the same "Incorrect username or password"
  error so the form does not leak whether a username exists locally,
  exists in the directory, or was rejected.
- Local users with `auth_source=local` cannot be flipped to `ldap` (and
  vice versa) via either the web UI or the API — the field is locked
  after creation. Letting it flip would either orphan the bcrypt hash
  or expose a directory-managed account to local password login.
- The directory never sets or clears the superadmin flag: an LDAP user
  who has it keeps it whatever their groups (see
  [Groups and roles](#groups-and-roles)).
- A group search that fails, or a role mapping that is invalid, refuses
  the sign-in and changes no role: a directory that cannot be read never
  costs a user their roles, and never signs them in with the wrong ones.
- Deactivating an account, local or LDAP, ends its sessions and
  remember-me cookies and deletes its API tokens; activating it again
  brings none of them back. Up to 2.18.0 they worked again once the
  account was activated.
- An account an admin deactivates in Ansilume stays inactive whatever the
  directory says: to lock out an LDAP user who is still in the directory,
  deactivate the account in Ansilume. A sign-in or `ldap/sync` activates
  again only an account that `ldap/sync` deactivated because the directory
  no longer had the user. Up to 2.10.1 `ldap/sync` activated every inactive
  LDAP account the directory had, and a sign-in the user's own.

---

## Operational checklist

- [ ] `docker compose exec app php -m | grep -x ldap` prints `ldap` (prebuilt images: 2.11.0 or later).
- [ ] `LDAP_ENABLED=true` and the rest of the block filled in.
- [ ] `php yii ldap/test-connection` exits with `0`, and its `Service bind:` and `Base DN search:` lines read `OK`.
- [ ] Its `Role mapping:` line says no `NOT FOUND`, and it runs again after every move or rename of a mapped group, whose DN key changes with it.
- [ ] `LDAP_ENCRYPTION` is `ldaps` or `starttls`, `LDAP_VERIFY_PEER` is `true`, and `LDAP_CA_CERT` names the CA of the directory unless the system CAs know it.
- [ ] `LDAP_HOST` names more than one domain controller, by the names their certificates carry.
- [ ] `php yii ldap/test-connection` prints no `Warning:` line: the transport is encrypted and checked, a service account is set, `LDAP_ROLE_MAPPING` maps group DNs, and every role it names exists.
- [ ] `php yii ldap/test-user <known-user>` returns the expected groups + roles; nested groups need the in-chain `LDAP_GROUP_FILTER`, and groups outside `LDAP_BASE_DN` need `LDAP_GROUP_BASE_DN`.
- [ ] A test login through the web UI succeeds.
- [ ] `LDAP_USER_FILTER` keeps `(objectCategory=person)` and finds only the users who may sign in (every one of them holds `viewer`).
- [ ] `LOGIN_MAX_FAILURES` is at most half the lowest lockout threshold of the domain and of every fine-grained password policy, and `LOGIN_FAILURE_WINDOW` longer than their longest lockout counter reset time.
- [ ] Behind a reverse proxy, `TRUSTED_PROXIES` names it and the audit log records the clients' addresses; otherwise `LOGIN_MAX_FAILURES_PER_IP` is sized for everyone who shares the address.
- [ ] `ldap/sync --dry-run` reports the user list you expect, and no role it would remove that it should keep.
- [ ] No LDAP user has the superadmin flag; the admin role comes from a mapped group.
- [ ] `ldap/sync` is scheduled in cron for the lifecycle reconciliation, as often as offboarding needs, and a non-zero exit code alerts someone (the script of [Console commands](#console-commands) mails its output; a line that only appends to a log does not).
- [ ] `bin/diagnose` shows a recent success in **LDAP Sync**, and monitoring alerts on `time() - ansilume_ldap_sync_last_success_timestamp > 90000`.
- [ ] The service account reads only, is no member of Protected Users, has no lockout threshold of its own (a fine-grained password policy) and a long random password; its rotation follows [The service account](#the-service-account).
- [ ] With a Global Catalog, the mapped groups are universal groups; read-only domain controllers come after writable ones in `LDAP_HOST`.
- [ ] `ldap/sync --dry-run` disables no account you expect to stay; `LDAP_SYNC_MAX_MISSING_PERCENT` fits how many users may leave between two runs, and `LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT` how many of a role's holders may leave its groups.
- [ ] LDAP users who must not sign in, also while the directory still has them, are deactivated in Ansilume: the directory does not activate such an account again.
- [ ] Local admin account is preserved as a break-glass — never delete it: `ldap/sync` disables an LDAP superadmin the directory no longer has like any other account.

---

## Testing against Active Directory

`tests/ad/run.sh all` starts a Samba Active Directory domain controller and a
fresh installation set up as this page says (the Active Directory example,
`LDAP_CA_CERT` with the override above), and runs a scenario of first
sign-ins, `ldap/sync`, users disabled, moved, renamed and recreated, the
account states AD refuses, wrong settings and a domain controller that stops
or hangs; [tests/ad/README.md](../tests/ad/README.md) says what it checks.
It is run by hand, before a release that changes LDAP, and is no part of the
test suites.

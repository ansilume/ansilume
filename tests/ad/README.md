# The AD test bed

A Samba 4 Active Directory domain controller and a fresh Ansilume
installation, set up as [docs/ldap.md](../../docs/ldap.md) tells a customer,
with a scenario that runs what a customer's directory does to Ansilume:
first sign-ins from AD groups, `ldap/sync`, a user disabled, moved, renamed,
deleted and created again, names with umlauts and commas, the account states
AD refuses, a filter that finds nobody, the domain's lockout, settings a
customer gets wrong, and a domain controller that stops or hangs while users
sign in.

It is run by hand, before a release that touches `services/ldap/`,
`commands/LdapController.php`, the sign-in, the LDAP settings or docs/ldap.md.
It is no part of the five suites of `bin/tests-*.sh` (it needs a few minutes
and about 3 GB of images), and it never touches the development stack: its
compose projects are `ansilume-ad-dc` (the DC, network `ansilume-ad`) and
`ansilume-ad` (the installation).

## Run

```bash
tests/ad/run.sh all        # from scratch: down, up, scenario (about 10 minutes the first time)
tests/ad/run.sh up         # build the images, start and seed the DC, install Ansilume
tests/ad/run.sh scenario   # the scenario against what "up" made (once per "up": it changes the directory)
tests/ad/run.sh seed       # seed the directory again
tests/ad/run.sh status
tests/ad/run.sh down       # remove both projects, their volumes and the work directory
```

Needs Docker with Compose v2, `curl`, `openssl` and `awk`. Settings, from the
environment:

| Setting | Default | |
|---------|---------|-|
| `AD_WORK_DIR` | `${TMPDIR:-/tmp}/ansilume-ad-testbed` | the installation, the generated passwords, the results |
| `AD_HTTP_PORT` | `18095` | the installation's nginx, on 127.0.0.1 only |
| `AD_IMAGE_TAG` | (none: images built from this checkout) | test the released images `ghcr.io/ansilume/*:<tag>` instead |
| `AD_BULK` | `50` | bulk users of the seed |

`up` writes new random passwords for every run to `$AD_WORK_DIR/secrets.env`
(the DC's Administrator, every seeded user, the service account and the local
admin `admin`); the repository holds none. While the installation is up, sign
in at `http://127.0.0.1:18095` with any seeded user and `AD_USER_PASSWORD`.

## What it does

`up`:

1. builds the DC (`dc/Dockerfile`, Debian with Samba, pinned by digest), the
   Playwright image of `docker/playwright/Dockerfile` and, without
   `AD_IMAGE_TAG`, the images of `docker/php/Dockerfile.prod`,
   `docker/nginx/Dockerfile.prod` and `docker/runner/Dockerfile`;
2. provisions the domain `AD.ANSILUME.TEST` (DC `dc1.ad.ansilume.test`, LDAPS
   on 636 and StartTLS on 389 with Samba's own CA, simple binds over plain
   LDAP refused) and seeds it (`seed/seed.py`): the OUs, users and groups
   below, a lockout policy (10 bad passwords) and a PSO that keeps `llocked`
   locked;
3. installs Ansilume in `$AD_WORK_DIR/install` as the quickstart's download
   mode does: `docker-compose.prebuilt.yml` as `docker-compose.yml` (without
   container names, and with the images built from the checkout), `.env` from
   `.env.prod.example` with every `CHANGE-ME` filled in, `LDAP_ENABLED=true`
   and the block of `install/ldap.env` (docs/ldap.md, "Minimum viable config
   (Active Directory)", with `LDAP_CA_CERT`), the DC's CA as `ldap-ca.pem` and
   `install/docker-compose.override.yml`, which mounts it as docs/ldap.md "TLS
   and the CA of your directory" says; then `setup/admin` and `docker compose
   up -d`.

`scenario` writes one line per check to `$AD_WORK_DIR/out/results.txt`
(`PASS` or `FAIL`, what was expected and what came), the Playwright output to
`out/playwright.log` and its report to `out/report`, and exits 1 when a check
failed. The browser checks are the tests of `specs/`, one phase per `[TAG]`,
which `scenario.sh` runs in order with `-g` while it changes the directory
with `samba-tool` and runs `ldap/sync` between them:

| Step | What is checked |
|------|-----------------|
| 1 | the checklist of docs/ldap.md: the ldap extension, `ldap/test-connection` without warnings, `ldap/test-user` |
| 2 `[P1]` | first sign-in of an admin, an operator, a viewer (default role), a member through a nested group and a user in no group; what each reaches in the browser and with an API token; `GET /api/v1/admin/ldap/test` |
| 2 `[UI]` | the pages only LDAP shows, which `tests/e2e` (LDAP off) never renders: New User hides the password of an LDAP account and creates one without it, the Role of an LDAP account whose roles the directory manages is disabled, Forgot Password tells directory users to reset their password in the directory |
| 3 | `ldap/sync --dry-run` and `ldap/sync` of unchanged users |
| 4 `[P2]` `[P3]` | AD disables `vviewer` and moves `jdoe` to the admins: the sync ends vviewer's session, remember-me cookie and token, refuses its sign-in with the reason audited, makes jdoe an admin; enabled again, vviewer signs in without its old token |
| 5 `[EDGE]` | umlauts, a comma, an apostrophe, the CN of another user, no or a shared mail, capitals and blanks sign in; disabled, must-change-password, locked, expired, outside the base DN, a computer account, the UPN and `DOMAIN\user` are refused with the reason audited; `jürgen` never gets `jurgen`'s account; a member of a look-alike "Ansilume Admins" in another OU gets no admin |
| 6 `[RENAMED]` | a user renamed in AD keeps the account; a user deleted and created again under the same name is refused until an admin rebinds the account (`PUT /api/v1/users/{id}` with an empty `ldap_uid`) |
| 7 | a `LDAP_USER_FILTER` that finds nobody: the sync stops before it disables anyone |
| 8 | one bad-password count per failed sign-in, the throttle stops below the domain's lockout |
| 9 | wrong settings: `ssl`, `ture`, `5s`, a host the certificate does not name, no CA, a base DN that does not exist, a name key of the mapping, a mapping that is no JSON, plain LDAP, StartTLS, a second DC in `LDAP_HOST` |
| 10 `[DCDOWN]` `[DCUP]` | the DC stopped: AD sign-ins refused within 8 s, the local admin and open sessions go on, the sync stops without changing anyone; back: sign-ins work. The DC paused (it answers nothing): a sign-in and the sync end within `LDAP_TIMEOUT` + 2 s |
| 11 `[TOTP]` | an AD user enrols TOTP; a code signs in once |
| 12 `[FILTER]` | the memberOf filter of docs/ldap.md "Who may sign in", applied with `docker compose up -d`: nginx answers at once, a user in no named group is refused, a member through a nested group only with the in-chain variant |

## The directory

Every seeded user has the password `AD_USER_PASSWORD`; the service account
`CN=svc-ansilume,OU=Service Accounts,…` has `AD_SERVICE_PASSWORD`.

| Under `OU=Departments,DC=ad,DC=ansilume,DC=test` | |
|---|---|
| `OU=Groups` | `Ansilume Admins` (aadmin, multi, outsider), `Ansilume Operators` (jdoe, multi, ddisabled, pexpired, llocked, aexpired, the primary group of pgroup, and the group `Team Ops`), `Ansilume Viewers` (not mapped), `Team Ops` (nops, nested1), `Betrieb, Süd`, `Bulk Users` |
| `OU=Ansilume,OU=Users` | jdoe, aadmin, vviewer, jmueller (Jörg Müller), mschmidt, jadoe (`CN=Doe\, Jane`), jsmith, o'brien, ddisabled, pexpired, llocked, aexpired, nomail, dup1 and dup2 (one mail), nops, multi, nogroup, pgroup, nested1, jurgen, jürgen, the computer `kiosk01$` |
| `OU=Finance,OU=Users` | jsmith2 (the CN of jsmith), flook, and a second group `Ansilume Admins` (flook) |
| `OU=Bulk,OU=Users` | bulk0001 … |

`outsider` lives in `OU=External,DC=…`, outside `LDAP_BASE_DN`.

## Where Samba differs from a Windows DC

- Samba refuses a simple bind over plain LDAP because the DC sets
  `ldap server require strong auth = yes` (Samba's default), as a Windows DC
  does once it requires LDAP signing; one that does not would take it.
- Samba's CA issues the DC's certificate directly, and the DC sends only its
  own certificate: an enterprise CA with an intermediate needs the whole chain
  in `LDAP_CA_CERT` unless the DC sends the intermediate.
- `samba-tool user rename --samaccountname` changes the `sAMAccountName`
  only; the CN and the DN stay.

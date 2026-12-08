# Credentials

Ansilume manages four kinds of credentials — SSH keys, username/password
pairs, Ansible Vault passwords, and generic tokens. They are stored
AES-256-CBC encrypted in the database and decrypted only where they are
used, for example when a runner claims a job (see
[Security model](#security-model)). Ansilume writes them to no log and shows
them on no page; a playbook that prints one puts it into the job output,
which Ansilume does not mask for credentials. Answers to password fields of
a job template's survey are stored with the same encryption, see
[Password survey answers](#password-survey-answers).

A job template may attach **multiple credentials** at once. The primary
credential claims the Ansible connection slots (`--user`,
`--private-key`); additional credentials contribute secret environment
variables that playbooks read at runtime. A template has at most one
vault password, see [One vault password per job template](#one-vault-password-per-job-template).
This lets a single template combine an SSH key with a 1Password service-
account token with an API key, without juggling multiple templates.

## Credential types

| Type | Purpose | Injected as |
|---|---|---|
| **SSH Key** | Connect to target hosts over SSH. | `--user <username>` + `--private-key <tmpfile>` on the `ansible-playbook` command. |
| **Username / Password** | SSH password auth (where keys aren't an option). | `--user <username>` + the password in a `0600` temp file named by `ANSIBLE_CONNECTION_PASSWORD_FILE`. |
| **Vault Secret** | Decrypt Ansible-Vault-encrypted vars files. | `--vault-password-file <tmpfile>`. |
| **Token** | Arbitrary secret surfaced to the playbook as an env var. Use this for API keys, service-account tokens, webhook secrets — anything that doesn't map onto the three above. | Named environment variable (see below). |

The `username` field is only read for SSH Key and Username/Password
credentials. Vault and Token credentials ignore it — the UI hides the
field when you pick one of those types.

Password logins: ansible-core reads the SSH password from the file in
`ANSIBLE_CONNECTION_PASSWORD_FILE`. Before 2.6.0 the runner only set
`ANSIBLE_SSH_PASS`, which ansible-core never reads, so password logins
failed. The runner still sets `ANSIBLE_SSH_PASS` for inventories that
read it with `lookup('env', 'ANSIBLE_SSH_PASS')`. ansible-core 2.19 and
later (the Ansilume images run 2.22) hand the password to `ssh`
through `SSH_ASKPASS`. Older ansible-core versions, and
`ANSIBLE_SSH_PASSWORD_MECHANISM=sshpass`, need the `sshpass` program on
the runner.

## Secrets are required

Every credential needs the secret of its type: the private key, the
password, the vault password or the token. The form and the API reject
a credential without it, for example with `Token is required for Token
credentials.`

- **Editing:** leave the secret blank to keep the stored one. A secret
  you enter replaces it.
- **Changing the type:** enter the secret of the new type. Otherwise
  the old type's secret would stay behind, so the change is rejected.

The credential page shows the state of the stored secret:

| Status | Meaning | What to do |
|---|---|---|
| Stored | The secret of the type is there. | Nothing. |
| Missing | No secret is stored, as in credentials saved before this check existed. Jobs get nothing from it. | Edit the credential and enter the secret. |
| Cannot be decrypted | The secret was encrypted with a different `APP_SECRET_KEY`. Jobs that use the credential fail before they start. | Restore the old key, or enter the secret again. |

The API reports the same as `secret_status` (`ok`, `incomplete`,
`undecryptable`) on `GET /api/v1/credentials/{id}`.

## Where a credential is used

The credential page has a **Used by** card. It lists the job templates
that use the credential (as primary or additional credential), the
projects that use it to clone their repository, and how many jobs that
have not started yet need it. Templates and projects of teams you don't
belong to are only counted, never named. `GET /api/v1/credentials/{id}`
returns the same as `used_by`.

## Deleting a credential

A credential that nothing uses is deleted after a plain confirmation.

A credential in use is not deleted right away. The page offers
**Delete anyway**, and the confirmation names how many templates,
projects and waiting jobs use it. Deleting it detaches it from all of
them, and waiting jobs that need it fail before they start. The audit
log records the forced delete with those counts. Job templates with an
approval rule lose the credential too, although only admins change what
they run otherwise, and so do job templates on an inventory with an
approval rule: deleting credentials (`credential.delete`) is for admins by
default, keep it so (see **What an approval rule does not stop** in
[the update notes of 2.12.0](updating.md#after-updating-from-2111-or-older-approval-rules-for-inventories)
and of [2.10.0](updating.md#after-updating-from-290-or-older-approvals-and-workflows)).

Over the API, `DELETE /api/v1/credentials/{id}` answers `409` with
`error.used_by` while the credential is in use. Repeat the request with
`?force=1` to delete it anyway. Before 2.6.0 the API deleted it without
asking.

## Token credentials and custom env var names

Every token credential has an optional **Env var name** field. At
runtime Ansilume exports the decrypted token under that name. If you
leave the field empty it falls back to the historical default
`ANSILUME_CREDENTIAL_TOKEN`, which is what a job with a single token
gets for free.

**You must set a distinct env var name when attaching more than one
token to the same template** — two credentials can't both claim
`ANSILUME_CREDENTIAL_TOKEN`. Ansilume will log a warning and keep the
first one if you forget.

Valid names: upper-case letters, digits, and underscores, starting
with a letter or underscore. The UI validates the pattern before save.

## Attaching credentials to a job template

Open a template's edit form. The first select (`Credential`) is the
**primary** credential — the one that takes precedence on single-slot
Ansible args. Below it, an `Additional credentials` checkbox list lets
you pick any number of extras; they are persisted in the
`job_template_credential` pivot table with deterministic sort order.

The template page, the launch page and the job page list the
credentials in this order, with their role. So do the API responses of
`GET /api/v1/job-templates/{id}` (`credentials`, `credential_ids`) and
`GET /api/v1/jobs/{id}` (`credentials`).

What happens with them:

1. At launch, the job records the template's credentials in precedence
   order: the primary first, then the additional ones as listed. It also
   records their names, so the job page still names a credential that
   was deleted later.
2. When a runner claims the job, the server decrypts them. If one was
   deleted since the launch or cannot be decrypted, the job fails before
   it starts, with the reason in the job log. Before 2.6.0 such a
   credential was skipped and the job ran without it.
3. The runner feeds the list through `CredentialInjector::injectAll()`:
   - SSH Key / Username+Password: first-wins on their slot.
     If you attach two SSH keys, only the primary wins; extras are
     skipped with an info-level log entry.
   - Vault: the one vault password becomes `--vault-password-file`.
   - Token: every distinct `env_var_name` becomes its own env var.
4. Runs `ansible-playbook` with the merged args and env.
5. Deletes any temp files (private keys, passwords, vault-password
   files) in a `finally` block so secrets never outlive the process.

The audit log records which runner started the job and which
credentials it got, by name and role, never their secrets.

## One vault password per job template

Ansible gets one vault password from Ansilume. Before 2.7.0 the runner
silently ignored any further vault credential, so a template with two
looked fine but never used the second. Now:

- **Saving** a template with more than one vault password is rejected,
  as primary or additional credential, in the form and with `422` in the
  API. The error names the vault passwords involved.
- **Older templates** that already have two keep running with the one
  that takes precedence, the primary first, then the additional ones as
  listed. Their page shows which one is used and which is ignored, and
  the template list offers a filter for them. Their next save is
  rejected until only one is left.
- **Changing a credential's type** to Vault Secret is rejected while a
  template that uses it already has another vault password.

If your repository has one vault file per environment, such as DEV, TEST
and PROD with different passwords, give each environment its own job
template with its own vault password. The [vault check](#vault-files-in-your-repository)
then tells you when a template got the password of another environment.

## Vault files in your repository

After every sync Ansilume scans the project checkout for ansible-vault
content, without decrypting anything:

- encrypted files (`$ANSIBLE_VAULT;1.1;AES256`, and `1.2` with a vault ID),
- inline `!vault |` values in YAML files,
- the vault settings of the repository's `ansible.cfg`
  (`vault_password_file`, `vault_identity_list`, `ask_vault_pass`,
  `vault_id_match`, `vault_encrypt_salt`),
- findings such as a committed plaintext password file (`.vault_pass`, or
  a `vault_password_file` that is not a script), a password script, files
  Ansible cannot read, or a scan that stopped at a limit.

Manual projects never sync: they are scanned when they are saved, and
**Rescan** on the project page (or `POST /api/v1/projects/{id}/vault/scan`)
scans any project on demand, for example after files changed by hand.
Rescan reads the checkout as it is; for a git project that is the commit of
the last sync, so after a push, sync the project instead (every sync
scans). The scan stores paths, vault IDs and a fingerprint of the
encrypted content, never plaintext or a password.

### Does the template's vault password fit?

For each job template Ansilume then checks whether its vault password
opens the encrypted files and values the template probably loads:

- `group_vars/` and `host_vars/` next to the template's inventory (the
  inventory directory, or the directory of an inventory file) and next to
  its playbook,
- the inventory source itself, if it is encrypted,
- the playbook's `vars_files` with literal paths.

A directory or file that is a symlink inside the repository (for example
`inventories/staging/group_vars -> ../prod/group_vars`) counts under its
real path, as Ansible follows it. Symlinks further down, inside
`group_vars/` or `host_vars/`, are not followed by the check.

The check verifies the HMAC of each vault envelope with the password,
the same check Ansible runs before decrypting, so it never produces
plaintext. It runs again when the template, its vault password or its
inventory changes. The template page, the launch page, the template list
and the API show a warning when

- the password does not open a file (`vault_password_mismatch`), also when
  the project uses the repository's settings and its `ansible.cfg` sets
  `vault_id_match`: Ansible then tries the template's password only on
  vaults without a vault ID or with the ID `default`;
- the template loads encrypted files but has no vault password
  (`vault_password_missing`);
- a file it loads is damaged, so Ansible cannot read it whatever the
  password (`vault_file_damaged`); the vault card says what is wrong;
- the check could not cover everything (`vault_check_incomplete`): the
  scan stopped at a limit, the check ran out of time, or a file name is
  not valid UTF-8.

Warnings never block a job: Ansible loads `group_vars` only for the groups
a play targets, so the check may name files a run never reads.

The checks of one sync, rescan or save share a time budget of 30 seconds,
so a repository with very many or very large encrypted files cannot hold
up a request or the queue worker. Templates a run does not finish are
shown as "not fully checked" and are checked first the next time.

The project page has a **Vault files** card with the scan, the findings
and, per job template, whether its vault password fits. The same data is
available from `GET /api/v1/projects/{id}/vault`.

### Vault passwords on runners

Each project chooses how runners treat the vault settings of the
repository's `ansible.cfg`:

| Setting | Runners use |
|---------|-------------|
| Ansilume only | Only the job template's vault password. `vault_password_file`, `vault_identity_list`, `ask_vault_pass` and `vault_id_match` from the repository are ignored, so a committed password file is not used, a password script never runs and Ansible never waits for a prompt. |
| Ansilume and repository | The job template's vault password and the repository's settings, as before 2.8. |

New projects start with "Ansilume only"; projects created before 2.8
keep "Ansilume and repository". Change it in the project form or with
`PUT /api/v1/projects/{id}` (`vault_password_source`: `ansilume` or
`repository`); every change is audited as `project.vault-source-changed`.

"Ansilume only" needs runners of 2.8 or newer. Older runners keep the
repository's settings regardless; the vault card lists such runners of
the project's runner groups. In "Ansilume and repository" mode with a
password file or vault identities in the repository, Ansilume cannot see
those passwords, so templates without a matching password of their own
are shown as "repository supplies passwords" instead of a warning.

## Assigning a vault password to several job templates

The page of a vault password has **Assign to job templates**. It lists
every job template you may change, with its current vault password, and
assigns this one to the ones you select:

- A template without a vault password gets it as the last additional
  credential.
- A template with another vault password gets it replaced in the same
  position, so a primary stays primary. Any further vault password is
  detached, which also fixes older templates that have two.
- Templates that already have exactly this one stay unchanged.

Each changed template is audited as `job-template.updated`, with the
credentials that were attached and detached. Jobs that already wait keep
the vault password they were launched with. The assignment needs the
`job-template.update` and `credential.view` permissions, and it is only
offered for vault passwords with a usable secret. One request changes at
most 500 job templates; "select all" selects the first 500, and a second
round assigns the rest.

A job template with an approval rule changes only for users with
`approval-rule.update`, admins by default, as in its own form (see
[updating.md](updating.md#after-updating-from-290-or-older-approvals-and-workflows),
**Only admins change what a gated job template runs**). For everyone else
the list offers it too, but the assignment leaves it as it is and reports
it as failed with
`This job template has an approval rule: only admins may change what it runs (approval-rule.update). You may change its name and description.`;
the other templates are assigned. A job template whose inventory has an
approval rule, and which has none of its own, is reported with
`The inventory of this job template has an approval rule: only admins may change what it runs (approval-rule.update). You may change its name and description.`
(see
[updating.md](updating.md#after-updating-from-2111-or-older-approval-rules-for-inventories),
**Job templates on a gated inventory are gated too**).

The API offers the same: `GET /api/v1/credentials/{id}/job-templates`
lists the templates you may change, and `POST` with
`{"job_template_ids": [12, 15]}` assigns the vault password and answers
with the outcome per template. A rejected request changes nothing, and
`error.job_template_ids` names the templates that were not found or may
not be changed.

## Rotating a vault password

Changing a vault password takes two steps, and jobs that start in
between fail to decrypt. Recommended order:

1. Pause the schedules of the affected templates and let running jobs
   finish.
2. Re-encrypt the vault files with `ansible-vault rekey`, then commit
   and push.
3. Right away, enter the new password on the credential page. Ansilume
   decrypts credentials when a runner claims a job, so jobs claimed
   afterwards get the new password.
4. Sync the project, run one job in check mode, then resume the
   schedules.

To move templates to a new vault credential instead of changing the
secret, use [Assign to job templates](#assigning-a-vault-password-to-several-job-templates).

## Example: 1Password lookup

Goal: a playbook pulls the MariaDB root password from 1Password at
runtime using a service-account token.

### 1. Create the credential

- Type: **Token**
- Name: `1password-service-account`
- Env var name: `OP_SERVICE_ACCOUNT_TOKEN`
- Token: paste the service-account token

### 2. Attach it to your job template

- Primary credential: your **SSH key** (so Ansible can connect to the
  target box).
- Additional credentials: tick the `1password-service-account`
  credential.

### 3. Use the env var in your playbook

> ⚠️ **Token credentials set a process-level environment variable,
> not a Jinja variable.** Reference them via
> `{{ lookup('env', 'OP_SERVICE_ACCOUNT_TOKEN') }}`. A bare
> reference like `OP_SERVICE_ACCOUNT_TOKEN` inside a Jinja
> expression is undefined and will fail with
> `'OP_SERVICE_ACCOUNT_TOKEN' is undefined`. This catches a lot
> of operators who see the `env_var_name` field and expect it to
> produce an Ansible variable directly.


```yaml
- name: Configure MariaDB
  hosts: dbservers
  vars:
    op_service_account_token: "{{ lookup('env', 'OP_SERVICE_ACCOUNT_TOKEN') }}"
    mariadb_mysql_root_password: "{{ lookup('community.general.onepassword',
      'mariadb-cluster-arm',
      service_account_token=op_service_account_token,
      field='password',
      vault='Servers') }}"
  roles:
    - mariadb
```

`community.general.onepassword` requires the `community.general`
Ansible collection and the `op` CLI. Ansilume's official runner image
pre-installs the collection; for the `op` CLI, bake it into your own
runner image or install it as an early task in the playbook.

## Example: multiple tokens

A playbook that provisions a VM needs **two** tokens — one for
1Password (to retrieve secrets) and one for a cloud API (to provision
the VM).

Create two Token credentials:

| Name | Env var name |
|---|---|
| `1password-service-account` | `OP_SERVICE_ACCOUNT_TOKEN` |
| `cloud-api-key` | `HCLOUD_TOKEN` |

Attach both to the template (plus your SSH key as primary). In the
playbook:

```yaml
- name: Provision VM
  hosts: localhost
  vars:
    op_token: "{{ lookup('env', 'OP_SERVICE_ACCOUNT_TOKEN') }}"
  tasks:
    - name: Create Hetzner Cloud VM
      hetzner.hcloud.server:
        api_token: "{{ lookup('env', 'HCLOUD_TOKEN') }}"
        name: new-db
        server_type: cpx21
        image: debian-12
```

Both env vars are set for the run; neither appears in logs.

## Bundled Ansible collections

The Ansilume images (app and runner) run the community package `ansible`
15.1.0 on ansible-core 2.22.1, both pinned in
`docker/ansible/requirements.txt`: about 90 collections, among them

- `community.general` — 1Password, HashiCorp Vault, Slack, dozens of
  misc. modules and lookups.
- `ansible.posix` — `ansible.posix.synchronize`, `firewalld`,
  `mount`, `selinux`, etc.
- `community.crypto` — X509 certificate + key generation, OpenSSL.

`ansible-galaxy collection list` in a runner's container lists every one
with its version. A job runs with these: the `collections/requirements.yml`
of a project is installed for lint only (in the queue-worker), not for its
jobs. For a collection the package does not have, or another version of
one, build a runner image of your own on Ansilume's; a collection in
`/usr/share/ansible/collections` wins over the one of the package:

```dockerfile
FROM ghcr.io/ansilume/ansilume-runner:latest
USER root
RUN ansible-galaxy collection install -p /usr/share/ansible/collections community.zabbix
USER www-data
```

Up to 2.16.5 the images ran Debian's `ansible` 12.0.0 on ansible-core
2.19.11; what changed for playbooks is in
[updating.md](updating.md#after-updating-from-2165-or-older-ansible-15-on-ansible-core-222).

## Security model

- **At rest:** `credential.secret_data` stores an AES-256-CBC
  encryption of `{"private_key": "...", "password": "...", ...}`.
  The key is derived from `APP_SECRET_KEY`, which needs at least 16
  characters (32 random characters recommended). Changing that key makes
  the stored credentials unreadable, and the stored password survey
  answers and TOTP secrets as well; there is no re-encryption command yet,
  so they have to be entered again after a key change.
- **In transit:** when a runner claims a job, the server decrypts the
  job's credentials and sends them to that runner in the claim response.
  Use HTTPS for runners that are not on the server host. The runner group
  page flags runners that connect over plain HTTP from outside the trusted
  networks, see [runners.md](runners.md#plain-http-warning). The runner
  writes private keys, SSH passwords and vault passwords to `0600` temp
  files and puts tokens (and, for compatibility, `ANSIBLE_SSH_PASS`)
  into the playbook environment. Temp files are unlinked in a `finally`
  block after `ansible-playbook` exits.
- **Subprocesses:** `ansible-playbook`, `ansible-lint` and
  `ansible-inventory` can run code from the project repository, so they
  only get an allowlisted environment. Ansilume's own secrets
  (`APP_SECRET_KEY`, database passwords, `RUNNER_BOOTSTRAP_SECRET`, …)
  never reach them. Console workers (queue-worker, runner) mark
  themselves non-dumpable, so these subprocesses cannot read the
  worker's own environment through `/proc` either. On a runner, other
  processes in the container (health check, `docker exec`) still carry
  the container environment; see
  [runners.md](runners.md#what-playbooks-can-see) for what that means
  for `RUNNER_BOOTSTRAP_SECRET`.
- **Vault content on the server:** "Parse Inventory" and ansible-lint
  run on the server, never with a vault password. A repository's
  `ansible.cfg` vault settings (`vault_password_file`,
  `vault_identity_list`, `ask_vault_pass`) are overridden with a random
  decoy, so a committed password file is not used and a password script
  never runs. Vault-encrypted `group_vars`/`host_vars` are skipped with
  a notice, inline `!vault` values are shown as `[vault-encrypted]`, an
  encrypted inventory file is reported as such, and lint of a playbook
  with encrypted `vars_files` shows "not lint-checked" instead of
  findings. The [vault check](#does-the-templates-vault-password-fit)
  only verifies the envelope's HMAC and never decrypts. Playbooks
  decrypt on the runner with the template's vault credential; with
  "Ansilume only" the runner applies the same decoy to the repository's
  vault settings, see [Vault passwords on runners](#vault-passwords-on-runners).
- **In the UI:** the secret inputs are `type="password"` and forms
  never echo stored secrets back to the browser. Audit logs record
  every credential create / update / delete with only the non-secret
  metadata: name, type, user, timestamps, which fields changed and
  whether the secret was replaced.
- **In API responses:** `controllers/api/v1/CredentialsController`
  never exposes `secret_data`; the injector is the only code path
  that touches decrypted material.
- **In logs:** Ansilume writes decrypted secrets to no log. The console
  log of the app, queue-worker and schedule-runner containers no longer
  records every SQL statement, which carried the values of every write,
  and web log lines carry no session ID.

## Password survey answers

A job template's survey can have password fields. The value of an extra
var whose top-level key is the name of such a field is a password answer,
whether it comes from the survey, the launch form's advanced overrides,
the API, a trigger, a schedule, a re-launch or the template's own extra
vars. Password answers are handled like credentials:

- **At rest:** stored only encrypted, with the same key, in
  `job.secret_extra_vars` and `schedule.secret_extra_vars`. Everywhere
  else, in the job's extra vars, its runner payload and its stored
  command, the value is `$encrypted$`. A launch with password answers
  therefore needs a usable `APP_SECRET_KEY`.
- **In the UI and the API:** the job page, its live log view, the jobs
  API, the schedule page, form and API, and the template page show
  `$encrypted$`. No page and no API response shows an encrypted answer,
  to admins neither. A launch that sends `$encrypted$` as an answer is
  refused; a schedule keeps its stored answer when its form or
  `extra_vars` sends it back. A password field has no default value, its
  name must be one that callers can send exactly (printable ASCII without
  a space at its start or end, not empty, not a number, without `[` or
  `]`), or every launch of its template is refused, and a template's extra
  vars may not hold a password field's name; a save that changes what
  these rules check must follow them (see
  [troubleshooting.md](troubleshooting.md#saving-a-job-template-fails-survey-rules)).
  A value stored under the exact name of a password field whose name breaks
  that rule is handled as a password answer all the same.
- **In transit:** the server decrypts the answers when a runner claims
  the job and sends them in the claim response, like credentials. A
  runner of this release writes them to a `0600` file in a directory of
  the job that only its own user can open, passes the file as
  `--extra-vars @<file>`, removes it after the job, and masks the
  answers in the job output as far as it can. Older runners get them
  inline in the command, with the verbosity capped so that
  `ansible-playbook` does not print them; see
  [runners.md](runners.md#password-survey-answers).
- **Re-launch and schedules** reuse the encrypted answers without showing
  them. A re-launch does so only while the template runs on the project
  and inventory the job ran with, and a schedule only while it keeps its
  job template.
- **Who can reach them:** anyone who may change a job template, or push to
  the repository of its project, can make the answers of its jobs and
  schedules reach a playbook of their choosing, as with credentials.

## Secrets in inventories and extra vars

The content of a static inventory and the extra vars of job templates,
jobs and schedules are stored as entered, without encryption, and shown to
everyone who may see them: the content on the page of the inventory and in
`GET /api/v1/inventories/{id}`, a job template's Default Extra Vars on its
page, a job's extra vars on its page, in its stored command and in
`GET /api/v1/jobs`, and a schedule's extra vars on its page and in
`GET /api/v1/schedules`. By default viewers see
inventories, job templates and jobs, and operators schedules; with teams,
the members of the teams that have their project do. A password, token or
key written there is readable by all of them, and only the answers of
password survey fields show as `$encrypted$`. Keep secrets in:

- a credential, which no page and no API answer shows: a token credential
  reaches the playbook as an environment variable (see
  [Token credentials and custom env var names](#token-credentials-and-custom-env-var-names));
- a vault-encrypted value, which the job template's vault password opens on
  the runner (see [Vault files in your repository](#vault-files-in-your-repository));
- a password survey field, whose answers show as `$encrypted$` (see
  [Password survey answers](#password-survey-answers)).

The same holds for the credentials of a repository URL
(`https://user:token@host/...`): give the project an SCM credential
instead, which no page, log or checkout shows (see
[updating.md](updating.md#after-updating-from-2101-or-older-workflow-steps-and-waiting-runs),
**Security: repository URLs in syncs and logs**).

## RBAC

| Permission | Who has it by default |
|---|---|
| `credential.view` | viewer, operator, admin |
| `credential.create` | operator, admin |
| `credential.update` | operator, admin |
| `credential.delete` | admin only |

Viewer can see that a credential exists, what type it is and where it
is used, but the secret fields are never rendered. Operator can create
and update but cannot delete. Deleting a credential detaches it from
every template and project that uses it, so deletion is admin-gated and
needs a second confirmation while the credential is in use.

Credentials have no team scope. Whoever may create or change a project
(`project.create`, `project.update`) can make its sync present any token
or username and password credential to a server of their choosing, so
grant `project.create` and `project.update` only to users you would trust
with every such credential. A later release scopes credentials to teams
(see **What an approval rule does not stop** in
[the update notes of 2.12.0](updating.md#after-updating-from-2111-or-older-approval-rules-for-inventories)).

The REST API enforces the same permissions: `GET /api/v1/credentials` and
`GET /api/v1/credentials/{id}` need `credential.view`. Every signed-in user
holds the viewer role implicitly, and operator and admin inherit viewer.
Removing `credential.view` from viewer therefore also removes it from
operator, admin and their API tokens. To hide credentials from read-only
users, first grant `credential.view` directly to operator, admin and every
custom role that needs it, then remove it from viewer. Superadmins keep every
permission.

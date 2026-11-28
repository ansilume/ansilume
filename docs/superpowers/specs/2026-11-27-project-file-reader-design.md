# Project file reader, a job's commit, manual project directories — design

Date: 2026-11-27. Issue: ansilume/ansilume#29. One MINOR release.

## Why

The reporter of #29 wants to read playbooks in the UI "to check if it's the right one, good version". Git stays
the only way to change them: no editor. Two things the reader depends on come with it: a job records the commit
it ran, so "the right version" has an answer, and the manual-project directory gap is closed, which a reader
would otherwise widen.

## Decisions (maintainer, 2026-11-27)

1. **Permission** `project.read-files` ("Read project files"), granted by migration to `operator` and `admin`,
   not to `viewer` (the default role of every signed-in user). Reading also needs team view access to the
   project (`ProjectAccessChecker::canView()`), as the project page.
2. **All files** of the checkout, not only playbooks, with **syntax highlighting**.
3. **Plaintext secrets are not masked**: they belong in Ansible Vault. Documented as a known limit.
4. **Vault ciphertext is masked**: a whole-file vault is shown as a badge without content; an inline
   `!vault` block as `[vault-encrypted]` (`VaultValueMasker::MARKER`).
5. **Every content read is audited** (web and API), one entry without content.
6. **A job records the commit it ran** (`job.scm_revision`), in the same release; runners of older releases
   keep working.
7. **The manual-project directory gap is confirmed by a test and fixed** in the same release.

Defaults (not contradicted): git projects only in the reader; no download; no sync when the reader opens
(a Sync button for users with `project.update`).

## Reader

- **Root:** the server checkout of a git project, `ProjectService::localPath()` (`runtime/projects/<id>`).
  Manual projects: not in this release (answered as such).
- **What it refuses**, each with a reason the page and the API name:
  - a path that is not a string, empty, longer than 512 bytes, with a NUL or control character, a `..`
    segment, or any segment that starts with `.` (`.git/config` holds the remote URL with its credentials);
  - a path whose resolved target leaves the checkout, or passes through a symlinked directory; a symlinked
    file is read only when it resolves inside the checkout to a path without a dot segment;
  - a vault password source: `vault_password_file` and every `vault_identity_list` source of the root
    `ansible.cfg` (files and scripts), and the root names `VaultFindings` knows (`.vault_pass`,
    `.vault_password`, `vault_pass.txt`, `vault_password.txt`, `.vault-password`);
  - a directory, FIFO or other non-regular file; a file gone or unreadable (named as such);
  - a binary file (a NUL byte in the first 8192 bytes);
  - a file larger than 524288 bytes (its size is named);
  - while the project syncs, or before its first sync.
- **What it shows:** the text, invalid UTF-8 scrubbed (`mb_scrub`), vault ciphertext masked, URL userinfo
  redacted (`GitSyncDiagnostics::redactUrl()`), every line encoded (`Html::encode`), with line numbers.
- **It never decrypts and never runs anything.**
- **Version header:** branch, the commit of the checkout read at request time (short, full in the title),
  last synced, status, and: "Jobs fetch the head of <branch> when they start; this is the server's copy from
  the last sync."
- **Highlighting:** CodeMirror 5.65.18 is vendored; add its `runmode` addon and the modes the files of an
  Ansible repository need. Highlighting happens in the browser on the escaped text; the content never enters
  `innerHTML`.
- **Entry points:** detected playbooks and file entries of the tree on the project page, the playbook of a
  job template, the playbook of a job.
- **API:** `GET /api/v1/projects/{id}/files` (branch, commit, sync state, detected playbooks, tree,
  unreadable paths) and `GET /api/v1/projects/{id}/files/content?path=` (the file, or the refusal).

## A job's commit

The runner reads `HEAD` of its checkout after its sync and reports it with the job's completion
(`scm_revision`, 40 or 64 hex characters). The server stores it in `job.scm_revision` (null for manual
projects, for runners of older releases and for a value of another shape, which never fails the completion).
The job page and the API show it; the job page says whether the server's copy is at the same commit and
links to the playbook in the reader.

## Manual project directories

Today a manual project's `local_path` is any directory, set by anyone with `project.create` or
`project.update` (operators), and a new project has no team. An operator can point one at another team's
checkout (`runtime/projects/<id>`) and read it through Parse Inventory and the project page. Fix:

- Setting or changing a manual project's directory (and making a project manual) needs the new permission
  `project.local-path` ("Set the server directory of manual projects"), granted to `admin` only.
- For everyone, a manual project's directory may not lie inside another project's checkout directory
  (`runtime/projects/<id>` of another project), checked on save and again whenever the directory is read
  (project page, Parse Inventory, lint, vault scan), through one resolver for all four readers.

# Version updates after 2.16.4: plan

> Source: the version audit of 2026-12-08 (each component researched on primary
> sources and verified by a second agent). Steps use checkbox (`- [ ]`) syntax;
> tick them off as they land. Dates and versions are as checked on 2026-12-08:
> check them again before a package starts.

## Order

| Package | What | Release |
|---|---|---|
| 1 | Composer 2.11 and the patch batch of the Composer packages | PATCH (2.16.5) with notes |
| 2 | The Ansible toolchain: a supported ansible-core, collections jobs really use | MINOR (2.17.0) with notes |
| 3 | Development images: Swagger UI, Adminer, Playwright, MailHog, dev-stack exposure | PLAIN |
| 4 | Advisories that `composer audit` does not report | with package 1 or after it |
| 5 | Planned moves with a date: MariaDB, Redis, Yii, PHP 8.6, dev-tool majors | each its own release |

## Package 1: Composer 2.11 and the patch batch (PATCH)

Why: `composer:2.10` gets no fixes since 2.11.0 (2026-10-29); 2.10.3 is
affected by GHSA-jhfp-4ppm-crmm (High 8.8, `--no-scripts`/`--no-plugins` do not
prevent it; the build stages run `composer install`), GHSA-374h-4mh9-7rpm,
GHSA-w6hj-6587-3jh5, GHSA-c968-33g3-wh7p and GHSA-fm2w-xgf2-f9fh. Locked
packages carry advisories that `composer audit` does not report (repository
advisories outside the reviewed database).

Status: released as 2.16.5 on 2026-12-08 (aa85479 + 8573db8).

- [x] `composer:2.10` → `composer:2.11` in the three Dockerfiles and the
      manual source update; guard `tests/unit/docker/ComposerImageTest.php`
      (one line tag for every image, at least `OLDEST_LINE` 2.11; fails on
      2.10). The prebuilt composer stage builds with Composer 2.11.3.
- [x] Named updates (`docker compose exec -T app composer update <names>
      --with symfony/<pkg>:^7.4 … --optimize-autoloader`): phpdotenv 5.8.1
      (phpoption 1.10, result-type 1.2), egulias 4.0.5, predis 3.8.0,
      yii2-redis 2.1.3, yii2-queue 2.3.9, symfony/yaml 7.4.25, every other
      symfony package to its newest 7.4 (process 7.4.24; a first run without
      `--with` moved event-dispatcher to 8.1, taken back), symfony contracts
      3.8.1 and polyfills, cron-expression 3.6.1, bacon-qr-code 3.1.1,
      paragonie 3.1.5, doctrine/lexer 3.0.3, inputmask 5.0.10; dev: pdepend
      3.1.0, php-cs-fixer 3.95.33 (no new fixes needed), phpunit 10.5.67,
      nikic/php-parser 5.10, composer/semver 3.6, xdebug-handler 3.1,
      cpu-core-counter 1.5. Stayed: otphp 11.5.2, phpstan 1.12.33,
      composer/pcre 3.3.2 (held by its dependants).
- [x] Floors: `vlucas/phpdotenv` `^5.8.1`, `yiisoft/yii2-queue` `~2.3.9`.
- [x] Tests: `tests/unit/EnvFilesLoadTest.php` (.env.example, the
      quickstart's .env, the runner's .env of docs/runners.md; regression:
      an unclosed quote stops the load, 5.6.3 dropped the rest silently,
      verified); `tests/integration/commands/RedeliveredQueueJobTest.php`
      (a job whose worker died runs again, both queues; fails with 2.3.8's
      Queue.php, verified); `CronRunsTest::libraryProvider` — 3.6.1 fixed
      the Lord Howe cases (CronRuns unchanged, `CronRuns` docblock and
      CLAUDE.md updated); `schedule/check` clean.
- [x] Update notes `## After updating from 2.16.4 or older: Composer 2.11,
      dependency fixes, queue jobs of a worker that stopped`, Rollback
      paragraph, `Composer211UpdateDocsContractTest`; the MariaDB section's
      test now names it as its newer neighbour.
- [x] PUSH IT: all five suites green (PHPUnit 18187 tests, 96.75 % lines; E2E 973 passed), commit, `./bin/release patch --notes` (why:
      Composer 2.10 advisories, phpdotenv/egulias/predis advisories; what
      operators do: nothing, a runner without Docker checks its .env for an
      unclosed quote).

Found on the way: Docker Compose refuses a `.env` with an unclosed quote
itself (`unterminated quoted value`), so the stricter phpdotenv only
reaches runners installed without Docker. Review (2026-12-08, 7 findings,
all fixed in the notes): a BOM was already stripped by 5.6.3 (no change);
a notification delivery gains nothing from yii2-queue 2.3.9 (its claim
stays until the notification sweep, `STALE_SENDING_SECONDS`), only syncs
and lint runs run again; Compose's message names the path and the last
line; with a later `"` both phpdotenv releases stop with "unexpected
whitespace"; the message quotes at most 80 bytes; a project sync also
clears a lint mark. Checked and fine: `composer audit` exit codes are the
same on 2.11.3 (bin/tests-lint.sh, LintSuiteComposerAuditTest and
docs/ci.md still name 2.10 in prose).

## Package 2: the Ansible toolchain (MINOR)

Why: the images install Debian trixie's `ansible` (ansible-core 2.19.11). 2.19 is
past its end of life (Nov 2026); 2.19.11 lacks CVE-2026-89091, CVE-2026-105929,
CVE-2026-84503 (fixed in 2.19.15) and CVE-2026-130644 (fixed only in 2.20.12,
2.21.7, 2.22.1). The images' `ansible-galaxy collection install --force
--ignore-certs community.general ansible.posix community.crypto` installs into
`/root/.ansible`, which no job reads: jobs run Debian's bundle `ansible`
12.0.0 (ansible.posix 2.1.0 with CVE-2026-11837 in `authorized_key`,
community.general 11.2.1 unmaintained, community.crypto 3.0.3), and
`--ignore-certs` downloads without TLS verification.

Status: implemented 2026-12-08, uncommitted, pending review and PUSH IT
(MINOR with notes).

- [x] `ansible` 15.1.0, ansible-core 2.22.1, ansible-lint 26.11.1 from PyPI in
      `/opt/ansible` (`--system-site-packages`, `--ignore-installed`), every
      package pinned with hashes: `docker/ansible/requirements.in` →
      pip-compile → `requirements.txt` (command in the .in file).
      `cryptography<51`: 51 deprecates DSA, which 2.22.1 imports, and every
      ansible command printed a warning. Commands linked into
      `/usr/local/bin`; the venv LAST on PATH (first, its python3.13 ran the
      modules of localhost; missing, ansible-lint warned "PATH altered").
      Apt `ansible` replaced by its Python libraries (python3-winrm,
      -kerberos, -selinux …). The `ansible-galaxy --ignore-certs` step is gone.
- [x] Decided: the full bundle (see above).
- [x] Guards: `AnsibleToolchainTest` (pins with hashes, lock made from the
      .in, the same install in all three Dockerfiles, no galaxy/ignore-certs,
      same Debian libs, END_OF_LIFE 2.22 → 2028-05-01, update notes,
      Dependabot pip entry), `AnsibleToolchainRunTest` (versions = pins, no
      stderr on start, www-data sees the collections in the venv, localhost
      modules on /usr/bin/python3); lint suite guard moved to /opt/ansible.
      Each verified to fail on the broken state.
- [x] 2.22 masks vault values: `RunnerVaultModeAnsibleTest` proves
      decryption by SHA-1; the callback plugin masks what it writes itself
      (`mask_secrets`, fallback before 2.22), regression test with a vaulted
      task name (fails on the old callback).
- [x] Selftest: `ansible_facts['hostname']` (INJECT_FACTS_AS_VARS warning).
      `RendersDeployRole` runs the Python of ansible-playbook.
- [x] Docs: credentials.md "Bundled Ansible collections", runners.md
      (Python 3.13+, venv from the lock, links, PATH advice venv last,
      `RunnerWithoutDockerDocsContractTest`), CLAUDE.md, update notes
      `## After updating from 2.16.5 or older: Ansible 15 on ansible-core
      2.22` + Rollback (`AnsibleToolchainUpdateDocsContractTest`, which runs
      the masking example and checks the quoted messages in ansible-core).
- [x] Dependabot: pip, /docker/ansible, weekly.
- [x] Review (workflow, 3 lenses + adversarial verify, 2026-12-08): 8 real
      findings fixed. The implicit localhost runs on the venv's Python
      (notes, runners.md, Dockerfile comments, CLAUDE.md;
      run test pins it); the conditional-error bullet removed (2.19
      already failed); the runner update paragraph covers quickstart from
      source, source builds and other hosts; runners without Docker install the
      images' Python libraries (docs = runner Dockerfile, tested), remove
      Debian's `ansible` (its Ansible 12 collections stayed in reach) and
      go back with `apt-get install ansible`; requirementsOf() fails on a line
      that is no requirement. Also pip pinned in the lock and upgraded
      on its own first (stale pip 25.1.1 metadata; grype: no findings).
- [x] PUSH IT, MINOR release with notes: v2.17.0 (2026-12-08), CI and
      Scrutinizer green; Dependabot PR #31 (cryptography 51) closed, its cap
      kept by an ignore rule (AnsibleToolchainTest).

Not done, on purpose: `requirements.yml` for jobs (own feature); masking
survey answers through `_ANSIBLE_SECRETS_INPUT_FILES` (internal option);
dropping `ANSIBLE_CALLBACK_WHITELIST`/`ANSIBLE_SSH_PASS` (dead but harmless).

## Package 3: development images (PLAIN)

Done 2026-12-09, together with package 4 (one commit, update notes "After
updating from 2.17.0 or older: the tools of the development stack").

- [x] `swaggerapi/swagger-ui:v5.17.14` → `v5.36.0` with digest; the OpenAPI
      3.1 spec renders (checked in a browser, no console errors).
- [x] `adminer:4-standalone` → `adminer:6.3.2-standalone` with digest; the
      auto-login (`docker/adminer/index.php`) is gone, the container gets
      `ADMINER_DEFAULT_SERVER` only (login checked against the dev database).
- [x] Playwright: image, `@playwright/test` (exact) and a committed
      `package-lock.json` on 1.65.2, `npm ci`, no browser download
      (`DevelopmentImagesTest`).
- [x] MailHog → Mailpit `axllent/mailpit:v1.34.1` with digest under the
      service name `mailhog`; send-test spec on `/api/v1` (search by
      recipient), secrets spec on Mailpit's 405.
- [x] Dev-stack exposure: `bin/diagnose` section Development Mode warns while
      `YII_ENV=dev` and nginx is published beyond loopback
      (`DiagnoseDevelopmentModeTest`). Binding nginx to loopback by default
      was not done: source installations started from docker-compose.yml
      serve Ansilume through it.
- [x] Dependabot: composer (minor/patch grouped, no majors), docker (the four
      Dockerfile directories), docker-compose; php/nginx/mariadb/redis patch
      only (`DependabotConfigTest`). No npm entry: Playwright moves with its
      image, which needs the package and the lock in the same PR.

## Package 4: advisories that `composer audit` misses

Done 2026-12-09. OSV and GitHub's advisory database did not know them
either: they were repository advisories, published by the maintainers and
not yet reviewed by GitHub.

- [x] `tests/repository-advisories.php` (+ `tests/advisories/`): every
      package of the lock (require-dev too) against the published repository
      advisories of its GitHub repository; GitHub's reviewed ranges win,
      a line without a lower bound gets its line's bound (PHPUnit's
      GHSA-vvj3-c3rp-c85p); semver order for pre-releases. Exit 0 / 1 /
      2. Allow-list = `config.audit.ignore` of composer.json with reasons
      (predis GHSA-9gpg-4h23-3w4q: no cluster, no Predis client, no fix).
      Against the lock of 2.16.4 it finds all 7 missed advisories.
- [x] Token: `GITHUB_TOKEN`, else `gh auth token` / `gh config get`; the CI
      lint job gets the workflow's read-only token (`permissions: contents:
      read` for ci.yaml).
- [x] Guard test `LintSuiteRepositoryAdvisoriesTest` (exit codes, token
      handover, token never printed); docs/ci.md rows.
- [x] Review (workflow, 17 findings verified, 1 refuted) fixed with
      regression tests: cursor pages of the Link header (?page= is
      ignored), split repositories checked where their advisories are
      published (`PUBLISHED_IN`: symfony/symfony, symfony/polyfill,
      symfony/contracts, yiisoft/yii2, phpstan/phpstan-src), names with
      commas, GitHub's review asked for every advisory naming the package
      (widens too; cached), an advisory naming no package holds every
      version, line bounds per major, gh 2.4's usage text no token,
      diagnose counts a stopped or missing nginx, .dockerignore keeps host
      E2E leftovers out of the Playwright image. A run asks about 150
      requests.
- [x] Pushed PLAIN as 0dd1ea9 (2026-12-09).
- [ ] After the push: check that the lint job's `GITHUB_TOKEN` may read the
      repository advisories of other repositories (if GitHub refuses it,
      use a fine-grained token secret instead). It read them, but
      GET /advisories/GHSA-9H5M-6MJ8-8R36 (egulias, not reviewed) answered
      it 403 where a user's token gets 404: the lint job of 0dd1ea9 and of
      Dependabot's #32 failed. Fixed: the review is asked of the list
      (/advisories?type=reviewed&ghsa_id=…, an empty list when not
      reviewed), and a failure quotes GitHub's message; check the next CI
      run.

## Package 5: planned moves

- [x] **MariaDB line** (10.11 supported until 2028-02-16): in 2027, target
      **12.3** (until 2029-06-12), not 11.8 (until 2028-06-04, only four months
      longer); re-check whether 13.3 is GA. Before or with it: the db health
      check `mysqladmin ping` (docker-compose.yml, docker-compose.prebuilt.yml,
      deploy template) → `healthcheck.sh --connect --innodb_initialized`;
      `mysqldump` → `mariadb-dump` (bin/quickstart, docs/updating.md,
      docs/deployment.md) — both can change already on 10.11;
      `MARIADB_AUTO_UPGRADE` (done 2026-12-09: health check, `MARIADB_AUTO_UPGRADE=1`,
      `mariadb-dump`, `DatabaseHealthcheckTest`, notes "the database's health check and
      backup"; verified on a data directory of 10.11.2); `MariadbImageTest::OLDEST_LINE`, the three places,
      `MARIADB_MIN_VERSION`, README badge, update notes with backup first.
      Watch for 10.11.21 (expected ~February 2027): raise `MARIADB_MIN_VERSION`
      with notes.
      Done 2026-12-10, moved ahead of 2027: `mariadb:12.3` (12.3.4, LTS, GA
      2026-05-28, until 2029-06-12) in the three places,
      `MariadbImageTest::OLDEST_LINE` 12.3, `MARIADB_MIN_VERSION` 12.3.4 with
      a warning and the backup command for a database of an older line
      (`MARIADB_LINE_NOTES`), the quickstart's update dumps the database
      before it pulls when the line moves (`QuickstartMariadbBackupTest`);
      every table in `utf8mb4_unicode_ci` (`m000098_000000_unify_collation`
      with a collision check, `TableOptions`, `MigrationTableOptionsTest`,
      `SchemaCollationTest`), the same server options in both `my.cnf` and
      the prebuilt `command:` (`character-set-collations`,
      `loose-innodb_snapshot_isolation = OFF`, no `innodb_file_per_table`;
      `DatabaseServerOptionsTest`), snapshot isolation off per session
      (`DbSessionSettings`), the claim of a job and the delete of a job
      template correct with it on (`SnapshotIsolationRaceTest`); notes
      "MariaDB 12.3" with the backup first, the log of the upgrade, the way
      back that keeps 12.3 and the one from a backup, Rollback paragraph,
      five troubleshooting entries, `Mariadb123UpdateDocsContractTest`
      (`Mariadb101120UpdateDocsContractTest` frozen to 10.11.20), README
      badge, CLAUDE.md. Run on throwaway containers: 12.3.4 upgraded 10.11.20
      and 10.11.2 volumes in 33 to 47 s with the data kept; 10.11.20 on the
      upgraded volume ended with `FATAL ERROR: Upgrade failed`, `up -d` exit 0
      with `required: false` and exit 1 after 230 s with a required
      dependency (the deploy role's shape); 12.3 again repaired it; dumps of
      10.11 and of 12.3 restored into a new 10.11 volume.
- [x] **Redis 8.12** (8.10 security-only since 2026-11-22, probably until
      ~2027-05-22): RDB 15 → 17, way back only with the volume removed; README
      badge, CLAUDE.md, `RedisImageTest::testAMoveOfTheLineWithoutUpdateNotesIsFound`
      must be adapted; go straight to 8.12.2 or later.
      Done 2026-12-10: `redis:8.12-alpine` (8.12.2, Alpine 3.23.8) in the three
      places, `RedisImageTest::OLDEST_LINE` 8.12 (its self-check on 8.14),
      notes "Redis 8.12" with the way back, Rollback paragraph, troubleshooting
      entry for RDB format 17, `Redis812UpdateDocsContractTest`. Run in a
      throwaway compose project with the prebuilt redis service: 8.12.2 loaded
      8.10.5's data (session with its TTL, queue), the compose file of 8.10 then
      failed with "dependency failed to start" and `Can't handle RDB format
      version 17` (7.2 too), rm + volume rm started 8.10 empty; the git way back
      run in a clone. Release notes: no command or config removed; 8.12.2 has
      four security fixes (Lua debugger, Sentinel, ACL, Vector Sets).
- [ ] **Yii 2.0.56** when released (DateValidator fix for PHP 8.5.12+), together
      with yii2-redis. **Yii 2.0 ends 2027-11-23** (security only since
      2026-11-23): put it on the roadmap.
      Checked 2026-12-10: not released (latest 2.0.55 of 2026-05-09; master
      "2.0.56 under development", the fix #21121 merged 2026-10-21). Ansilume
      is not affected: the images have no intl, and both date rules
      (`JobSearchForm`, `AnalyticsQuery`) use `php:Y-m-d`, which never reaches
      `IntlDateFormatter`. 2.0.56 brings a session strict mode that asks the
      session backend whether an ID exists (yii2-redis 2.1.3, already locked):
      check it against `RedisSession` when it comes. Dependabot proposes it
      (`~2.0.49`). yiiframework.com/release-cycle: >= 2.0.50 security fixes
      only since 2026-11-23, end of life 2027-11-23.
      Decided 2026-12-10 (user): stay on Yii 2.0.* until it is no longer
      maintained (2027-11-23); no move to Yii 22 (yii2's next major, branch
      `22.0`, PHP 8.3+, expected end of 2026) or Yii3 (a separate framework,
      a rewrite) before then. Take the 2.0.x patch releases as they come.
- [ ] **PHP 8.6**: blocked until ezyang/htmlpurifier releases `~8.6.0`; then
      phpredis/pcov through PIE or phpize (fpm images are ZTS, no PECL).
- [x] **Dev-tool majors**: PHPStan 2 (also fix `bin/tests-phpstan.sh`, which
      uses `|| true` and a marker instead of the exit code), PHPUnit 12.5/13.x
      (1,198 `@dataProvider` doc comments, 40 stub helpers), phpcs 4 (exit
      codes, STDERR), phpcpd 9 (PHP 8.4, new findings); unlocks PHP 8.4 syntax.
      Done 2026-12-10: PHPStan 2.4.0 + strict-rules 2.1.3, PHPUnit 13.5.2,
      phpcs 4.0.4, phpcpd 9.2.0; 1198 `@dataProvider` and 33 `@requires`
      converted to attributes in 442 files; PHPStan 2 findings fixed (the
      `ReflectionConstant::getAttributes()` workaround of `PhpDeprecations`
      dropped, PHPStan 2.4 knows it); phpcpd 9 clones removed; the suites
      judge phpcs 4's bit mask and PHPStan's exit code (docs/ci.md). It does
      not unlock the new syntax yet: probe files of property hooks, asymmetric
      visibility, `new Foo()->bar()` and `|>` pass `php -l`, PHPStan 2.4,
      PHPUnit 13.5 (a stub and a mock of an interface with a property hook),
      php-cs-fixer 3.95, PHPMD 3.0.0 and phpcpd 9.2.0, but phpcs 4.0.4 reports
      false errors on a property hook with a body (here and in Scrutinizer's
      `tests` node), and Scrutinizer's analyzer is untested; CLAUDE.md keeps
      PHP 8.3 syntax and says how to find out.
- [x] **Symfony stays on 7.4 LTS only by hand**: composer.json names only
      symfony/yaml; php-cs-fixer, phpmd, pdepend, symfony/mailer and
      yii2-queue 2.3.9 allow 8.x of the others, so a plain `composer update`
      moves them to a non-LTS line. Add a guard (every symfony/* of the lock,
      contracts and polyfills aside, on 7.4) or document
      `--with symfony/<pkg>:^7.4`; plan the move to Symfony 8.4 LTS.
      Done 2026-12-09: composer.json's conflict keeps the 14 components of
      the lock `>=8.0` out (a plain `composer update --dry-run` had moved 11
      to 8.2.0, fixes until July 2027), `SymfonyLtsLineTest` (every component
      of the lock on 7.4 and in the conflict; fails from 2028-11-30, the end
      of 7.4's bug fixes); the move to 8.4 LTS (November 2027) is on the
      CLAUDE.md roadmap.
- [ ] **CLAUDE.md roadmap**: MariaDB item names 12.3; Yii 2.0 EOL; Redis item
      with the 8.12 GA date. (Redis done 2026-12-10: the next Redis line, with the GA
      date of 8.12.) (MariaDB done 2026-12-10: Completed item 16 "MariaDB 12.3",
      Next item "The next MariaDB LTS line before 2029-06-12".)

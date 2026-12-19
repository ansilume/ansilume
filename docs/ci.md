# Continuous integration

Two systems check every push to `main`. They have different jobs, and keeping
them apart is what keeps both of them reliable.

| System | What it runs | Role |
|--------|--------------|------|
| GitHub Actions, `.github/workflows/ci.yaml` | The five suites `bin/tests-lint.sh`, `bin/tests-style.sh`, `bin/tests-phpstan.sh`, `bin/tests-phpunit.sh` and `bin/tests-e2e.sh`, against the docker compose stack with MariaDB and Redis; the E2E job also starts runner-1, runner-2 and the schedule-runner, and waits until both runners registered | **The test gate.** Every suite must be green before a release. |
| GitHub Actions, `.github/workflows/release.yml` | Image builds for `v*` tags, multi-arch manifests, the arm64 smoke test of the prebuilt compose file and the vulnerability scan of the images, then `latest` and the floating tags, then the GitHub release of the tag (`github-release.yml`, see [releasing.md](releasing.md#container-images)) | Release images and GitHub releases |
| Scrutinizer | Static analysis of PHP and JavaScript (`php-scrutinizer-run`, `js-scrutinizer-run`, plus PHPMD and PHPCPD from `tools`) and PSR-12 with the project's own phpcs | Code quality signal and the README badges |

**Scrutinizer runs no tests.** It starts no database, no Redis and no other
service, and it runs neither PHPUnit nor migrations. Every test already runs in
GitHub Actions against the real stack, so nothing is lost. The
[history](#why-scrutinizer-runs-no-tests) below explains why this rule exists.

Neither runs the AD test bed (`tests/ad/run.sh`, [tests/ad/README.md](../tests/ad/README.md)):
a Samba domain controller and an installation of the prebuilt images built
from the checkout, which take minutes and gigabytes the CI jobs do not have
to spare. Run it by hand before a release that changes LDAP;
`AdTestBedContractTest` keeps it in step with docs/ldap.md and the compose
files meanwhile.

## Pinned actions

Every action a workflow uses is pinned to the commit of its release, with
the release in a comment, so that what runs cannot change under the same
name (`tests/unit/config/WorkflowActionPinTest.php`):

```yaml
uses: actions/checkout@d23441a48e516b6c34aea4fa41551a30e30af803 # v6.1.0
```

Dependabot (`.github/dependabot.yml`) opens one pull request a month with new
pins for all of them; CI runs on it. Read the release notes of the actions
it updates, and merge it when CI is green. To pin an action by hand, take
the commit its release tag names:

```bash
gh api repos/actions/checkout/commits/v6.1.0 --jq .sha
```

## Rules for `.scrutinizer.yml`

- **This file is the complete config.** The repository settings on
  scrutinizer-ci.com stay empty (see [below](#scrutinizer-web-ui-settings)).
- No `services`, no PHPUnit, no `php yii …`, no `.env`, no `before` or `after`
  steps, and no PECL extensions. The build needs PHP and `composer install`,
  nothing else: the image's own Composer, never `composer self-update`,
  which cannot replace `/usr/bin/composer` there. The image keeps its
  Composer current (2.11.3 until the release of 2.11.4 on 2026-12-09).
- Exactly two nodes:
  - `analysis` runs `php-scrutinizer-run` and `js-scrutinizer-run`, and its
    `project_setup` does nothing (`'true'`). Defining this node keeps
    Scrutinizer's default `phpcs-run` from running. That command installs phpcs
    3.7.1, which Composer refuses because of a security advisory, so every
    build failed with exit code 127.
  - `tests` runs PSR-12 with `vendor/bin/phpcs`, with the same scope as
    `bin/tests-style.sh`. The name is deliberate: Scrutinizer's default config
    enables a `tests` node with auto-detected commands. That node would run
    PHPUnit without a database, and only a node of the same name replaces it.
- Quote every step that contains `: ` (a colon followed by a space).
  Unquoted, YAML reads it as a mapping, and Scrutinizer aborts the whole
  inspection with `Config Error: Unrecognized option`.
- `build.image` is `default-jammy` and `build.environment.php.version` is a
  release of the PHP line that `composer.json` requires, `8.5.8` for
  `>=8.5`: the build's `composer install` refuses an older PHP. Name a
  release, not the line: builds with a plain `8.5` errored, on every
  image. The default image has no build of PHP 8.4 or 8.5: 8.5 releases
  failed there with a 403 from Scrutinizer's own mirror, while
  default-jammy builds 8.5.2, 8.5.6, 8.5.8 and 8.5.11 (for example for
  OpenConext/Stepup-Middleware and spotweb). A new release appears there
  some weeks after its release (8.5.10 was missing in September 2026), so
  do not chase the newest one. `tests/unit/docker/PhpBaseImageTest.php`
  checks the version against `composer.json`, and
  `tests/unit/config/ScrutinizerConfigTest.php` pins the image and the
  release.

`tests/unit/config/ScrutinizerConfigTest.php` enforces these rules, so PHPUnit
fails in GitHub Actions before a broken config reaches Scrutinizer. If you
really need to change a rule, change the test, this document and the config in
the same commit, and write down why.

## Code that Scrutinizer's analyzer cannot read

Scrutinizer's PHP analyzer is older than the PHP versions it checks.

- **No numeric literal separators.** Write `1048576`, not `1_048_576`. The
  analyzer reports `A parse error occurred: Syntax error, unexpected T_STRING`
  and skips the whole file, so nothing in that file gets analysed.
  `ScrutinizerConfigTest` scans every file that Scrutinizer analyses, which is
  every PHP file outside `filter.excluded_paths`. Tests are excluded, so
  separators are fine there.
- **PHPStan-only doc types are false positives.** Types such as `list<…>`,
  `array-key` and `class-string<…>` produce "doc comment could not be parsed"
  and "type was not found" issues. Issues do not fail the build, because no
  build failure conditions are configured.

## Checking a commit after a push

The build log pages on scrutinizer-ci.com need a login. The API below is
public for this repository and shows the real result. The GitHub commit status
can stay "pending" after the inspection has finished, as it did for v2.7.0.

```bash
SHA=$(git rev-parse HEAD)

# GitHub Actions: every workflow run for the commit
gh api "repos/ansilume/ansilume/actions/runs?head_sha=$SHA" \
  -q '.workflow_runs[] | "\(.name): \(.status) \(.conclusion)"'

# Scrutinizer: the latest inspections (build, tests and analysis status)
curl -s 'https://scrutinizer-ci.com/api/repositories/g/ansilume/ansilume/inspections?per_page=10' \
  | jq -r '._embedded.inspections[] | "\(.created_at[0:16])  \(.metadata.source_reference[0:7])  build=\(.build.status)  tests=\(.build.details.tests.status // "-")  analysis=\(.build.details.analysis.status // "-")"'
```

## When GitHub Actions is red

The output of the step that failed shows the real error:

```bash
gh run view <run id> --log-failed
```

| Symptom | Cause | Fix |
|---------|-------|-----|
| PHPStan: `Child process error ... PHPStan process crashed because it reached configured PHP memory limit`, only in CI | PHPStan's parallel workers inherit the container's CLI `memory_limit` (256M). The CI runner has 4 cores, so each worker analyses a quarter of the files; a development machine with more cores splits them finer and passes | `bin/tests-phpstan.sh` passes `--memory-limit=1G` to every worker (since the CI run of v2.10.0). If the code outgrows it, raise it there and in `PhpstanMemoryLimitTest`. To reproduce it locally, include `phpstan.neon` in a config that sets `parallel: maximumNumberOfProcesses: 4` |
| Playwright E2E: the specs whose jobs a runner runs fail with `exactly one option default in #jobtemplate-runner_group_id` (`createRunTemplate`, tests/e2e/lib/run-helpers.ts), or wait for a job that stays Queued, or a schedule that never fires | The E2E stack has no runners or no schedule-runner: the runner group `default` comes into being when the first runner registers, and nothing claims a job or fires a schedule without them. Up to 2.18.0 CI started only the app and its workers, and 16 specs of 2.18.0 failed so | The E2E job of `.github/workflows/ci.yaml` starts `runner-1`, `runner-2` and `schedule-runner` in the step `Start runners and the schedule-runner` and waits up to 300 s for each runner's health check (its registration token), with their logs and `::error::ansilume_runner_1 did not register with the server within 300 s` when one does not register; `CiE2eRunnersTest` keeps that step while a spec needs the runners. Locally, `docker compose up -d` starts them |
| A job ends with `##[error]The operation was canceled.` in the middle of a suite, without a failing test (PHPUnit during `PHPUnit — integration tests + coverage`), and its run took as long as the job's `timeout` in `.github/workflows/ci.yaml` | GitHub canceled the job at its time limit. Each suite grows with its tests: the PHPUnit job took 18 to 19 minutes of its 20 for 2.17.0 and was canceled after 20 for eb3a48d | Raise the suite's `timeout` in the matrix of `.github/workflows/ci.yaml` to about one and a half times its longest runs, and its least value in `CiJobTimeoutsTest` (PHPUnit 30 and E2E 40 minutes since then; E2E 55 since its specs run jobs on the runners). A run that took far longer than the ones before points to a hanging test instead: its log shows where it stopped |
| PHPUnit: `Integration tests failed (exit 255)`, and the output ends with `Allowed memory size of 268435456 bytes exhausted` before any test failed | The coverage run keeps, for every covered line, the tests that ran it, so its memory grows with the number of tests; the 10444 tests of 2.11.0 outgrew the container's CLI `memory_limit` (256M) | `bin/tests-phpunit.sh` passes `-d memory_limit=1G` to every PHPUnit run (since 2.11.0). If the tests outgrow it, raise it there and in `PhpunitMemoryLimitTest` |
| A check of `bin/tests-*.sh` fails with `echo: write error: Broken pipe` above it, although the tool's own output says OK (PHPUnit: `Integration tests failed` and `Code coverage (could not parse output)` after `OK, but some tests were skipped!`), only in CI | The script fed a captured output to a command that stops reading early, `echo "$OUT" \| grep -q`: grep stopped at its match while echo still wrote the rest (the coverage report behind the result), and under `pipefail` the failed write failed the check. GitHub's runners ignore SIGPIPE, so echo reports the write error; locally the race usually went the other way | The scripts pass a captured output to `grep -q`, `head` and awk with `exit` as a here-string, `grep -q … <<< "$OUT"` (since the CI run of v2.12.2). `PipefailCapturedOutputTest` keeps the shape out of `bin/` and the workflows, and `PhpunitSuiteLargeOutputTest` runs the PHPUnit script with a large coverage report |
| A suite of `bin/tests-*.sh` fails without a summary and without saying why: its output stops after a section heading, the lint suite's after `Shell script checks` when a script has a ShellCheck warning (GitHub's runners have ShellCheck) or a syntax error | The check kept the output of a command that failed with a plain statement and tested `$?` after it, `sc_output=$(shellcheck …)` and then `if [[ $? -ne 0 ]]`: `set -e` ended the suite at the statement, before the check showed its finding, and no later check ran. A statement whose empty result a check handles after it, such as `x=$(grep … \| head -1)` without a match under `pipefail`, ended it the same way | The checks test such a command in a condition, `if ! out=$(cmd); then`, keep its status after `\|\|`, `rc=0; out=$(cmd) \|\| rc=$?`, or tolerate its failure in the substitution, `out=$(cmd \|\| true)` (after 2.13.0). A suite that `set -e` still ends early names the line and the command it ended at: `The suite ended early (exit N), before its summary, at tests-lint.sh:97: …`; for a pipeline the command is its last one, so look at that line. `ErrexitExitStatusTest` keeps a test of `$?` after a statement out of `bin/`, the entrypoints and the workflows; no test finds a plain capture whose empty result is tested after it. `LintSuiteFindingsTest`, `PhpunitSuiteSkipsTest` and `StyleSuiteFixerListTest` run the suites with such failures, and `SuiteEndedEarlyTest` the early-end report |
| The lint suite fails with `ShellCheck 0.12.0 could not run: no shellcheck 0.12.0 on PATH, and docker could not run koalaman/shellcheck:v0.12.0@sha256:…` | The suite runs ShellCheck in the version it pins (`SHELLCHECK_VERSION` in `bin/tests-lint.sh`): a `shellcheck` of that version on PATH, or else its image by digest. Neither ran: PATH has another version or none (Ubuntu packages 0.9.0), and docker could not pull or start the image. Up to 2.16.3 the suite skipped ShellCheck where none was installed, and CI ran Ubuntu's 0.9.0, which does not know SC2337, so `docker exec … \| grep -q` in `bin/diagnose` stood unseen | Let docker reach Docker Hub (`docker pull koalaman/shellcheck:v0.12.0`), or install ShellCheck 0.12.0. Never make the check skip again (`LintSuiteFindingsTest`). To move to a newer ShellCheck, raise `SHELLCHECK_VERSION` and the image's digest together (`docker image inspect -f '{{index .RepoDigests 0}}' koalaman/shellcheck:v<version>`) and fix what it finds |
| A check fails with `did not complete (exit N)`: `PSR-12: phpcs did not complete (exit 16)`, `PHPStan did not complete (exit 1)`, `PHP-CS-Fixer did not complete (exit 1)`, `PHPMD did not complete for controllers/ (exit 255)`, `PHPCPD did not complete (exit 255)`, `composer audit did not complete (exit 100)`, `Repository advisory check did not complete (exit 2)`; with `could not start (exit N)`: `PHPStan could not start (exit 255)`, `PSR-12: phpcs could not start (exit 64)`, `PHP-CS-Fixer could not start (exit 1)`, `PHPMD could not start (exit 255)`, `PHPCPD could not start (exit 1)`, `ansible-lint could not start (exit 127)`; or with the exit code after its name: `Unit tests failed (exit 2)`, `Integration tests failed (exit 1)`, `Test database migration failed (exit 1)`, `Migrations failed on a fresh schema (exit 0)`, `Playwright E2E tests did not run (exit 0)` | The tool did not finish its run, or its run failed: a ruleset or config it could not read, a PHP newer than it supports (PHP-CS-Fixer 3.94 exits 1 on PHP 8.6 before it checks a file), a service it could not reach (the advisories of Packagist for the audit), a test that failed or errored, a PHPUnit warning (exit 1 under `OK, but there were issues!` with `PHPUnit Warnings: N`, the warning listed above it: a test class without tests), no code coverage driver (PHPUnit 13.5 then runs no test and exits 1 under `No tests executed!`, with the warning `No code coverage driver available that supports line coverage` above it), a run that selects no test (exit 1 under `No tests executed!`), a migration that failed, a PHPStan result that is incomplete (`Result is incomplete because of severe errors`: a worker that crashed or a file it could not parse), a fatal error, a Playwright run whose every test was skipped (Playwright exits 0 for it, and a pass needs its `N passed`); `could not start` is a tool whose `--version` probe failed: a fatal error, phpcs 4's exit 64 for requirements its PHP does not meet, a `vendor/` without the dev packages (`Could not open input file: vendor/bin/…`), where the line `The app container is not running, so the suite ran PHP on this host` under it says that the suite ran without the stack. Every check judges its tool by the exit code, with the line a good run prints where there is one (PHPUnit's `OK`, `Migrated up successfully`, Playwright's `N passed`). phpcs 4's exit code is a bit mask: 1 to 3 are findings (that phpcbf can fix, cannot fix, or both), 16 a run that did not complete; up to phpcs 3 an exit 3 meant that it could not run. Up to 2.14.0 these checks read only the output: phpcs and PHP-CS-Fixer passed when their report gave no count, a PHPUnit run with a PHPUnit warning passed on `OK, but there were issues!`, a failing integration run whose output named `Connection refused` or `Access denied` was a skip, a failed migration passed on `0 from 1 migration was applied.`, and an audit that could not reach Packagist passed; PHPCPD reported a run that did not complete as clones (`? clone(s) found`), and up to 2.17.2 the PHPStan check ended PHPStan with `|| true` and read only its `[OK]` marker, reported more than 1000 errors (`Found 1000+ errors`) as a run that did not complete, and the PHPStan, style and ansible-lint checks skipped a tool that could not start (`phpstan not available`, `ansible-lint not available`), so the suite passed without it | The lines under the check are the tool's last lines (`(no output)` when it printed none; the style checks run PHP with `-d display_errors=stderr`, so a fatal error that the container's php.ini would only log shows there). Fix that cause: for a PHPUnit warning, what it names (give the class its tests or remove it); for no coverage driver, where PHPUnit runs without Docker, install pcov or xdebug, as `Code coverage (no coverage driver, which fails the integration run — …)` says; for `could not start`, start the stack (`docker compose up -d`) or install the dev packages (`composer install`); when Packagist was down, run the suite again, and never pass `--ignore-unreachable`, which passes such an audit. `Migrations failed on a fresh schema (exit 0)` with `No new migrations found` means the run migrated another database than the fresh one. `StyleSuiteExitStatusTest`, `PhpstanSuiteExitStatusTest`, `PhpunitSuiteExitStatusTest`, `LintSuiteComposerAuditTest` and `E2eSuiteExitStatusTest` run the suites with such tools; `SuiteCountFallbackTest` keeps a count with a fallback to 0 (`\|\| echo "0"`) out of the suites |
| PHPUnit fails `Test database migration failed (exit 1)` with `Access denied`, `Connection refused` or `Unknown database` under it, and skips `Integration tests (test database not available — …)` and `Code coverage (test database not available)` | The migration of the test database cannot connect to it: it does not exist, the database user has no grant on it, or the database is down. The suite decides this from the migration, before the integration run, which would fail in every test | Create and migrate the test database as the skip says; in CI the step `Set up test database` does both |
| The lint suite fails `composer audit found abandoned packages` | A dependency was marked abandoned. Composer's own default (`audit.abandoned` is `fail`, and `composer.json` keeps it) fails the audit with exit 1 for it; up to 2.14.0 the check reported `No known security vulnerabilities` | Replace the package with its suggested replacement. If it must stay for now, name it in `config.audit.ignore-abandoned` of `composer.json` and write down why in the commit |
| The lint suite fails `composer audit found packages on a filter list (malware)`, above a table whose `List` column says `malware` | An installed version of a dependency is on Packagist's malware list: Composer 2.10's built-in `config.policy.malware` audits it with `fail` by default (`composer.json` sets no `policy`), so the audit exits 1 and prints `Found N package(s) matching filters:` and the table last, with the package, its versions, the list, the ID (`PKFE-…`) and the source. The same policy blocks installing a listed version, so a fresh `composer install` refuses it, and a new stack or a CI run fails earlier, when the dependencies are installed; this check finds it on a stack whose `vendor/` was installed before the listing. Up to 2.14.0 the check passed it as `No known security vulnerabilities in dependencies`, as its output names no `CVE-`, and beside an advisory reported `composer audit found security advisories`, whose first 20 lines could leave the table out | Treat the dependency as compromised, not as an outage: do not run the suite again to get past it. Update the package to a version that is not listed (`composer update <package>`) or remove it, and restart the stack; then check what the listed version could reach where it ran (the containers' environment and secrets, the database, the stored credentials). Never set `config.policy.malware` to `false` or its `audit` to `ignore`, and name the package in `config.policy.malware.ignore` only with a written reason |
| The lint suite fails `Repository advisories affect locked packages`, above `Found N repository advisories affecting the locked packages:` and a line per advisory: the package, its locked version, the advisory's GHSA ID (and CVE), its severity, the range that holds the version, its summary and its address | A maintainer published a security advisory in the GitHub repository of a locked package, require-dev included, whose range holds the locked version (`tests/repository-advisories.php`). `composer audit` knows such an advisory only once GitHub reviewed it, and audits only the packages of require: up to 2.17.0 the suite passed the lock of 2.16.4 with four advisories of phpdotenv, a high one of egulias/email-validator, one of predis and one of pdepend that composer audit, OSV and GitHub's advisory database did not know yet. Where GitHub reviewed an advisory and names the package, its ranges count, whether they hold more or less than the repository's; a repository's range of a release line without a lower bound gets the lower bound of its line (`RepositoryAdvisories::linesOf()`); an advisory that names no package holds every version of the packages of its repository. A package of a read-only split repository (symfony/yaml, yiisoft/yii2-framework, the Symfony polyfills and contracts, phpstan/phpstan) is checked against the repository whose maintainers publish its advisories too (`RepositoryAdvisories::PUBLISHED_IN`) | Update the package to a release that fixes it (`composer update <package>`). When no release fixes it, or it does not concern Ansilume, name its GHSA ID in `config.audit.ignore` of `composer.json` with the reason why (an entry without a reason fails the check); `composer audit` reads the same list. The ignored advisories stay listed in the check's output |
| The lint suite fails `Repository advisory check did not complete (exit 2)` with `GitHub refused the request for its rate limit (HTTP 403)` | GitHub answers 60 requests an hour without a token, fewer than one run asks (about 150: the advisories of each repository, and GitHub's review of each advisory that names a locked package). The suite hands the check `GITHUB_TOKEN`, or else the token of the GitHub CLI (`gh auth token`, or `gh config get -h github.com oauth_token` of gh 2.4); the CI passes the lint job the workflow's read-only token. The check also stops for a package whose repository is not on GitHub, an answer of GitHub that is no list of advisories, a range it cannot read, any other answer than 200 (`GHSA-…: GitHub answered HTTP 403. GitHub says: "…"`, with GitHub's message where its answer has one), and a `GITHUB_TOKEN` with a blank or a control character (`GITHUB_TOKEN holds a blank or a control character: set it to the token alone.`), each named in the line | Sign in with the GitHub CLI (`gh auth login`) or set `GITHUB_TOKEN`, and run the suite again. GitHub's review of an advisory is asked of the list of its database (`/advisories?type=reviewed&ghsa_id=…`), which answers an empty list for an advisory it has not reviewed: the single advisory (`/advisories/{ghsa_id}`) answered the workflow token 403 for such an advisory, where a user's token gets 404, and the first CI run of the check, of 0dd1ea9, did not complete. The token reaches the app container by its name (`docker compose exec -e GITHUB_TOKEN`), never on a command line, and goes to api.github.com only. For a package that is not on GitHub, check its advisories by hand and replace it, or extend the check |
| The lint suite fails `PHP syntax check` with `✘  N PHP file(s) fail the syntax check` and, under a file, `Deprecated: …`, such as `Implicitly marking parameter $x as nullable is deprecated` or `Non-canonical cast (integer) is deprecated` | A compile-time deprecation or warning: `php -l` exits with 0 for it, but Yii's error handler turns it into an exception when the file loads (one aborted the whole Integration suite on PHP 8.5) | Fix the code (`?int $x = null`, `(int)`). A file passes only when PHP prints nothing but `No syntax errors detected in <file>` (`LintSyntaxCheckTest`) |
| PHPUnit fails `DeprecatedPhpCallsTest::testNoCode…ThatPhpDeprecates` with `<path>:<line>: Function/Method/Constant … is deprecated since …` | The running PHP deprecates something the code uses, and the error handler would throw at that line | Change the code as the message says |
| PHPUnit fails `DeprecatedPhpCallsTest::testTheDeprecatedNamesThatUserlandDeclaresTooAreKnown` | A deprecated method or class constant name that userland declares too came or went (a new PHP line, a dependency update), so the scan cannot check its calls | Check the calls of that name by hand, then update `USERLAND_METHODS` or `USERLAND_CLASS_CONSTANTS` |
| PHPUnit fails `ProductionClassesLoadTest::testEveryProductionClassLoadsWithoutAnError` with `<class>: E_DEPRECATED … (<file>:<line>)` | A dependency raises an error while its class loads, and the autoloader would throw it instead of declaring the class (yii2-redis 2.0.20 on PHP 8.4 and later) | Update that package to a release without it; otherwise stay on the PHP line until one exists |
| The same test reports that the number of production classes that cannot load changed | A dependency update added or removed a class that needs a package Ansilume does not install | Set `CLASSES_THAT_CANNOT_LOAD` when every class it lists needs such a package |
| PHPUnit fails `TimeZoneRulesTest::testTheRulesOfEveryTimeZoneAreThoseOfTheFixture` with `The rules of time zones differ from those of tests/fixtures/time-zone-rules.json …`, a line such as `Changed: America/Havana, Cuba` and `This run: PHP … with time zone data …. The fixture: PHP … with time zone data ….`, often after a build that pulled a new PHP release (the CI builds its images with `pull`) | PHP bundles its own time zone data, and the PHP of the run has data that changes when the clocks change in these zones from the fixture's start (`TimeZoneRules::FROM`) to 2040, or adds or removes zones. A schedule's next run is stored as a moment computed with the rules of the PHP that stored it, so each next run that the release before stored in such a zone stays off by the change until it has run: PHP 8.5.13 (data 2026.6) keeps America/Havana and Cuba at UTC-4 over the winter of 2026, and 2.15.1, on 8.5.12 (2026.5), ran their schedules an hour late from 2026-11-01. New data that changes no rule in that window passes | Do not only write the fixture anew. See how the zones changed with the `diff` command the message prints (the fixture's PHP image against the stack's); where a stored next run moves, write a migration that computes the next runs of the schedules in these zones anew, as `m000090_000000_recompute_schedule_next_runs_for_time_zone_data` and `m000095_000000_recompute_schedule_next_runs_for_cuba` do (the rules are in CLAUDE.md), with update notes in `docs/updating.md`. Then write the fixture anew and commit it: `docker compose exec -T app php tests/time-zone-rules.php > tests/fixtures/time-zone-rules.json`. A fixture edited by hand or written for another window fails `testTheFixtureIsTheTextTheScriptWritesForTheWindowOfTheRules`: write it anew the same way. When the PHP of the run, or its time zone data, is older than the fixture's, as on a stack built before the fixture was written, the message says `This PHP is older than the fixture's` instead: build the images anew (`docker compose up -d --build`, which pulls the base images) and run the tests again, and never write the fixture there, which would commit the older rules |

## When Scrutinizer is red

| Symptom | Cause | Fix |
|---------|-------|-----|
| `tests=failed` | PSR-12 violation | Run `bin/tests-style.sh` and fix what it reports |
| `analysis=errored`, `Config Error` | Invalid `.scrutinizer.yml` (for example an unquoted `: `) | `ScrutinizerConfigTest` should have caught it; extend the test |
| `analysis=errored` in `phpcs-run` | The `analysis` node is missing or was changed | Restore the `analysis` node |
| `build=failed` or `errored` in `composer self-update --2` with `Composer update failed: "/usr/bin/composer" could not be written.` and `Permission denied` | The build ran `composer self-update --2` before `composer install`. It did nothing while the image's Composer was the newest; once Composer 2.11.4 came out (2026-12-09) it tried to replace `/usr/bin/composer`, which the build's user may not write, and every build failed | The build runs the image's Composer and no `composer self-update` (`ScrutinizerConfigTest::testEveryNodeInstallsTheDependencies`) |
| `build=failed` in `composer install` with `Root composer.json requires php >=8.5 but your php version (…) does not satisfy that requirement` | `build.environment.php.version` is older than the PHP line `composer.json` requires | Set a release of that line, see the rules above |
| `build=errored` after a change of `build.environment.php.version` or `build.image` | Scrutinizer's image has no such PHP: a plain line such as `8.5`, a release its mirror does not have yet (403), or an 8.4 or 8.5 release on the default image | Use `default-jammy` and a release that builds there, such as `8.5.8` (if that errors, `8.5.11`, then `8.5.2`), and change `ScrutinizerConfigTest` with it |
| Fails without any code reason | An outage at Scrutinizer | Retry the inspection in Scrutinizer's UI. Do not add services, tests or wait loops to work around it |

Treat a red Scrutinizer build like a red GitHub Actions run: fix it before
starting new work.

## Scrutinizer web UI settings

Scrutinizer merges two configs before every inspection. It reads the
repository settings on scrutinizer-ci.com first and `.scrutinizer.yml` second.
For a conflicting value, the file wins. A list in the file replaces the whole
list from the website; the two are not merged. Because of that, defining the
`analysis` node in the file to stop `phpcs-run` also dropped the website's
`js-scrutinizer-run`. The JavaScript analysis then stopped on 2026-10-06, and
nobody noticed.

Since then, everything lives in `.scrutinizer.yml`. That includes the PHP and
JavaScript checks, the coding style of suggested fixes and the excluded paths.
The repository's configuration on scrutinizer-ci.com contains only this
comment:

```yaml
# Everything lives in .scrutinizer.yml in the repository, see docs/ci.md.
```

If the form does not accept a config without settings, use this one instead.
The file sets the same list, and its list replaces this one:

```yaml
filter:
    excluded_paths:
        - 'tests/*'
```

Do not keep the old default config there (`tests: true`, `phpcs-run`). It is
harmless only as long as the file defines both nodes. If a later change ever
drops one of them, these defaults come back: PHPUnit without a database, or a
phpcs that Composer refuses.

## Why Scrutinizer runs no tests

- **March 2026:** Scrutinizer ran the PHPUnit Unit suite against its own
  MySQL 5.7 and Redis services, so it could show code coverage. Until May, all
  builds but one passed.
- **May to August 2026:** the tests node failed in 8 of 15 inspections. The
  logs of those builds are no longer available.
- **2026-10-06 and 07:** 10 of 12 inspections did not pass. For every one of
  these commits with a finished GitHub Actions run, the PHPUnit job passed.
  Some failures came from `phpcs-run` and from a YAML error in the config (see
  the rules above). The others came from the database service: it accepted
  TCP connections but never sent the MySQL greeting. mysqlnd waits up to a day
  for that greeting, so builds hung for hours.
- **2026-10-07:** we switched to MariaDB 10.11 and bounded the wait. The next
  two builds happened to get working services and passed, so it looked fixed.
- **v2.8.0 (2026-10-07):** the build failed again.
  - MariaDB and Redis both accepted connections without answering, and
    `php yii migrate` died with `Failed to read from socket`.
  - PHPUnit then hung in a health check test until Scrutinizer killed it
    after 180 seconds without output. That kill also cut off PHPUnit's failure
    summary, which is why every one of these builds looked mysterious.
  - Six new tests failed as well, and they were exactly the ones that call
    `git init -b`. That option needs git 2.28 or newer. The other tests in the
    same classes passed, so Scrutinizer's build image evidently ships an older
    git. GitHub Actions passed the same commit.
- **2026-10-09:** Scrutinizer stopped running tests and starting services.
  Scrutinizer's own services and toolchain are outside our control, and the
  tests gain nothing from running there twice. Scrutinizer's coverage figure
  came from the Unit suite only (about 28 %) and is gone now. The full coverage
  report is in the PHPUnit job of GitHub Actions.

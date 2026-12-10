#!/usr/bin/env bash
# =============================================================================
# Static checks: syntax, security, consistency, validation
# =============================================================================

set -euo pipefail
# shellcheck source=tests-common.sh
source "$(dirname "$0")/tests-common.sh"

# =============================================================================
# PHP syntax check
# =============================================================================
section "PHP syntax check"

# Lints every file of the NUL-separated list on stdin and sets SYNTAX_ERRORS.
# dc runs `docker compose exec`, which reads stdin: without </dev/null it
# swallowed the rest of the list, so only the first file was ever checked.
# php -l exits 0 for a compile-time deprecation (an implicitly nullable
# parameter, a cast such as (integer)), and the app container's php.ini
# writes every message to the error log: the check passed a test file whose
# deprecation aborted the whole Integration suite on PHP 8.5, where Yii's
# error handler throws it when the file loads. So PHP shows every message
# here, and a file passes only when its output is the one line of a clean
# file (tests/unit/bin/LintSyntaxCheckTest.php). || true keeps set -e from
# aborting at the first broken file, whose output fails the comparison.
php_syntax_check() {
    local file output
    SYNTAX_ERRORS=0
    while IFS= read -r -d '' file; do
        output=$(dc php -d display_errors=stderr -d log_errors=0 -d error_reporting=-1 -l "$file" </dev/null 2>&1 || true)
        if [[ "$output" != "No syntax errors detected in $file" ]]; then
            echo -e "  ${RED}✘${NC}  $file"
            sed 's/^/     /' <<< "$output"
            SYNTAX_ERRORS=$((SYNTAX_ERRORS+1))
        fi
    done
}

# Every PHP file outside the dependencies, runtime/ and docker/, and the yii
# entry script, which every console command, queue worker, runner and
# schedule run starts and which has no .php extension.
php_syntax_check < <(find . \
    -not -path "./vendor/*" \
    -not -path "./.composer/*" \
    -not -path "./runtime/*" \
    -not -path "./@runtime/*" \
    -not -path "./docker/*" \
    \( -name "*.php" -o -path ./yii \) -print0)

if [[ $SYNTAX_ERRORS -eq 0 ]]; then
    ok "All PHP files pass syntax check"
else
    fail "$SYNTAX_ERRORS PHP file(s) fail the syntax check"
fi

# =============================================================================
# Shell script checks
# =============================================================================
section "Shell script checks"

SHELL_SCRIPTS=$(find . -path ./vendor -prune -o -path ./node_modules -prune -o -path ./runtime -prune -o -path './@runtime' -prune -o \( -name '*.sh' -o -path './bin/*' \) -print | sed 's|^\./||' | sort)
SHELL_ERRORS=0

# The checks test the parser and ShellCheck in a condition (if !) and read
# a first line with || true: set -e ended the suite at the first syntax
# error or ShellCheck warning, before the check showed it
# (tests/unit/bin/LintSuiteFindingsTest.php).

# ── Shebang ─────────────────────────────────────────────────────────────────
for script in $SHELL_SCRIPTS; do
    firstline=$(head -1 "$script" || true)
    case "$firstline" in
        '#!'*) ;;
        *)
            fail "Missing shebang: $script"
            SHELL_ERRORS=$((SHELL_ERRORS+1))
            ;;
    esac
done

# ── Syntax ───────────────────────────────────────────────────────────────────
for script in $SHELL_SCRIPTS; do
    shebang=$(head -1 "$script" || true)
    case "$shebang" in
        *bash*)  checker="bash" ;;
        *sh*)    checker="sh"   ;;
        *)       continue       ;;
    esac
    if ! output=$($checker -n "$script" 2>&1); then
        fail "Syntax error ($checker): $script"
        echo "     $output"
        SHELL_ERRORS=$((SHELL_ERRORS+1))
    fi
done

# ── Executable bit (bin/ scripts must be executable) ─────────────────────────
for script in $SHELL_SCRIPTS; do
    case "$script" in
        bin/*)
            if [[ ! -x "$script" ]]; then
                fail "Not executable: $script"
                SHELL_ERRORS=$((SHELL_ERRORS+1))
            fi
            ;;
    esac
done

# ── ShellCheck ───────────────────────────────────────────────────────────────
# ShellCheck runs on every machine, in the version pinned here: a shellcheck
# of this version on PATH as it is, anywhere else its image. Up to 2.16.3 the
# suite skipped it where none was installed (the development machines), and
# CI ran the version Ubuntu packages (0.9.0), which does not know SC2337: four
# `docker exec … | grep -q` of bin/diagnose, which fail under pipefail when
# grep stops reading first, stood there unseen. A run that cannot start the
# pinned version fails; it never skips (tests/unit/bin/LintSuiteFindingsTest.php).
SHELLCHECK_VERSION=0.12.0
SHELLCHECK_IMAGE="koalaman/shellcheck:v${SHELLCHECK_VERSION}@sha256:58f379f5dc85dd049c9795f66706745f7cf9c8638f5149f4a5b87c0d42de4149"
SHELLCHECK=()
if command -v shellcheck >/dev/null 2>&1 \
    && [[ "$(shellcheck --version 2>/dev/null || true)" == *"version: ${SHELLCHECK_VERSION}"* ]]; then
    SHELLCHECK=(shellcheck)
elif docker run --rm "$SHELLCHECK_IMAGE" --version >/dev/null 2>&1; then
    SHELLCHECK=(docker run --rm -v "$PWD:/mnt:ro" -w /mnt "$SHELLCHECK_IMAGE")
fi

if [[ ${#SHELLCHECK[@]} -eq 0 ]]; then
    fail "ShellCheck ${SHELLCHECK_VERSION} could not run: no shellcheck ${SHELLCHECK_VERSION} on PATH, and docker could not run ${SHELLCHECK_IMAGE}"
    SHELL_ERRORS=$((SHELL_ERRORS+1))
else
    SC_ERRORS=0
    for script in $SHELL_SCRIPTS; do
        if ! sc_output=$("${SHELLCHECK[@]}" -S warning "$script" 2>&1); then
            fail "ShellCheck warnings: $script"
            head -20 <<< "$sc_output" | sed 's/^/     /'
            SC_ERRORS=$((SC_ERRORS+1))
        fi
    done
    if [[ $SC_ERRORS -eq 0 ]]; then
        ok "ShellCheck ${SHELLCHECK_VERSION} passed"
    else
        SHELL_ERRORS=$((SHELL_ERRORS+SC_ERRORS))
    fi
fi

if [[ $SHELL_ERRORS -eq 0 ]]; then
    ok "All shell scripts pass checks ($(echo "$SHELL_SCRIPTS" | wc -w) scripts)"
else
    fail "$SHELL_ERRORS shell script issue(s) found"
fi

# =============================================================================
# strict_types declarations
# =============================================================================
section "strict_types declarations"

MISSING_STRICT=()
while IFS= read -r -d '' file; do
    if ! grep -q "declare(strict_types=1)" "$file" 2>/dev/null; then
        MISSING_STRICT+=("$file")
    fi
done < <(find controllers models services commands jobs components helpers mail \
    -name "*.php" -print0 2>/dev/null)

if [[ ${#MISSING_STRICT[@]} -eq 0 ]]; then
    ok "All source PHP files declare strict_types=1"
else
    fail "${#MISSING_STRICT[@]} file(s) missing strict_types=1"
    for f in "${MISSING_STRICT[@]}"; do echo "     $f"; done
fi

# =============================================================================
# Security: detect dangerous patterns
# =============================================================================
section "Security checks"

# The repository-wide scans below skip dependencies and runtime/, which is
# git-ignored scratch space and never shipped: throwaway copies of classes
# there (runtime/verify-*) are not part of the sources.
SOURCE_SCAN_EXCLUDES=(--exclude-dir=vendor --exclude-dir=.composer --exclude-dir=runtime --exclude-dir=@runtime)

check_pattern() {
    local label="$1"; shift
    local matches
    matches=$(grep -rn --include="*.php" \
        "${SOURCE_SCAN_EXCLUDES[@]}" \
        "$@" . 2>/dev/null || true)
    if [[ -n "$matches" ]]; then
        fail "$label"
        head -20 <<< "$matches" | sed 's/^/     /'
    else
        ok "$label"
    fi
}

check_pattern "No eval() calls"                  -P '\beval\s*\('
check_pattern "No shell_exec() calls"            -P '\bshell_exec\s*\('
check_pattern "No exec() calls outside services" -P '\bexec\s*\(' \
    --exclude-dir=services --exclude-dir=commands
check_pattern "No system() calls"                -P '\bsystem\s*\('
check_pattern "No passthru() calls"              -P '\bpassthru\s*\('
check_pattern "No hardcoded passwords in code"   -P "password\s*=\s*['\"][^'\"]{4,}['\"]" \
    --exclude="*.example*" --exclude=".env*" --exclude-dir=tests
check_pattern "No raw \$_GET/\$_POST/\$_REQUEST" -P '\$_(GET|POST|REQUEST|COOKIE)\s*\[' \
    --exclude-dir=views --exclude-dir=docker
check_pattern "No var_dump / print_r left in"    -P '\b(var_dump|print_r|dd)\s*\('
check_pattern "No die()/exit() with debug data"  -P '\b(die|exit)\s*\([^)]{10,}\)'

# @ error suppression: only @stream_select is allowed (known PHP quirk)
AT_SUPPRESS=$(grep -rn --include="*.php" \
    "${SOURCE_SCAN_EXCLUDES[@]}" \
    -P '@[a-z_]+\(' . 2>/dev/null \
    | grep -v '@stream_select' \
    || true)
if [[ -z "$AT_SUPPRESS" ]]; then
    ok "No inline error suppression (@) outside allowed exceptions"
else
    fail "Inline error suppression (@) found — use proper error handling"
    head -20 <<< "$AT_SUPPRESS" | sed 's/^/     /'
fi

# =============================================================================
# XSS: unescaped output in views
# =============================================================================
section "XSS / output escaping (views)"

UNESCAPED=$(grep -rn --include="*.php" -P '<\?=\s*\$' views/ 2>/dev/null \
    | grep -vP '(Html::|->field\(|->widget\(|\$this->|\$form->|\$f->|\$pager)' \
    | grep -vP '(->id\b|->enabled\b|_at\b|_by\b|_id\b|->verbosity\b|->forks\b|->become\b)' \
    | grep -vP "(\\\$badge\b|\\\$class\b|\\\$isNew\b|\\\$isEdit\b|\\\$stats\[)" \
    | grep -vP "'\s*\?\s*'[^']*'\s*:\s*'|'\s*\?\s*'[^']*'\s*:\s*\"" \
    | grep -vF '// xss-ok' \
    || true)
if [[ -z "$UNESCAPED" ]]; then
    ok "No obvious unescaped variable output in views"
else
    echo -e "  ${YELLOW}⚠${NC}  Unescaped output candidates (review manually — may be false positives):"
    head -20 <<< "$UNESCAPED" | sed 's/^/     /'
fi

# The browser decodes an attribute before JavaScript runs, so neither
# addslashes() nor Html::encode() keeps a name inside a confirm('...') string.
UNSAFE_CONFIRM=$(grep -rn --include="*.php" -P "addslashes\(|confirm\('[^']*<\?=" views/ 2>/dev/null || true)
if [[ -z "$UNSAFE_CONFIRM" ]]; then
    ok "No values interpolated into confirm('...') dialogs"
else
    fail "Values interpolated into confirm('...') — use ConfirmHelper::attribute()"
    head -20 <<< "$UNSAFE_CONFIRM" | sed 's/^/     /'
fi

# =============================================================================
# CSRF safety
# =============================================================================
section "CSRF safety (no data-method='post')"

CSRF_ISSUES=$(grep -rn --include="*.php" -P "data-method.*post|data.method.*post|'method'\s*=>\s*'post'" views/ 2>/dev/null \
    | grep -vP ':[0-9]+:\s*//' \
    | grep -vP "ActiveForm::begin|Html::beginForm" || true)
if [[ -z "$CSRF_ISSUES" ]]; then
    ok "No data-method=\"post\" patterns found in views"
else
    fail "Found data-method=\"post\" — replace with explicit <form> + CSRF token"
    echo "$CSRF_ISSUES" | sed 's/^/     /'
fi

# =============================================================================
# Offline: no external CSS/JS/font references
# =============================================================================
section "Offline capability (no external assets)"

EXTERNAL_ASSETS=$(grep -rn --include="*.php" --include="*.html" --include="*.js" --include="*.css" \
    -P '(<link\b.*href|<script\b.*src|@import\s+url|url\()\s*[=\(]?\s*["\x27]?https?://' \
    views/ web/ assets/ 2>/dev/null \
    | grep -vP '^\s*//' \
    | grep -vP '// offline-ok' \
    || true)
if [[ -z "$EXTERNAL_ASSETS" ]]; then
    ok "No external CSS/JS/font references found — fully offline capable"
else
    fail "Found external asset references — app must work offline"
    echo "$EXTERNAL_ASSETS" | sed 's/^/     /'
fi

# =============================================================================
# Migration naming consistency
# =============================================================================
section "Migration naming consistency"

MIGRATION_ERRORS=0
while IFS= read -r file; do
    filename=$(basename "$file" .php)
    classname=$(grep -oP 'class\s+\K[A-Za-z0-9_]+' "$file" 2>/dev/null | head -1 || true)
    if [[ -n "$classname" && "$classname" != "$filename" ]]; then
        echo -e "  ${RED}✘${NC}  $file: class '$classname' ≠ filename '$filename'"
        MIGRATION_ERRORS=$((MIGRATION_ERRORS+1))
    fi
done < <(find migrations -name "*.php" 2>/dev/null)

if [[ $MIGRATION_ERRORS -eq 0 ]]; then
    ok "All migration class names match their filenames"
else
    fail "$MIGRATION_ERRORS migration(s) have mismatched class names"
fi

# Duplicate migration timestamps
DUPES=$(find migrations -name "m*.php" 2>/dev/null \
    | sed 's|.*/||;s|\.php||' | sort | uniq -d || true)
if [[ -z "$DUPES" ]]; then
    ok "No duplicate migration timestamps"
else
    fail "Duplicate migration timestamps found: $DUPES"
fi

# =============================================================================
# OpenAPI spec
# =============================================================================
section "OpenAPI spec"

OPENAPI_FILE="web/openapi.yaml"
if [[ ! -f "$OPENAPI_FILE" ]]; then
    fail "$OPENAPI_FILE is missing — the API spec is mandatory (see CLAUDE.md)"
else
    OPENAPI_OUT=$(dc php -r '
        require "vendor/autoload.php";
        try {
            $data = Symfony\Component\Yaml\Yaml::parseFile("web/openapi.yaml");
            if (!is_array($data)) { fwrite(STDERR, "openapi.yaml did not parse as a mapping\n"); exit(1); }
            foreach (["openapi","info","paths","components"] as $key) {
                if (!array_key_exists($key, $data)) { fwrite(STDERR, "openapi.yaml missing top-level key: $key\n"); exit(1); }
            }
            $refs = [];
            $walk = function ($node) use (&$walk, &$refs) {
                if (is_array($node)) {
                    foreach ($node as $k => $v) {
                        if ($k === "\$ref" && is_string($v)) { $refs[] = $v; }
                        else { $walk($v); }
                    }
                }
            };
            $walk($data);
            $missing = [];
            foreach ($refs as $ref) {
                if (strpos($ref, "#/") !== 0) { continue; }
                $parts = explode("/", substr($ref, 2));
                $cur = $data;
                foreach ($parts as $p) {
                    if (!is_array($cur) || !array_key_exists($p, $cur)) { $missing[] = $ref; continue 2; }
                    $cur = $cur[$p];
                }
            }
            if ($missing) { fwrite(STDERR, "unresolved \$refs: " . implode(", ", array_unique($missing)) . "\n"); exit(1); }
            echo "ok:" . count($data["paths"]) . ":" . count($refs);
        } catch (\Throwable $e) {
            fwrite(STDERR, "openapi.yaml parse error: " . $e->getMessage() . "\n");
            exit(1);
        }
    ' 2>&1 || true)
    if [[ "$OPENAPI_OUT" =~ ^ok: ]]; then
        PATHS=$(echo "$OPENAPI_OUT" | cut -d: -f2)
        REFS=$(echo "$OPENAPI_OUT" | cut -d: -f3)
        ok "OpenAPI spec valid (${PATHS} paths, ${REFS} \$refs resolved)"
    else
        fail "OpenAPI spec invalid: $OPENAPI_OUT"
    fi
fi

# =============================================================================
# Composer
# =============================================================================
section "Composer"

if dc composer validate --no-check-all --quiet 2>&1; then
    ok "composer.json is valid"
else
    fail "composer.json validation failed"
fi

# Judged by the exit code of composer audit (bin/tests-common.sh): Composer
# 2.10 exits 0 when it has nothing to report and 1 for a security advisory,
# for an abandoned package (its default for audit.abandoned is "fail", which
# composer.json keeps; config.audit.ignore-abandoned names one that may
# stay), for an installed package on a filter list whose audit is "fail"
# (Packagist's malware list, which Composer's built-in config.policy.malware
# audits with "fail" by default; composer.json sets no policy) and for an
# error of the command, such as "No installed packages found"; it exits 100
# when it cannot reach a repository, such as the advisories API of
# Packagist, and 255 on a fatal error. Composer prints the filter list's
# table last, after the advisories and the abandoned packages, so that
# check comes first and shows the end of the output: a malware hit is never
# filed as advisories with its table cut off, nor as an audit that did not
# complete. The check read only the output for "CVE-" or "GHSA-", so an
# audit that could not reach Packagist passed, and so would one whose
# advisories have no CVE, for which Composer prints NO CVE and an ID of
# PKSA- (tests/unit/bin/LintSuiteComposerAuditTest.php).
AUDIT_RC=0
AUDIT=$(dc composer audit --no-dev 2>&1) || AUDIT_RC=$?
if [[ $AUDIT_RC -eq 0 ]]; then
    ok "No known security vulnerabilities in dependencies"
elif [[ $AUDIT_RC -eq 1 ]] && grep -qP '^Found \d+ packages? matching filters' <<< "$AUDIT"; then
    fail "composer audit found packages on a filter list (malware)"
    show_output_tail "$AUDIT"
elif [[ $AUDIT_RC -eq 1 ]] && grep -qP 'Found \d+ security vulnerability advisor' <<< "$AUDIT"; then
    fail "composer audit found security advisories"
    head -20 <<< "$AUDIT" | sed 's/^/     /'
elif [[ $AUDIT_RC -eq 1 ]] && grep -qP 'Found \d+ abandoned package' <<< "$AUDIT"; then
    fail "composer audit found abandoned packages"
    head -20 <<< "$AUDIT" | sed 's/^/     /'
else
    fail "composer audit did not complete (exit $AUDIT_RC)"
    show_output_tail "$AUDIT"
fi

# The advisories that maintainers publish in the GitHub repositories of the
# locked packages, require-dev included: composer audit knows them only once
# GitHub reviewed them, and it missed the four of phpdotenv, egulias's
# (high), predis's and pdepend's that 2.16.4 locked. Judged by the exit code
# of tests/repository-advisories.php: 0 when none affects a locked package,
# 1 with "Found N repository advisor…" and one line each, 2 when it did not
# complete (GitHub's rate limit, no answer, a package that is not on GitHub),
# anything else as a crash (LintSuiteRepositoryAdvisoriesTest). An advisory
# that does not concern Ansilume goes into config.audit.ignore of
# composer.json with its reason. GitHub answers 60 requests an hour without
# a token, fewer than the lock has repositories: GITHUB_TOKEN (the CI sets
# it), else the token of the GitHub CLI (gh auth token; gh 2.4 only knows
# gh config get, and prints its usage for auth token on stdout, so only the
# output of a command that succeeded counts, and only a value without
# blanks). It reaches the container by its name, never on a command line,
# and goes to api.github.com only.
ADVISORY_TOKEN=${GITHUB_TOKEN:-}
if [[ -z $ADVISORY_TOKEN ]] && command -v gh &>/dev/null; then
    if ! ADVISORY_TOKEN=$(gh auth token 2>/dev/null); then
        ADVISORY_TOKEN=$(gh config get -h github.com oauth_token 2>/dev/null || true)
    fi
    if [[ $ADVISORY_TOKEN =~ [[:space:]] ]]; then
        ADVISORY_TOKEN=''
    fi
fi
ADVISORIES_RC=0
if [[ $DOCKER_AVAILABLE -eq 1 ]]; then
    ADVISORIES=$(GITHUB_TOKEN=$ADVISORY_TOKEN docker compose exec -T -e GITHUB_TOKEN app php tests/repository-advisories.php </dev/null 2>&1) || ADVISORIES_RC=$?
else
    ADVISORIES=$(GITHUB_TOKEN=$ADVISORY_TOKEN php tests/repository-advisories.php </dev/null 2>&1) || ADVISORIES_RC=$?
fi
unset ADVISORY_TOKEN
if [[ $ADVISORIES_RC -eq 0 ]]; then
    ok "No repository advisories affect the locked packages"
    # Those config.audit.ignore names stay in sight, with their reason.
    IGNORED_ADVISORIES=$(grep ' Ignored: ' <<< "$ADVISORIES" || true)
    if [[ -n $IGNORED_ADVISORIES ]]; then
        sed 's/^/     /' <<< "$IGNORED_ADVISORIES"
    fi
elif [[ $ADVISORIES_RC -eq 1 ]] && grep -qP '^Found \d+ repository advisor(y|ies) affecting' <<< "$ADVISORIES"; then
    fail "Repository advisories affect locked packages"
    sed 's/^/     /' <<< "$ADVISORIES"
else
    fail "Repository advisory check did not complete (exit $ADVISORIES_RC)"
    show_output_tail "$ADVISORIES"
fi

# =============================================================================
# Consistency checks
# =============================================================================
section "Consistency checks"

CTRL_ISSUES=$(grep -rLn "extends BaseController\|extends Base.*Controller\|extends Controller\|extends \\\yii" controllers/ 2>/dev/null \
    | grep -v "^Binary" | grep -v '/traits/' || true)
if [[ -z "$CTRL_ISSUES" ]]; then
    ok "All controllers extend a base controller"
else
    fail "Controller(s) with unexpected base class"
    echo "$CTRL_ISSUES" | sed 's/^/     /'
fi

MODEL_ISSUES=$(grep -rL "extends ActiveRecord\|extends Model\|extends \\\yii\|extends FormModel" models/ 2>/dev/null \
    | grep -v "^Binary" | grep -v '/traits/' || true)
if [[ -z "$MODEL_ISSUES" ]]; then
    ok "All models extend an ActiveRecord/Model base"
else
    fail "Model(s) with unexpected base class"
    echo "$MODEL_ISSUES" | sed 's/^/     /'
fi

TODOS=$(grep -rn --include="*.php" \
    "${SOURCE_SCAN_EXCLUDES[@]}" \
    -P '\b(TODO|FIXME|HACK|XXX)\b' . 2>/dev/null || true)
if [[ -z "$TODOS" ]]; then
    ok "No TODO/FIXME/HACK markers in source"
else
    echo -e "  ${YELLOW}⚠${NC}  TODO/FIXME markers found (not a failure, review later):"
    head -10 <<< "$TODOS" | sed 's/^/     /'
fi

# =============================================================================
# Ansible Lint
# =============================================================================
section "Ansible Lint (deploy/)"

# Judge by the exit code. ansible-lint prints "Failed: N failure(s) ... but
# 'min' profile passed" when the required production profile fails, so a
# grep for "passed" used to report a failing run as green.
# Every image ships ansible-lint (/opt/ansible), so one that cannot start in
# the app container fails the check: up to 2.17.2 it was skipped as "not
# available", and the suite passed without linting deploy/
# (LintSuiteAnsibleLintTest).
ALINT_RC=0
ALINT_PROBE_RC=0
ALINT_PROBE=""
if command -v ansible-lint &>/dev/null; then
    ALINT_OUT=$(cd deploy && ansible-lint 2>&1) || ALINT_RC=$?
else
    ALINT_PROBE=$(dc ansible-lint --version 2>&1) || ALINT_PROBE_RC=$?
    if [[ $ALINT_PROBE_RC -eq 0 ]]; then
        ALINT_OUT=$(dc bash -c "cd deploy && ansible-lint 2>&1") || ALINT_RC=$?
    fi
fi
if [[ $ALINT_PROBE_RC -ne 0 ]]; then
    fail "ansible-lint could not start (exit $ALINT_PROBE_RC)"
    show_output_tail "$ALINT_PROBE"
elif [[ $ALINT_RC -eq 0 ]]; then
    ok "ansible-lint (production profile) passed"
else
    fail "ansible-lint found issues in deploy/ (exit $ALINT_RC)"
    tail -30 <<< "$ALINT_OUT" | sed 's/^/     /'
fi

# =============================================================================
# Docker privilege drop (regression: "Run Lint" EACCES on SCM projects)
# =============================================================================
#
# queue-worker and schedule-runner containers run `php yii …` which, left
# to their own devices, exec as root (the php-fpm base image's default
# USER). When the worker clones an SCM project and runs LintService's
# post-sync auto-lint, the cache dir ends up root-owned. The web container
# (app) later runs as www-data via php-fpm pool config — it can no longer
# write to that dir, so "Run Lint" in the UI fails with EACCES. The fix is
# to gosu-drop to www-data in the entrypoint for every non-php-fpm command.
# If this regression lands again, users only notice in production — catch
# it at lint time instead.
section "Docker privilege drop (gosu www-data for non-php-fpm)"

for dockerfile in docker/php/Dockerfile docker/php/Dockerfile.prod; do
    if ! grep -qE '^\s+gosu\s*\\?$' "$dockerfile"; then
        fail "$dockerfile missing gosu in apt-get install"
    else
        ok "$dockerfile installs gosu"
    fi
done

for entrypoint in docker/php/entrypoint.sh docker/php/entrypoint-prod.sh; do
    if ! grep -qE 'exec\s+gosu\s+www-data' "$entrypoint"; then
        fail "$entrypoint does not drop privileges to www-data for non-php-fpm commands"
    else
        ok "$entrypoint drops privileges to www-data"
    fi
done

# =============================================================================
# Ansible and ansible-lint must not be pip-installed into the system interpreter
#
# Regression: `pip3 install --break-system-packages ansible-lint` worked until
# the php:8.2 base image moved to Debian trixie, whose apt `ansible` package
# depended on a Debian-managed python3-cryptography. pip then tried to
# uninstall that package and every image build (dev, prod, runner) failed with
# "Cannot uninstall cryptography ... no RECORD file". Only cached images kept
# working, so the breakage surfaced late — in the release pipeline. The fix
# is a dedicated virtualenv, which since the update after 2.16.5 holds the
# whole pinned toolchain (/opt/ansible, tests/unit/docker/AnsibleToolchainTest.php);
# keep it that way in all three Dockerfiles.
# =============================================================================
section "Ansible and ansible-lint installed in an isolated virtualenv (not system pip)"

for dockerfile in docker/php/Dockerfile docker/php/Dockerfile.prod docker/runner/Dockerfile; do
    if grep -v '^\s*#' "$dockerfile" | grep -- '--break-system-packages' >/dev/null; then
        fail "$dockerfile installs into the system interpreter (--break-system-packages) — use the /opt/ansible venv"
    elif ! grep -q 'python3 -m venv --system-site-packages /opt/ansible ' "$dockerfile"; then
        fail "$dockerfile does not create the /opt/ansible virtualenv"
    elif ! grep -qx 'ENV PATH="${PATH}:/opt/ansible/bin"' "$dockerfile"; then
        fail "$dockerfile does not put /opt/ansible/bin last on PATH"
    else
        ok "$dockerfile installs Ansible and ansible-lint via isolated venv"
    fi
done

# =============================================================================
# Writable subprocess HOME (regression: SSH/git/ansible permission denied)
#
# The php-fpm base image's default www-data home is /var/www, which on our
# bind-mounted compose layout is root-owned. Anything that probes
# ~/.ssh/known_hosts (git-via-SSH), ~/.gitconfig, or ~/.ansible (lookup
# plugins, op CLI, etc.) blows up with EACCES. The fix is two-sided:
# the application sets HOME to a runtime dir (constants in ProjectService /
# GitEnvBuilder / AnsibleInventoryRunner / PlaybookEnvironment), and the
# entrypoints create + chown that dir. Both halves must agree, otherwise
# operators see "Permission denied" at runtime even though every PHPUnit
# test passes.
# =============================================================================
section "Subprocess HOME directories prepared by entrypoints"

REQUIRED_HOMES="/var/www/runtime/ansible-home /var/www/runtime/git-home"
for entrypoint in docker/php/entrypoint.sh docker/php/entrypoint-prod.sh docker/runner/entrypoint.sh; do
    if [ ! -f "$entrypoint" ]; then
        skip "$entrypoint not found"
        continue
    fi
    for home_dir in $REQUIRED_HOMES; do
        if ! grep -qF "$home_dir" "$entrypoint"; then
            fail "$entrypoint does not prepare $home_dir (mkdir/chown)"
        else
            ok "$entrypoint prepares $home_dir"
        fi
    done
done

print_summary

#!/usr/bin/env bash
# =============================================================================
# PHPStan static analysis
# =============================================================================

set -euo pipefail
# shellcheck source=tests-common.sh
source "$(dirname "$0")/tests-common.sh"

# The level the analysis runs at, as phpstan.neon sets it. PHPStan 2's
# "max" is level 10, which phpstan.neon does not set: the section and the
# pass name the level that ran (tests/unit/bin/PhpstanSuiteExitStatusTest.php).
PHPSTAN_LEVEL=$(grep -m1 -oP '^\s+level:\s*\K\S+' phpstan.neon || true)

# Fails the check when PHPStan cannot start: its --version probe exited with
# another code than 0, with the probe's code and its last lines. A tool that
# cannot start is no tool to skip: the check skipped it as "not available",
# the summary passes with skips, and a PHPStan that could not start (a fatal
# error, a vendor/ without the dev packages) passed the suite with no
# analysis. Where the app container is not running, the suite runs PHP on
# this host (dc in bin/tests-common.sh, which ends the suite where this host
# has no PHP either), and the check says so.
phpstan_starts() {
    local rc=0 out
    out=$(dc php -d display_errors=stderr vendor/bin/phpstan --version 2>&1) || rc=$?
    if [[ $rc -eq 0 ]]; then
        return 0
    fi
    fail "PHPStan could not start (exit $rc)"
    show_output_tail "$out"
    if [[ $DOCKER_AVAILABLE -eq 0 ]]; then
        echo "     The app container is not running, so the suite ran PHP on this host: start the stack (docker compose up -d)."
    fi
    return 1
}

section "PHPStan (level ${PHPSTAN_LEVEL:-?})"

if [[ $FAST -eq 1 ]]; then
    skip "PHPStan (--fast mode)"
elif phpstan_starts; then
    # The parallel workers would inherit the container's CLI memory_limit
    # (256M). On a 4-core CI runner each worker analyses a quarter of the
    # files and runs out of it (the CI run of v2.10.0); PHPStan hands
    # --memory-limit to every worker. See tests/unit/bin/PhpstanMemoryLimitTest.php.
    #
    # The check judges PHPStan by its exit code (bin/tests-common.sh).
    # PHPStan 2.4 exits 0 with "[OK] No errors" and 1 with its findings
    # ("[ERROR] Found N errors"), but 1 as well for a config it cannot read
    # or use, a path that does not exist, a memory limit it cannot set, and
    # after a worker that crashed or ran out of memory or a file it could not
    # parse, where it lists the crash as an error under "Result is
    # incomplete because of severe errors"; 255 on a fatal error. An exit 1
    # is findings only with the "Found N error" line and a complete result;
    # anything else did not complete. Past 1000 errors
    # (TableErrorFormatter::ERRORS_LIMIT) it prints "[ERROR] Found 1000+
    # errors" instead of the number. PHP runs it with
    # -d display_errors=stderr: the app container's php.ini only logs
    # errors, so a fatal error would leave the output empty.
    # Regression: the check read only the "[OK]" marker of an output whose
    # command it ended with || true, so a tool that did not complete was
    # reported as "PHPStan found errors", and any output that held "[OK]"
    # passed whatever PHPStan exited with
    # (tests/unit/bin/PhpstanSuiteExitStatusTest.php).
    PHPSTAN_RC=0
    PHPSTAN_OUT=$(dc php -d display_errors=stderr vendor/bin/phpstan analyse \
        --no-progress \
        --error-format=table \
        --memory-limit=1G \
        --configuration=phpstan.neon \
        2>&1) || PHPSTAN_RC=$?
    PHPSTAN_COUNT=""
    if [[ $PHPSTAN_RC -eq 1 ]] && ! grep -q "Result is incomplete" <<< "$PHPSTAN_OUT"; then
        PHPSTAN_COUNT=$(grep -m1 -oP '\[ERROR\] Found \K\d+\+?(?= errors?\b)' <<< "$PHPSTAN_OUT" || true)
    fi
    if [[ $PHPSTAN_RC -eq 0 ]] && grep -q "\[OK\] No errors" <<< "$PHPSTAN_OUT"; then
        ok "PHPStan level ${PHPSTAN_LEVEL:-?} passed"
    elif [[ -n "$PHPSTAN_COUNT" ]]; then
        fail "PHPStan: ${PHPSTAN_COUNT} error(s) found"
        tail -30 <<< "$PHPSTAN_OUT" | sed 's/^/     /'
    else
        fail "PHPStan did not complete (exit $PHPSTAN_RC)"
        show_output_tail "$PHPSTAN_OUT"
    fi
fi

print_summary

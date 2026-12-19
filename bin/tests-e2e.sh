#!/usr/bin/env bash
# =============================================================================
# Playwright E2E browser tests
# =============================================================================

set -euo pipefail
# shellcheck source=tests-common.sh
source "$(dirname "$0")/tests-common.sh"

# =============================================================================
# Worker/schedule-runner privilege drop (regression: prebuilt lint EACCES)
#
# queue-worker, notification-worker and schedule-runner containers run
# `php yii …` commands. Left at the default USER of the php-fpm base image
# they exec as root — and everything
# they write to the shared runtime volume becomes root-owned. The www-data
# pool workers in the app container then can't mkdir inside those trees, so
# clicking "Run Lint" on a freshly synced SCM project fails with
#   [Errno 13] Permission denied: '.../.ansible/tmp/ansible-local-…'.
# entrypoint.sh / entrypoint-prod.sh drop to www-data via gosu for any
# command that is not `php-fpm`. This section asserts the drop is actually
# in effect by inspecting the running main process, not just the script.
# =============================================================================
section "Container user (worker runs as www-data)"

# A worker's PID 1 runs as root while its entrypoint still runs: the
# composer install, one container after the other under flock, and the
# chown -R of runtime/. The check waits until each worker, the app and the
# runners have reached their command, and so does the seed after it: an
# entrypoint that ended after the seed gave the seed's root file locked.txt
# to www-data, and jobs/artifacts-unreadable.spec.ts read it (200 instead of
# 404: the queue-worker's in PR #32, runner-1's after a restart of the
# runners right before the suite; E2eSuiteWaitsForEntrypointsTest).
ENTRYPOINT_WAIT_SECONDS=${E2E_ENTRYPOINT_WAIT_SECONDS:-300}
ENTRYPOINT_POLL_SECONDS=${E2E_ENTRYPOINT_POLL_SECONDS:-5}

# Prints "<PID 1's UID> <www-data's UID>" of the service $1, or nothing.
# The php-fpm base image ships without procps, so `ps` is unavailable:
# read PID 1's effective UID from /proc/1/status and compare it to
# www-data's UID inside the container. The dev Dockerfile remaps www-data's
# UID to the host UID (USER_ID build arg), so comparing by name or a
# hardcoded 33 would both be wrong.
worker_uids() {
    docker compose exec -T "$1" sh -c '
        set -e
        pid1_uid=$(awk "/^Uid:/ {print \$2}" /proc/1/status)
        wwwdata_uid=$(id -u www-data)
        echo "${pid1_uid} ${wwwdata_uid}"
    ' 2>/dev/null || true
}

# The entrypoint of docker/php/Dockerfile, which PID 1 runs until it execs
# the service's command.
ENTRYPOINT_SCRIPT=entrypoint.sh

# Prints the command line of PID 1 of the service $1, or nothing.
entrypoint_cmdline() {
    docker compose exec -T "$1" sh -c 'tr "\0" " " < /proc/1/cmdline' 2>/dev/null || true
}

if [[ $DOCKER_AVAILABLE -eq 1 ]]; then
    entrypoint_deadline=$((SECONDS + ENTRYPOINT_WAIT_SECONDS))
    for svc in queue-worker notification-worker schedule-runner; do
        while :; do
            uids=$(worker_uids "$svc")
            pid1_uid=$(awk '{print $1}' <<< "$uids")
            wwwdata_uid=$(awk '{print $2}' <<< "$uids")
            # A worker that is not running answers nothing: skipped at once,
            # not waited for. CI starts the schedule-runner for this suite
            # (.github/workflows/ci.yaml), whose spec fails without it.
            if [[ -z "$uids" || "$pid1_uid" == "$wwwdata_uid" ]] || (( SECONDS >= entrypoint_deadline )); then
                break
            fi
            sleep "$ENTRYPOINT_POLL_SECONDS"
        done

        if [[ -z "$uids" ]]; then
            skip "$svc not running or /proc not readable"
        elif [[ "$pid1_uid" == "$wwwdata_uid" ]]; then
            ok "$svc main process runs as www-data (uid=$pid1_uid)"
        else
            fail "$svc main process uid=$pid1_uid (expected www-data uid=$wwwdata_uid) after ${ENTRYPOINT_WAIT_SECONDS}s — gosu drop missing"
        fi
    done

    # The app and the runners run the same entrypoint, with its chown -R of
    # runtime/artifacts, and the runners' composer install waits for the
    # others' under the flock: a restart of the runners before the suite
    # gave locked.txt to www-data one second after the seed, while the
    # workers were done already. PID 1 runs entrypoint.sh until it execs the
    # command, which keeps root for php-fpm's master, so these are waited
    # for by PID 1's command line, not its UID. One that is not running
    # answers nothing and is not waited for.
    for svc in app runner-1 runner-2; do
        while :; do
            cmdline=$(entrypoint_cmdline "$svc")
            if [[ -z "$cmdline" || "$cmdline" != *"$ENTRYPOINT_SCRIPT"* ]] || (( SECONDS >= entrypoint_deadline )); then
                break
            fi
            sleep "$ENTRYPOINT_POLL_SECONDS"
        done
        if [[ -n "$cmdline" && "$cmdline" == *"$ENTRYPOINT_SCRIPT"* ]]; then
            fail "$svc still runs $ENTRYPOINT_SCRIPT after ${ENTRYPOINT_WAIT_SECONDS}s — see docker compose logs $svc"
        fi
    done
else
    skip "Container user check (Docker not available)"
fi

section "Playwright E2E tests"

if [[ $FAST -eq 1 ]] || [[ $SKIP_E2E -eq 1 ]]; then
    skip "Playwright E2E tests (skipped)"
elif [[ $DOCKER_AVAILABLE -eq 1 ]]; then
    # Seed E2E test data. As root, as dc runs both E2E data commands: the
    # seed makes files and directories that php-fpm's user may not read
    # (E2eUnreadableArtifactSeeder, E2eUnreadableProjectSeeder), which only
    # root can make. They run only where YII_ENV is dev or test, never on an
    # installation (tests/unit/YiiExecUserTest.php, AS_ROOT).
    # The seed and the Playwright run are judged by their exit codes: the
    # seed printed "already exists" for the items it found before it failed,
    # and a run that ended with an error after "N passed" printed no
    # "N failed". The run needs its "N passed" as well: Playwright exits 0
    # when every test was skipped (tests/unit/bin/E2eSuiteExitStatusTest.php).
    SEED_RC=0
    SEED_OUT=$(dc php yii e2e/seed 2>&1) || SEED_RC=$?
    if [[ $SEED_RC -eq 0 ]]; then
        # Build the Playwright image only (the specs are baked in) and run it
        # against the running stack: `run --build` would rebuild the images of
        # the stack too, each pulling its base image (build.pull).
        E2E_RC=0
        E2E_OUT=$({ docker compose --profile e2e build playwright && docker compose --profile e2e run --rm playwright; } 2>&1) || E2E_RC=$?
        # The summary's last "N passed" / "N failed" / "N skipped" lines. A
        # run passes only with exit 0, a "N passed" line and no "N failed"
        # with N > 0: a run whose every test was skipped exits 0 and ran no
        # test. The counts fill the message too. A summary line starts with
        # its number; a test's line starts with its mark and may hold such
        # words in its title ("after 5 failed sign-ins"), which no count is.
        E2E_PASSED=$(grep -oP '^\s*\K\d+(?= passed\b)' <<< "$E2E_OUT" | tail -1 || true)
        E2E_FAILED=$(grep -oP '^\s*\K\d+(?= failed\b)' <<< "$E2E_OUT" | tail -1 || true)
        E2E_SKIPPED=$(grep -oP '^\s*\K\d+(?= skipped\b)' <<< "$E2E_OUT" | tail -1 || true)
        E2E_PASSED=${E2E_PASSED:-0}
        E2E_FAILED=${E2E_FAILED:-0}
        E2E_SKIPPED=${E2E_SKIPPED:-0}

        if [[ $E2E_RC -eq 0 ]] && [[ "$E2E_FAILED" -eq 0 ]] && [[ "$E2E_PASSED" -gt 0 ]]; then
            ok "Playwright E2E passed (${E2E_PASSED} tests, ${E2E_SKIPPED} skipped)"
        elif [[ "$E2E_PASSED" -gt 0 ]]; then
            fail "Playwright E2E: ${E2E_PASSED} passed, ${E2E_FAILED} failed, ${E2E_SKIPPED} skipped (exit ${E2E_RC})"
            tail -30 <<< "$E2E_OUT" | sed 's/^/     /'
        else
            fail "Playwright E2E tests did not run (exit ${E2E_RC})"
            show_output_tail "$E2E_OUT"
        fi

        # Teardown E2E data. It exits non-zero when e2e users or fixtures are
        # left behind, which the next seed would silently build on.
        TEARDOWN_RC=0
        TEARDOWN_OUT=$(dc php yii e2e/teardown 2>&1) || TEARDOWN_RC=$?
        if [[ $TEARDOWN_RC -eq 0 ]]; then
            ok "E2E teardown complete"
        else
            fail "E2E teardown failed (exit ${TEARDOWN_RC})"
            echo "$TEARDOWN_OUT" | tail -15 | sed 's/^/     /'
        fi
    else
        fail "E2E seed failed (exit ${SEED_RC})"
        show_output_tail "$SEED_OUT"
    fi
else
    skip "Playwright E2E tests (Docker not available)"
fi

print_summary

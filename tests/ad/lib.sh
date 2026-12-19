#!/bin/bash
# Shared settings and helpers of the AD test bed (tests/ad/run.sh, scenario.sh).
# Sourced, never run on its own.
# SC2034: its variables are read by run.sh and scenario.sh, which source it.
# SC2016: the image names below are literal text; compose expands the tag, not bash.
# shellcheck disable=SC2034,SC2016

AD_HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
AD_ROOT="$(cd "$AD_HERE/../.." && pwd)"
AD_WORK="${AD_WORK_DIR:-${TMPDIR:-/tmp}/ansilume-ad-testbed}"
AD_INSTALL="$AD_WORK/install"
AD_OUT="$AD_WORK/out"
AD_SECRETS="$AD_WORK/secrets.env"
AD_PORT="${AD_HTTP_PORT:-18095}"
AD_BASE="http://127.0.0.1:${AD_PORT}"
AD_DC_COMPOSE="$AD_HERE/dc/docker-compose.yml"
AD_DC="ansilume-ad-dc-dc-1"
AD_INSTALL_PROJECT="ansilume-ad"
AD_PLAYWRIGHT_IMAGE="ansilume-ad:playwright"
AD_FAILURES=0

# The images docker-compose.prebuilt.yml names, as run.sh replaces them with
# the images built from the checkout (AdTestBedContractTest keeps them those
# of the compose file).
PREBUILT_APP_IMAGE='ghcr.io/ansilume/ansilume:${ANSILUME_IMAGE_TAG:-latest}'
PREBUILT_NGINX_IMAGE='ghcr.io/ansilume/ansilume-nginx:${ANSILUME_IMAGE_TAG:-latest}'
PREBUILT_RUNNER_IMAGE='ghcr.io/ansilume/ansilume-runner:${ANSILUME_IMAGE_TAG:-latest}'

ad_say() { printf '[ad] %s\n' "$*"; }
ad_die() { printf '[ad] ERROR: %s\n' "$*" >&2; exit 1; }

# The generated passwords of this run (run.sh up writes them).
ad_load_secrets() {
    [ -f "$AD_SECRETS" ] || ad_die "no $AD_SECRETS: run tests/ad/run.sh up first"
    # shellcheck source=/dev/null
    source "$AD_SECRETS"
    export AD_ADMIN_PASSWORD AD_USER_PASSWORD AD_SERVICE_PASSWORD LOCAL_ADMIN_PASSWORD
}

ad_dc_compose() { docker compose -f "$AD_DC_COMPOSE" "$@"; }

# docker compose in the installation's directory, as an operator runs it there.
ad_compose() { (cd "$AD_INSTALL" && docker compose "$@"); }

# php yii <route> in the app container, as www-data.
ad_yii() { ad_compose exec -T -u www-data app php yii "$@"; }

# ad_yii_env KEY=VALUE ... -- <route> [args]: one console call with other settings.
ad_yii_env() {
    local envs=()
    while [ $# -gt 0 ] && [ "$1" != "--" ]; do envs+=(-e "$1"); shift; done
    shift
    ad_compose exec -T -u www-data "${envs[@]}" app php yii "$@"
}

ad_sql() {
    local pw
    pw=$(grep -E '^DB_ROOT_PASSWORD=' "$AD_INSTALL/.env" | cut -d= -f2-)
    ad_compose exec -T -e MYSQL_PWD="$pw" db mariadb -uroot -N ansilume -e "$1"
}

ad_samba() { docker exec "$AD_DC" samba-tool "$@" >/dev/null; }

# The reason of the newest ldap.login.failed entry.
ad_last_refusal() { ad_sql "select metadata from audit_log where action='ldap.login.failed' order by id desc limit 1"; }

# ad_sign_in <user> [password]: a sign-in through the login form with curl;
# prints "<HTTP code> <seconds>" (302 = signed in, 200 = the form again).
ad_sign_in() {
    local user=$1 pass=${2:-$AD_USER_PASSWORD} jar page csrf out
    jar=$(mktemp)
    page=$(curl -s -c "$jar" -b "$jar" --max-time 120 "$AD_BASE/site/login" || true)
    csrf=$(sed -n 's/.*name="_csrf" value="\([^"]*\)".*/\1/p' <<< "$page")
    csrf=${csrf%%$'\n'*}
    out=$(curl -s -o /dev/null -c "$jar" -b "$jar" --max-time 120 -w '%{http_code} %{time_total}' \
        --data-urlencode "_csrf=$csrf" --data-urlencode "LoginForm[username]=$user" \
        --data-urlencode "LoginForm[password]=$pass" "$AD_BASE/site/login" || true)
    rm -f "$jar"
    printf '%s\n' "$out"
}

# ad_check <id> <what> <expected substring> <actual>: one line of the result table.
ad_check() {
    local id=$1 what=$2 want=$3 got=$4 verdict=FAIL
    if [[ "$got" == *"$want"* ]]; then
        verdict=PASS
    else
        AD_FAILURES=$((AD_FAILURES + 1))
    fi
    printf '%s | %s | %s | want: %s | got: %s\n' "$verdict" "$id" "$what" "$want" "$(tr '\n' ' ' <<< "${got:0:400}")" \
        | tee -a "$AD_OUT/results.txt"
}

# ad_playwright <playwright args>: the specs of tests/ad against the installation.
ad_playwright() {
    docker run --rm --network host --ipc=host --user "$(id -u):$(id -g)" \
        -e HOME=/tmp -e BASE_URL="$AD_BASE" -e OUT_DIR=/e2e/out \
        -e AD_USER_PASSWORD -e LOCAL_ADMIN_PASSWORD -e DC_LIMIT_S -e NESTED -e PHASE \
        -v "$AD_HERE:/e2e/ad:ro" -v "$AD_OUT:/e2e/out" -w /e2e "$AD_PLAYWRIGHT_IMAGE" \
        npx playwright test -c /e2e/ad/playwright.config.ts "$@"
}

# ad_phase <tag> [title of the result line]: one phase of the specs, as one line of the table.
ad_phase() {
    local tag=$1 rc=0 out
    out=$(PHASE=$tag ad_playwright -g "\\[$tag\\]" 2>&1) || rc=$?
    printf '%s\n' "$out" >> "$AD_OUT/playwright.log"
    ad_check "$tag" "${2:-Playwright phase [$tag]}" "rc=0" "rc=$rc $(grep -E '✘|passed|failed|DCDOWN' <<< "$out" || true)"
}

# Waits until the login page of the installation answers 200.
ad_wait_web() {
    local i code
    for i in $(seq 1 90); do
        code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "$AD_BASE/site/login" || true)
        if [ "$code" = 200 ]; then
            return 0
        fi
        sleep 2
    done
    ad_die "the login page did not answer 200 within 180 s (last: $code, try $i)"
}

ad_wait_dc() {
    local i
    for i in $(seq 1 120); do
        if [ "$(docker inspect -f '{{.State.Health.Status}}' "$AD_DC" 2>/dev/null || true)" = healthy ]; then
            return 0
        fi
        sleep 2
    done
    ad_die "the domain controller did not get healthy within 240 s (try $i)"
}

# ad_set_env KEY 'VALUE' in the installation's .env (the value as it stands in the file).
ad_set_env() {
    local key=$1 value=$2 tmp
    tmp=$(mktemp)
    # ENVIRON, not -v: awk would read the backslashes of a DN as escapes.
    K="$key" V="$value" awk 'BEGIN { k = ENVIRON["K"]; v = ENVIRON["V"]; done = 0 }
        index($0, k "=") == 1 { print k "=" v; done = 1; next }
        { print }
        END { if (!done) print k "=" v }' "$AD_INSTALL/.env" > "$tmp"
    cat "$tmp" > "$AD_INSTALL/.env"
    rm -f "$tmp"
}

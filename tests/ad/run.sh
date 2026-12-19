#!/bin/bash
# The AD test bed: a Samba Active Directory domain controller and a fresh
# Ansilume installation configured as docs/ldap.md tells a customer, with a
# scenario that signs in, syncs, disables, moves, renames and stops the
# domain controller (tests/ad/README.md). Run by hand; it is no part of the
# five suites of bin/tests-*.sh and never touches the development stack
# (compose project "ansilume"): its projects are ansilume-ad-dc and ansilume-ad.
#
#   tests/ad/run.sh all        down, up, scenario: the whole run from scratch
#   tests/ad/run.sh up         build the images, start and seed the DC, install Ansilume
#   tests/ad/run.sh seed       seed the directory again (new objectGUIDs)
#   tests/ad/run.sh scenario   run the scenario against what "up" made
#   tests/ad/run.sh down       remove both projects, their volumes and the work directory
#   tests/ad/run.sh status     what runs, where the results are
#
# Settings (environment): AD_WORK_DIR (default ${TMPDIR:-/tmp}/ansilume-ad-testbed),
# AD_HTTP_PORT (default 18095, on 127.0.0.1), AD_IMAGE_TAG (test the released
# images ghcr.io/ansilume/*:<tag> instead of images built from this checkout),
# AD_BULK (bulk users of the seed, default 50).
set -euo pipefail
# shellcheck source=tests/ad/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
trap 'ad_say "stopped at line $LINENO: $BASH_COMMAND"' ERR

new_password() { printf 'Ad1-%s-x' "$(openssl rand -hex 10)"; }

write_secrets() {
    mkdir -p "$AD_WORK"
    (
        umask 077
        {
            printf 'AD_ADMIN_PASSWORD=%s\n' "$(new_password)"
            printf 'AD_USER_PASSWORD=%s\n' "$(new_password)"
            printf 'AD_SERVICE_PASSWORD=%s\n' "$(new_password)"
            printf 'LOCAL_ADMIN_PASSWORD=%s\n' "$(new_password)"
        } > "$AD_SECRETS"
    )
}

build_images() {
    ad_say "building the domain controller and the Playwright image"
    ad_dc_compose build --quiet dc
    docker build --quiet -f "$AD_ROOT/docker/playwright/Dockerfile" -t "$AD_PLAYWRIGHT_IMAGE" "$AD_ROOT" >/dev/null
    if [ -n "${AD_IMAGE_TAG:-}" ]; then
        ad_say "Ansilume images: ghcr.io/ansilume/*:${AD_IMAGE_TAG} (released)"
        return 0
    fi
    ad_say "building the Ansilume images from $AD_ROOT (a few minutes the first time)"
    docker build --quiet -f "$AD_ROOT/docker/php/Dockerfile.prod" -t ansilume-ad:app "$AD_ROOT" >/dev/null
    docker build --quiet -f "$AD_ROOT/docker/nginx/Dockerfile.prod" -t ansilume-ad:nginx "$AD_ROOT" >/dev/null
    docker build --quiet -f "$AD_ROOT/docker/runner/Dockerfile" -t ansilume-ad:runner "$AD_ROOT" >/dev/null
}

start_dc() {
    ad_say "starting the domain controller (the first start provisions the domain, about a minute)"
    ad_dc_compose up -d dc
    ad_wait_dc
}

seed_dc() {
    ad_say "seeding the directory (${AD_BULK:-50} bulk users)"
    docker exec -e AD_USER_PASSWORD -e AD_SERVICE_PASSWORD "$AD_DC" python3 /seed/seed.py --bulk "${AD_BULK:-50}"
    # The lockout policy of a customer domain, and a PSO that keeps llocked locked.
    docker exec "$AD_DC" samba-tool domain passwordsettings set \
        --account-lockout-threshold=10 --account-lockout-duration=15 --reset-account-lockout-after=15 >/dev/null
    if docker exec "$AD_DC" samba-tool domain passwordsettings pso show 'PSO Lockout Test' >/dev/null 2>&1; then
        ad_samba domain passwordsettings pso delete 'PSO Lockout Test'
    fi
    ad_samba domain passwordsettings pso create 'PSO Lockout Test' 10 \
        --account-lockout-threshold=3 --account-lockout-duration=99999 --reset-account-lockout-after=99999
    ad_samba domain passwordsettings pso apply 'PSO Lockout Test' llocked
    local i
    for i in 1 2 3 4; do
        docker exec -e LDAPTLS_REQCERT=never "$AD_DC" ldapsearch -x -H ldaps://localhost \
            -D 'CN=Lars Locked,OU=Ansilume,OU=Users,OU=Departments,DC=ad,DC=ansilume,DC=test' \
            -w "wrong-password-$i" -s base -b '' dn >/dev/null 2>&1 || true
    done
}

# Replaces every occurrence of $2 by $3 in file $1 (exact text, no patterns).
replace_text() {
    local tmp
    tmp=$(mktemp)
    FROM="$2" TO="$3" awk 'BEGIN { f = ENVIRON["FROM"]; t = ENVIRON["TO"] }
        { out = ""; line = $0
          while ((i = index(line, f)) > 0) { out = out substr(line, 1, i - 1) t; line = substr(line, i + length(f)) }
          print out line }' "$1" > "$tmp"
    cat "$tmp" > "$1"
    rm -f "$tmp"
}

install_ansilume() {
    ad_say "installing Ansilume in $AD_INSTALL as docs/installation.md and docs/ldap.md say"
    if [ -f "$AD_INSTALL/docker-compose.yml" ]; then
        ad_compose down -v --remove-orphans >/dev/null 2>&1 || true
    fi
    rm -rf "$AD_INSTALL"
    mkdir -p "$AD_INSTALL" "$AD_OUT"
    # docker-compose.yml: the prebuilt compose file, as the quickstart downloads
    # it, without container names (the development stack has them).
    grep -v 'container_name:' "$AD_ROOT/docker-compose.prebuilt.yml" > "$AD_INSTALL/docker-compose.yml"
    if [ -z "${AD_IMAGE_TAG:-}" ]; then
        replace_text "$AD_INSTALL/docker-compose.yml" "$PREBUILT_APP_IMAGE" ansilume-ad:app
        replace_text "$AD_INSTALL/docker-compose.yml" "$PREBUILT_NGINX_IMAGE" ansilume-ad:nginx
        replace_text "$AD_INSTALL/docker-compose.yml" "$PREBUILT_RUNNER_IMAGE" ansilume-ad:runner
    fi
    # .env: .env.prod.example with every CHANGE-ME filled in, then the LDAP block.
    cp "$AD_ROOT/.env.prod.example" "$AD_INSTALL/.env"
    local key
    for key in DB_ROOT_PASSWORD DB_PASSWORD REDIS_PASSWORD COOKIE_VALIDATION_KEY APP_SECRET_KEY RUNNER_BOOTSTRAP_SECRET; do
        ad_set_env "$key" "$(openssl rand -hex 32)"
    done
    ad_set_env NGINX_PORT "127.0.0.1:${AD_PORT}"
    # Plain http on loopback: a production installation keeps true.
    ad_set_env SESSION_COOKIE_SECURE false
    ad_set_env APP_URL "$AD_BASE"
    ad_set_env COMPOSE_PROJECT_NAME "$AD_INSTALL_PROJECT"
    ad_set_env ANSILUME_IMAGE_TAG "${AD_IMAGE_TAG:-latest}"
    ad_set_env LDAP_ENABLED true
    {
        printf '\n'
        cat "$AD_HERE/install/ldap.env"
        printf "LDAP_BIND_PASSWORD='%s'\n" "$AD_SERVICE_PASSWORD"
    } >> "$AD_INSTALL/.env"
    chmod 600 "$AD_INSTALL/.env"
    # The CA of the directory, and the override that mounts it (docs/ldap.md).
    docker exec "$AD_DC" cat /var/lib/samba/private/tls/ca.pem > "$AD_INSTALL/ldap-ca.pem"
    chmod 644 "$AD_INSTALL/ldap-ca.pem"
    cp "$AD_HERE/install/docker-compose.override.yml" "$AD_INSTALL/docker-compose.override.yml"

    ad_compose up -d --wait --wait-timeout 300 app
    ad_yii setup/admin admin admin@ansilume.test "$LOCAL_ADMIN_PASSWORD" >/dev/null
    ad_compose up -d --wait --wait-timeout 300
    ad_wait_web
}

cmd_up() {
    write_secrets
    ad_load_secrets
    build_images
    start_dc
    seed_dc
    install_ansilume
    ad_say "up: $AD_BASE (admin / the LOCAL_ADMIN_PASSWORD of $AD_SECRETS); next: tests/ad/run.sh scenario"
}

cmd_seed() {
    ad_load_secrets
    seed_dc
}

cmd_scenario() {
    ad_load_secrets
    mkdir -p "$AD_OUT"
    rm -rf "$AD_OUT/state" "$AD_OUT/test-results" "$AD_OUT/report"
    : > "$AD_OUT/results.txt"
    : > "$AD_OUT/playwright.log"
    # shellcheck source=tests/ad/scenario.sh
    source "$AD_HERE/scenario.sh"
    run_scenario
    local passed
    passed=$(grep -c '^PASS' "$AD_OUT/results.txt" || true)
    ad_say "results: $AD_OUT/results.txt ($passed passed, $AD_FAILURES failed); Playwright: $AD_OUT/playwright.log, $AD_OUT/report"
    [ "$AD_FAILURES" -eq 0 ]
}

cmd_down() {
    if [ -f "$AD_INSTALL/docker-compose.yml" ]; then
        ad_compose down -v --remove-orphans || true
    fi
    # The compose file needs the password only to start the DC, not to remove it.
    AD_ADMIN_PASSWORD=${AD_ADMIN_PASSWORD:-unused} ad_dc_compose down -v --remove-orphans || true
    rm -rf "$AD_WORK"
    ad_say "down: both projects, their volumes and $AD_WORK removed"
}

cmd_status() {
    docker ps --filter name=ansilume-ad --format '{{.Names}}\t{{.Status}}'
    ad_say "work directory: $AD_WORK; installation: $AD_BASE"
}

case "${1:-}" in
    up) cmd_up ;;
    seed) cmd_seed ;;
    scenario) cmd_scenario ;;
    down) cmd_down ;;
    status) cmd_status ;;
    all)
        cmd_down
        cmd_up
        cmd_scenario
        ;;
    *)
        sed -n '2,/^set -euo/p' "$0" | sed '$d'
        exit 2
        ;;
esac

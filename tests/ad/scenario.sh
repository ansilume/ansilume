#!/bin/bash
# The scenario of the AD test bed: sourced by tests/ad/run.sh scenario, after
# run.sh up made a fresh installation and seeded the directory. Each check
# writes one line of $AD_OUT/results.txt; the Playwright phases are the tests
# of tests/ad/specs, picked by their [TAG].

G_BASE='OU=Groups,OU=Departments,DC=ad,DC=ansilume,DC=test'

roles_of() {
    ad_sql "select coalesce(group_concat(a.item_name order by a.item_name), '-') from auth_assignment a join user u on u.id = a.user_id where u.username = '$1'"
}

admin_token() { cat "$AD_OUT/state/aadmin.token"; }

api() {
    local method=$1 path=$2
    shift 2
    curl -s -X "$method" -H "Authorization: Bearer $(admin_token)" -H 'Accept: application/json' \
        -H 'Content-Type: application/json' "$@" "$AD_BASE$path" || true
}

api_code() {
    local method=$1 path=$2 token=$3
    shift 3
    curl -s -o /dev/null -w '%{http_code}' -X "$method" -H "Authorization: Bearer $token" \
        -H 'Accept: application/json' -H 'Content-Type: application/json' "$@" "$AD_BASE$path" || true
}

bad_pwd_count() {
    local out
    out=$(docker exec "$AD_DC" ldbsearch -H /var/lib/samba/private/sam.ldb "(sAMAccountName=$1)" badPwdCount 2>/dev/null || true)
    out=$(sed -n 's/^badPwdCount: //p' <<< "$out")
    printf '%s\n' "${out%%$'\n'*}"
}

# Seconds (whole) a command took, then its exit code and the last line of its output.
timed() {
    local start rc=0 out
    start=$(date +%s)
    out=$("$@" 2>&1) || rc=$?
    printf 'rc=%s secs=%s %s' "$rc" "$(($(date +%s) - start))" "$(tail -n 2 <<< "$out" | tr '\n' ' ')"
}

step_checklist() {
    ad_say "1. the checklist of docs/ldap.md"
    ad_check CHECK "the app container has the ldap extension" "ldap" "$(ad_compose exec -T app php -m || true)"
    local out rc=0
    out=$(ad_yii ldap/test-connection 2>&1) || rc=$?
    ad_check CHECK "ldap/test-connection exits 0" "rc=0" "rc=$rc"
    ad_check CHECK "Service bind: OK" "Service bind:     OK" "$out"
    ad_check CHECK "Base DN search: OK" "Base DN search:   OK" "$out"
    ad_check CHECK "CA file: the mounted CA" "CA file:          /etc/ssl/ldap/corp-ca.pem" "$out"
    ad_check CHECK "no Warning line" "warnings=0" "warnings=$(grep -c 'Warning:' <<< "$out" || true)"
    ad_check CHECK "test-user aadmin: admin" "Mapped roles: admin" "$(ad_yii ldap/test-user aadmin 2>&1 || true)"
    ad_check CHECK "test-user nops (nested): operator" "Mapped roles: operator" "$(ad_yii ldap/test-user nops 2>&1 || true)"
    ad_check CHECK "test-user outsider (outside the base DN): not found" "User not found in directory." "$(ad_yii ldap/test-user outsider 2>&1 || true)"
}

step_first_sign_ins() {
    ad_say "2. first sign-ins from AD groups, roles and RBAC"
    ad_phase P1 "first sign-in of admin, operator, viewer, nested operator, no group; what each reaches"
    ad_phase UI "the pages only LDAP shows: New User of an LDAP account, the directory's roles disabled, Forgot Password's note"
    ad_check API "GET /api/v1/admin/ldap/test as an LDAP admin: no warnings" '"warnings":[]' "$(api GET /api/v1/admin/ldap/test)"
    ad_check API "the same as an LDAP viewer: 403" "403" "$(api_code GET /api/v1/admin/ldap/test "$(cat "$AD_OUT/state/nogroup.token")")"
}

step_sync_unchanged() {
    ad_say "3. ldap/sync of unchanged users"
    ad_check SYNC "dry-run: all unchanged" "updated=0 unchanged=5 disabled=0 re-enabled=0 errors=0" "$(timed ad_yii ldap/sync --dry-run)"
    ad_check SYNC "sync: exit 0, all unchanged" "rc=0" "$(timed ad_yii ldap/sync)"
}

step_offboarding() {
    ad_say "4. AD disables vviewer and moves jdoe from the operators to the admins"
    ad_samba user disable vviewer
    ad_samba group removemembers 'Ansilume Operators' jdoe
    ad_samba group addmembers 'Ansilume Admins' jdoe
    local out
    out=$(ad_yii ldap/sync --dry-run 2>&1 || true)
    ad_check SYNC "dry-run names the disable" "vviewer: disabled in the directory → DISABLE (Account disabled in the directory (userAccountControl).)" "$out"
    ad_check SYNC "dry-run names the role change" "roles +admin -operator" "$out"
    ad_check SYNC "sync: exit 0, one updated, one disabled" "rc=0 secs" "$(timed ad_yii ldap/sync)"
    ad_check SYNC "vviewer has no roles" "[-]" "[$(roles_of vviewer)]"
    ad_phase P2 "vviewer's session, cookie and token end, its sign-in is refused; jdoe is an admin"
    ad_check AUDIT "the refusal names AD's reason" "account disabled (AD data 533)" "$(ad_last_refusal)"
    ad_samba user enable vviewer
    ad_check SYNC "vviewer enabled in AD: sync re-enables it" "re-enabled=1" "$(timed ad_yii ldap/sync)"
    ad_phase P3 "vviewer signs in again, without its old token"
}

step_edge() {
    ad_say "5. names and entries of a customer directory"
    ad_phase EDGE "umlauts, commas, apostrophes, no or shared mail, case and blanks sign in; AD account states, outsiders, computers, UPN and DOMAIN\\user are refused; look-alikes get nothing"
    local reasons
    reasons=$(ad_sql "select metadata from audit_log where action='ldap.login.failed' order by id desc limit 12")
    ad_check AUDIT "must change password" "user must change password (AD data 773)" "$reasons"
    ad_check AUDIT "locked out" "account locked out (AD data 775)" "$reasons"
    ad_check AUDIT "account expired" "account expired (AD data 701)" "$reasons"
    ad_check AUDIT "the look-alike jürgen" "The directory username is taken by another Ansilume account" "$reasons"
    ad_check EDGE "JDOE and ' multi ' made no second account" "1 1" "$(ad_sql "select count(*) from user where username='jdoe'") $(ad_sql "select count(*) from user where username='multi'")"
    ad_check EDGE "dup2 (mail of dup1) and nomail get an address of their own" "dup2@ldap.local nomail@ldap.local" "$(ad_sql "select group_concat(email order by username separator ' ') from user where username in ('dup2','nomail')")"
}

step_rename_and_recreate() {
    ad_say "6. a user renamed in AD, a user deleted and created again"
    local id
    id=$(ad_sql "select id from user where username='multi'")
    id=${id:-"(multi has no account)"}
    ad_samba user rename multi --samaccountname=mia.multi
    ad_check RENAME "dry-run names the new username" "username multi → mia.multi" "$(ad_yii ldap/sync --dry-run 2>&1 || true)"
    ad_check RENAME "sync: exit 0" "rc=0" "$(timed ad_yii ldap/sync)"
    ad_check RENAME "the same account under the new name" "[$id]" "[$(ad_sql "select id from user where username='mia.multi'")]"
    ad_phase RENAMED "mia.multi signs in under the new name, with its roles; multi is refused"

    ad_samba user delete dup1
    ad_samba user create dup1 "$AD_USER_PASSWORD" --userou='OU=Ansilume,OU=Users,OU=Departments' --mail-address=dup1@ad.ansilume.test
    ad_check RECREATE "the new dup1 cannot sign in to the old account" "200" "$(ad_sign_in dup1)"
    ad_check RECREATE "audited as another directory entry" "belongs to another directory entry" "$(ad_last_refusal)"
    ad_check RECREATE "dry-run disables the old account" "dup1: missing in directory → DISABLE (The directory entry of this username has another LDAP UID" "$(ad_yii ldap/sync --dry-run 2>&1 || true)"
    id=$(ad_sql "select id from user where username='dup1'")
    ad_check RECREATE "an admin rebinds it: PUT ldap_uid empty" "200" "$(api_code PUT "/api/v1/users/$id" "$(admin_token)" -d '{"ldap_uid":""}')"
    ad_check RECREATE "then it signs in" "302" "$(ad_sign_in dup1)"
}

step_mass_disable_guard() {
    ad_say "7. a filter that finds nobody: the sync stops before it disables everyone"
    local before
    before=$(ad_sql "select count(*) from user where auth_source='ldap' and status=10")
    ad_check GUARD "sync with LDAP_USER_FILTER that matches nobody: exit 1" "rc=1" "$(timed ad_yii_env 'LDAP_USER_FILTER=(&(objectCategory=person)(sAMAccountName=nobody-%s))' -- ldap/sync)"
    ad_check GUARD "no account disabled" "$before" "$(ad_sql "select count(*) from user where auth_source='ldap' and status=10")"
    ad_check GUARD "audited" "ldap.sync.refused" "$(ad_sql "select action from audit_log order by id desc limit 3")"
}

step_throttle() {
    ad_say "8. one bind per sign-in, throttling below the domain's lockout"
    ad_sign_in jsmith wrong-password-1 >/dev/null
    ad_check THROTTLE "one wrong password costs one bad-password count" "1" "$(bad_pwd_count jsmith)"
    local i
    for i in 2 3 4 5 6 7; do
        ad_sign_in jsmith "wrong-password-$i" >/dev/null
    done
    ad_check THROTTLE "the right password after 7 wrong ones: refused" "200" "$(ad_sign_in jsmith)"
    ad_check THROTTLE "audited as throttled" "user.login.throttled" "$(ad_sql "select action from audit_log order by id desc limit 2")"
    ad_check THROTTLE "the domain counted 5, below its lockout threshold of 10" "5" "$(bad_pwd_count jsmith)"
}

step_settings() {
    ad_say "9. settings a customer can get wrong"
    local out
    out=$(ad_yii_env LDAP_ENCRYPTION=ssl -- ldap/test-connection 2>&1 || true)
    ad_check SETTING "LDAP_ENCRYPTION=ssl: no connection" "LDAP_ENCRYPTION is 'ssl', not none, starttls or ldaps." "$out"
    out=$(ad_yii_env LDAP_VERIFY_PEER=ture -- ldap/test-connection 2>&1 || true)
    ad_check SETTING "LDAP_VERIFY_PEER=ture: no connection" "LDAP_VERIFY_PEER is 'ture'" "$out"
    out=$(ad_yii_env LDAP_TIMEOUT=5s -- ldap/test-connection 2>&1 || true)
    ad_check SETTING "LDAP_TIMEOUT=5s: no connection" "LDAP_TIMEOUT is '5s'" "$out"
    out=$(ad_yii_env LDAP_HOST=ad.ansilume.test -- ldap/test-connection 2>&1 || true)
    ad_check SETTING "a host name the certificate does not name: the hint says so" "the certificate does not name the host" "$out"
    out=$(ad_yii_env LDAP_CA_CERT= -- ldap/test-connection 2>&1 || true)
    ad_check SETTING "no LDAP_CA_CERT: the hint names it" "give the CA that issued it with LDAP_CA_CERT" "$out"
    out=$(ad_yii_env LDAP_BASE_DN=OU=Nope,DC=ad,DC=ansilume,DC=test -- ldap/test-connection 2>&1 || true)
    ad_check SETTING "a base DN that does not exist" "Reading LDAP_BASE_DN failed" "$out"
    out=$(ad_yii_env 'LDAP_ROLE_MAPPING={"Ansilume Admins":"admin"}' -- ldap/test-connection 2>&1 || true)
    ad_check SETTING "a name key: warned" "Map the group's DN instead" "$out"
    out=$(ad_yii_env 'LDAP_ROLE_MAPPING={"a":"admin",}' -- ldap/test-connection 2>&1 || true)
    ad_check SETTING "a mapping with a trailing comma: INVALID" "Role mapping:     INVALID" "$out"
    ad_check SETTING "LDAP_ENCRYPTION=none: the DC refuses the simple bind" "Strong(er) authentication required" "$(ad_yii_env LDAP_ENCRYPTION=none LDAP_PORT=389 -- ldap/test-connection 2>&1 || true)"
    ad_check SETTING "StartTLS on 389 works" "Service bind:     OK" "$(ad_yii_env LDAP_ENCRYPTION=starttls LDAP_PORT=389 -- ldap/test-connection 2>&1 || true)"
    ad_check SETTING "a second DC when the first does not resolve" "Service bind:     OK" "$(ad_yii_env 'LDAP_HOST=dc0.ad.ansilume.test dc1.ad.ansilume.test' -- ldap/test-connection 2>&1 || true)"
}

step_dc_down() {
    ad_say "10. the domain controller stops while users sign in, and comes back"
    docker stop "$AD_DC" >/dev/null
    DC_LIMIT_S=8 ad_phase DCDOWN "DC stopped: AD sign-ins refused in time; local admin and open sessions go on"
    local before
    before=$(ad_sql "select count(*) from user where auth_source='ldap' and status=10")
    ad_check DCDOWN "ldap/sync with the DC stopped: exit 1, stopped" "sync stopped" "$(timed ad_yii ldap/sync)"
    ad_check DCDOWN "no account changed" "$before" "$(ad_sql "select count(*) from user where auth_source='ldap' and status=10")"
    docker start "$AD_DC" >/dev/null
    ad_wait_dc
    ad_phase DCUP "the DC is back: AD users sign in again"

    # A DC that is there but answers nothing (a hung DC, a firewall that drops):
    # docs/ldap.md promises at most LDAP_TIMEOUT (5 s) per operation and DC.
    docker pause "$AD_DC" >/dev/null
    local signin
    signin=$(ad_sign_in aadmin)
    ad_check DCHUNG "one AD sign-in against a DC that answers nothing: at most LDAP_TIMEOUT + 2 s" "ok" "$(awk '{ print ($1 == "200" && $2 <= 7) ? "ok" : "too slow or not refused" }' <<< "$signin") ($signin)"
    ad_check DCHUNG "ldap/sync against it: exit 1 within LDAP_TIMEOUT + 2 s" "ok" "$(timed ad_yii ldap/sync | awk '{ split($2, s, "="); print ($1 == "rc=1" && s[2] <= 7) ? "ok " $0 : "too slow " $0 }')"
    docker unpause "$AD_DC" >/dev/null
    ad_check DCHUNG "after the DC answers again" "302" "$(ad_sign_in aadmin)"
}

step_totp() {
    ad_say "11. TOTP for an AD user"
    ad_phase TOTP "enrol, password then code, a code signs in once"
}

step_filter() {
    ad_say "12. docs/ldap.md 'Who may sign in': the memberOf filter, applied with docker compose up -d"
    cp "$AD_INSTALL/.env" "$AD_WORK/env.before-filter"
    ad_set_env LDAP_USER_FILTER "'(&(objectCategory=person)(objectClass=user)(sAMAccountName=%s)(|(memberOf=CN=Ansilume Admins,$G_BASE)(memberOf=CN=Ansilume Operators,$G_BASE)))'"
    ad_compose up -d --wait --wait-timeout 300 >/dev/null 2>&1
    ad_check NGINX "nginx answers at once after up -d recreated the app" "200" "$(curl -s -o /dev/null -w '%{http_code}' "$AD_BASE/site/login" || true)"
    NESTED=out ad_phase FILTER "nogroup refused, aadmin signs in"
    NESTED=out ad_phase FILTER-NESTED "memberOf: a member through a nested group only is refused"
    ad_set_env LDAP_USER_FILTER "'(&(objectCategory=person)(objectClass=user)(sAMAccountName=%s)(|(memberOf:1.2.840.113556.1.4.1941:=CN=Ansilume Admins,$G_BASE)(memberOf:1.2.840.113556.1.4.1941:=CN=Ansilume Operators,$G_BASE)))'"
    ad_compose up -d --wait --wait-timeout 300 >/dev/null 2>&1
    NESTED=in ad_phase FILTER-NESTED "the in-chain memberOf: the nested member signs in"
    cp "$AD_WORK/env.before-filter" "$AD_INSTALL/.env"
    ad_compose up -d --wait --wait-timeout 300 >/dev/null 2>&1
    ad_wait_web
}

run_scenario() {
    step_checklist
    step_first_sign_ins
    step_sync_unchanged
    step_offboarding
    step_edge
    step_rename_and_recreate
    step_mass_disable_guard
    step_throttle
    step_settings
    step_dc_down
    step_totp
    step_filter
}

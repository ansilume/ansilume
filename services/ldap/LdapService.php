<?php

declare(strict_types=1);

namespace app\services\ldap;

use yii\base\Component;

/**
 * Orchestrates LDAP authentication: locate user → verify password →
 * fetch group membership → resolve Ansilume roles.
 *
 * Returns a neutral {@see LdapAuthResult} with no side effects on the
 * local DB. Local account provisioning lives in {@see LdapUserProvisioner}
 * (Phase 6) so this service is testable without touching ActiveRecord.
 *
 * Failure handling — anything short of a complete successful flow returns
 * null. The reason is exposed via {@see getLastError()} for diagnostics
 * (logged + audited by the LoginForm) but never surfaced to the user, so
 * we do not leak directory state at the login screen.
 *
 * A lookup without a password ({@see lookup()}) tells a user the directory
 * no longer has from a lookup that failed, so that ldap/sync disables only
 * the first.
 */
class LdapService extends Component
{
    /** Why a sign-in or a lookup fails while LDAP is not enabled or its host or base DN is not set. */
    public const NOT_USABLE = 'LDAP is not enabled or not fully configured.';

    /** Why the service bind failed, when the client gives no reason. */
    public const SERVICE_BIND_FAILED = 'Service bind failed.';

    /**
     * Why a lookup finds no user: the user search ran and found no entry. A
     * sign-in answers it for every user search that answers no user.
     */
    public const USER_NOT_FOUND = 'User not found in directory.';

    /**
     * Why a sign-in failed at the user's bind (sprintf: the reason): the
     * reason of Active Directory's sub-code ({@see AdBindRefusal}), else
     * {@see INVALID_CREDENTIALS}.
     */
    public const USER_BIND_FAILED = 'User bind failed (%s).';

    /** The reason of a refused user bind that names none. */
    public const INVALID_CREDENTIALS = 'invalid credentials';

    /**
     * Logged (category `ldap`, level warning) when a sign-in fails because
     * the service account could not bind (sprintf: the reason): the
     * directory cannot be reached, a setting cannot be used, or the service
     * account's password is wrong. The sign-in form says
     * `Incorrect username or password.` to everyone, as a message of its own
     * would tell the names of the local accounts (which never ask the
     * directory) during the outage; this line and ldap.login.failed tell the
     * operator. Every such sign-in also binds the service account once: with
     * a wrong LDAP_BIND_PASSWORD, Active Directory's lockout counts them.
     */
    public const SIGN_IN_SERVICE_BIND_FAILED = 'LDAP sign-in failed before the user was looked up: %s';

    /**
     * The user search found a computer account ({@see LdapEntry::isComputer()}):
     * a sign-in is refused before any bind, and a lookup answers it as no user.
     */
    public const COMPUTER_ACCOUNT = 'Directory entry is a computer account, not a person.';

    /** The user's bind of the last authenticate() succeeded ({@see getLastUserBind()}). */
    public const USER_BIND_ACCEPTED = 'accepted';

    /**
     * The directory judged the password of the last authenticate() and
     * refused the bind: Active Directory counts it toward the account's
     * lockout (badPwdCount).
     */
    public const USER_BIND_REFUSED = 'refused';

    /** The user's bind of the last authenticate() got no verdict (no answer, a lost connection). */
    public const USER_BIND_NO_VERDICT = 'no_verdict';

    /**
     * Why a sign-in was refused after the user search and before the bind:
     * the directory account's throttle ({@see authenticate()}'s $mayBindAs)
     * is used up, whatever name the user typed. The login form audits it as
     * user.login.throttled.
     */
    public const ACCOUNT_THROTTLED = 'The sign-ins of the directory account are throttled.';

    /** A sign-in with an empty username or password, refused before any connection is opened. */
    public const EMPTY_CREDENTIALS = 'Empty credentials.';

    /**
     * Either an instance of {@see LdapClientInterface}, a Yii2 config
     * array (`['class' => SomeClient::class, ...]`), or null to fall
     * back to {@see PhpLdapClient}.
     *
     * Tests inject a {@see FakeLdapClient} here.
     *
     * @var LdapClientInterface|array<string, mixed>|null
     */
    public $client;

    private ?LdapClientInterface $resolvedClient = null;

    private ?LdapConfig $resolvedConfig = null;

    private ?string $lastError = null;

    /** @var self::USER_BIND_*|null what the user's bind of the last authenticate() gave; null: none was sent */
    private ?string $lastUserBind = null;

    public function init(): void
    {
        parent::init();
        // Resolve config eagerly so isEnabled() / config() never depend on
        // first authentication call having happened. Client stays lazy —
        // PhpLdapClient throws if the ldap extension is missing, which
        // would crash the bootstrap when LDAP is disabled.
        $params = \Yii::$app->params['ldap'] ?? [];
        if (!is_array($params)) {
            $params = [];
        }
        $this->resolvedConfig = LdapConfig::fromArray($params);
    }

    public function getConfig(): LdapConfig
    {
        if ($this->resolvedConfig === null) {
            $this->init();
        }
        /** @var LdapConfig $cfg PHPStan: init() always sets it. */
        $cfg = $this->resolvedConfig;
        return $cfg;
    }

    public function isEnabled(): bool
    {
        return $this->getConfig()->enabled;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * What the user's bind of the last {@see authenticate()} gave:
     * USER_BIND_ACCEPTED, USER_BIND_REFUSED (the directory judged the
     * password, and Active Directory counts it toward the lockout),
     * USER_BIND_NO_VERDICT, or null when no bind with the user's password
     * was sent (no such user, a failed service bind, a refused setting).
     * POST /api/v1/admin/ldap/test records it in ldap.test.performed.
     *
     * @return self::USER_BIND_*|null
     */
    public function getLastUserBind(): ?string
    {
        return $this->lastUserBind;
    }

    /**
     * Why a sign-in is refused before the directory is asked, or null: LDAP
     * is not usable, a transport or account setting cannot be used
     * ({@see LdapConfig::$settingsError}), the role mapping is invalid (it
     * refuses every sign-in: up to 2.18.0 it became an empty one, which
     * revoked every mapped role),
     * or a credential is empty (also refused by the client; refused here,
     * no connection is opened).
     */
    private static function refusalBeforeBind(LdapConfig $config, bool $emptyCredentials): ?string
    {
        if (!$config->isUsable()) {
            return self::NOT_USABLE;
        }
        $problem = $config->blockingProblem();
        if ($problem !== null) {
            return $problem;
        }
        return $emptyCredentials ? self::EMPTY_CREDENTIALS : null;
    }

    /**
     * Run the full authentication flow against the directory.
     *
     * Returns null when LDAP is disabled, the user does not exist, the
     * password is wrong, or any directory operation fails. Inspect
     * {@see getLastError()} for diagnostic detail (NEVER show to the
     * end user — see class docblock).
     *
     * $mayBindAs, when given, is asked with the found entry's UID (its DN
     * when it has none) before the user's bind; false refuses the sign-in
     * with ACCOUNT_THROTTLED and no bind, so that every name of one account
     * (sAMAccountName, user principal name) counts against one throttle.
     *
     * @param (\Closure(string): bool)|null $mayBindAs
     */
    public function authenticate(string $username, #[\SensitiveParameter] string $password, ?\Closure $mayBindAs = null): ?LdapAuthResult
    {
        $this->lastError = null;
        $this->lastUserBind = null;

        $config = $this->getConfig();
        $refusal = self::refusalBeforeBind($config, $username === '' || $password === '');
        if ($refusal !== null) {
            $this->lastError = $refusal;
            return null;
        }

        $client = $this->getClient();
        if (!$client->bindServiceAccount()) {
            $this->lastError = $client->getLastError() ?? self::SERVICE_BIND_FAILED;
            \Yii::warning(sprintf(self::SIGN_IN_SERVICE_BIND_FAILED, $this->lastError), 'ldap');
            return null;
        }

        $entry = $this->personToBind($client, $username, $config, $mayBindAs);
        if ($entry === null) {
            return null;
        }

        if (!$client->bindAsUser($entry->dn, $password)) {
            $this->lastError = $this->bindRefusal($client->getLastError());
            $this->lastUserBind = $this->userBindOf($client->getLastError());
            return null;
        }
        $this->lastUserBind = self::USER_BIND_ACCEPTED;
        // Active Directory refuses the bind of a disabled or expired account
        // (533, 701); a directory that accepts it does not sign it in either.
        $state = AdAccountState::refusalOf($entry, time());
        if ($state !== null) {
            $this->lastError = $state;
            return null;
        }

        // Re-bind as service account so the upcoming group lookup uses
        // the privileged identity. The user's bind already proved they
        // know the password — we don't need it any more.
        // @phpstan-ignore-next-line booleanNot.alwaysFalse — bindAsUser() above clears serviceBound
        if ($client->bindServiceAccount() !== true) {
            $this->lastError = 'Re-bind as service account failed: '
                . ($client->getLastError() ?? 'unknown');
            return null;
        }

        // A group search that fails refuses the sign-in, as it fails a lookup:
        // up to 2.18.0 it counted as no group, and the sign-in revoked every
        // mapped role of the user (an admin signed in without admin).
        $groups = $this->groupsOf($client, $entry);
        return $groups === null ? null : $this->buildResult($entry, $groups, $username, $config);
    }

    /**
     * The groups of $entry, or null with the group search's error in
     * lastError: a search that failed says nothing about the user's groups.
     *
     * @return list<LdapGroup>|null
     */
    private function groupsOf(LdapClientInterface $client, LdapEntry $entry): ?array
    {
        $groups = $client->findUserGroupEntries($entry->dn);
        $error = $client->getLastError();
        if ($error !== null) {
            $this->lastError = $error;
            return null;
        }
        return $groups;
    }

    /**
     * The entry of the person $username whose password authenticate() may
     * try, or null with the reason in lastError: {@see findPerson()}, or
     * ACCOUNT_THROTTLED when $mayBindAs refuses the entry's UID.
     *
     * @param (\Closure(string): bool)|null $mayBindAs
     */
    private function personToBind(LdapClientInterface $client, string $username, LdapConfig $config, ?\Closure $mayBindAs): ?LdapEntry
    {
        $entry = $this->findPerson($client, $username);
        if ($entry !== null && $mayBindAs !== null && !$mayBindAs($entry->uid($config->attrUid))) {
            $this->lastError = self::ACCOUNT_THROTTLED;
            return null;
        }
        return $entry;
    }

    /**
     * The entry of the person $username, or null with the reason in
     * lastError. The sign-in form answers every failure alike; the audit
     * entry keeps why: no such user, a search that failed or matched more
     * than one entry (the client's error), or a computer account, whose
     * password is never tried.
     */
    private function findPerson(LdapClientInterface $client, string $username): ?LdapEntry
    {
        $entry = $client->findUser($username);
        if ($entry === null || $entry->isComputer()) {
            $this->lastError = $entry !== null ? self::COMPUTER_ACCOUNT : ($client->getLastError() ?? self::USER_NOT_FOUND);
            return null;
        }
        return $entry;
    }

    /**
     * Look up a user without verifying a password, for ldap/sync and the
     * diagnostics.
     *
     * Only a user search that ran and found no entry answers
     * {@see LdapLookupResult::MISSING}. LDAP that is not usable, a failed
     * service bind, a user search that failed or answered more than one
     * entry, and a failed group search answer a failure with its reason,
     * which {@see getLastError()} gives too: such a lookup says nothing about
     * the user.
     */
    public function lookup(string $username): LdapLookupResult
    {
        $this->lastError = null;
        $config = $this->getConfig();
        if (!$config->isUsable()) {
            return $this->failedLookup(LdapLookupResult::NOT_USABLE, self::NOT_USABLE);
        }
        $problem = $config->blockingProblem();
        if ($problem !== null) {
            return $this->failedLookup(LdapLookupResult::NOT_USABLE, $problem);
        }
        $client = $this->getClient();
        if (!$client->bindServiceAccount()) {
            return $this->failedLookup(LdapLookupResult::BIND_FAILED, $client->getLastError() ?? self::SERVICE_BIND_FAILED);
        }
        $entry = $client->findUser($username);
        if ($entry === null) {
            return $this->noEntry($client->getLastError());
        }
        if ($entry->isComputer()) {
            // No person: ldap/sync disables an account of it as missing,
            // ldap/test-user says why (getLastError()).
            $this->lastError = self::COMPUTER_ACCOUNT;
            return LdapLookupResult::missing();
        }
        $state = AdAccountState::refusalOf($entry, time());
        if ($state !== null) {
            // Disabled or expired in the directory: ldap/sync disables the
            // account with this reason, ldap/test-user says it.
            $this->lastError = $state;
            return LdapLookupResult::disabled($state);
        }
        $groups = $this->groupsOf($client, $entry);
        if ($groups === null) {
            return $this->failedLookup(LdapLookupResult::GROUPS_FAILED, (string)$this->lastError);
        }
        return LdapLookupResult::found($this->buildResult($entry, $groups, $username, $config));
    }

    /**
     * Look up the directory entry of an account for ldap/sync: by the LDAP UID
     * it stores ($uid), so that a user renamed in the directory is found
     * under their new name, else by its username.
     *
     * The UID search ({@see LdapClientInterface::findUserByUid()}) only tells
     * the entry's current username; the entry is then looked up by that name
     * with LDAP_USER_FILTER ({@see lookup()}), so that the filter still
     * decides who may sign in. An entry the UID search does not find (it was
     * deleted, or lies outside LDAP_BASE_DN) is looked up by $username, as up
     * to 2.18.0 every account was: a user renamed in the directory was then
     * not found, and every ldap/sync disabled the account (and deleted its
     * API tokens) until the user signed in again. A UID that names no entry
     * of its own, the DN the account got as its UID ($dn) or a binary UID
     * that is no hexadecimal, is not searched for.
     */
    public function lookupAccount(string $username, string $uid, string $dn): LdapLookupResult
    {
        $this->lastError = null;
        $config = $this->getConfig();
        if (!$this->searchesByUid($config, $uid, $dn)) {
            return $this->lookup($username);
        }
        $client = $this->getClient();
        if (!$client->bindServiceAccount()) {
            return $this->failedLookup(LdapLookupResult::BIND_FAILED, $client->getLastError() ?? self::SERVICE_BIND_FAILED);
        }
        $entry = $client->findUserByUid($uid);
        $searchError = $client->getLastError();
        if ($searchError !== null) {
            return $this->failedLookup(LdapLookupResult::SEARCH_FAILED, $searchError);
        }
        $name = $entry?->first($config->attrUsername);
        return $this->lookup($name !== null && $name !== '' ? $name : $username);
    }

    /**
     * Whether {@see lookupAccount()} searches for the UID $uid of an account
     * whose DN is $dn: LDAP is usable and $uid names an entry of its own.
     */
    private function searchesByUid(LdapConfig $config, string $uid, string $dn): bool
    {
        return $uid !== $dn
            && $config->isUsable()
            && $config->blockingProblem() === null
            && LdapUidFilter::isSearchable($config, $uid);
    }

    /**
     * The user {@see lookup()} finds, or null when the directory has no such
     * user or the lookup failed: {@see getLastError()} says which. Used by
     * `ldap/test-user` and `POST /api/v1/admin/ldap/test`.
     */
    public function lookupByUsername(string $username): ?LdapAuthResult
    {
        return $this->lookup($username)->user;
    }

    /**
     * Translate the groups of a user into Ansilume role names
     * ({@see LdapRoleMapping::rolesFor()}): a mapping key that is a group
     * name matches a group of that name (without case, of every letter), a
     * key that is a DN matches the group of that DN, the one group it names.
     *
     * Falls back to {@see LdapConfig::$defaultRole} when no group matches
     * AND a default is set; otherwise returns an empty list. Every
     * signed-in user holds Ansilume's default role viewer besides, whatever
     * this returns. Without a mapping the roles are managed in Ansilume
     * ({@see LdapConfig::rolesAreManaged()}): the list is what a new account
     * gets.
     *
     * @param list<string> $groups the names of the user's groups
     * @param list<string> $groupDns the DNs of the user's groups
     * @return list<string>
     */
    public function mapGroupsToRoles(array $groups, array $groupDns = []): array
    {
        $config = $this->getConfig();
        return $config->mapping()->rolesFor($groups, $groupDns, $config->defaultRole);
    }

    /**
     * Diagnostic snapshot of LDAP connectivity for `ldap/test-connection`
     * and the admin endpoint: the settings as they are used, the service
     * bind, the read of the search bases ({@see LdapClientInterface::hasReadableSearchBases()}:
     * null when it was not tried), the groups of the mapping's keys
     * ({@see LdapMappedGroups}, after a read of the bases), the first problem, and the warnings of
     * transport settings that expose passwords ({@see LdapSettings::warningsOf()}).
     * Never includes the bind password or any secret.
     *
     * @return array{
     *     enabled: bool,
     *     host: string,
     *     port: int,
     *     uri: string,
     *     encryption: string,
     *     verify_peer: bool,
     *     ca_cert: string,
     *     timeout: int,
     *     base_dn: string,
     *     bind_dn_configured: bool,
     *     service_bind: bool,
     *     base_dn_search: ?bool,
     *     error: ?string,
     *     warnings: list<string>,
     *     group_base_dn: string,
     *     role_mapping: array{groups: int, managed: bool, default_role: string, error: ?string, warnings: list<string>, missing_keys: list<array{key: string, role: string, reason: string}>|null},
     * }
     */
    public function diagnose(): array
    {
        $config = $this->getConfig();
        $bindOk = false;
        $basesOk = null;
        $keys = null;
        if ($config->isUsable()) {
            $client = $this->getClient();
            $bindOk = $client->bindServiceAccount();
            $basesOk = $bindOk ? $client->hasReadableSearchBases() : null;
            $keys = $bindOk && $basesOk ? LdapMappedGroups::check($client, $config) : null;
            $error = $keys !== null ? $config->configProblem() ?? $keys['error'] : $client->getLastError();
            $client->close();
        } else {
            $error = $config->settingsError ?? 'LDAP not enabled or not fully configured.';
        }
        return [
            'enabled' => $config->enabled,
            'host' => $config->host,
            'port' => $config->port,
            'uri' => $config->uri(),
            'encryption' => $config->encryption,
            'verify_peer' => $config->verifyPeer,
            'ca_cert' => $config->caCert,
            'timeout' => $config->timeout,
            'base_dn' => $config->baseDn,
            'bind_dn_configured' => $config->bindDn !== '',
            'service_bind' => $bindOk,
            'base_dn_search' => $basesOk,
            'error' => $error,
            'warnings' => LdapSettings::warningsOf($config),
            'group_base_dn' => $config->groupSearchBase(),
            'role_mapping' => LdapRoleMappingCheck::of($config, \Yii::$app->authManager, $keys['missing'] ?? null),
        ];
    }

    /**
     * Resolve / cache the LdapClient instance. Lazy because PhpLdapClient
     * checks for the ldap extension in its constructor.
     */
    private function getClient(): LdapClientInterface
    {
        if ($this->resolvedClient !== null) {
            return $this->resolvedClient;
        }
        $config = $this->getConfig();
        if ($this->client instanceof LdapClientInterface) {
            $this->resolvedClient = $this->client;
        } elseif (is_array($this->client)) {
            $params = $this->client;
            $class = (string)($params['class'] ?? PhpLdapClient::class);
            unset($params['class']);
            // We pass the resolved config as the first ctor arg so client
            // configs in web.php don't have to repeat the params block.
            /** @var array{class: class-string<LdapClientInterface>} $definition */
            $definition = ['class' => $class] + $params;
            /** @var LdapClientInterface $obj */
            $obj = \Yii::createObject($definition, [$config]);
            $this->resolvedClient = $obj;
        } else {
            $this->resolvedClient = new PhpLdapClient($config);
        }
        return $this->resolvedClient;
    }

    /**
     * Why the user's bind failed, as {@see authenticate()} keeps it: the
     * reason of AD's sub-code, the client's refusal of a NUL byte, a bind
     * that failed before the directory judged the password (with the
     * client's error: no answer, a lost connection), else invalid
     * credentials. Never the directory's text of a judged password.
     */
    private function bindRefusal(?string $clientError): string
    {
        if ($clientError === PhpLdapClient::NUL_BYTE_REFUSED || self::isNoVerdict($clientError)) {
            return (string)$clientError;
        }
        return sprintf(self::USER_BIND_FAILED, AdBindRefusal::isReason($clientError) ? $clientError : self::INVALID_CREDENTIALS);
    }

    /**
     * What a refused user's bind gave: null when the client refused to send
     * it (a NUL byte), USER_BIND_NO_VERDICT when it failed before the
     * directory judged the password, else USER_BIND_REFUSED.
     *
     * @return self::USER_BIND_*|null
     */
    private function userBindOf(?string $clientError): ?string
    {
        if ($clientError === PhpLdapClient::NUL_BYTE_REFUSED) {
            return null;
        }
        return self::isNoVerdict($clientError) ? self::USER_BIND_NO_VERDICT : self::USER_BIND_REFUSED;
    }

    /**
     * Whether the user's bind failed before the directory judged the
     * password ({@see PhpLdapClient::USER_BIND_NO_VERDICT}): a lost
     * connection or a timeout is no wrong password.
     */
    private static function isNoVerdict(?string $clientError): bool
    {
        $prefix = strstr(PhpLdapClient::USER_BIND_NO_VERDICT, '%s', true);
        return $clientError !== null && is_string($prefix) && str_starts_with($clientError, $prefix);
    }

    /**
     * The answer of a user search that answered no entry: the user is
     * missing when the client reports no error, the search failed when it
     * does.
     */
    private function noEntry(?string $searchError): LdapLookupResult
    {
        if ($searchError !== null) {
            return $this->failedLookup(LdapLookupResult::SEARCH_FAILED, $searchError);
        }
        $this->lastError = self::USER_NOT_FOUND;
        return LdapLookupResult::missing();
    }

    /**
     * @param LdapLookupResult::NOT_USABLE|LdapLookupResult::BIND_FAILED|LdapLookupResult::SEARCH_FAILED|LdapLookupResult::GROUPS_FAILED $outcome
     */
    private function failedLookup(string $outcome, string $error): LdapLookupResult
    {
        $this->lastError = $error;
        return LdapLookupResult::failed($outcome, $error);
    }

    /**
     * The directory entry of a user, with the roles their groups map to.
     *
     * @param list<LdapGroup> $groups
     */
    private function buildResult(LdapEntry $entry, array $groups, string $username, LdapConfig $config): LdapAuthResult
    {
        $names = [];
        $dns = [];
        foreach ($groups as $group) {
            if ($group->name !== '') {
                $names[] = $group->name;
            }
            $dns[] = $group->dn;
        }
        return new LdapAuthResult(
            dn: $entry->dn,
            uid: $entry->uid($config->attrUid),
            username: $entry->first($config->attrUsername) ?? $username,
            email: $entry->first($config->attrEmail) ?? '',
            displayName: $entry->first($config->attrDisplayName) ?? '',
            groups: $names,
            roles: $this->mapGroupsToRoles($names, $dns),
            groupDns: $dns,
            rolesManaged: $config->rolesAreManaged(),
            inMappedGroup: $config->mapping()->rolesFor($names, $dns, '') !== [],
        );
    }
}

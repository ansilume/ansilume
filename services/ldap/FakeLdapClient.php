<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * In-memory LDAP client for tests and the local dev environment.
 *
 * Holds a fixed set of users + group memberships keyed by username.
 * No network access, no external server required. Tests configure the
 * directory by calling addUser() / addGroupMembership() before the
 * code under test runs.
 *
 * Behaviour parity with PhpLdapClient is intentional: same return
 * types, same null-on-not-found semantics, same "wrong password
 * returns false (not exception)" contract, and the same last error after
 * a search that fails ({@see failSearch()}, {@see failGroupSearch()}).
 */
class FakeLdapClient implements LdapClientInterface
{
    /** The last error of a service bind that {@see failServiceBind()} makes fail. */
    public const SERVICE_BIND_FAILURE = 'Simulated service bind failure.';

    /** The last error of a user search that {@see failSearch()} makes fail. */
    public const SEARCH_FAILURE = 'Simulated user search failure.';

    /** The last error of a group search that {@see failGroupSearch()} makes fail. */
    public const GROUP_SEARCH_FAILURE = 'Simulated group search failure.';

    private LdapConfig $config;

    /** @var array<string, array{dn: string, password: string, attributes: array<string, list<string>>}> */
    private array $users = [];

    /** @var array<string, list<LdapGroup>> Map of user DN → their groups. */
    private array $groupMemberships = [];

    private bool $serviceBound = false;

    private bool $serviceBindShouldFail = false;

    private bool $searchShouldFail = false;

    private bool $groupSearchShouldFail = false;

    /** Why reading the search bases fails ({@see setSearchBaseFailure()}), or null. */
    private ?string $searchBaseError = null;

    /** Why looking up the group of a mapping key fails ({@see setGroupKeyFailure()}), or null. */
    private ?string $groupKeyError = null;

    /** @var array<string, string> Map of user DN → the reason their bind is refused ({@see refuseBind()}). */
    private array $bindRefusals = [];

    /** How many user binds were asked for ({@see bindAsUser()}): one per sign-in. */
    public int $userBinds = 0;

    /** How many user searches were asked for ({@see findUser()}). */
    public int $userSearches = 0;

    private ?string $lastError = null;

    public function __construct(LdapConfig $config)
    {
        $this->config = $config;
    }

    public function getConfig(): LdapConfig
    {
        return $this->config;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Register a user in the fake directory.
     *
     * @param array<string, list<string>|string> $attributes Extra attributes;
     *   single strings are wrapped into a one-element list. The configured
     *   username/email/displayName/uid attributes should be supplied here.
     */
    public function addUser(
        string $username,
        string $dn,
        #[\SensitiveParameter] string $password,
        array $attributes = []
    ): void {
        $normalised = [];
        foreach ($attributes as $name => $value) {
            $key = strtolower((string)$name);
            $normalised[$key] = is_array($value) ? array_values(array_map('strval', $value)) : [(string)$value];
        }
        $this->users[strtolower($username)] = [
            'dn' => $dn,
            'password' => $password,
            'attributes' => $normalised,
        ];
    }

    /**
     * Register that the given user DN is a member of the given group, whose
     * DN is $groupDn, or `cn=<name>,<base DN>` when none is given.
     */
    public function addGroupMembership(string $userDn, string $groupName, ?string $groupDn = null): void
    {
        $this->groupMemberships[$userDn] ??= [];
        $this->groupMemberships[$userDn][] = new LdapGroup(
            $groupDn ?? 'cn=' . addcslashes($groupName, ',+"\\<>;=') . ',' . $this->config->groupSearchBase(),
            $groupName,
        );
    }

    /**
     * Remove a user (simulates an admin deleting them in the directory).
     */
    public function removeUser(string $username): void
    {
        unset($this->users[strtolower($username)]);
    }

    /**
     * Force the next service-account bind to fail. Used by tests to
     * exercise connection-error handling.
     */
    public function failServiceBind(bool $fail = true): void
    {
        $this->serviceBindShouldFail = $fail;
    }

    /**
     * Make every user search fail after a successful service bind, as a
     * directory does that cannot answer it. Used by tests to tell a failed
     * search from a user the directory does not have.
     */
    public function failSearch(bool $fail = true): void
    {
        $this->searchShouldFail = $fail;
    }

    /**
     * Make every group search fail after a successful service bind. Used by
     * tests to tell a failed group search from a user in no group.
     */
    public function failGroupSearch(bool $fail = true): void
    {
        $this->groupSearchShouldFail = $fail;
    }

    /**
     * Refuse every bind of the user $username, whatever the password, with
     * $reason as the last error, as Active Directory refuses a disabled,
     * locked or expired account ({@see AdBindRefusal}).
     */
    public function refuseBind(string $username, string $reason): void
    {
        $dn = $this->users[strtolower($username)]['dn'] ?? null;
        if ($dn !== null) {
            $this->bindRefusals[$dn] = $reason;
        }
    }

    /**
     * Make reading the search bases fail with $reason
     * ({@see hasReadableSearchBases()}), as a base DN that does not exist or an
     * anonymous bind of Active Directory does; null makes it succeed.
     */
    public function setSearchBaseFailure(?string $reason): void
    {
        $this->searchBaseError = $reason;
    }

    /**
     * Make looking up the group of a mapping key fail with $reason
     * ({@see hasGroupOfKey()}); null makes it succeed.
     */
    public function setGroupKeyFailure(?string $reason): void
    {
        $this->groupKeyError = $reason;
    }

    /**
     * Whether the group of a membership ({@see addGroupMembership()}) is the
     * one $key names: a DN key by its DN, a name key by its name.
     */
    public function hasGroupOfKey(string $key): ?bool
    {
        $this->lastError = null;
        if (!$this->serviceBound && !$this->bindServiceAccount()) {
            return null;
        }
        if ($this->groupKeyError !== null) {
            $this->lastError = $this->groupKeyError;
            return null;
        }
        $groups = [];
        foreach ($this->groupMemberships as $memberships) {
            foreach ($memberships as $group) {
                $groups['dn' . "\0" . (string)LdapDistinguishedName::canonical($group->dn)] = true;
                $groups['name' . "\0" . LdapDistinguishedName::fold($group->name)] = true;
            }
        }
        $dn = LdapDistinguishedName::canonical($key);
        return isset($groups[$dn !== null ? 'dn' . "\0" . $dn : 'name' . "\0" . LdapDistinguishedName::fold($key)]);
    }

    public function hasReadableSearchBases(): bool
    {
        $this->lastError = null;
        if (!$this->serviceBound && !$this->bindServiceAccount()) {
            return false;
        }
        $this->lastError = $this->searchBaseError;
        return $this->searchBaseError === null;
    }

    public function bindServiceAccount(): bool
    {
        if (!$this->config->isUsable()) {
            $this->lastError = 'LDAP not configured (host or base DN missing).';
            return false;
        }
        // As PhpLdapClient opens no connection while a setting cannot be used.
        if ($this->config->settingsError !== null) {
            $this->lastError = $this->config->settingsError;
            $this->serviceBound = false;
            return false;
        }
        if ($this->serviceBindShouldFail) {
            $this->lastError = self::SERVICE_BIND_FAILURE;
            $this->serviceBound = false;
            return false;
        }
        $this->serviceBound = true;
        $this->lastError = null;
        return true;
    }

    public function findUser(string $username): ?LdapEntry
    {
        $this->userSearches++;
        $this->lastError = null;
        if (!$this->serviceBound && !$this->bindServiceAccount()) {
            return null;
        }
        if ($this->searchShouldFail) {
            $this->lastError = self::SEARCH_FAILURE;
            return null;
        }
        $key = strtolower($username);
        if (!isset($this->users[$key])) {
            return null;
        }
        $row = $this->users[$key];
        return new LdapEntry($row['dn'], $row['attributes']);
    }

    /**
     * The user whose configured UID attribute is $uid, as
     * {@see PhpLdapClient::findUserByUid()} finds them.
     */
    public function findUserByUid(string $uid): ?LdapEntry
    {
        $this->lastError = null;
        if (!$this->serviceBound && !$this->bindServiceAccount()) {
            return null;
        }
        if ($this->searchShouldFail) {
            $this->lastError = self::SEARCH_FAILURE;
            return null;
        }
        foreach ($this->users as $row) {
            if (($row['attributes'][strtolower($this->config->attrUid)][0] ?? null) === $uid) {
                return new LdapEntry($row['dn'], $row['attributes']);
            }
        }
        return null;
    }

    public function bindAsUser(string $dn, #[\SensitiveParameter] string $password): bool
    {
        $this->userBinds++;
        if ($password === '' || $dn === '') {
            $this->lastError = 'Empty DN or password rejected.';
            return false;
        }
        if (isset($this->bindRefusals[$dn])) {
            $this->lastError = $this->bindRefusals[$dn];
            return false;
        }
        foreach ($this->users as $row) {
            if ($row['dn'] === $dn) {
                if (hash_equals($row['password'], $password)) {
                    $this->serviceBound = false;
                    $this->lastError = null;
                    return true;
                }
                $this->lastError = 'Invalid credentials.';
                return false;
            }
        }
        $this->lastError = 'No such DN.';
        return false;
    }

    public function findUserGroups(string $userDn): array
    {
        $names = [];
        foreach ($this->findUserGroupEntries($userDn) as $group) {
            if ($group->name !== '') {
                $names[] = $group->name;
            }
        }
        return $names;
    }

    public function findUserGroupEntries(string $userDn): array
    {
        $this->lastError = null;
        if (!$this->serviceBound && !$this->bindServiceAccount()) {
            return [];
        }
        if ($this->groupSearchShouldFail) {
            $this->lastError = self::GROUP_SEARCH_FAILURE;
            return [];
        }
        return $this->groupMemberships[$userDn] ?? [];
    }

    public function close(): void
    {
        $this->serviceBound = false;
    }
}

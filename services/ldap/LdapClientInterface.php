<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Contract for an LDAP/AD client.
 *
 * Two implementations exist:
 *  - {@see PhpLdapClient}  — production, wraps PHP's ldap_* functions.
 *  - {@see FakeLdapClient} — used by unit/integration tests so a real
 *    directory is never required in CI.
 *
 * Authentication failures (wrong password, no such user) are NOT exceptions.
 * They are signalled via the boolean / null return values so callers can
 * report a generic "invalid credentials" message without leaking timing or
 * directory existence information. Truly broken states (PHP ldap extension
 * missing, malformed config) throw {@see LdapException}.
 *
 * {@see findUser()} and {@see findUserGroups()} clear the last error when
 * they start and set it when the directory cannot answer, so that a caller
 * tells "the directory has no such user" (or "no such group membership")
 * from "the directory could not be read": ldap/sync disables an account only
 * for the first.
 */
interface LdapClientInterface
{
    /**
     * Open the connection (if not already open) and bind as the configured
     * service account. Returns true on success. On failure, the last error
     * is available via {@see getLastError()}.
     */
    public function bindServiceAccount(): bool;

    /**
     * Look up a user by the username submitted at login. Returns the entry,
     * or null.
     *
     * A null with no last error ({@see getLastError()} answers null) means
     * that the search ran and no entry matches the configured filter. When
     * the search cannot run (the service bind or the search fails) or
     * matches more than one entry, the result is null too, and the last
     * error says why: such a null says nothing about the user.
     *
     * Must be called after {@see bindServiceAccount()}.
     */
    public function findUser(string $username): ?LdapEntry;

    /**
     * Look up the entry whose LDAP_ATTR_UID is $uid (as Ansilume stores it:
     * a binary attribute as the hexadecimal of its bytes) under the base DN,
     * whatever LDAP_USER_FILTER says, for its current username
     * ({@see LdapService::lookupAccount()}). Returns the entry with the
     * username and UID attributes, or null.
     *
     * A null with no last error means that the search ran and found no
     * entry, or that $uid cannot be searched for ({@see LdapUidFilter}); a
     * null with a last error, that the search failed or matched more than one
     * entry. Must be called after {@see bindServiceAccount()}.
     */
    public function findUserByUid(string $uid): ?LdapEntry;

    /**
     * Whether the service account reads the search bases: LDAP_BASE_DN, and
     * LDAP_GROUP_BASE_DN when it is set. False with the reason in the last
     * error: a base that does not exist, a bind that may not read it, or a
     * failed service bind. Used by the diagnostics
     * ({@see LdapService::diagnose()}).
     */
    public function hasReadableSearchBases(): bool;

    /**
     * Whether the directory has the group that the key $key of
     * LDAP_ROLE_MAPPING names: a DN key by a read of that entry, a name key
     * by a search of the group search base for an entry whose
     * LDAP_GROUP_NAME_ATTR has that name ({@see LdapGroupKeyRead}). Null
     * with the reason in the last error when the service bind or the lookup
     * failed. Used by the diagnostics ({@see LdapMappedGroups}).
     */
    public function hasGroupOfKey(string $key): ?bool;

    /**
     * Verify a user's password by re-binding as their DN. Returns true only
     * if the directory accepts the credentials.
     */
    public function bindAsUser(string $dn, #[\SensitiveParameter] string $password): bool;

    /**
     * Return the names of the groups {@see findUserGroupEntries()} finds,
     * those that have one (the configured groupNameAttr, typically `cn`).
     *
     * @return list<string>
     */
    public function findUserGroups(string $userDn): array;

    /**
     * Return the groups that the configured group filter finds for the user
     * (identified by their DN) under the group search base
     * ({@see LdapConfig::groupSearchBase()}), each with its DN and name. The
     * default filter `(&(objectClass=group)(member=%s))` finds the groups
     * the user is a direct member of; nested groups only with a filter that
     * resolves them, such as Active Directory's
     * `member:1.2.840.113556.1.4.1941:=%s`. The primary group of an Active
     * Directory account (primaryGroupID, usually Domain Users) is never
     * found: the directory lists it in no `member`.
     *
     * An empty list with no last error ({@see getLastError()} answers null)
     * means that the user is in no group. When the group search cannot run,
     * fails or does not run to the end, the list is empty too, and the last
     * error says why.
     *
     * @return list<LdapGroup>
     */
    public function findUserGroupEntries(string $userDn): array;

    /**
     * Disconnect / unbind. Safe to call multiple times.
     */
    public function close(): void;

    /**
     * Most recent error message from the underlying LDAP layer, or null
     * if no error has occurred. Used for diagnostics, never shown to
     * end users at login (would leak directory state).
     */
    public function getLastError(): ?string;

    /**
     * Configuration this client was built with. Used by the diagnostic
     * endpoint and for sanity-checking before issuing operations.
     */
    public function getConfig(): LdapConfig;
}

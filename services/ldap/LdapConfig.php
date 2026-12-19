<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Immutable LDAP configuration value object.
 *
 * Built from the `params['ldap']` config block (which itself comes from
 * environment variables). Passed into LdapClient implementations and
 * services so they never reach into globals.
 */
final class LdapConfig
{
    public const ENCRYPTION_NONE = 'none';
    public const ENCRYPTION_STARTTLS = 'starttls';
    public const ENCRYPTION_LDAPS = 'ldaps';

    /**
     * The user filter when LDAP_USER_FILTER is not set: people only.
     * `(objectClass=user)` alone matches computer accounts too (their classes
     * are top, person, organizationalPerson, user, computer), whose
     * passwords every local administrator of the machine can read, and
     * `(objectClass=person)` matches them as well; `(objectCategory=person)`
     * does not. Up to 2.18.0 the default was
     * `(&(objectClass=user)(sAMAccountName=%s))`, so a computer account
     * signed in and held the default role viewer.
     */
    public const DEFAULT_USER_FILTER = '(&(objectCategory=person)(objectClass=user)(sAMAccountName=%s))';

    /** The setting of the user filter, as {@see LdapFilterTemplate} names it. */
    public const USER_FILTER_SETTING = 'LDAP_USER_FILTER';

    /** The setting of the group filter, as {@see LdapFilterTemplate} names it. */
    public const GROUP_FILTER_SETTING = 'LDAP_GROUP_FILTER';

    /**
     * LDAP_SYNC_MAX_MISSING_PERCENT when it is not set or no whole number from
     * 0 to 100: ldap/sync stops when it would disable more than this share of
     * the active LDAP accounts because the directory has no entry of them
     * ({@see LdapSyncPlan}).
     */
    public const DEFAULT_SYNC_MAX_MISSING_PERCENT = 20;

    /**
     * LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT when it is not set or no whole
     * number from 0 to 100: ldap/sync stops when it would revoke a role from
     * more than this share of the LDAP accounts that hold it
     * ({@see LdapRoleRemovalGuard}).
     */
    public const DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT = 50;

    /**
     * @param array<string, string> $roleMapping Map of directory group name → Ansilume role name.
     * @param list<string>          $binaryAttributes Attribute names (lowercased) that are returned as binary
     *                                            and must be hex-encoded before use as identifiers.
     * @param string|null           $roleMappingError Why LDAP_ROLE_MAPPING is invalid ({@see LdapRoleMapping}), or null.
     * @param string                $groupBaseDn Where groups are searched (LDAP_GROUP_BASE_DN); '' searches under $baseDn.
     * @param int                   $syncMaxMissingPercent LDAP_SYNC_MAX_MISSING_PERCENT, 0 to 100 ({@see LdapSyncPlan}).
     * @param string                $caCert LDAP_CA_CERT: the PEM file of the CA(s) the directory's certificate is checked
     *                                      against, or '' for libldap's default (the system's CAs, LDAPTLS_CACERT).
     * @param string|null           $settingsError Why a transport or account setting cannot be used ({@see LdapSettings},
     *                                             {@see LdapHosts}), or null: while set, no connection is opened.
     * @param int                   $syncMaxRoleRemovalPercent LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT, 0 to 100
     *                                                         ({@see LdapRoleRemovalGuard}).
     *
     * @SuppressWarnings("PHPMD.ExcessiveParameterList") Immutable DTO; splitting reduces cohesion without benefit.
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly string $host,
        public readonly int $port,
        public readonly string $encryption,
        public readonly bool $verifyPeer,
        public readonly int $timeout,
        public readonly string $baseDn,
        public readonly string $bindDn,
        #[\SensitiveParameter]
        public readonly string $bindPassword,
        public readonly string $userFilter,
        public readonly string $attrUsername,
        public readonly string $attrEmail,
        public readonly string $attrDisplayName,
        public readonly string $attrUid,
        public readonly string $groupFilter,
        public readonly string $groupNameAttr,
        public readonly array $roleMapping,
        public readonly string $defaultRole,
        public readonly bool $autoProvision,
        public readonly array $binaryAttributes = ['objectguid'],
        public readonly ?string $roleMappingError = null,
        public readonly string $groupBaseDn = '',
        public readonly int $syncMaxMissingPercent = self::DEFAULT_SYNC_MAX_MISSING_PERCENT,
        public readonly string $caCert = '',
        public readonly ?string $settingsError = null,
        public readonly int $syncMaxRoleRemovalPercent = self::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT,
    ) {
    }

    /**
     * Build from the params['ldap'] array. Missing keys fall back to safe
     * defaults so a partially-configured params block does not crash.
     *
     * @param array<string, mixed> $params
     */
    public static function fromArray(#[\SensitiveParameter] array $params): self
    {
        // The raw JSON of LDAP_ROLE_MAPPING (config/params.php) or a decoded
        // map: either is checked and trimmed the same way.
        $roleMapping = LdapRoleMapping::of($params['roleMapping'] ?? null);
        // The transport settings as set: a value that is none of those known
        // is an error, never another meaning (LdapSettings).
        $encryption = LdapSettings::encryption($params['encryption'] ?? null);
        $verifyPeer = LdapSettings::verifyPeer($params['verifyPeer'] ?? null);
        $timeout = LdapSettings::timeout($params['timeout'] ?? null);
        $host = trim((string)($params['host'] ?? ''));
        $port = (int)($params['port'] ?? 389);
        $bindDn = (string)($params['bindDn'] ?? '');
        $password = LdapSettings::bindPassword($bindDn, (string)($params['bindPassword'] ?? ''), (string)($params['bindPasswordFile'] ?? ''));
        $settingsError = $encryption['error'] ?? $verifyPeer['error'] ?? $timeout['error']
            ?? LdapHosts::of($host, $encryption['value'], $port)['error'] ?? $password['error'];
        return new self(
            enabled: (bool)($params['enabled'] ?? false),
            host: $host,
            port: $port,
            encryption: $encryption['value'],
            verifyPeer: $verifyPeer['value'],
            timeout: $timeout['value'],
            baseDn: (string)($params['baseDn'] ?? ''),
            bindDn: $bindDn,
            bindPassword: $password['value'],
            userFilter: (string)($params['userFilter'] ?? self::DEFAULT_USER_FILTER),
            attrUsername: (string)($params['attrUsername'] ?? 'sAMAccountName'),
            attrEmail: (string)($params['attrEmail'] ?? 'mail'),
            attrDisplayName: (string)($params['attrDisplayName'] ?? 'displayName'),
            attrUid: (string)($params['attrUid'] ?? 'objectGUID'),
            groupFilter: (string)($params['groupFilter'] ?? '(&(objectClass=group)(member=%s))'),
            groupNameAttr: (string)($params['groupNameAttr'] ?? 'cn'),
            roleMapping: $roleMapping->map,
            defaultRole: trim((string)($params['defaultRole'] ?? '')),
            autoProvision: (bool)($params['autoProvision'] ?? true),
            roleMappingError: $roleMapping->error,
            groupBaseDn: trim((string)($params['groupBaseDn'] ?? '')),
            syncMaxMissingPercent: self::percentOf($params['syncMaxMissingPercent'] ?? null),
            caCert: trim((string)($params['caCert'] ?? '')),
            settingsError: $settingsError,
            syncMaxRoleRemovalPercent: self::percentOf(
                $params['syncMaxRoleRemovalPercent'] ?? null,
                self::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT,
            ),
        );
    }

    /**
     * A percentage setting of ldap/sync (LDAP_SYNC_MAX_MISSING_PERCENT,
     * LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT) as a whole number from 0 to 100,
     * or $default for any other value (unset, empty, a fraction, a word).
     */
    private static function percentOf(mixed $value, int $default = self::DEFAULT_SYNC_MAX_MISSING_PERCENT): int
    {
        $text = is_int($value) ? (string)$value : (is_string($value) ? trim($value) : '');
        if (preg_match('/^\d{1,3}$/', $text) !== 1 || (int)$text > 100) {
            return $default;
        }
        return (int)$text;
    }

    /**
     * The URIs ldap_connect() takes, e.g. `ldaps://dc1.example.com:636
     * ldaps://dc2.example.com:636` ({@see LdapHosts}); '' while LDAP_HOST
     * cannot be used.
     */
    public function uri(): string
    {
        return LdapHosts::of($this->host, $this->encryption, $this->port)['uri'];
    }

    /**
     * True when integration is configured well enough to attempt a bind.
     * Used by the master switch + diagnostics endpoint to avoid surprising
     * "connect to empty host" errors.
     */
    public function isUsable(): bool
    {
        return $this->enabled && $this->host !== '' && $this->baseDn !== '';
    }

    /**
     * Where groups are searched: LDAP_GROUP_BASE_DN, or LDAP_BASE_DN when it
     * is not set.
     */
    public function groupSearchBase(): string
    {
        return $this->groupBaseDn !== '' ? $this->groupBaseDn : $this->baseDn;
    }

    /**
     * The role mapping, to match a user's groups with
     * ({@see LdapRoleMapping::rolesFor()}).
     */
    public function mapping(): LdapRoleMapping
    {
        return LdapRoleMapping::of($this->roleMapping);
    }

    /**
     * Whether the directory manages the roles of LDAP users: while
     * LDAP_ROLE_MAPPING maps at least one group, each sign-in and ldap/sync
     * sets them to what the user's groups map to (or LDAP_DEFAULT_ROLE).
     * Without a mapping the roles are managed in Ansilume: a new account
     * gets LDAP_DEFAULT_ROLE, and sign-ins and ldap/sync leave the roles as
     * they are. Up to 2.18.0 an empty mapping revoked every role of an LDAP
     * user at their next sign-in, also those an admin had granted.
     */
    public function rolesAreManaged(): bool
    {
        return $this->roleMapping !== [];
    }

    /**
     * Why LDAP cannot be used as configured, or null: a transport or account
     * setting ({@see $settingsError}), an invalid user or group filter
     * ({@see filterProblem()}), or an invalid LDAP_ROLE_MAPPING.
     * Every LDAP sign-in is refused with it, ldap/sync stops before the
     * first user, and ldap/test-connection and the diagnostics report it.
     */
    public function configProblem(): ?string
    {
        return $this->settingsError ?? $this->filterProblem() ?? $this->roleMappingError;
    }

    /**
     * Why every sign-in and lookup is refused before the directory is
     * asked, or null: a transport or account setting that cannot be used
     * ({@see $settingsError}), or an invalid LDAP_ROLE_MAPPING.
     */
    public function blockingProblem(): ?string
    {
        return $this->settingsError ?? $this->roleMappingError;
    }

    /**
     * Why the user filter or the group filter cannot be used, or null when
     * both can ({@see LdapFilterTemplate::problemOf()}).
     */
    public function filterProblem(): ?string
    {
        return LdapFilterTemplate::problemOf(self::USER_FILTER_SETTING, $this->userFilter)
            ?? LdapFilterTemplate::problemOf(self::GROUP_FILTER_SETTING, $this->groupFilter);
    }
}

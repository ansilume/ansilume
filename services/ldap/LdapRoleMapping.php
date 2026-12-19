<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * LDAP_ROLE_MAPPING: which directory groups give which Ansilume role.
 *
 * A key is a group's name (the value of LDAP_GROUP_NAME_ATTR, `cn` by
 * default) or a group's distinguished name
 * (`CN=Ansilume Admins,OU=Groups,DC=corp,DC=example,DC=com`); a value is a
 * role name. Names and DNs compare without case, of every letter
 * ({@see LdapDistinguishedName}), and keys and values are trimmed.
 *
 * A name is not unique in a directory: Active Directory keeps a `cn`
 * unique only within its OU, so whoever may create a group anywhere under
 * the group search base can make one of a mapped name and give its members
 * that role. A DN names one group: map DNs ({@see nameKeys()} lists the
 * keys that are names, which ldap/test-connection and the diagnostics
 * report).
 *
 * A value that does not parse, a pair without a group or a role name, and
 * two keys that are one group but map to different roles make the mapping
 * invalid ({@see $error}). Up to 2.18.0 such a value became an empty
 * mapping without a word, and the next sign-in or ldap/sync revoked the
 * mapped roles of every LDAP user; now every LDAP sign-in is refused and
 * ldap/sync stops until the value is fixed.
 */
final class LdapRoleMapping
{
    /** Why the mapping cannot be used (sprintf: why). */
    public const INVALID = 'LDAP_ROLE_MAPPING is invalid: %s';

    /** The value is no JSON object (sprintf: the JSON parser's message). */
    public const NOT_AN_OBJECT = 'it is no JSON object of group names and role names (%s); in .env, quote a value with blanks, # or $ in single quotes.';

    /** A key that is empty. */
    public const NO_GROUP = 'a group name is empty.';

    /** A value that is no role name (sprintf: the group). */
    public const NO_ROLE = 'the group "%s" maps to no role name.';

    /** Two keys that name one group, mapped to different roles (sprintf: both keys). */
    public const CONFLICT = 'the keys "%s" and "%s" name one group (names compare without case) but map to different roles.';

    /**
     * @param array<string, string> $map group name or DN => role name, trimmed
     * @param string|null $error why the mapping is invalid ({@see INVALID}), or null
     */
    private function __construct(
        public readonly array $map,
        public readonly ?string $error,
    ) {
    }

    /**
     * The mapping of a setting: the raw value of LDAP_ROLE_MAPPING (a JSON
     * object), a decoded map (tests, the params of an installation), or
     * anything else for none.
     */
    public static function of(mixed $value): self
    {
        if (is_string($value)) {
            return self::parse($value);
        }
        return is_array($value) ? self::fromPairs($value) : new self([], null);
    }

    /**
     * The mapping of the JSON object $raw; an empty value maps nothing.
     */
    public static function parse(string $raw): self
    {
        if (trim($raw) === '') {
            return new self([], null);
        }
        try {
            $decoded = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return self::invalid(sprintf(self::NOT_AN_OBJECT, $e->getMessage()));
        }
        if (!$decoded instanceof \stdClass) {
            return self::invalid(sprintf(self::NOT_AN_OBJECT, 'a JSON ' . get_debug_type($decoded)));
        }
        return self::fromPairs(get_object_vars($decoded));
    }

    /**
     * @param array<mixed> $pairs
     */
    private static function fromPairs(array $pairs): self
    {
        $map = [];
        $seen = [];
        foreach ($pairs as $group => $role) {
            $group = trim((string)$group);
            if ($group === '') {
                return self::invalid(self::NO_GROUP);
            }
            if (!is_string($role) || trim($role) === '') {
                return self::invalid(sprintf(self::NO_ROLE, $group));
            }
            $role = trim($role);
            $key = self::keyOf($group);
            if (isset($seen[$key]) && $map[$seen[$key]] !== $role) {
                return self::invalid(sprintf(self::CONFLICT, (string)$seen[$key], $group));
            }
            $seen[$key] ??= $group;
            $map[$group] = $role;
        }
        return new self($map, null);
    }

    private static function invalid(string $why): self
    {
        return new self([], sprintf(self::INVALID, $why));
    }

    /**
     * How a key compares: a DN by its canonical form, a name folded.
     */
    private static function keyOf(string $group): string
    {
        $dn = LdapDistinguishedName::canonical($group);
        return $dn !== null ? "dn\0" . $dn : "name\0" . LdapDistinguishedName::fold($group);
    }

    /**
     * The roles the groups of a user map to: a name key matches a group's
     * name, a DN key a group's DN; $defaultRole when none matches and it is
     * set.
     *
     * @param list<string> $groupNames
     * @param list<string> $groupDns
     * @return list<string>
     */
    public function rolesFor(array $groupNames, array $groupDns, string $defaultRole): array
    {
        $groups = [];
        foreach ($groupNames as $name) {
            $groups["name\0" . LdapDistinguishedName::fold($name)] = true;
        }
        foreach ($groupDns as $dn) {
            $canonical = LdapDistinguishedName::canonical($dn);
            if ($canonical !== null) {
                $groups["dn\0" . $canonical] = true;
            }
        }
        $matched = [];
        foreach ($this->map as $group => $role) {
            if (isset($groups[self::keyOf((string)$group)])) {
                $matched[$role] = true;
            }
        }
        if ($matched === [] && $defaultRole !== '') {
            $matched[$defaultRole] = true;
        }
        return array_map('strval', array_keys($matched));
    }

    /**
     * The keys that are group names, not DNs: any group of such a name under
     * the group search base gives its role.
     *
     * @return list<string>
     */
    public function nameKeys(): array
    {
        $names = [];
        foreach (array_keys($this->map) as $group) {
            if (LdapDistinguishedName::canonical((string)$group) === null) {
                $names[] = (string)$group;
            }
        }
        return $names;
    }
}

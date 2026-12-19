<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Single directory entry returned by an LDAP search.
 *
 * Attribute names are lowercased so callers can match against the configured
 * attribute names case-insensitively (LDAP is case-insensitive on attribute
 * names but PHP keys are not).
 */
final class LdapEntry
{
    /** sAMAccountType of an Active Directory computer account (SAM_MACHINE_ACCOUNT). */
    public const MACHINE_ACCOUNT_TYPE = '805306369';

    /**
     * @param array<string, list<string>> $attributes Lowercased attribute name → list of string values.
     */
    public function __construct(
        public readonly string $dn,
        public readonly array $attributes,
    ) {
    }

    /**
     * First value for an attribute, or null if absent.
     */
    public function first(string $name): ?string
    {
        $key = strtolower($name);
        return $this->attributes[$key][0] ?? null;
    }

    /**
     * All values for an attribute, or empty list if absent.
     *
     * @return list<string>
     */
    public function all(string $name): array
    {
        $key = strtolower($name);
        return $this->attributes[$key] ?? [];
    }

    /**
     * The value of the UID attribute $attribute as a non-empty string, else
     * the DN: not ideal, but stable enough that a sign-in again resolves the
     * same local account when the directory does not return the configured
     * UID attribute (a rare misconfiguration). Also the key of the entry's
     * sign-in throttle.
     */
    public function uid(string $attribute): string
    {
        $uid = $this->first($attribute);
        return $uid !== null && $uid !== '' ? $uid : $this->dn;
    }

    public function has(string $name): bool
    {
        $key = strtolower($name);
        return isset($this->attributes[$key]);
    }

    /**
     * Whether the entry is an Active Directory computer account: its object
     * classes include `computer` (as those of a managed service account do)
     * or its sAMAccountType is that of a machine account. Such an entry has
     * the classes `user` and `person` too, so a user filter on those finds
     * it; it never signs in to Ansilume.
     */
    public function isComputer(): bool
    {
        $classes = array_map('strtolower', $this->all('objectClass'));
        return in_array('computer', $classes, true)
            || in_array(self::MACHINE_ACCOUNT_TYPE, $this->all('sAMAccountType'), true);
    }
}

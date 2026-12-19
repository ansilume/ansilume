<?php

declare(strict_types=1);

namespace app\services;

use app\models\User;

/**
 * Who an account is: its username, its email address and, for an LDAP
 * account, the DN and the LDAP UID that tie it to its directory entry.
 * user.updated records each that a save changed as {from, to} under
 * `identity` (the Edit User form and PUT /api/v1/users/{id}).
 *
 * Up to 2.18.0 user.updated recorded only the username after the save: a
 * rename, a new email address and an LDAP UID set through the API, which
 * decides which directory person signs in to the account, left no trace of
 * what they had been.
 */
final class UserIdentity
{
    /** The attributes recorded, in this order. */
    public const ATTRIBUTES = ['username', 'email', 'ldap_dn', 'ldap_uid'];

    /**
     * @param array<string, string|null> $values attribute => value, for each of ATTRIBUTES
     */
    private function __construct(private readonly array $values)
    {
    }

    /**
     * $user as it is now (its attributes as set, saved or not).
     */
    public static function of(User $user): self
    {
        $values = [];
        foreach (self::ATTRIBUTES as $attribute) {
            $value = $user->getAttribute($attribute);
            $values[$attribute] = $value === null || $value === '' ? null : (string)$value;
        }
        return new self($values);
    }

    /**
     * What changed since $before, as user.updated records it: `identity`,
     * each changed attribute as {from, to} (an empty value as null); [] when
     * none changed.
     *
     * @return array{identity?: array<string, array{from: string|null, to: string|null}>}
     */
    public function changesSince(self $before): array
    {
        $changed = [];
        foreach (self::ATTRIBUTES as $attribute) {
            if ($before->values[$attribute] !== $this->values[$attribute]) {
                $changed[$attribute] = ['from' => $before->values[$attribute], 'to' => $this->values[$attribute]];
            }
        }
        return $changed === [] ? [] : ['identity' => $changed];
    }
}

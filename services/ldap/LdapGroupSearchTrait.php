<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * What every {@see LdapClientInterface} does alike around its group search:
 * the names of the groups it finds, and the start of the search, which
 * clears the last error and binds the service account unless it is bound.
 *
 * It declares the state the search starts from, which the classes that use
 * it ({@see PhpLdapClient}, {@see FakeLdapClient}) keep up to date: the last
 * error and whether the service account is bound.
 */
trait LdapGroupSearchTrait
{
    private ?string $lastError = null;

    private bool $serviceBound = false;

    /**
     * @return list<LdapGroup>
     */
    abstract public function findUserGroupEntries(string $userDn): array;

    abstract public function bindServiceAccount(): bool;

    /**
     * @return list<string>
     */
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

    /**
     * Clear the last error and bind the service account unless it is bound:
     * whether the group search may go on. When it may not, the last error
     * is the bind's.
     */
    private function startGroupSearch(): bool
    {
        $this->lastError = null;
        return $this->serviceBound || $this->bindServiceAccount();
    }
}

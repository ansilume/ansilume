<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * A group the group search found for a user: its distinguished name, which
 * names one group, and its name (the value of LDAP_GROUP_NAME_ATTR, `cn`
 * by default), which a directory may give to several groups.
 */
final class LdapGroup
{
    public function __construct(
        public readonly string $dn,
        public readonly string $name,
    ) {
    }
}

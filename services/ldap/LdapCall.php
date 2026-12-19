<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Runs an ldap_* call with its warnings kept from the error handler: PHP's
 * ldap extension reports a failure by returning false AND warning, and the
 * error handler would turn the warning into an exception. The `@` operator
 * is banned, so every call of {@see PhpLdapClient}, {@see LdapConnector} and
 * {@see LdapEntryReader} goes through here; the caller still inspects the
 * return value.
 */
final class LdapCall
{
    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function silently(callable $fn)
    {
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }
}

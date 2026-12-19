<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * LDAP_HOST as the list of URIs ldap_connect() takes: one domain controller
 * or several, separated by blanks or commas, each a host name, an IP
 * address (IPv6 in brackets) or an `ldap://` / `ldaps://` URI. libldap tries
 * them in order and takes the first that answers, so a domain controller
 * that is down (a monthly patch reboot) no longer stops every sign-in.
 *
 * An entry without a scheme takes that of LDAP_ENCRYPTION and LDAP_PORT; an
 * URI keeps its port, and its scheme must fit LDAP_ENCRYPTION: `ldaps://`
 * only with ldaps, `ldap://` only with none or starttls, so that no entry
 * goes without the TLS the setting asks for. Up to 2.18.0 the whole value
 * became one URI, and a list, or an URI, failed with `Failed to initialise
 * LDAP connection.`
 */
final class LdapHosts
{
    /** An entry that is no host name, address or LDAP URI (sprintf: the entry). */
    public const ENTRY_INVALID = "LDAP_HOST holds '%s', which is no host name, IP address or ldap:// or ldaps:// URI."
        . ' Separate several domain controllers with blanks or commas. No connection to the directory is opened until it is fixed.';

    /** An URI whose scheme does not fit LDAP_ENCRYPTION (sprintf: the entry, the encryption). */
    public const SCHEME_MISMATCH = "LDAP_HOST holds '%s', whose scheme does not fit LDAP_ENCRYPTION=%s"
        . ' (ldaps:// only with ldaps, ldap:// only with none or starttls). No connection to the directory is opened until it is fixed.';

    /** A host name, an IPv4 address, or an IPv6 address in brackets. */
    private const HOST = '(?:\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9])?)';

    /**
     * The URIs of $host, separated by one blank, or the reason they cannot
     * be built. An empty $host gives no URI and no error (LDAP is then not
     * usable, {@see LdapConfig::isUsable()}).
     *
     * @return array{uri: string, error: ?string}
     */
    public static function of(string $host, string $encryption, int $port): array
    {
        $uris = [];
        foreach (self::entries($host) as $entry) {
            $one = self::uriOf($entry, $encryption, $port);
            if ($one['error'] !== null) {
                return ['uri' => '', 'error' => $one['error']];
            }
            $uris[] = $one['uri'];
        }
        return ['uri' => implode(' ', $uris), 'error' => null];
    }

    /**
     * The entries of LDAP_HOST, split at blanks and commas.
     *
     * @return list<string>
     */
    public static function entries(string $host): array
    {
        return array_values(array_filter(
            preg_split('/[\s,]+/', trim($host)) ?: [],
            static fn (string $entry): bool => $entry !== '',
        ));
    }

    /**
     * The URI of one entry, or why it is refused.
     *
     * @return array{uri: string, error: ?string}
     */
    private static function uriOf(string $entry, string $encryption, int $port): array
    {
        $scheme = $encryption === LdapConfig::ENCRYPTION_LDAPS ? 'ldaps' : 'ldap';
        if (preg_match('/^' . self::HOST . '$/D', $entry) === 1) {
            return ['uri' => $scheme . '://' . $entry . ':' . $port, 'error' => null];
        }
        if (preg_match('#^(ldaps?)://(' . self::HOST . ')(?::(\d{1,5}))?/?$#Di', $entry, $m) !== 1) {
            return ['uri' => '', 'error' => sprintf(self::ENTRY_INVALID, LdapSettings::shown($entry))];
        }
        if (strtolower($m[1]) !== $scheme) {
            return ['uri' => '', 'error' => sprintf(self::SCHEME_MISMATCH, LdapSettings::shown($entry), $encryption)];
        }
        $entryPort = ($m[3] ?? '') !== '' ? (int)$m[3] : $port;
        return ['uri' => $scheme . '://' . $m[2] . ':' . $entryPort, 'error' => null];
    }
}

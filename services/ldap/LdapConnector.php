<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Opens the connection of {@see PhpLdapClient}: the URIs of LDAP_HOST, LDAPv3,
 * no referrals, the TLS settings, the timeouts, StartTLS.
 *
 * Every operation is bounded by LDAP_TIMEOUT: the connect
 * (LDAP_OPT_NETWORK_TIMEOUT), every request that waits for an answer, StartTLS
 * and binds included (LDAP_OPT_TIMEOUT), and the directory's own work on a
 * search (LDAP_OPT_TIMELIMIT). Up to 2.18.0 only the connect was: a domain
 * controller that took the connection and never answered (a hung LSASS, a
 * load balancer whose backend was gone) held every php-fpm worker that
 * signed a directory user in, without end, until the instance answered no
 * request at all, the local admin's sign-in and /health included, and
 * ldap/sync never ended.
 *
 * The TLS settings are set as libldap's defaults right before each
 * ldap_connect(), which builds the TLS context of the connection from them:
 * LDAP_OPT_X_TLS_REQUIRE_CERT from LDAP_VERIFY_PEER, for every connection
 * (up to 2.18.0 `LDAP_VERIFY_PEER=false` set `LDAPTLS_REQCERT=never` in the
 * process's environment, and nothing set it back), and
 * LDAP_OPT_X_TLS_CACERTFILE from LDAP_CA_CERT.
 */
final class LdapConnector
{
    /** ldap_connect() refused the URIs, or could not build their TLS context. */
    public const NOT_INITIALISED = 'Failed to initialise LDAP connection.';

    /**
     * LDAP_CA_CERT names no file the PHP processes may read (sprintf: the
     * path). They run as www-data, so a file of the host's root with mode
     * 0600 or 0640 mounted there cannot be read either: a CA certificate is
     * no secret, and 0644 is its mode.
     */
    public const CA_CERT_UNREADABLE = "LDAP_CA_CERT '%s' cannot be read by the PHP processes: mount the CA file there,"
        . ' readable by every user (chmod 644 on the host: the PHP processes run as www-data, and a CA certificate is no secret)'
        . ' (docs/ldap.md, "TLS and the CA of your directory"). No connection to the directory is opened until it is fixed.';

    /** What fails when the protocol version cannot be set. */
    public const PROTOCOL_FAILED = 'Failed to set LDAPv3';

    /** What fails when the StartTLS request fails. */
    public const STARTTLS_FAILED = 'STARTTLS failed';

    /**
     * A connection ready for a bind, or why there is none.
     *
     * @return array{connection: ?\LDAP\Connection, error: ?string}
     */
    public static function open(LdapConfig $config): array
    {
        if ($config->settingsError !== null) {
            return self::refused($config->settingsError);
        }
        if ($config->caCert !== '' && !is_readable($config->caCert)) {
            return self::refused(sprintf(self::CA_CERT_UNREADABLE, LdapSettings::shown($config->caCert)));
        }
        $uri = $config->uri();
        if ($config->encryption !== LdapConfig::ENCRYPTION_NONE) {
            self::setTlsDefaults($config);
        }
        $conn = $uri !== '' ? LdapCall::silently(static fn () => ldap_connect($uri)) : false;
        if (!($conn instanceof \LDAP\Connection)) {
            return self::refused(self::NOT_INITIALISED);
        }
        $error = self::configure($conn, $config);
        if ($error !== null) {
            LdapCall::silently(static fn () => ldap_unbind($conn));
            return self::refused($error);
        }
        return ['connection' => $conn, 'error' => null];
    }

    /**
     * The text of the last failed operation of $conn ({@see LdapErrorText}),
     * which waited $waited seconds.
     */
    public static function errorOf(\LDAP\Connection $conn, string $context, int $timeout, float $waited = 0.0): string
    {
        $diagnostic = null;
        LdapCall::silently(static function () use ($conn, &$diagnostic): bool {
            return ldap_get_option($conn, LDAP_OPT_DIAGNOSTIC_MESSAGE, $diagnostic);
        });
        return LdapErrorText::of(
            $context,
            (int)LdapCall::silently(static fn () => ldap_errno($conn)),
            (string)LdapCall::silently(static fn () => ldap_error($conn)),
            is_string($diagnostic) ? $diagnostic : null,
            $timeout,
            $waited,
        );
    }

    /**
     * libldap's TLS defaults, which the next ldap_connect() takes.
     */
    private static function setTlsDefaults(LdapConfig $config): void
    {
        $require = $config->verifyPeer ? LDAP_OPT_X_TLS_DEMAND : LDAP_OPT_X_TLS_NEVER;
        LdapCall::silently(static fn () => ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, $require));
        $caCert = $config->caCert;
        if ($caCert !== '') {
            LdapCall::silently(static fn () => ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $caCert));
        }
    }

    /**
     * LDAPv3, no referrals, the timeouts, StartTLS; why one failed, or null.
     */
    private static function configure(\LDAP\Connection $conn, LdapConfig $config): ?string
    {
        $timeout = $config->timeout;
        // LDAPv3 is required for STARTTLS, modern AD, and SASL.
        if (!(bool)LdapCall::silently(static fn () => ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3))) {
            return self::errorOf($conn, self::PROTOCOL_FAILED, $timeout);
        }
        // Referrals on AD cause searches to follow back to root DC, which
        // hangs without auth on those servers. Almost everyone wants this off.
        LdapCall::silently(static fn () => ldap_set_option($conn, LDAP_OPT_REFERRALS, 0));
        LdapCall::silently(static fn () => ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, $timeout));
        LdapCall::silently(static fn () => ldap_set_option($conn, LDAP_OPT_TIMEOUT, $timeout));
        LdapCall::silently(static fn () => ldap_set_option($conn, LDAP_OPT_TIMELIMIT, $timeout));
        if ($config->encryption !== LdapConfig::ENCRYPTION_STARTTLS) {
            return null;
        }
        $start = microtime(true);
        if (!(bool)LdapCall::silently(static fn () => ldap_start_tls($conn))) {
            return self::errorOf($conn, self::STARTTLS_FAILED, $timeout, microtime(true) - $start);
        }
        return null;
    }

    /**
     * @return array{connection: null, error: string}
     */
    private static function refused(string $error): array
    {
        return ['connection' => null, 'error' => $error];
    }
}

<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * The text of a failed LDAP operation as the client keeps it: the
 * operation, libldap's error, and for a failure on the client's side (no
 * connection, TLS, a timeout: a negative result code) libldap's diagnostic
 * message with a hint at the setting to check.
 *
 * libldap reports an untrusted certificate, a certificate for another host
 * name, a name that does not resolve, a closed port and LDAPS sent to the
 * plain port alike as `Can't contact LDAP server` (StartTLS: `Connect
 * error`); the reason of the TLS failures is only in its diagnostic message
 * (`certificate verify failed`, `hostname does not match name in peer
 * certificate`). Up to 2.18.0 the client kept the first text only, and the
 * operator looked for a network problem when the CA was not trusted.
 *
 * A failed bind with a result of the directory (49, invalid credentials)
 * gets the reason of Active Directory's sub-code ({@see AdBindRefusal}),
 * never its diagnostic text.
 */
final class LdapErrorText
{
    /** libldap's result code of an operation that got no answer within LDAP_OPT_TIMEOUT. */
    public const TIMED_OUT = -5;

    /** libldap's result code of a refused simple bind. */
    public const INVALID_CREDENTIALS = 49;

    /** The certificate of the directory is not signed by a CA the client trusts. */
    public const HINT_CERTIFICATE = 'the certificate of the directory is not trusted: give the CA that issued it with LDAP_CA_CERT'
        . ' (docs/ldap.md, "TLS and the CA of your directory"); never turn LDAP_VERIFY_PEER off for it';

    /** The certificate names another host than the entry of LDAP_HOST. */
    public const HINT_HOST_NAME = 'the certificate does not name the host LDAP_HOST connects to: use a name the certificate names'
        . ' (its CN or a subjectAltName)';

    /** No connection without a reason of libldap. */
    public const HINT_UNREACHABLE = 'no connection: check that LDAP_HOST resolves, LDAP_PORT, the firewall, and that LDAP_ENCRYPTION fits'
        . ' the port (ldaps on 636, starttls or none on 389)';

    /** No answer within LDAP_TIMEOUT (sprintf: its seconds). */
    public const HINT_TIMED_OUT = 'the directory did not answer within LDAP_TIMEOUT (%d s)';

    /**
     * No connection after LDAP_TIMEOUT (sprintf: its seconds): libldap
     * reports a connect or a TLS handshake that timed out as `Can't contact
     * LDAP server`, as it does a closed port, and up to the AD campaign's
     * fixes the hint said `no connection` of a domain controller that hung.
     */
    public const HINT_CONNECT_TIMED_OUT = 'timed out: no connection within LDAP_TIMEOUT (%d s): the domain controller took the connection'
        . ' and did not end the TLS handshake, or does not answer at all (a firewall that drops the packets): check that it runs'
        . ' and answers on LDAP_HOST and LDAP_PORT';

    /**
     * How much earlier than LDAP_TIMEOUT a failure on the client's side
     * still counts as one that waited for it: the clock of the wait and
     * libldap's own are not the same.
     */
    private const TIMEOUT_TOLERANCE = 0.1;

    /** How the hint follows the error. */
    private const HINT = '%s; hint: %s';

    /** The longest diagnostic message kept. */
    private const DIAGNOSTIC_MAX = 300;

    /**
     * The text of a failed operation.
     *
     * @param string $context the operation, e.g. `Service account bind failed`
     * @param int $code libldap's result code (ldap_errno())
     * @param string $error libldap's text of it (ldap_error())
     * @param string|null $diagnostic libldap's LDAP_OPT_DIAGNOSTIC_MESSAGE
     * @param int $timeout LDAP_TIMEOUT
     * @param float $waited the seconds the operation waited
     */
    public static function of(string $context, int $code, string $error, ?string $diagnostic, int $timeout, float $waited = 0.0): string
    {
        $text = $context . ': ' . $error;
        if ($code === self::INVALID_CREDENTIALS) {
            $reason = AdBindRefusal::fromDiagnostic($diagnostic);
            return $reason !== null ? $text . ' (' . $reason . ')' : $text;
        }
        if ($code >= 0) {
            return $text;
        }
        $diagnostic = self::clean($diagnostic);
        if ($diagnostic !== '') {
            $text .= ' (' . $diagnostic . ')';
        }
        $hint = self::hintOf($code, $diagnostic, $timeout, $waited);
        return $hint !== null ? sprintf(self::HINT, $text, $hint) : $text;
    }

    /**
     * The hint of a failure on the client's side, or null: one without a
     * diagnostic message that waited LDAP_TIMEOUT timed out.
     */
    private static function hintOf(int $code, string $diagnostic, int $timeout, float $waited): ?string
    {
        if (stripos($diagnostic, 'certificate verify failed') !== false) {
            return self::HINT_CERTIFICATE;
        }
        if (stripos($diagnostic, 'hostname does not match') !== false) {
            return self::HINT_HOST_NAME;
        }
        if ($code === self::TIMED_OUT) {
            return sprintf(self::HINT_TIMED_OUT, $timeout);
        }
        if ($diagnostic !== '') {
            return null;
        }
        return $waited + self::TIMEOUT_TOLERANCE >= $timeout ? sprintf(self::HINT_CONNECT_TIMED_OUT, $timeout) : self::HINT_UNREACHABLE;
    }

    /**
     * The diagnostic message without control characters, at most
     * DIAGNOSTIC_MAX characters.
     */
    private static function clean(?string $diagnostic): string
    {
        $text = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)$diagnostic));
        return mb_substr(mb_scrub($text, 'UTF-8'), 0, self::DIAGNOSTIC_MAX, 'UTF-8');
    }
}

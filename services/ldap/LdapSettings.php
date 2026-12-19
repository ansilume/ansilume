<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Reads the transport settings of LDAP (LDAP_ENCRYPTION, LDAP_VERIFY_PEER,
 * LDAP_TIMEOUT) strictly: a value it does not know is a configuration error
 * ({@see LdapConfig::$settingsError}), and while there is one no connection
 * to the directory is opened, never one with another meaning.
 *
 * Up to 2.18.0 every LDAP_ENCRYPTION but `ldaps` and `starttls` connected
 * without TLS, so `ssl` or `tls` sent the service account's password and
 * every user's in clear text; an empty or misspelled LDAP_VERIFY_PEER
 * (`ture`) turned certificate verification off; and an empty, zero or
 * non-numeric LDAP_TIMEOUT broke every connection with `Can't contact LDAP
 * server`, -1 waited for the operating system's TCP timeout.
 */
final class LdapSettings
{
    /** The end of every refusal of a setting: what it stops. */
    private const STOPS = ' No connection to the directory is opened until it is fixed.';

    /** LDAP_ENCRYPTION is none of the three (sprintf: the value as set). */
    public const ENCRYPTION_INVALID = "LDAP_ENCRYPTION is '%s', not none, starttls or ldaps." . self::STOPS;

    /** LDAP_VERIFY_PEER is no boolean (sprintf: the value as set). */
    public const VERIFY_PEER_INVALID = "LDAP_VERIFY_PEER is '%s', not true or false (1, 0, yes, no, on, off)." . self::STOPS;

    /** LDAP_TIMEOUT is no whole number of seconds in range (sprintf: the value, the lowest, the highest). */
    public const TIMEOUT_INVALID = "LDAP_TIMEOUT is '%s', not a whole number of seconds from %d to %d." . self::STOPS;

    /** LDAP_BIND_DN without a password: Active Directory takes such a bind for an anonymous one. */
    public const BIND_PASSWORD_MISSING = 'LDAP_BIND_DN is set but LDAP_BIND_PASSWORD (or LDAP_BIND_PASSWORD_FILE) is empty:'
        . ' Active Directory would take the bind for an anonymous one.' . self::STOPS;

    /** Both ways of the service account's password are set. */
    public const BIND_PASSWORD_TWICE = 'LDAP_BIND_PASSWORD and LDAP_BIND_PASSWORD_FILE are both set: set one of them.' . self::STOPS;

    /** LDAP_BIND_PASSWORD_FILE cannot be read (sprintf: the path). */
    public const BIND_PASSWORD_FILE_UNREADABLE = "LDAP_BIND_PASSWORD_FILE '%s' cannot be read by the PHP processes." . self::STOPS;

    /** A warning of the diagnostics: LDAP_ENCRYPTION=none sends every password in clear text. */
    public const WARNING_PLAINTEXT = 'LDAP_ENCRYPTION is none: the password of the service account and of every user who signs in'
        . ' cross the network in clear text. Use starttls or ldaps.';

    /** A warning of the diagnostics: certificate verification is off. */
    public const WARNING_NO_VERIFY = 'LDAP_VERIFY_PEER is false: the certificate of the directory is not checked, so whoever can'
        . ' intercept the connection reads every password. Give the CA with LDAP_CA_CERT instead.';

    /** A warning of the diagnostics: no service account. */
    public const WARNING_ANONYMOUS = 'LDAP_BIND_DN is not set: the searches bind anonymously, which Active Directory refuses.'
        . ' Set a service account.';

    /** The connect, TLS and operation timeout when LDAP_TIMEOUT is not set. */
    public const DEFAULT_TIMEOUT = 5;

    /** The shortest LDAP_TIMEOUT taken. */
    public const TIMEOUT_MIN = 1;

    /** The longest LDAP_TIMEOUT taken: a sign-in waits for it, so does a php-fpm worker. */
    public const TIMEOUT_MAX = 120;

    /** The longest part of a refused value a message repeats. */
    private const SHOWN_MAX = 60;

    /**
     * LDAP_ENCRYPTION: the value, lower case and trimmed, and why it is
     * refused, or null. Unset or empty is none, as before.
     *
     * @return array{value: string, error: ?string}
     */
    public static function encryption(mixed $raw): array
    {
        $value = strtolower(trim(is_scalar($raw) ? (string)$raw : ''));
        if ($value === '') {
            return ['value' => LdapConfig::ENCRYPTION_NONE, 'error' => null];
        }
        $known = [LdapConfig::ENCRYPTION_NONE, LdapConfig::ENCRYPTION_STARTTLS, LdapConfig::ENCRYPTION_LDAPS];
        $error = in_array($value, $known, true) ? null : sprintf(self::ENCRYPTION_INVALID, self::shown($raw));
        return ['value' => $value, 'error' => $error];
    }

    /**
     * LDAP_VERIFY_PEER: true unless it is explicitly false (false, 0, no,
     * off); unset or empty is true; any other text is refused, and
     * verification stays on.
     *
     * @return array{value: bool, error: ?string}
     */
    public static function verifyPeer(mixed $raw): array
    {
        if (is_bool($raw)) {
            return ['value' => $raw, 'error' => null];
        }
        $text = trim(is_scalar($raw) ? (string)$raw : '');
        if ($text === '') {
            return ['value' => true, 'error' => null];
        }
        $value = filter_var($text, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if (!is_bool($value)) {
            return ['value' => true, 'error' => sprintf(self::VERIFY_PEER_INVALID, self::shown($raw))];
        }
        return ['value' => $value, 'error' => null];
    }

    /**
     * LDAP_TIMEOUT: a whole number of seconds from TIMEOUT_MIN to
     * TIMEOUT_MAX; unset or empty is DEFAULT_TIMEOUT; any other value is
     * refused, and the default kept.
     *
     * @return array{value: int, error: ?string}
     */
    public static function timeout(mixed $raw): array
    {
        $text = is_int($raw) ? (string)$raw : trim(is_string($raw) ? $raw : '');
        if ($text === '' && !is_int($raw)) {
            return ['value' => self::DEFAULT_TIMEOUT, 'error' => null];
        }
        if (preg_match('/^\d{1,3}$/', $text) === 1 && (int)$text >= self::TIMEOUT_MIN && (int)$text <= self::TIMEOUT_MAX) {
            return ['value' => (int)$text, 'error' => null];
        }
        return [
            'value' => self::DEFAULT_TIMEOUT,
            'error' => sprintf(self::TIMEOUT_INVALID, self::shown($raw), self::TIMEOUT_MIN, self::TIMEOUT_MAX),
        ];
    }

    /**
     * The service account's password: LDAP_BIND_PASSWORD, or the content of
     * LDAP_BIND_PASSWORD_FILE without its last line break (a Docker secret,
     * which no .env parser reads), and why it cannot be used, or null. A
     * bind DN without a password is refused before it is sent.
     *
     * @return array{value: string, error: ?string}
     */
    public static function bindPassword(string $bindDn, #[\SensitiveParameter] string $password, string $file): array
    {
        $file = trim($file);
        if ($file !== '') {
            if ($password !== '') {
                return ['value' => '', 'error' => self::BIND_PASSWORD_TWICE];
            }
            $read = self::readFile($file);
            if ($read === null) {
                return ['value' => '', 'error' => sprintf(self::BIND_PASSWORD_FILE_UNREADABLE, self::shown($file))];
            }
            $password = $read;
        }
        if ($bindDn !== '' && $password === '') {
            return ['value' => '', 'error' => self::BIND_PASSWORD_MISSING];
        }
        return ['value' => $password, 'error' => null];
    }

    /**
     * The content of $path without one trailing line break, or null when it
     * cannot be read. SplFileObject throws where file_get_contents() warns.
     */
    private static function readFile(string $path): ?string
    {
        try {
            $file = new \SplFileObject($path, 'rb');
            $content = $file->fread(4096);
        } catch (\RuntimeException | \LogicException | \ValueError) {
            return null;
        }
        if (!is_string($content)) {
            return '';
        }
        return (string)preg_replace('/\r?\n\z/', '', $content);
    }

    /**
     * The warnings of settings that work but expose passwords, or that
     * Active Directory refuses: `ldap/test-connection` prints them, the
     * admin endpoint answers them. Up to 2.18.0 nothing warned.
     *
     * @return list<string>
     */
    public static function warningsOf(LdapConfig $config): array
    {
        if (!$config->enabled) {
            return [];
        }
        $warnings = [];
        if ($config->encryption === LdapConfig::ENCRYPTION_NONE) {
            $warnings[] = self::WARNING_PLAINTEXT;
        } elseif (!$config->verifyPeer) {
            $warnings[] = self::WARNING_NO_VERIFY;
        }
        if ($config->bindDn === '') {
            $warnings[] = self::WARNING_ANONYMOUS;
        }
        return $warnings;
    }

    /**
     * A value as a message repeats it: at most SHOWN_MAX characters, control
     * characters escaped.
     */
    public static function shown(mixed $raw): string
    {
        $text = is_scalar($raw) ? (string)$raw : get_debug_type($raw);
        return addcslashes(mb_substr($text, 0, self::SHOWN_MAX, 'UTF-8'), "\0..\37\177");
    }
}

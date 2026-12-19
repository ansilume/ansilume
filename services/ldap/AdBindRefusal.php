<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Why Active Directory refused a user's bind, read from the sub-code of its
 * answer.
 *
 * AD answers every refused simple bind with LDAP result 49 (invalid
 * credentials) and puts the reason into the diagnostic message:
 * `80090308: LdapErr: DSID-…, comment: AcceptSecurityContext error, data 533, v4563`.
 * Up to 2.18.0 Ansilume recorded every such refusal as invalid
 * credentials, so a disabled, locked, expired or must-change-password
 * account read like a typo in the audit log. The reason goes to the audit
 * entry `ldap.login.failed` only: the sign-in form keeps its one generic
 * error, as a reason there would tell a guesser which accounts exist and
 * which are locked (775 comes with any password).
 *
 * Only the reason of the sub-code is kept, never the diagnostic text,
 * which carries the DC's internal identifiers; a sub-code this class does
 * not know is kept as it is ({@see UNKNOWN}).
 */
final class AdBindRefusal
{
    public const USER_NOT_FOUND = 'user not found (AD data 525)';
    public const INVALID_CREDENTIALS = 'invalid credentials (AD data 52e)';
    public const LOGON_HOURS = 'not permitted to sign in at this time (AD data 530)';
    public const WORKSTATION = 'not permitted to sign in from this workstation (AD data 531)';
    public const PASSWORD_EXPIRED = 'password expired (AD data 532)';
    public const ACCOUNT_DISABLED = 'account disabled (AD data 533)';
    public const ACCOUNT_EXPIRED = 'account expired (AD data 701)';
    public const MUST_CHANGE_PASSWORD = 'user must change password (AD data 773)';
    public const ACCOUNT_LOCKED = 'account locked out (AD data 775)';

    /**
     * An account restriction keeps the account from a simple bind: a
     * member of the group Protected Users (the simple bind goes the NTLM
     * way, which Protected Users refuses), for one. Up to the AD campaign's
     * fixes it was recorded as invalid credentials.
     */
    public const ACCOUNT_RESTRICTION = 'account restriction, such as membership of Protected Users (AD data 52f)';

    /**
     * A sub-code this class does not know (sprintf: the sub-code, lower
     * case): kept, so that the audit entry names it. Up to the AD campaign's
     * fixes it was recorded as invalid credentials.
     */
    public const UNKNOWN = 'refused by Active Directory (AD data %s)';

    /** @var array<int|string, string> AD sub-code (lower case) → reason. */
    public const REASONS = [
        '525' => self::USER_NOT_FOUND,
        '52e' => self::INVALID_CREDENTIALS,
        '52f' => self::ACCOUNT_RESTRICTION,
        '530' => self::LOGON_HOURS,
        '531' => self::WORKSTATION,
        '532' => self::PASSWORD_EXPIRED,
        '533' => self::ACCOUNT_DISABLED,
        '701' => self::ACCOUNT_EXPIRED,
        '773' => self::MUST_CHANGE_PASSWORD,
        '775' => self::ACCOUNT_LOCKED,
    ];

    private const SUB_CODE = '/AcceptSecurityContext error, data ([0-9a-f]{3,4})\b/i';

    /** {@see UNKNOWN} as fromDiagnostic() fills it. */
    private const UNKNOWN_REASON = '/^refused by Active Directory \(AD data [0-9a-f]{3,4}\)$/';

    /**
     * The reason of the sub-code in an AD diagnostic message ({@see UNKNOWN}
     * for one this class does not know), or null when the message has no
     * sub-code (another directory, or no message at all).
     */
    public static function fromDiagnostic(?string $diagnostic): ?string
    {
        if ($diagnostic === null || preg_match(self::SUB_CODE, $diagnostic, $match) !== 1) {
            return null;
        }
        $code = strtolower($match[1]);
        return self::REASONS[$code] ?? sprintf(self::UNKNOWN, $code);
    }

    /**
     * The reason of the sub-code in the diagnostic message of the last
     * operation of $conn ({@see fromDiagnostic()}), or null.
     */
    public static function ofConnection(\LDAP\Connection $conn): ?string
    {
        $diagnostic = null;
        LdapCall::silently(static function () use ($conn, &$diagnostic): bool {
            return ldap_get_option($conn, LDAP_OPT_DIAGNOSTIC_MESSAGE, $diagnostic);
        });
        return self::fromDiagnostic(is_string($diagnostic) ? $diagnostic : null);
    }

    /**
     * Whether $error is one of the reasons of this class.
     */
    public static function isReason(?string $error): bool
    {
        if ($error === null) {
            return false;
        }
        return in_array($error, self::REASONS, true) || preg_match(self::UNKNOWN_REASON, $error) === 1;
    }
}

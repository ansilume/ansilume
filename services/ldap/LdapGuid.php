<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * The form in which Ansilume stores an Active Directory objectGUID
 * (`user.ldap_uid`): the 16 bytes as the directory sends them, in hex, 32
 * lower-case digits (PhpLdapClient hex-encodes the binary attributes).
 *
 * AD's tools (ADUC, `Get-ADUser`, `samba-tool user show`) show the GUID in
 * its string form, `84be745b-3356-43eb-925d-f7968b9ec0f6`, whose first three
 * groups are the little-endian fields of those bytes: stored, that GUID is
 * `5b74be845633eb43925df7968b9ec0f6`. Up to 2.18.0 a pre-created account
 * with the string form never matched its directory entry by its UID, so the
 * sign-in claimed it by its username only and replaced the UID.
 */
final class LdapGuid
{
    /**
     * Why an LDAP UID an administrator enters (Edit User of a new account,
     * POST and PUT /api/v1/users) is refused while LDAP_ATTR_UID is
     * objectGUID: it is neither the 32 hex digits Ansilume stores nor the
     * GUID's string form. Up to 2.18.0 any text was stored, and an account
     * with a mistyped UID never matched its directory entry.
     */
    public const NOT_A_GUID = 'The LDAP UID is no objectGUID: give the 32 hex digits Ansilume shows, or the GUID in its string form (84be745b-3356-43eb-925d-f7968b9ec0f6).';

    private const STORED_FORM = '/^[0-9a-f]{32}$/i';

    private const STRING_FORM = '/^\{?([0-9a-f]{8})-([0-9a-f]{4})-([0-9a-f]{4})-([0-9a-f]{4})-([0-9a-f]{12})\}?$/i';

    /**
     * $value in the stored form when it is a GUID in its string form (with
     * or without braces, any case); any other value unchanged.
     */
    public static function toStoredForm(string $value): string
    {
        if (preg_match(self::STRING_FORM, trim($value), $m) !== 1) {
            return $value;
        }
        $bytes = strrev((string)hex2bin($m[1])) . strrev((string)hex2bin($m[2])) . strrev((string)hex2bin($m[3]))
            . hex2bin($m[4]) . hex2bin($m[5]);
        return bin2hex($bytes);
    }

    /**
     * The value an administrator enters as an account's LDAP UID, as
     * Ansilume stores it: a GUID in its string form becomes the stored form
     * while the UID attribute is binary (objectGUID, the default), any other
     * value stays as entered (entryUUID of OpenLDAP is text). Without
     * $config, the application's LDAP configuration decides.
     */
    public static function asEntered(string $value, ?LdapConfig $config = null): string
    {
        $config ??= self::appConfig();
        $binary = in_array(strtolower($config->attrUid), $config->binaryAttributes, true);
        return $binary ? self::toStoredForm($value) : $value;
    }

    /**
     * Why $value may not be entered as an account's LDAP UID (NOT_A_GUID),
     * or null: while the UID attribute is objectGUID, a value that is no
     * GUID in either form. '' (no UID) and any value of another UID
     * attribute (entryUUID is text) are taken.
     */
    public static function refusalOfEntered(string $value, ?LdapConfig $config = null): ?string
    {
        $config ??= self::appConfig();
        if ($value === '' || strtolower($config->attrUid) !== 'objectguid') {
            return null;
        }
        return preg_match(self::STORED_FORM, self::toStoredForm($value)) === 1 ? null : self::NOT_A_GUID;
    }

    /**
     * The LDAP configuration of the application (its params when the
     * service is not registered).
     */
    private static function appConfig(): LdapConfig
    {
        if (\Yii::$app->has('ldapService')) {
            /** @var LdapService $service */
            $service = \Yii::$app->get('ldapService');
            return $service->getConfig();
        }
        $params = \Yii::$app->params['ldap'] ?? [];
        return LdapConfig::fromArray(is_array($params) ? $params : []);
    }
}

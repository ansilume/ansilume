<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Compares directory group names and distinguished names as a directory
 * does: without case, also of letters beyond ASCII (`groups-äöü-admins`
 * and `groups-ÄÖÜ-Admins` are one name, as Active Directory compares them),
 * and a DN without blanks around its `,` and `=` and with its escapes
 * (`\,`, `\2C`) read.
 *
 * The canonical form keeps a DN's structure: a `,`, `+`, `=`, `;`, `"`,
 * `<`, `>` or `\` of a value stays escaped (`\,`), so that a group whose
 * name holds such a character (`CN=Ansilume Admins\,OU\3DGroups,OU=IT,…`)
 * never shares the form of a DN with more RDNs (`CN=Ansilume Admins,
 * OU=Groups,OU=IT,…`). Up to 2.18.0 the role mapping compared DNs as text,
 * and the change after it read the escapes without writing them again:
 * whoever could create a group in a parent OU of a mapped group got its
 * role ({@see LdapRoleMapping}).
 *
 * Up to 2.18.0 the role mapping folded names with strtolower(), which
 * changes only A-Z: a mapping key with a lower-case umlaut matched no
 * group of Active Directory that stores it in upper case.
 */
final class LdapDistinguishedName
{
    /** The type of an RDN: a name (`CN`, `OU`, `DC`, `msDS-x`) or an OID. */
    private const ATTRIBUTE_TYPE = '/^(?:[A-Za-z][A-Za-z0-9-]*|\d+(?:\.\d+)+)$/';

    /** The characters a value of the canonical form escapes wherever they stand. */
    private const SPECIAL = ['\\', ',', '+', '=', ';', '"', '<', '>'];

    /** The blanks that surround a type or a value unless escaped. */
    private const BLANKS = " \t\n\r\0\x0B";

    /**
     * $name as the mapping compares names: lower case, of every letter
     * (mb_strtolower() in UTF-8), with no blanks around it.
     */
    public static function fold(string $name): string
    {
        return mb_strtolower(trim($name), 'UTF-8');
    }

    /**
     * The form of $dn that two spellings of one DN share, or null when $dn
     * is no distinguished name of at least two RDNs, each of one or more
     * `type=value` joined by `+` (`CN=Ansilume Admins,OU=Groups,DC=corp,
     * DC=example,DC=com`), or a value is no UTF-8 text. A group name such
     * as `Betrieb, Süd` is none.
     */
    public static function canonical(string $dn): ?string
    {
        $rdns = self::split($dn);
        if (count($rdns) < 2) {
            return null;
        }
        $parts = [];
        foreach ($rdns as $avas) {
            $rdn = [];
            foreach ($avas as $ava) {
                $form = self::avaForm($ava);
                if ($form === null) {
                    return null;
                }
                $rdn[] = $form;
            }
            sort($rdn, SORT_STRING);
            $parts[] = implode('+', $rdn);
        }
        return implode(',', $parts);
    }

    /**
     * One `type=value` of an RDN in the canonical form, or null when its
     * type is none or its value is empty or no UTF-8.
     *
     * @param array{type: string|null, value: list<array{0: string, 1: bool}>} $ava
     */
    private static function avaForm(array $ava): ?string
    {
        $type = trim((string)$ava['type']);
        $value = self::trimmed($ava['value']);
        if ($value === [] || preg_match(self::ATTRIBUTE_TYPE, $type) !== 1) {
            return null;
        }
        $text = self::escaped($value);
        if (!mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        return strtolower($type) . '=' . mb_strtolower($text, 'UTF-8');
    }

    /**
     * $value without the blanks around it that were not escaped.
     *
     * @param list<array{0: string, 1: bool}> $value
     * @return list<array{0: string, 1: bool}>
     */
    private static function trimmed(array $value): array
    {
        $isBlank = static fn (array $byte): bool => !$byte[1] && str_contains(self::BLANKS, $byte[0]);
        while ($value !== [] && $isBlank($value[0])) {
            array_shift($value);
        }
        while ($value !== [] && $isBlank($value[count($value) - 1])) {
            array_pop($value);
        }
        return $value;
    }

    /**
     * The bytes of a value with its special characters escaped: each of
     * SPECIAL, a `#` that was escaped at its start and a blank at its start
     * or end (which trimmed() left only when it was escaped).
     *
     * @param list<array{0: string, 1: bool}> $value
     */
    private static function escaped(array $value): string
    {
        $last = count($value) - 1;
        $text = '';
        foreach ($value as $i => [$byte, $wasEscaped]) {
            $text .= self::escapes($byte, $wasEscaped, $i === 0, $i === $last) ? '\\' . $byte : $byte;
        }
        return $text;
    }

    /**
     * Whether the canonical form escapes $byte of a value: each of SPECIAL,
     * an escaped `#` at the start and a blank at the start or end.
     */
    private static function escapes(string $byte, bool $wasEscaped, bool $first, bool $last): bool
    {
        if (in_array($byte, self::SPECIAL, true)) {
            return true;
        }
        if ($byte === '#') {
            return $first && $wasEscaped;
        }
        return ($first || $last) && str_contains(self::BLANKS, $byte);
    }

    /**
     * The RDNs of $dn, each a list of its `type=value` with the bytes of
     * the value and whether each was escaped; a `type=value` without `=`
     * has the type null, which is no attribute type.
     *
     * @return list<list<array{type: string|null, value: list<array{0: string, 1: bool}>}>>
     */
    private static function split(string $dn): array
    {
        $rdns = [];
        $avas = [];
        $ava = ['type' => null, 'value' => []];
        foreach (self::bytes($dn) as $byte) {
            $role = $byte[1] ? 'byte' : self::roleOf($byte[0], $ava['type'] !== null);
            if ($role === 'rdn') {
                $rdns[] = [...$avas, $ava];
                [$avas, $ava] = [[], ['type' => null, 'value' => []]];
            } elseif ($role === 'ava') {
                $avas[] = $ava;
                $ava = ['type' => null, 'value' => []];
            } elseif ($role === 'type') {
                $ava = ['type' => self::text($ava['value']), 'value' => []];
            } else {
                $ava['value'][] = $byte;
            }
        }
        $rdns[] = [...$avas, $ava];
        return $rdns;
    }

    /**
     * What a byte that was not escaped does: `rdn` ends an RDN (`,`, `;`),
     * `type` ends the type of a `type=value` (its first `=`), `ava` starts
     * another `type=value` of the RDN (a `+` after a type), else `byte`.
     */
    private static function roleOf(string $char, bool $hasType): string
    {
        return match (true) {
            $char === ',', $char === ';' => 'rdn',
            $char === '=' && !$hasType => 'type',
            $char === '+' && $hasType => 'ava',
            default => 'byte',
        };
    }

    /**
     * The bytes of $dn with whether each was escaped: an escape (a
     * backslash and two hex digits, or a backslash and the character it
     * escapes) is the one byte it stands for.
     *
     * @return list<array{0: string, 1: bool}>
     */
    private static function bytes(string $dn): array
    {
        $bytes = [];
        $length = strlen($dn);
        for ($i = 0; $i < $length; $i++) {
            if ($dn[$i] !== '\\' || $i + 1 === $length) {
                $bytes[] = [$dn[$i], false];
                continue;
            }
            $hex = substr($dn, $i + 1, 2);
            $isHex = strlen($hex) === 2 && ctype_xdigit($hex);
            $bytes[] = [$isHex ? chr((int)hexdec($hex) & 0xFF) : $dn[$i + 1], true];
            $i += $isHex ? 2 : 1;
        }
        return $bytes;
    }

    /**
     * The bytes of $value as text, escaped ones as the byte they stand for.
     *
     * @param list<array{0: string, 1: bool}> $value
     */
    private static function text(array $value): string
    {
        return implode('', array_column($value, 0));
    }
}

<?php

declare(strict_types=1);

namespace app\services\audit;

/**
 * Keeps every field of an audit entry within what the audit_log table
 * stores, so that no entry is lost to the length or the encoding of a value
 * a request controls.
 *
 * Up to 2.18.0 the database target dropped an entry whose User-Agent was
 * longer than 512 characters or whose metadata was longer than 65535
 * characters (a username padded with spaces): a sign-in, a failed sign-in
 * or any other audited action of such a request left no audit entry, only
 * a line in app.log without the action. Now a value is cut instead: the
 * User-Agent to 512 characters, the IP address to 45, and a context whose
 * JSON exceeds the 65535 bytes of the TEXT column has each string value cut
 * to {@see MAX_CONTEXT_STRING} characters and `_truncated: true` added; one
 * that still exceeds them keeps only {@see METADATA_DROPPED}. Bytes that are
 * no UTF-8 become U+FFFD.
 */
final class AuditEntryBounds
{
    /** The bytes of audit_log.metadata (TEXT). */
    public const MAX_METADATA_BYTES = 65535;

    /** The characters of audit_log.user_agent. */
    public const MAX_USER_AGENT = 512;

    /** The characters of audit_log.ip_address. */
    public const MAX_IP_ADDRESS = 45;

    /** The characters a string value of a context keeps when the context is too long. */
    public const MAX_CONTEXT_STRING = 1024;

    /** The key that marks a context whose string values were cut. */
    public const TRUNCATED = '_truncated';

    /** The key of the note that replaces a context that could not be kept. */
    public const DROPPED = '_dropped';

    /** The note that replaces a context too long even with its values cut. */
    public const METADATA_DROPPED = 'The metadata of this entry exceeded 65535 bytes and was dropped.';

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * The JSON of $context as audit_log.metadata stores it, or null for an
     * empty context.
     *
     * @param array<string, mixed> $context
     */
    public static function metadata(array $context): ?string
    {
        if ($context === []) {
            return null;
        }
        $json = self::encode($context);
        if ($json !== null && strlen($json) <= self::MAX_METADATA_BYTES) {
            return $json;
        }
        $cut = self::cutStrings($context);
        $cut[self::TRUNCATED] = true;
        $json = self::encode($cut);
        if ($json !== null && strlen($json) <= self::MAX_METADATA_BYTES) {
            return $json;
        }
        return self::encode([self::TRUNCATED => true, self::DROPPED => self::METADATA_DROPPED]);
    }

    /**
     * $value as valid UTF-8 of at most $max characters, or null.
     */
    public static function text(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        return mb_substr(mb_scrub($value, 'UTF-8'), 0, $max, 'UTF-8');
    }

    private static function encode(mixed $value): ?string
    {
        $json = json_encode($value, self::JSON_FLAGS);
        return is_string($json) ? $json : null;
    }

    /**
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private static function cutStrings(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = self::cutStrings($value);
            } elseif (is_string($value)) {
                $values[$key] = mb_substr(mb_scrub($value, 'UTF-8'), 0, self::MAX_CONTEXT_STRING, 'UTF-8');
            }
        }
        return $values;
    }
}

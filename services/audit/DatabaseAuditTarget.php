<?php

declare(strict_types=1);

namespace app\services\audit;

use app\models\AuditLog;

/**
 * Persists audit entries to the database via the AuditLog ActiveRecord model.
 * This is the default (always-active) target.
 *
 * An entry the rules of AuditLog refuse is never dropped: it is written
 * again without its metadata and User-Agent, with a note naming the fields
 * that were refused ({@see FIELDS_REFUSED}), so the action, its object, its
 * user, its time and its IP address stay in the audit log. AuditService
 * keeps every field within the table's limits already
 * ({@see AuditEntryBounds}); this is the last line for anything else. Only
 * when that write is refused too is the entry lost, and app.log names it
 * ({@see NOT_SAVED}).
 */
class DatabaseAuditTarget implements AuditTargetInterface
{
    /** The key of the note an entry written without its refused fields carries. */
    public const NOTE = '_audit_note';

    /** The note (sprintf: the attributes AuditLog refused). */
    public const FIELDS_REFUSED = 'The metadata and the User-Agent of this entry were dropped: AuditLog refused %s.';

    /**
     * Logged when not even the entry without its metadata and User-Agent
     * could be saved (sprintf: the action, the object type, the object ID,
     * the user ID, then the attributes AuditLog refused): never the values.
     */
    public const NOT_SAVED = 'DatabaseAuditTarget: entry %s (object %s #%s, user #%s) not saved: AuditLog refused %s.';

    public function send(array $entry): void
    {
        $record = $this->record($entry, $entry['metadata'] ?? null, $entry['user_agent'] ?? null);
        if ($record->save()) {
            return;
        }
        $refused = implode(', ', array_keys($record->getErrors()));
        $note = json_encode([self::NOTE => sprintf(self::FIELDS_REFUSED, $refused)], JSON_UNESCAPED_UNICODE);
        $fallback = $this->record($entry, is_string($note) ? $note : null, null);
        if (!$fallback->save()) {
            \Yii::error(sprintf(
                self::NOT_SAVED,
                (string)$entry['action'],
                (string)($entry['object_type'] ?? '-'),
                (string)($entry['object_id'] ?? '-'),
                (string)($entry['user_id'] ?? '-'),
                implode(', ', array_keys($fallback->getErrors())),
            ), __CLASS__);
        }
    }

    /**
     * @param array{
     *     action: string,
     *     object_type: ?string,
     *     object_id: ?int,
     *     user_id: ?int,
     *     metadata: ?string,
     *     ip_address: ?string,
     *     user_agent: ?string,
     *     created_at: int
     * } $entry
     */
    private function record(array $entry, ?string $metadata, ?string $userAgent): AuditLog
    {
        $record = new AuditLog();
        $record->action = $entry['action'];
        $record->object_type = $entry['object_type'] ?? null;
        $record->object_id = $entry['object_id'] ?? null;
        $record->user_id = $entry['user_id'] ?? null;
        $record->metadata = $metadata;
        $record->ip_address = $entry['ip_address'] ?? null;
        $record->user_agent = $userAgent;
        $record->created_at = $entry['created_at'];
        return $record;
    }
}

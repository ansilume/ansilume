<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * user.totp_last_used_step, BIGINT UNSIGNED NULL, after recovery_codes: the
 * time step (Unix time / 30) of the last TOTP code the account accepted.
 * A code is accepted only for a later step, with one conditional UPDATE
 * (TotpService::acceptCode()), so that a code signs in once, as RFC 6238
 * section 5.2 requires. null: no code accepted since TOTP was enabled
 * without one (the E2E seed) or disabled.
 *
 * up()/down(), not safeUp(): DDL commits implicitly, so a transaction would
 * not undo a half-applied run. The column is added only when it is missing,
 * and removed only when it is there, so a run that failed is retried at the
 * next container start instead of failing on the duplicate column.
 */
class m000099_000000_add_user_totp_last_used_step extends Migration
{
    public const TABLE = '{{%user}}';

    public const COLUMN = 'totp_last_used_step';

    public function up(): void
    {
        if (!$this->hasColumn()) {
            $this->addColumn(
                self::TABLE,
                self::COLUMN,
                $this->bigInteger()->unsigned()->null()->after('recovery_codes')
                    ->comment('The time step of the last TOTP code accepted; null: none since TOTP was enabled')
            );
        }
    }

    public function down(): void
    {
        if ($this->hasColumn()) {
            $this->dropColumn(self::TABLE, self::COLUMN);
        }
    }

    private function hasColumn(): bool
    {
        return $this->db->getTableSchema(self::TABLE, true)?->getColumn(self::COLUMN) !== null;
    }
}

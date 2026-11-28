<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * job.scm_revision, VARCHAR(64) NULL, after exit_code: the commit a job ran,
 * as its runner reported it with the job's completion (JobRevision): 40
 * (SHA-1) or 64 (SHA-256) lower-case hex digits. A runner reads it from its
 * checkout of a git project after its sync. null for a job of a manual
 * project, of a runner of an older release, for a value of another shape
 * and for a job that has not run.
 *
 * up()/down(), not safeUp(): DDL commits implicitly, so a transaction would
 * not undo a half-applied run. The column is added only when it is missing,
 * and removed only when it is there, so a run that failed is retried at the
 * next container start instead of failing on the duplicate column.
 */
class m000097_000000_add_job_scm_revision extends Migration
{
    public const TABLE = '{{%job}}';

    public const COLUMN = 'scm_revision';

    public function up(): void
    {
        if (!$this->hasColumn()) {
            $this->addColumn(
                self::TABLE,
                self::COLUMN,
                $this->string(64)->null()->after('exit_code')
                    ->comment('The commit the job ran, as its runner reported it; null: none reported')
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

<?php

declare(strict_types=1);

use app\components\TableOptions;
use yii\db\Migration;

/**
 * ldap_sync_status: one row (id 1) with when ldap/sync last ran with LDAP
 * enabled and not as a dry run, its exit code, and when it last succeeded
 * (exit code 0; null: never), written by every such run
 * (app\services\ldap\LdapSyncStatus). bin/diagnose and /metrics
 * (ansilume_ldap_sync_last_success_timestamp) read it, so that a sync that
 * stopped running or keeps failing is seen: offboarding depends on it, and
 * up to 2.18.0 nothing showed when it last ran.
 *
 * up()/down(), not safeUp(): DDL commits implicitly. The table is created
 * only when it is missing and dropped only when it is there, so a run that
 * failed is retried at the next container start.
 */
class m000100_000000_create_ldap_sync_status extends Migration
{
    public const TABLE = '{{%ldap_sync_status}}';

    public function up(): void
    {
        if ($this->db->getTableSchema(self::TABLE, true) !== null) {
            return;
        }
        $this->createTable(self::TABLE, [
            'id' => $this->tinyInteger()->unsigned()->notNull()->comment('Always 1: the table holds one row'),
            'last_run_at' => $this->integer()->unsigned()->notNull()->comment('When the last ldap/sync with LDAP enabled, not a dry run, ended'),
            'last_exit_code' => $this->smallInteger()->unsigned()->notNull()->comment('Its exit code: 0 succeeded, 1 errors or stopped, 78 not configured'),
            'last_success_at' => $this->integer()->unsigned()->null()->comment('When such a run last exited with 0; null: never'),
            'PRIMARY KEY ([[id]])',
        ], TableOptions::UTF8MB4_UNICODE_CI);
    }

    public function down(): void
    {
        if ($this->db->getTableSchema(self::TABLE, true) !== null) {
            $this->dropTable(self::TABLE);
        }
    }
}

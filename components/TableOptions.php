<?php

declare(strict_types=1);

namespace app\components;

/**
 * The table options every migration passes to createTable():
 * `$this->createTable($table, $columns, TableOptions::UTF8MB4_UNICODE_CI)`.
 *
 * A table created without options takes the default of its database, which
 * the server decides when the database is created: utf8mb4_unicode_ci with
 * the my.cnf of the development stack and the deploy role, but
 * utf8mb4_general_ci on a MariaDB 10.11 and utf8mb4_uca1400_ai_ci on a
 * MariaDB 12.3 started without it, as docker-compose.prebuilt.yml started
 * them up to 2.17.2. Twelve tables were created so, and a comparison of
 * their strings with those of the other tables fails there with "Illegal
 * mix of collations"; m000098_000000_unify_collation converts them.
 *
 * The collation is named, never the character set alone: on MariaDB 11.2
 * and later `CHARACTER SET utf8mb4` without COLLATE takes the collation of
 * the server's character_set_collations (utf8mb4_uca1400_ai_ci by default),
 * not its collation_server. MigrationTableOptionsTest enforces both.
 *
 * The columns of BINARY_COLUMNS hold case-sensitive identifiers that a
 * lookup or a unique key compares, and have utf8mb4_bin, which compares
 * byte by byte: under utf8mb4_unicode_ci 'Web01' = 'web01', 'café' = 'cafe'
 * and 'straße' = 'strasse'. A migration that adds such a column names
 * `COLLATE utf8mb4_bin` (no CHARACTER SET, which takes the table's
 * utf8mb4), and the column goes on the list with its reason;
 * SchemaCollationTest compares the list with the schema.
 */
final class TableOptions
{
    public const CHARSET = 'utf8mb4';

    public const COLLATION = 'utf8mb4_unicode_ci';

    public const BINARY_COLLATION = 'utf8mb4_bin';

    /**
     * The columns in BINARY_COLLATION (`table.column`), with the reason.
     * Columns that hold such identifiers but that nothing compares in the
     * database stay utf8mb4_unicode_ci: job_task.host (shown and counted
     * per task, never looked up or grouped), the hashes of tokens
     * (lower-case hex the server computes), job.scm_revision (lower-case
     * hex, validated), playbook and inventory paths, branches and URLs
     * (compared in PHP, never by a query), and user.password_reset_token:
     * its lookup folds case, which leaves more than 2^160 values of its 32
     * random characters, so it stays unguessable. Usernames, emails and team
     * names compare case- and accent-insensitively on purpose.
     */
    public const BINARY_COLUMNS = [
        'job_host_summary.host' => 'an Ansible host name, case-sensitive: JobCompletionService looks a job\'s host summary up by it, the unique key uq_job_host_summary (job_id, host) holds one row per host, and the analytics and metrics group by it; under utf8mb4_unicode_ci Web01 and web01, or straße and strasse, became one row with the counts of both (m000098_000000_unify_collation)',
    ];

    public const UTF8MB4_UNICODE_CI = 'CHARACTER SET ' . self::CHARSET
        . ' COLLATE ' . self::COLLATION
        . ' ENGINE=InnoDB';
}

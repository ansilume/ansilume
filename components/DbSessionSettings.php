<?php

declare(strict_types=1);

namespace app\components;

use yii\base\Event;
use yii\db\Connection;

/**
 * Settings every database connection of the app gives its session as it
 * opens (config/db.php and config/db-test.php: 'on afterOpen').
 *
 * innodb_snapshot_isolation: since MariaDB 11.6.2, where it is ON by
 * default, a locking read, UPDATE, DELETE or INSERT in a REPEATABLE READ
 * transaction fails with "Record has changed since last read" (1020) and
 * rolls back the whole transaction when another transaction changed the row
 * after this one's first plain read, of any table. Ansilume's transactions
 * are written for the newest row, as MariaDB 10.11 gives it: there a
 * conditional UPDATE of a row another process changed matches nothing and
 * the transaction goes on. The bundled database turns it off for the server
 * (docker/mysql/my.cnf, the flags of docker-compose.prebuilt.yml); this
 * turns it off for each session on an external server too.
 *
 * MariaDB knows the variable since 10.11.8 (10.6.18 of the line before),
 * OFF by default up to 11.6.1, where an administrator may still have set it
 * ON for the server, so the statement runs on every server, not only on
 * 11.6.2 and later. A server that does not know the variable (MySQL, MariaDB
 * 10.11.7 and older) answers "Unknown system variable" (1193) and leaves
 * the session as it was: there is nothing to turn off. Every other error
 * closes the connection and goes on to the caller, as a failed connection
 * does: Yii's open() sets the PDO before it fires the event and catches only
 * a PDOException, so without the close the connection stayed active and its
 * next use ran on the session whose setting failed; closed, the next use
 * opens it again and runs this again. The error handlers log a database
 * error without its message (ExceptionLogText).
 */
final class DbSessionSettings
{
    /** Turns snapshot isolation off for the session. */
    public const SNAPSHOT_ISOLATION_OFF = 'SET SESSION innodb_snapshot_isolation=OFF';

    /** The driver's error code of a server that does not know the variable: ER_UNKNOWN_SYSTEM_VARIABLE. */
    public const UNKNOWN_SYSTEM_VARIABLE = '1193';

    /** The handler was attached to something that is no database connection. */
    public const NOT_A_CONNECTION = 'DbSessionSettings::apply() handles Connection::EVENT_AFTER_OPEN of a database connection only, not of %s.';

    /**
     * The handler of Connection::EVENT_AFTER_OPEN.
     *
     * @throws \yii\db\Exception any error of the statement but 1193, after it closed the connection
     */
    public static function apply(Event $event): void
    {
        $connection = $event->sender;
        if (!$connection instanceof Connection) {
            throw new \LogicException(sprintf(self::NOT_A_CONNECTION, get_debug_type($connection)));
        }
        try {
            $connection->createCommand(self::SNAPSHOT_ISOLATION_OFF)->execute();
        } catch (\yii\db\Exception $e) {
            if (DbErrorSummary::of($e)[2] !== self::UNKNOWN_SYSTEM_VARIABLE) {
                $connection->close();
                throw $e;
            }
        }
    }
}

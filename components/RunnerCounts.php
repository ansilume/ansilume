<?php

declare(strict_types=1);

namespace app\components;

use app\models\Runner;
use app\models\RunnerGroup;
use yii\db\Connection;

/**
 * How many runners are registered and how many of them reported within
 * RunnerGroup::STALE_AFTER seconds: what GET /health and GET /metrics show.
 *
 * Both endpoints answer even when the database cannot be read, so a
 * failed count is reported as no runners at all.
 */
class RunnerCounts
{
    /**
     * @param Connection|null $db the connection to count with, the runner table's own when null
     */
    public function __construct(private readonly ?Connection $db = null)
    {
    }

    /**
     * @return array{total: int, online: int, offline: int}
     */
    public function count(): array
    {
        try {
            $cutoff = time() - RunnerGroup::STALE_AFTER;
            $total = (int)Runner::find()->count('*', $this->db);
            $online = (int)Runner::find()->where(['>=', 'last_seen_at', $cutoff])->count('*', $this->db);

            return [
                'total' => $total,
                'online' => $online,
                'offline' => $total - $online,
            ];
        } catch (\Throwable) {
            return ['total' => 0, 'online' => 0, 'offline' => 0];
        }
    }
}

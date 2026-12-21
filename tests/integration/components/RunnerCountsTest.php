<?php

declare(strict_types=1);

namespace app\tests\integration\components;

use app\components\RunnerCounts;
use app\models\RunnerGroup;
use app\tests\integration\DbTestCase;
use yii\db\Connection;

/**
 * The runner counts that GET /health and GET /metrics report: registered
 * runners, those seen within RunnerGroup::STALE_AFTER, and the rest.
 */
class RunnerCountsTest extends DbTestCase
{
    /**
     * Counted on top of the runners the test database already holds, so that
     * a runner another run left behind changes nothing.
     */
    public function testRunnersSeenWithinTheStaleWindowAreOnlineAndTheRestOffline(): void
    {
        $before = (new RunnerCounts())->count();
        $user = $this->createUser();
        $group = $this->createRunnerGroup($user->id);
        $this->runnerLastSeenAt((int)$group->id, $user->id, time());
        $this->runnerLastSeenAt((int)$group->id, $user->id, time() - RunnerGroup::STALE_AFTER + 30);
        $this->runnerLastSeenAt((int)$group->id, $user->id, time() - RunnerGroup::STALE_AFTER - 30);
        $this->runnerLastSeenAt((int)$group->id, $user->id, null);

        $this->assertSame(
            ['total' => $before['total'] + 4, 'online' => $before['online'] + 2, 'offline' => $before['offline'] + 2],
            (new RunnerCounts())->count()
        );
    }

    public function testACountThatFailsIsReportedAsNoRunners(): void
    {
        $user = $this->createUser();
        $group = $this->createRunnerGroup($user->id);
        $this->runnerLastSeenAt((int)$group->id, $user->id, time());

        $unreachable = new Connection(['dsn' => 'nodriver:host=nowhere']);

        $this->assertSame(['total' => 0, 'online' => 0, 'offline' => 0], (new RunnerCounts($unreachable))->count());
    }

    private function runnerLastSeenAt(int $groupId, int $userId, ?int $lastSeenAt): void
    {
        $runner = $this->createRunner($groupId, $userId);
        $runner->last_seen_at = $lastSeenAt;
        $runner->save(false);
    }
}

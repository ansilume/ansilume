<?php

declare(strict_types=1);

namespace app\tests\unit\components;

use app\components\SessionMerge;
use PHPUnit\Framework\TestCase;

/**
 * What one request changed in a session, stored on top of what other
 * requests stored meanwhile (RedisSession::close()).
 */
final class SessionMergeTest extends TestCase
{
    private const FLASH = '__flash';

    /**
     * Regression: the debug toolbar request of a page that showed a flash
     * removed it and wrote back the session it had read, without the flash
     * that a form's POST set meanwhile (assigned-role.spec.ts, eb3a48d).
     */
    public function testRegressionAShownFlashGoesAndANewOneOfAnotherRequestStays(): void
    {
        $read = ['__id' => 1, self::FLASH => ['created' => 1], 'created' => 'User created.'];
        $mine = ['__id' => 1, self::FLASH => []];
        $stored = ['__id' => 1, self::FLASH => ['created' => 1, 'updated' => -1], 'created' => 'User created.', 'updated' => 'User updated.'];

        $this->assertSame(
            ['__id' => 1, self::FLASH => ['updated' => -1], 'updated' => 'User updated.'],
            SessionMerge::of($read, $mine, $stored, self::FLASH),
        );
    }

    public function testTheRequestsOwnChangesWin(): void
    {
        $read = ['a' => 1, 'b' => 2, 'c' => 3];
        $mine = ['a' => 10, 'c' => 3, 'd' => 4];
        $stored = ['a' => 5, 'b' => 2, 'c' => 30, 'e' => 6];

        $this->assertSame(['a' => 10, 'c' => 30, 'e' => 6, 'd' => 4], SessionMerge::of($read, $mine, $stored, self::FLASH));
    }

    /** A sign-out destroyed the session meanwhile: the sign-in, which the request did not change, stays gone. */
    public function testASessionDestroyedMeanwhileKeepsOnlyTheRequestsChanges(): void
    {
        $read = ['__id' => 7, 'returnUrl' => '/job/index'];
        $mine = ['__id' => 7, 'returnUrl' => '/job/index', 'filter' => 'failed'];

        $this->assertSame(['filter' => 'failed'], SessionMerge::of($read, $mine, [], self::FLASH));
        $this->assertSame([], SessionMerge::of($read, $read, [], self::FLASH));
    }

    /** A value that only another request changed keeps that change, a nested one too. */
    public function testValuesAreComparedWhole(): void
    {
        $read = ['list' => [1, 2], 'n' => 1];
        $mine = ['list' => [1, 2], 'n' => '1'];
        $stored = ['list' => [1, 2, 3], 'n' => 1];

        $this->assertSame(['list' => [1, 2, 3], 'n' => '1'], SessionMerge::of($read, $mine, $stored, self::FLASH));
    }

    /** Flash counters that are no list are merged as any value. */
    public function testFlashCountersThatAreNoListAreTakenWhole(): void
    {
        $this->assertSame([self::FLASH => []], SessionMerge::of([self::FLASH => 'x'], [self::FLASH => []], [self::FLASH => 'x'], self::FLASH));
        $this->assertSame([self::FLASH => ['a' => 1]], SessionMerge::of([], [self::FLASH => ['a' => 1]], [self::FLASH => []], self::FLASH));
    }
}

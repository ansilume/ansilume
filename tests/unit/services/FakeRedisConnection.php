<?php

declare(strict_types=1);

namespace app\tests\unit\services;

use yii\redis\Connection;

/**
 * In-memory fake of yii\redis\Connection that records executed commands
 * and emulates INCR/DECR/EXPIRE/GET/DEL/SCAN. Used by the TotpRateLimiter and LoginRateLimiter tests to
 * exercise the atomic Redis branch without requiring a live Redis server.
 *
 * EXPIRE sets a deadline on a clock of its own, which {@see tick()} moves
 * on: a key whose deadline passed is gone, as in Redis.
 */
class FakeRedisConnection extends Connection
{
    /** @var array<int, array{0: string, 1: array<int, mixed>}> */
    public array $commands = [];

    /** @var array<string, int> */
    private array $store = [];

    /** @var array<string, int> the deadline of a key, on {@see $now} */
    private array $deadlines = [];

    /** The fake clock, in seconds. */
    private int $now = 0;

    /**
     * Move the clock on by $seconds; keys whose deadline passed expire.
     */
    public function tick(int $seconds): void
    {
        $this->now += $seconds;
        foreach ($this->deadlines as $key => $deadline) {
            if ($deadline <= $this->now) {
                unset($this->store[$key], $this->deadlines[$key]);
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        parent::__construct($config);
    }

    /**
     * @param string $name
     * @param array<int, mixed> $params
     * @return mixed
     */
    public function executeCommand($name, $params = [])
    {
        $this->commands[] = [$name, $params];
        $key = (string)($params[0] ?? '');
        switch ($name) {
            case 'INCR':
                $this->store[$key] = ($this->store[$key] ?? 0) + 1;
                return $this->store[$key];
            case 'DECR':
                $this->store[$key] = ($this->store[$key] ?? 0) - 1;
                return $this->store[$key];
            case 'EXPIRE':
                if (!isset($this->store[$key])) {
                    return 0;
                }
                $this->deadlines[$key] = $this->now + (int)($params[1] ?? 0);
                return 1;
            case 'GET':
                return isset($this->store[$key]) ? (string)$this->store[$key] : null;
            case 'DEL':
                $existed = isset($this->store[$key]);
                unset($this->store[$key], $this->deadlines[$key]);
                return $existed ? 1 : 0;
            case 'SCAN':
                $pattern = (string)($params[2] ?? '*');
                return ['0', array_values(array_filter(array_map('strval', array_keys($this->store)), static fn (string $k): bool => fnmatch($pattern, $k)))];
            case 'SET':
                $this->store[$key] = (int)($params[1] ?? 0);
                return 'OK';
        }
        return null;
    }

    public function open(): void
    {
        // No-op — never opens a real socket.
    }

    public function close(): void
    {
        // No-op
    }
}

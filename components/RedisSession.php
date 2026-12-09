<?php

declare(strict_types=1);

namespace app\components;

use yii\redis\ConnectionInterface;
use yii\redis\Session;

/**
 * The session in Redis, which a request writes back only with what it
 * changed itself.
 *
 * yii2-redis wrote back at the end of every request the whole session it
 * had read: two requests of one session that overlapped lost what the one
 * that ended first wrote. The debug toolbar request, which the page that a
 * form led to loads after it, ended after the next POST and dropped its
 * flash (`User "…" updated.` was missing in the E2E run of eb3a48d), and so
 * can a second tab or the poll of a workflow run's page, which could also
 * bring back the sign-in of a session that a sign-out destroyed meanwhile.
 *
 * Now a request that changed nothing only refreshes the expiry
 * (SessionTimestampHandler), and one that changed something, while another
 * request changed the stored session, stores its own changes on top of the
 * stored session (SessionMerge), unless its session ID changed (a sign-in
 * regenerates it). An empty session is not stored; a stored session that
 * does not decode is destroyed, as PHP does at a request's start. Between the merge's read
 * and the write nothing locks: a request that ends within that moment can
 * still be lost.
 */
class RedisSession extends Session
{
    /** @var array<array-key, mixed>|null the session as the request read it */
    private ?array $readValues = null;

    /** The stored data as the request read it. */
    private ?string $readData = null;

    /** The session ID whose data readData holds. */
    private string $readDataId = '';

    /** The session ID the request started with. */
    private string $readId = '';

    /**
     * Refreshes the expiry of a stored session, which a request read and
     * did not change; a session that is gone meanwhile stays gone.
     *
     * @return bool whether the session was there
     */
    public function touchSession(string $id): bool
    {
        return (int)$this->connection()->executeCommand('EXPIRE', [$this->calculateKey($id), $this->getTimeout()]) === 1;
    }

    /**
     * Session read handler: keeps what it read, which close() compares
     * with what is stored then.
     *
     * @param string $id session ID
     * @return string the session data
     */
    public function readSession($id)
    {
        $data = (string)parent::readSession($id);
        $this->readData = $data;
        $this->readDataId = (string)$id;

        return $data;
    }

    /**
     * Session write handler: an empty session is removed, not stored, so
     * that a request whose session another request destroyed meanwhile
     * does not store it anew.
     *
     * @param string $id session ID
     * @param string $data session data
     * @return bool whether the session was written
     */
    public function writeSession($id, #[\SensitiveParameter] $data)
    {
        if ((string)$data === '') {
            $this->connection()->executeCommand('DEL', [$this->calculateKey((string)$id)]);
            return true;
        }

        return parent::writeSession($id, $data);
    }

    /**
     * Stores the request's changes on top of what other requests stored
     * meanwhile, then writes and closes the session.
     */
    public function close(): void
    {
        if ($this->getIsActive()) {
            $this->mergeStoredSession();
        }
        parent::close();
    }

    protected function registerSessionHandler(): void
    {
        if ($this->handler === null) {
            $this->handler = new SessionTimestampHandler($this);
        }
        parent::registerSessionHandler();
    }

    /** Runs right after the session started: keeps the session as it was read. */
    protected function updateFlashCounters(): void
    {
        $this->readValues = $_SESSION;
        $this->readId = (string)session_id();
        parent::updateFlashCounters();
    }

    private function mergeStoredSession(): void
    {
        $id = (string)session_id();
        if ($this->readValues === null || $this->readData === null || $id !== $this->readId || $id !== $this->readDataId) {
            return;
        }
        $stored = (string)parent::readSession($id);
        if ($stored === $this->readData) {
            return;
        }
        $mine = $_SESSION;
        $_SESSION = [];
        if (!$this->decode($stored)) {
            return;
        }
        $_SESSION = SessionMerge::of($this->readValues, $mine, $_SESSION, $this->flashParam);
        $this->readValues = null;
    }

    /**
     * Decodes the stored session into $_SESSION. PHP destroys a session
     * whose data it cannot decode, and warns, which the error handler would
     * turn into an exception at the end of the request: the warning of this
     * one call is kept from it, and the session stays destroyed, as it
     * would at the next request's start.
     */
    private function decode(#[\SensitiveParameter] string $stored): bool
    {
        set_error_handler(static fn (): bool => true);
        try {
            return session_decode($stored);
        } finally {
            restore_error_handler();
        }
    }

    private function connection(): ConnectionInterface
    {
        $redis = $this->redis;
        if (!$redis instanceof ConnectionInterface) {
            throw new \LogicException('RedisSession::$redis is no connection after init().');
        }

        return $redis;
    }
}

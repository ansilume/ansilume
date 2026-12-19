<?php

declare(strict_types=1);

namespace app\components;

use yii\web\SessionHandler;

/**
 * The session handler of RedisSession: with updateTimestamp(), PHP's
 * session.lazy_write writes a session only when the request changed it,
 * and refreshes the expiry of one it did not change (RedisSession says why).
 * With session.use_strict_mode PHP asks the parent's validateId() (Yii
 * 2.0.56 and later) whether a session ID is stored, which asks
 * RedisSession::sessionIdExists(), and replaces an ID that no session has.
 */
class SessionTimestampHandler extends SessionHandler implements \SessionUpdateTimestampHandlerInterface
{
    public function __construct(private readonly RedisSession $redisSession)
    {
        parent::__construct($redisSession);
    }

    /**
     * Refreshes the expiry of the session the request read and did not
     * change, instead of writing back what it read: a session that another
     * request changed meanwhile keeps that change, and one that another
     * request destroyed stays destroyed. The data, which can hold a pending
     * TOTP secret or a return URL, is not needed.
     */
    public function updateTimestamp(string $id, #[\SensitiveParameter] string $data): bool
    {
        $this->redisSession->touchSession($id);

        return true;
    }
}

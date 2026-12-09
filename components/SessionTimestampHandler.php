<?php

declare(strict_types=1);

namespace app\components;

use yii\web\SessionHandler;

/**
 * The session handler of RedisSession: with updateTimestamp(), PHP's
 * session.lazy_write writes a session only when the request changed it,
 * and refreshes the expiry of one it did not change (RedisSession says why).
 */
class SessionTimestampHandler extends SessionHandler implements \SessionUpdateTimestampHandlerInterface
{
    public function __construct(private readonly RedisSession $redisSession)
    {
        parent::__construct($redisSession);
    }

    /**
     * Whether a session with the ID is stored: PHP asks it with
     * session.use_strict_mode, to replace an ID that no session has.
     */
    public function validateId(string $id): bool
    {
        return $this->redisSession->sessionIdExists($id);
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

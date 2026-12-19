<?php

declare(strict_types=1);

namespace app\services;

use yii\base\Component;
use yii\redis\Cache as RedisCache;
use yii\caching\CacheInterface;
use yii\redis\Connection as RedisConnection;

/**
 * Throttles password sign-ins, local and LDAP alike, per username, per
 * directory account and per client IP address.
 *
 * Every sign-in takes a slot of its username's and of its IP address's
 * window before any password is checked ({@see attempt()}); the username of
 * a local account counts per client address (see below). A directory
 * sign-in a slot of its directory account's window once the user search
 * found the entry, before the bind ({@see attemptAccount()}): once the
 * username or the account has had {@see $maxFailuresPerUsername} attempts,
 * or the address {@see $maxFailuresPerIp} failed ones, within
 * {@see $windowSeconds}, the sign-in is refused without asking the
 * directory or checking a password, with the error of a wrong password. A
 * successful sign-in frees its slots and the windows of its username and
 * account ({@see succeeded()}), so only failures count.
 *
 * Up to 2.18.0 nothing throttled sign-ins: one client locked an Active
 * Directory account out (the domain's lockout threshold, 10 bad passwords
 * by default) within a second, through Ansilume, and could guess passwords
 * at about 1000 a minute. The default per username (5) stays below the
 * usual AD lockout threshold, so throttled guesses never reach the domain
 * controller. A slot is taken with Redis's INCR before the check, so
 * parallel requests cannot pass the limit together.
 *
 * The window slides: every attempt starts it again, as Active Directory's
 * "Reset account lockout counter after" runs from the last bad password. A
 * counter of an account is the same whatever name the user typed for it:
 * with a user filter that takes the sAMAccountName and the user principal
 * name, each name had a budget of its own, and the two together locked the
 * account out (AD campaign, N1). Up to then the window also ran from the
 * first attempt, and a burst at its end and one at the start of the next
 * reached the directory with twice the limit.
 *
 * A local account's name counts per client address: its sign-in binds to
 * no directory whose lockout it must protect, and a counter of the name
 * alone let whoever knows it keep it refused, the right password too, for
 * as long as they sent one attempt per window from anywhere (review of the
 * AD campaign: the only superadmin of an installation without LDAP stayed
 * locked out until a shell cleared the counter). Each address still has
 * {@see $maxFailuresPerUsername} attempts of the name and
 * {@see $maxFailuresPerIp} failures in all.
 *
 * 0 turns a limit off. The address is the one Yii's request gives: the
 * peer of the bundled nginx, or the client that X-Forwarded-For names when
 * the peer is one of TRUSTED_PROXIES ({@see \app\components\TrustedProxies}).
 * Behind a proxy that is not trusted, every client has the proxy's address
 * and the per-IP limit counts them all together. `php yii login/unthrottle`
 * clears counters ({@see clearUsername()}, {@see clearAccount()},
 * {@see clearIp()}, {@see clearAll()}).
 */
class LoginRateLimiter extends Component
{
    /** Sign-in attempts of one username per window before it is throttled; 0: no limit. */
    public int $maxFailuresPerUsername = 5;

    /** Failed sign-ins from one IP address per window before it is throttled; 0: no limit. */
    public int $maxFailuresPerIp = 100;

    /** The window, in seconds, from the last counted attempt of a counter. */
    public int $windowSeconds = 900;

    private const USER_PREFIX = 'login_user_';

    private const IP_PREFIX = 'login_ip_';

    private const ACCOUNT_PREFIX = 'login_account_';

    /** How many keys one SCAN of {@see clearAll()} asks Redis for. */
    private const SCAN_COUNT = 1000;

    /**
     * The whole number of the environment variable $name, or $default when
     * it is unset or empty; a value that is no whole number of 0 or more
     * keeps the default too.
     */
    public static function setting(string $name, int $default): int
    {
        $value = getenv($name);
        if (!is_string($value) || preg_match('/^\s*(\d{1,9})\s*$/', $value, $match) !== 1) {
            return $default;
        }
        return (int)$match[1];
    }

    /**
     * Take a slot for a sign-in of $username from $ip. False when the
     * username or the address has used up its window: the sign-in is then
     * refused without any password check. $localAccount: $username names a
     * local account, whose attempts count per client address.
     */
    public function attempt(string $username, ?string $ip, bool $localAccount = false): bool
    {
        $allowed = true;
        foreach ($this->keys($username, $ip, $localAccount) as $key => $max) {
            if ($this->increment($key) > $max) {
                $allowed = false;
            }
        }
        return $allowed;
    }

    /**
     * Take a slot of the directory account $account (the entry's UID, else
     * its DN), counted with the limit of a username, once the user search
     * found the entry and before the bind. False when the account has used
     * up its window, whatever name the earlier attempts typed: the sign-in
     * is then refused without the bind.
     */
    public function attemptAccount(string $account): bool
    {
        if ($this->maxFailuresPerUsername <= 0 || trim($account) === '') {
            return true;
        }
        return $this->increment(self::accountKey($account)) <= $this->maxFailuresPerUsername;
    }

    /**
     * A sign-in of $username from $ip succeeded: the windows of the username
     * (also its window of this address) and of the directory account
     * $account (when one was counted) start again and the address's slot is
     * given back.
     */
    public function succeeded(string $username, ?string $ip, ?string $account = null): void
    {
        if ($this->maxFailuresPerUsername > 0) {
            $this->forget(self::userKey($username));
            $this->forget(self::userAddressKey($username, $ip));
        }
        if ($this->maxFailuresPerIp > 0 && $ip !== null && $ip !== '') {
            $this->decrement(self::ipKey($ip));
        }
        if ($account !== null && trim($account) !== '') {
            $this->forget(self::accountKey($account));
        }
    }

    /**
     * Clear the counter of the typed username $username, and in Redis its
     * counters per client address (of a local account). True when there was
     * one.
     */
    public function clearUsername(string $username): bool
    {
        $cleared = $this->forget(self::userKey($username));
        $redis = $this->getRedisConnection();
        if ($redis !== null && $this->deleteMatching($redis, self::userKey($username) . '_*') > 0) {
            $cleared = true;
        }
        return $cleared;
    }

    /**
     * Clear the counter of the directory account $account (its UID, else
     * its DN). True when there was one.
     */
    public function clearAccount(string $account): bool
    {
        return $this->forget(self::accountKey($account));
    }

    /**
     * Clear the counter of the client address $ip, as Yii's request gives
     * it. True when there was one.
     */
    public function clearIp(string $ip): bool
    {
        return $this->forget(self::ipKey($ip));
    }

    /**
     * Clear every counter of the throttle: the number cleared, or null when
     * the cache is not Redis, whose keys cannot be listed.
     */
    public function clearAll(): ?int
    {
        $redis = $this->getRedisConnection();
        if ($redis === null) {
            return null;
        }
        $cleared = 0;
        foreach ([self::USER_PREFIX, self::IP_PREFIX, self::ACCOUNT_PREFIX] as $prefix) {
            $cleared += $this->deleteMatching($redis, $prefix . '*');
        }
        return $cleared;
    }

    /**
     * Delete every key of Redis that matches the glob $pattern: the number
     * deleted.
     */
    private function deleteMatching(RedisConnection $redis, string $pattern): int
    {
        $deleted = 0;
        $cursor = '0';
        do {
            $reply = $redis->executeCommand('SCAN', [$cursor, 'MATCH', $pattern, 'COUNT', self::SCAN_COUNT]);
            $cursor = is_array($reply) ? (string)($reply[0] ?? '0') : '0';
            $keys = is_array($reply) && is_array($reply[1] ?? null) ? $reply[1] : [];
            foreach ($keys as $key) {
                $deleted += (int)$redis->executeCommand('DEL', [(string)$key]);
            }
        } while ($cursor !== '0');
        return $deleted;
    }

    /**
     * The counters of a sign-in and their limits; a limit of 0 has none.
     *
     * @return array<string, int>
     */
    private function keys(string $username, ?string $ip, bool $localAccount): array
    {
        $keys = [];
        if ($this->maxFailuresPerUsername > 0) {
            $key = $localAccount ? self::userAddressKey($username, $ip) : self::userKey($username);
            $keys[$key] = $this->maxFailuresPerUsername;
        }
        if ($this->maxFailuresPerIp > 0 && $ip !== null && $ip !== '') {
            $keys[self::ipKey($ip)] = $this->maxFailuresPerIp;
        }
        return $keys;
    }

    private static function userKey(string $username): string
    {
        return self::USER_PREFIX . hash('sha256', mb_strtolower(trim($username), 'UTF-8'));
    }

    /**
     * The counter of the name of a local account from the client address
     * $ip: the name's key, `_` and the address's hash, so that
     * {@see clearUsername()} finds it.
     */
    private static function userAddressKey(string $username, ?string $ip): string
    {
        return self::userKey($username) . '_' . hash('sha256', (string)$ip);
    }

    private static function ipKey(string $ip): string
    {
        return self::IP_PREFIX . hash('sha256', $ip);
    }

    private static function accountKey(string $account): string
    {
        return self::ACCOUNT_PREFIX . hash('sha256', mb_strtolower(trim($account), 'UTF-8'));
    }

    /**
     * Count an attempt and start the counter's window again: the window
     * slides from the last attempt (up to the AD campaign it ran from the
     * first, so a burst at its end and one after it counted apart).
     */
    private function increment(string $key): int
    {
        $redis = $this->getRedisConnection();
        if ($redis !== null) {
            $count = (int)$redis->executeCommand('INCR', [$key]);
            $redis->executeCommand('EXPIRE', [$key, $this->windowSeconds]);
            return $count;
        }
        $cache = $this->cache();
        $raw = $cache->get($key);
        $count = (is_int($raw) ? $raw : 0) + 1;
        $cache->set($key, $count, $this->windowSeconds);
        return $count;
    }

    private function decrement(string $key): void
    {
        $redis = $this->getRedisConnection();
        if ($redis !== null) {
            // A window that ended meanwhile leaves no counter: DECR would
            // make one of -1 that never expires.
            if ((int)$redis->executeCommand('DECR', [$key]) < 0) {
                $redis->executeCommand('DEL', [$key]);
            }
            return;
        }
        $cache = $this->cache();
        $raw = $cache->get($key);
        $cache->set($key, max(0, (is_int($raw) ? $raw : 0) - 1), $this->windowSeconds);
    }

    /**
     * Remove a counter; true when there was one.
     */
    private function forget(string $key): bool
    {
        $redis = $this->getRedisConnection();
        if ($redis !== null) {
            return (int)$redis->executeCommand('DEL', [$key]) > 0;
        }
        $cache = $this->cache();
        $existed = $cache->exists($key);
        $cache->delete($key);
        return $existed;
    }

    private function cache(): CacheInterface
    {
        /** @var CacheInterface $cache */
        $cache = \Yii::$app->cache;
        return $cache;
    }

    /**
     * The Redis connection of the cache, or null when the cache is not
     * Redis (the tests' ArrayCache). Protected so tests can replace it.
     */
    protected function getRedisConnection(): ?RedisConnection
    {
        $cache = \Yii::$app->cache;
        if (!$cache instanceof RedisCache) {
            return null;
        }
        $redis = $cache->redis;
        return $redis instanceof RedisConnection ? $redis : null;
    }
}

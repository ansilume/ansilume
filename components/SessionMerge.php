<?php

declare(strict_types=1);

namespace app\components;

/**
 * Merges what one request changed in a session into the session as other
 * requests left it meanwhile (RedisSession::close()): each key the request
 * set, changed or removed takes the request's value, every other key keeps
 * the stored one. The flash counters are merged flash by flash, as two
 * requests that each set or show a flash both change that one key.
 *
 * Regression: the debug toolbar request of a page that showed a flash
 * removes the flash, a change, and wrote back the whole session it had read:
 * a form's POST that ended meanwhile lost its flash (`User "…" updated.`,
 * tests/e2e/tests/users/assigned-role.spec.ts in the CI run of eb3a48d).
 */
final class SessionMerge
{
    /**
     * @param array<array-key, mixed> $read the session as the request read it
     * @param array<array-key, mixed> $mine the session as the request leaves it
     * @param array<array-key, mixed> $stored the session as it is stored now
     * @param string $flashParam the key of the flash counters (yii\web\Session::$flashParam)
     * @return array<array-key, mixed> the session to store
     */
    public static function of(array $read, array $mine, array $stored, string $flashParam): array
    {
        $merged = self::level($read, $mine, $stored);
        $myFlashes = $mine[$flashParam] ?? null;
        $storedFlashes = $stored[$flashParam] ?? null;
        if (is_array($myFlashes) && is_array($storedFlashes)) {
            $readFlashes = $read[$flashParam] ?? null;
            $merged[$flashParam] = self::level(is_array($readFlashes) ? $readFlashes : [], $myFlashes, $storedFlashes);
        }

        return $merged;
    }

    /**
     * @param array<array-key, mixed> $read
     * @param array<array-key, mixed> $mine
     * @param array<array-key, mixed> $stored
     * @return array<array-key, mixed>
     */
    private static function level(array $read, array $mine, array $stored): array
    {
        $merged = $stored;
        foreach (array_keys($read + $mine) as $key) {
            if (!self::changed($read, $mine, $key)) {
                continue;
            }
            if (array_key_exists($key, $mine)) {
                $merged[$key] = $mine[$key];
            } else {
                unset($merged[$key]);
            }
        }

        return $merged;
    }

    /**
     * @param array<array-key, mixed> $read
     * @param array<array-key, mixed> $mine
     */
    private static function changed(array $read, array $mine, int|string $key): bool
    {
        if (array_key_exists($key, $read) !== array_key_exists($key, $mine)) {
            return true;
        }

        return serialize($read[$key] ?? null) !== serialize($mine[$key] ?? null);
    }
}

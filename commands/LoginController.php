<?php

declare(strict_types=1);

namespace app\commands;

use app\models\AuditLog;
use app\models\User;
use app\services\LoginRateLimiter;
use app\services\ldap\LdapAccountMatch;
use app\services\ldap\LdapLookupResult;
use app\services\ldap\LdapService;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Sign-in maintenance.
 *
 * Usage:
 *   php yii login/unthrottle <username>     — clear the throttle of a username and of its directory account
 *   php yii login/unthrottle --ip=<address> — clear the throttle of a client address
 *   php yii login/unthrottle --all          — clear every counter of the throttle
 *
 * Whoever knows the name of a directory user can keep its sign-in throttled
 * (LOGIN_MAX_FAILURES attempts per LOGIN_FAILURE_WINDOW; a local account's
 * name counts per client address), and behind a proxy that is not one of
 * TRUSTED_PROXIES every client shares one address, whose limit
 * (LOGIN_MAX_FAILURES_PER_IP) a few wrong passwords of anyone used up for
 * every sign-in, the local superadmin's too: up to the AD campaign only
 * waiting, or a command in Redis, ended that. Every run that clears is
 * audited as user.login.unthrottled, with no user, as the console has none.
 */
class LoginController extends Controller
{
    /** login/unthrottle names no target, or more than one. */
    public const UNTHROTTLE_USAGE = 'Name exactly one of: a username, --ip=<address>, --all.';

    /** sprintf(): the value of --ip, which is no IP address. */
    public const INVALID_IP = 'Not an IP address: %s';

    /** sprintf(): the username as typed or of its account, then CLEARED or NO_COUNTER. */
    public const USERNAME_LINE = 'Username %s: %s';

    /** sprintf(): the directory account (its LDAP UID or DN), then CLEARED or NO_COUNTER. */
    public const ACCOUNT_LINE = 'Directory account %s: %s';

    /** sprintf(): the client address, then CLEARED or NO_COUNTER. */
    public const ADDRESS_LINE = 'Address %s: %s';

    /** A counter was there and is cleared. */
    public const CLEARED = 'cleared';

    /** No counter was there: nothing throttled it. */
    public const NO_COUNTER = 'no counter';

    /** sprintf(): how many counters --all cleared. */
    public const ALL_CLEARED = 'Cleared %d counter(s) of the sign-in throttle.';

    /** --all while the cache is not Redis, whose keys alone can be listed. */
    public const ALL_NEEDS_REDIS = 'The counters can be listed only in the Redis cache: clear them by username or --ip.';

    /** sprintf(): the username, then why the directory could not be asked. */
    public const DIRECTORY_NOT_ASKED = 'The directory could not be asked for the account of %s (%s): use --all to clear its directory account too.';

    /**
     * A username's counter counts what was typed: the other names of the
     * same user keep theirs.
     */
    public const OTHER_NAMES = 'Other names the user may type (such as the user principal name) keep their counters: clear them too, or use --all.';

    /** Clear the throttle of a client address (login/unthrottle). */
    public string $ip = '';

    /** Clear every counter of the throttle (login/unthrottle). */
    public bool $all = false;

    /**
     * @return list<string>
     */
    public function options($actionID): array
    {
        $options = parent::options($actionID);
        if ($actionID === 'unthrottle') {
            $options[] = 'ip';
            $options[] = 'all';
        }
        return array_values($options);
    }

    /**
     * Clear counters of the sign-in throttle: those of a username (the name
     * as typed, the name of its Ansilume account, and its directory account,
     * from the account's stored LDAP UID and DN and, while LDAP is enabled,
     * from the directory), of a client address (--ip, as the audit log
     * records it), or all of them (--all, Redis only). Exits with 64 (USAGE)
     * unless exactly one is named, 65 (DATAERR) for an --ip that is no
     * address, 78 (CONFIG) for --all without Redis.
     */
    public function actionUnthrottle(string $username = ''): int
    {
        $username = trim($username);
        $named = ($username !== '' ? 1 : 0) + ($this->ip !== '' ? 1 : 0) + ($this->all ? 1 : 0);
        if ($named !== 1) {
            $this->stderr(self::UNTHROTTLE_USAGE . "\n");
            return ExitCode::USAGE;
        }
        $limiter = $this->limiter();
        if ($this->all) {
            return $this->unthrottleAll($limiter);
        }
        if ($this->ip !== '') {
            return $this->unthrottleIp($limiter, $this->ip);
        }
        return $this->unthrottleUsername($limiter, $username);
    }

    private function unthrottleAll(LoginRateLimiter $limiter): int
    {
        $cleared = $limiter->clearAll();
        if ($cleared === null) {
            $this->stderr(self::ALL_NEEDS_REDIS . "\n");
            return ExitCode::CONFIG;
        }
        $this->stdout(sprintf(self::ALL_CLEARED, $cleared) . "\n");
        $this->audit(null, ['all' => true, 'cleared' => $cleared]);
        return ExitCode::OK;
    }

    private function unthrottleIp(LoginRateLimiter $limiter, string $ip): int
    {
        $packed = filter_var(trim($ip), FILTER_VALIDATE_IP) !== false ? inet_pton(trim($ip)) : false;
        $address = $packed !== false ? inet_ntop($packed) : false;
        if ($address === false) {
            $this->stderr(sprintf(self::INVALID_IP, $ip) . "\n");
            return ExitCode::DATAERR;
        }
        $cleared = $limiter->clearIp($address);
        $this->line(self::ADDRESS_LINE, $address, $cleared);
        $this->audit(null, ['ip' => $address, 'cleared' => $cleared ? 1 : 0]);
        return ExitCode::OK;
    }

    private function unthrottleUsername(LoginRateLimiter $limiter, string $username): int
    {
        $account = LdapAccountMatch::accountNamed($username);
        $names = [mb_strtolower($username, 'UTF-8') => $username];
        if ($account !== null) {
            $names += [mb_strtolower((string)$account->username, 'UTF-8') => (string)$account->username];
        }
        $cleared = 0;
        foreach ($names as $name) {
            $done = $limiter->clearUsername($name);
            $this->line(self::USERNAME_LINE, $name, $done);
            $cleared += $done ? 1 : 0;
        }
        foreach ($this->directoryAccounts($account, $username) as $directoryAccount) {
            $done = $limiter->clearAccount($directoryAccount);
            $this->line(self::ACCOUNT_LINE, $directoryAccount, $done);
            $cleared += $done ? 1 : 0;
        }
        $this->stdout(self::OTHER_NAMES . "\n");
        $this->audit($account, ['username' => $username, 'cleared' => $cleared]);
        return ExitCode::OK;
    }

    /**
     * The keys of the directory account of $username: the LDAP UID and DN
     * its Ansilume account stores, and, while LDAP is enabled, the UID of
     * the entry the directory finds now (LdapEntry::uid(), as the sign-in
     * counts it).
     *
     * @return list<string>
     */
    private function directoryAccounts(?User $account, string $username): array
    {
        $keys = $account !== null && $account->auth_source === User::AUTH_SOURCE_LDAP
            ? [(string)$account->ldap_uid, (string)$account->ldap_dn]
            : [];
        $ldap = \Yii::$app->has('ldapService') ? \Yii::$app->get('ldapService') : null;
        if ($ldap instanceof LdapService && $ldap->isEnabled()) {
            $found = $ldap->lookup($username);
            if ($found->user !== null) {
                $keys[] = $found->user->uid;
            } elseif ($found->outcome !== LdapLookupResult::MISSING && $found->outcome !== LdapLookupResult::DISABLED) {
                $this->stderr(sprintf(self::DIRECTORY_NOT_ASKED, $username, (string)$found->error) . "\n");
            }
        }
        return array_values(array_unique(array_filter($keys, static fn (string $key): bool => $key !== '')));
    }

    private function line(string $pattern, string $counter, bool $cleared): void
    {
        $this->stdout(sprintf($pattern, $counter, $cleared ? self::CLEARED : self::NO_COUNTER) . "\n");
    }

    /**
     * @param array<string, string|int|bool> $context
     */
    private function audit(?User $account, array $context): void
    {
        /** @var \app\services\AuditService $audit */
        $audit = \Yii::$app->get('auditService');
        $audit->log(AuditLog::ACTION_USER_LOGIN_UNTHROTTLED, $account !== null ? 'user' : null, $account !== null ? (int)$account->id : null, null, $context);
    }

    private function limiter(): LoginRateLimiter
    {
        /** @var LoginRateLimiter $limiter */
        $limiter = \Yii::$app->get('loginRateLimiter');
        return $limiter;
    }
}

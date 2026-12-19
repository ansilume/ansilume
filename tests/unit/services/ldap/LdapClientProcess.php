<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\LdapConfig;
use app\services\ldap\PhpLdapClient;

/**
 * Runs an operation of PhpLdapClient in a child PHP process with a
 * deadline, so that a test of a call that can block (a domain controller
 * that never answers) fails when it blocks instead of blocking the suite.
 *
 * The child builds the client from LdapConfig::fromArray($params), runs
 * {@see operate()} and prints its result as JSON: whether the operation
 * succeeded, the client's last error and the seconds it took.
 */
final class LdapClientProcess
{
    /**
     * The result of $operation, or null when the child did not end within
     * $deadline seconds (it is killed then).
     *
     * @param array<string, mixed> $params
     * @param 'service-bind'|'user-bind'|'find-user'|'search-bases'|'service-bind-after-unverified'|'service-bind-after-user-bind' $operation
     * @return array{ok: bool, error: ?string, seconds: float}|null
     */
    public static function run(array $params, string $operation, int $deadline): ?array
    {
        $code = 'require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';'
            . ' echo json_encode(' . self::class . '::operate(' . var_export($params, true) . ', ' . var_export($operation, true) . '));';
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('could not start the LDAP client process');
        }
        stream_set_blocking($pipes[1], false);
        $output = '';
        $end = microtime(true) + $deadline;
        while (microtime(true) < $end) {
            $output .= (string)stream_get_contents($pipes[1]);
            if (!proc_get_status($process)['running']) {
                $output .= (string)stream_get_contents($pipes[1]);
                break;
            }
            usleep(50000);
        }
        $running = proc_get_status($process)['running'];
        if ($running) {
            proc_terminate($process, 9);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        if ($running) {
            return null;
        }
        $decoded = json_decode($output, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException("the LDAP client process answered no result: {$output}");
        }
        /** @var array{ok: bool, error: ?string, seconds: float} $decoded */
        return $decoded;
    }

    /**
     * Run by the child process.
     *
     * @param array<string, mixed> $params
     * @return array{ok: bool, error: ?string, seconds: float}
     */
    public static function operate(array $params, string $operation): array
    {
        $client = new PhpLdapClient(LdapConfig::fromArray($params));
        $start = microtime(true);
        $ok = match ($operation) {
            'service-bind' => $client->bindServiceAccount(),
            'user-bind' => $client->bindServiceAccount() && $client->bindAsUser('cn=jdoe,dc=test', 'secret'),
            'find-user' => $client->findUser('jdoe') !== null,
            'search-bases' => $client->hasReadableSearchBases(),
            // A connection without verification first, in the same process:
            // up to 2.18.0 it turned verification off for every later one.
            'service-bind-after-unverified' => (new PhpLdapClient(LdapConfig::fromArray(['verifyPeer' => 'false'] + $params)))->bindServiceAccount()
                && $client->bindServiceAccount(),
            // The service bind of the group search after a sign-in's user
            // bind, on the connection the user was bound on.
            'service-bind-after-user-bind' => $client->bindServiceAccount() && $client->bindAsUser('cn=jdoe,dc=test', 'secret')
                && $client->bindServiceAccount(),
            default => throw new \InvalidArgumentException($operation),
        };
        return ['ok' => $ok, 'error' => $client->getLastError(), 'seconds' => round(microtime(true) - $start, 2)];
    }
}

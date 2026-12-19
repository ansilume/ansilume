<?php

declare(strict_types=1);

namespace app\components;

/**
 * The proxies whose X-Forwarded-For Ansilume believes (TRUSTED_PROXIES): the
 * `trustedHosts` of Yii's request (config/web.php), so that the client
 * address of the audit log, the log lines and the sign-in throttle
 * (LoginRateLimiter) is the client's, not the proxy's.
 *
 * PHP gets the TCP peer of the bundled nginx as REMOTE_ADDR (fastcgi_params
 * passes `$remote_addr`), and nginx passes a client's X-Forwarded-For on as
 * it got it. Without TRUSTED_PROXIES no forwarding header is believed, and
 * every client behind a TLS proxy, a NAT or Docker's userland proxy has the
 * same address, so that 100 wrong passwords from anyone throttled every
 * sign-in, the local superadmin's too (AD campaign, N3).
 *
 * Only X-Forwarded-For is believed, and only from a peer within one of the
 * networks: Yii takes the right-most address of the header that is not
 * within them, so a header a client sent itself is believed from no client
 * and, behind a proxy that appends the address it got the request from,
 * only left of that address, which is ignored. X-Forwarded-Proto,
 * X-Forwarded-Host, X-Forwarded-Port and Forwarded stay unbelieved, so the
 * links Ansilume builds and its HSTS header do not change.
 *
 * The runner API's transport warning reads the forwarding headers with its
 * own networks (RUNNER_TRUSTED_NETWORKS, {@see RunnerTransportClassifier}).
 */
final class TrustedProxies
{
    /** The one forwarding header believed from a trusted proxy. */
    public const HEADER = 'X-Forwarded-For';

    /**
     * Yii's `trustedHosts` for TRUSTED_PROXIES (comma-separated IP addresses
     * or CIDR ranges): each valid entry trusts X-Forwarded-For only. Empty,
     * unset or without a valid entry: none, so no proxy is trusted.
     *
     * @return array<string, list<string>>
     */
    public static function trustedHosts(string $configured): array
    {
        $hosts = [];
        foreach (self::entries($configured) as $entry) {
            if (RunnerTransportClassifier::isNetwork($entry)) {
                $hosts[$entry] = [self::HEADER];
            }
        }
        return $hosts;
    }

    /**
     * The entries of TRUSTED_PROXIES that trustedHosts() ignores, as no IP
     * address or CIDR range.
     *
     * @return list<string>
     */
    public static function ignoredEntries(string $configured): array
    {
        return array_values(array_filter(
            self::entries($configured),
            static fn (string $entry): bool => !RunnerTransportClassifier::isNetwork($entry)
        ));
    }

    /**
     * @return list<string>
     */
    private static function entries(string $configured): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $configured)),
            static fn (string $entry): bool => $entry !== ''
        ));
    }
}

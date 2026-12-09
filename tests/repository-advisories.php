<?php

/**
 * Checks the packages of composer.lock, require-dev included, against the
 * security advisories their maintainers published in their GitHub
 * repositories, which composer audit does not know until GitHub reviewed
 * them (RepositoryAdvisories says why). The lint suite runs it, from the
 * root of the repository, and judges it by its exit code:
 *
 *   0  no advisory affects a locked package;
 *   1  "Found N repository advisories …", one line each;
 *   2  it did not complete (GitHub's rate limit, no answer, a package that is
 *      not on GitHub, a range it cannot read), with the reason.
 *
 * It reads the composer.lock of the repository, or the lock file its argument
 * names (an older one, to see what it would have found).
 *
 * An advisory that does not concern Ansilume goes into composer.json's
 * config.audit.ignore with its reason. GITHUB_TOKEN, when set, raises
 * GitHub's limit of 60 requests an hour without a token.
 */

declare(strict_types=1);

use app\tests\advisories\GitHubRepositoryAdvisories;
use app\tests\advisories\RepositoryAdvisories;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Sends a GET with curl: https only, no redirect but within api.github.com,
 * connect 10 s, total 30 s.
 *
 * @param list<string> $headers
 * @return array{status: int, headers: array<string, string>, body: string}
 */
$transport = static function (string $url, #[\SensitiveParameter] array $headers): array {
    $received = [];
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $received[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($handle);
    if (!is_string($body)) {
        throw new \RuntimeException(sprintf('%s: no answer from GitHub (curl error %d).', parse_url($url, PHP_URL_PATH), curl_errno($handle)));
    }

    return ['status' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'headers' => $received, 'body' => $body];
};

try {
    $root = dirname(__DIR__);
    $lockFile = (string)($_SERVER['argv'][1] ?? $root . '/composer.lock');
    $lock = json_decode((string)file_get_contents($lockFile), true, 512, JSON_THROW_ON_ERROR);
    $composerJson = json_decode((string)file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $packages = RepositoryAdvisories::packagesOf(is_array($lock) ? $lock : []);
    $ignored = RepositoryAdvisories::ignoredOf(is_array($composerJson) ? $composerJson : []);

    $client = new GitHubRepositoryAdvisories($transport, (string)getenv('GITHUB_TOKEN'));
    $advisories = [];
    foreach (array_unique(array_merge(...array_column($packages, 'repositories'))) as $repository) {
        $advisories[$repository] = $client->of($repository);
    }
    $result = RepositoryAdvisories::findings($packages, $advisories, $ignored, [$client, 'reviewed']);
} catch (\Throwable $e) {
    fwrite(STDOUT, 'The repository advisories could not be checked: ' . $e->getMessage() . "\n");
    exit(2);
}

foreach ($result['ignored'] as $line) {
    fwrite(STDOUT, $line . "\n");
}
if ($result['findings'] === []) {
    fwrite(STDOUT, sprintf("No repository advisory affects the %d locked packages (%d repositories).\n", count($packages), count($advisories)));
    exit(0);
}
$count = count($result['findings']);
fwrite(STDOUT, sprintf("Found %d repository %s affecting the locked packages:\n", $count, $count === 1 ? 'advisory' : 'advisories'));
foreach ($result['findings'] as $line) {
    fwrite(STDOUT, '  ' . $line . "\n");
}
exit(1);

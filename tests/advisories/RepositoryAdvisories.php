<?php

declare(strict_types=1);

namespace app\tests\advisories;

use Composer\Semver\VersionParser;

/**
 * Matches the repository security advisories of GitHub against the packages
 * of composer.lock, for the lint suite (tests/repository-advisories.php).
 *
 * composer audit reads the advisories of Packagist, which take GitHub's only
 * once GitHub reviewed them, and the lint suite audits only the packages of
 * require. A maintainer publishes an advisory in the package's repository
 * first, and it may stay unreviewed for weeks: on 2026-12-08 composer audit,
 * OSV and GitHub's advisory database knew none of those of vlucas/phpdotenv
 * 5.6.3 (four, published 2026-11-23), egulias/email-validator 4.0.4
 * (GHSA-9h5m-6mj8-8r36, high, 2026-11-22), predis/predis 3.7.0
 * (GHSA-8hxw-46gv-qcm9) and pdepend/pdepend 3.0.0 (GHSA-3v6p-9fw4-w68r),
 * which the lock held. Every package of the lock is checked, those of
 * require-dev too: they run in the suites and the CI.
 *
 * A package of a read-only split repository (symfony/yaml,
 * yiisoft/yii2-framework) is checked against the repository where its
 * maintainers publish the advisories too (PUBLISHED_IN).
 *
 * An advisory that does not concern Ansilume is listed in composer.json's
 * config.audit.ignore, with its reason, where composer audit reads it too.
 */
final class RepositoryAdvisories
{
    /** A package whose repository is not on GitHub cannot be checked. */
    public const NOT_ON_GITHUB = '%s: its repository is not on GitHub (%s), so its repository advisories cannot be read.';

    /** An entry of config.audit.ignore needs the reason why the advisory does not concern Ansilume. */
    public const IGNORE_WITHOUT_REASON = 'composer.json config.audit.ignore: %s names no reason.';

    /** A version range of an advisory that this check cannot read. */
    public const RANGE_UNREADABLE = '%s of %s: the version range "%s" cannot be read.';

    /** An owner/repository on GitHub. */
    private const REPOSITORY = '[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+';

    /**
     * Read-only split repositories, and the repository whose advisories
     * cover them: the first pattern that matches counts. Their own
     * repositories publish none (checked 2026-12-09).
     */
    public const PUBLISHED_IN = [
        '~^symfony/polyfill-[^/]+$~i' => 'symfony/polyfill',
        '~^symfony/[^/]+-contracts$~i' => 'symfony/contracts',
        '~^symfony/(?!symfony$|polyfill$|contracts$)[^/]+$~i' => 'symfony/symfony',
        '~^yiisoft/yii2-framework$~i' => 'yiisoft/yii2',
        '~^phpstan/phpstan$~i' => 'phpstan/phpstan-src',
    ];

    /** One condition of a range: an operator, then a version. */
    private const CONDITION = '/^(>=|<=|>|<|=)?\s*([0-9A-Za-z][0-9A-Za-z.+-]*)$/';

    /**
     * The packages of composer.lock, require-dev included.
     *
     * @param array<mixed> $lock composer.lock, decoded
     * @return list<array{name: string, version: string, repositories: list<string>, dev: bool}>
     * @throws \UnexpectedValueException for a package that is not on GitHub
     */
    public static function packagesOf(array $lock): array
    {
        $packages = [];
        foreach (['packages' => false, 'packages-dev' => true] as $key => $dev) {
            foreach (self::listOf($lock[$key] ?? []) as $package) {
                $name = self::text($package['name'] ?? '');
                $repository = self::repositoryOf($package);
                if ($repository === null) {
                    $url = self::text($package['source']['url'] ?? $package['dist']['url'] ?? 'none');
                    throw new \UnexpectedValueException(sprintf(self::NOT_ON_GITHUB, $name, $url));
                }
                $packages[] = [
                    'name' => $name,
                    'version' => self::text($package['version'] ?? ''),
                    'repositories' => self::repositoriesOf($repository),
                    'dev' => $dev,
                ];
            }
        }

        return $packages;
    }

    /**
     * The repository and, for a split repository, the one that publishes
     * its advisories.
     *
     * @return list<string>
     */
    private static function repositoriesOf(string $repository): array
    {
        foreach (self::PUBLISHED_IN as $pattern => $publisher) {
            if (preg_match($pattern, $repository) === 1) {
                return [$repository, $publisher];
            }
        }

        return [$repository];
    }

    /**
     * The owner/repository on GitHub of a package of the lock, from its
     * source, or else from its dist; null when neither is on GitHub.
     *
     * @param array<mixed> $package
     */
    public static function repositoryOf(array $package): ?string
    {
        $patterns = [
            '~^https://github\.com/(' . self::REPOSITORY . '?)(?:\.git)?/?$~',
            '~^git@github\.com:(' . self::REPOSITORY . '?)(?:\.git)?$~',
            '~^https://api\.github\.com/repos/(' . self::REPOSITORY . ')/(?:zipball|tarball)/~',
        ];
        $source = is_array($package['source'] ?? null) ? $package['source'] : [];
        $dist = is_array($package['dist'] ?? null) ? $package['dist'] : [];
        foreach ([$source['url'] ?? null, $dist['url'] ?? null] as $url) {
            foreach ($patterns as $pattern) {
                if (is_string($url) && preg_match($pattern, $url, $match) === 1) {
                    return $match[1];
                }
            }
        }

        return null;
    }

    /**
     * The advisories composer.json's config.audit.ignore names, each with
     * its reason: Composer takes a list of IDs, or a map of an ID to its
     * reason or to an object with "reason"; this check takes only those with
     * a reason.
     *
     * @param array<mixed> $composerJson composer.json, decoded
     * @return array<string, string> the ID in upper case, its reason
     * @throws \UnexpectedValueException for an entry without a reason
     */
    public static function ignoredOf(array $composerJson): array
    {
        $config = is_array($composerJson['config'] ?? null) ? $composerJson['config'] : [];
        $audit = is_array($config['audit'] ?? null) ? $config['audit'] : [];
        $ignored = [];
        foreach (is_array($audit['ignore'] ?? null) ? $audit['ignore'] : [] as $id => $entry) {
            $name = is_int($id) ? self::text($entry) : (string)$id;
            $reason = is_array($entry) ? ($entry['reason'] ?? '') : (is_int($id) ? '' : $entry);
            if (!is_string($reason) || trim($reason) === '') {
                throw new \UnexpectedValueException(sprintf(self::IGNORE_WITHOUT_REASON, $name));
            }
            $ignored[strtoupper($name)] = trim($reason);
        }

        return $ignored;
    }

    /**
     * Whether $version lies in the vulnerable version range of an advisory,
     * as GitHub writes it: conditions separated by commas, all of which
     * hold (">= 1.0.0, < 1.2.3", "<= 4.0.4", "= 3.0.0"), in the order of
     * semantic versions, where a pre-release comes before its release ("<
     * 3.0.0" holds 3.0.0-RC1, which Composer's "<3.0.0" leaves out). An
     * advisory without a range concerns every version.
     *
     * @throws \UnexpectedValueException for a range or a version that cannot be read, a branch among them
     */
    public static function affects(?string $range, string $version): bool
    {
        if ($range === null || trim($range) === '') {
            return true;
        }
        $locked = self::normalized($version);
        foreach (explode(',', $range) as $condition) {
            if (preg_match(self::CONDITION, trim($condition), $match) !== 1) {
                throw new \UnexpectedValueException($range);
            }
            $operator = $match[1] === '' || $match[1] === '=' ? '==' : $match[1];
            if (!version_compare($locked, self::normalized($match[2]), $operator)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A version as Composer normalizes it ("v5.6.3" is "5.6.3.0", "3.0.0-RC1"
     * is "3.0.0.0-RC1"), which version_compare() orders.
     *
     * @throws \UnexpectedValueException for a branch, or what is no version
     */
    private static function normalized(string $version): string
    {
        $normalized = (new VersionParser())->normalize($version);
        if (str_starts_with($normalized, 'dev-') || str_ends_with($normalized, '-dev')) {
            throw new \UnexpectedValueException($version);
        }

        return $normalized;
    }

    /**
     * The advisories that affect the locked packages, and those of them that
     * config.audit.ignore names, each advisory once per package. A withdrawn
     * advisory affects nothing. Where GitHub reviewed an advisory and names
     * the package, its ranges count ($reviewed), whether they hold more or
     * less than the repository's: those of a repository advisory may lack
     * the lower bound of each release line (PHPUnit's GHSA-vvj3-c3rp-c85p:
     * "<= 10.5.61", "<= 11.5.49", "<= 12.5.7"), which linesOf() gives them
     * meanwhile. An advisory that names no package affects every version of
     * the packages of its repository.
     *
     * @param list<array{name: string, version: string, repositories: list<string>, dev: bool}> $packages
     * @param array<string, list<array<mixed>>> $advisories by owner/repository
     * @param array<string, string> $ignored the IDs of config.audit.ignore, in upper case, with their reason
     * @param callable(string): (list<array<mixed>>|null) $reviewed the vulnerabilities GitHub gave the advisory of a GHSA ID, null while it has not reviewed it
     * @return array{findings: list<string>, ignored: list<string>}
     * @throws \UnexpectedValueException for a range that cannot be read
     */
    public static function findings(array $packages, array $advisories, array $ignored, callable $reviewed): array
    {
        $result = ['findings' => [], 'ignored' => []];
        foreach ($packages as $package) {
            $seen = [];
            foreach ($package['repositories'] as $repository) {
                foreach ($advisories[$repository] ?? [] as $advisory) {
                    $id = self::idsOf($advisory)[0];
                    if (!isset($seen[$id])) {
                        $seen[$id] = true;
                        self::judge($result, $advisory, $package, $ignored, $reviewed);
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Adds the line of an advisory that affects the package to the findings,
     * or to the ignored ones where config.audit.ignore names it.
     *
     * @param array{findings: list<string>, ignored: list<string>} $result
     * @param array<mixed> $advisory
     * @param array{name: string, version: string, repositories: list<string>, dev: bool} $package
     * @param array<string, string> $ignored
     * @param callable(string): (list<array<mixed>>|null) $reviewed
     */
    private static function judge(array &$result, array $advisory, array $package, array $ignored, callable $reviewed): void
    {
        $range = self::affectingRange($advisory, $package, $reviewed);
        if ($range === false) {
            return;
        }
        $line = self::describe($advisory, $package, $range);
        $ids = self::idsOf($advisory);
        $reason = $ignored[$ids[0]] ?? (isset($ids[1]) ? $ignored[$ids[1]] ?? null : null);
        if ($reason !== null) {
            $result['ignored'][] = $line . ' Ignored: ' . $reason;
        } else {
            $result['findings'][] = $line;
        }
    }

    /**
     * The ranges of the vulnerabilities of one package, each of a release
     * line that has no lower bound given the lower bound of its line, where
     * the advisory names several lines: the major version of its first
     * patched release for the lowest line of each major, its major and
     * minor version for the other lines of that major. The line of the
     * lowest patched release keeps its range, and so does the only one.
     *
     * @param list<array<mixed>> $vulnerabilities of one package
     * @return list<string|null> their ranges, null for every version
     */
    public static function linesOf(array $vulnerabilities): array
    {
        $ranges = [];
        $patched = [];
        foreach ($vulnerabilities as $vulnerability) {
            $range = self::text($vulnerability['vulnerable_version_range'] ?? '');
            $ranges[] = $range === '' ? null : $range;
            $patched[] = self::firstPatched($vulnerability);
        }
        $known = array_filter($patched, 'is_string');
        if (count($ranges) < 2 || $known === []) {
            return $ranges;
        }
        uasort($known, static fn (string $a, string $b): int => version_compare($a, $b));
        $lowest = array_key_first($known);
        $firstOfMajor = [];
        foreach ($known as $index => $version) {
            $firstOfMajor[explode('.', $version)[0]] ??= $index;
        }
        foreach ($ranges as $index => $range) {
            $version = $patched[$index];
            if ($index === $lowest || $version === null || self::hasLowerBound($range)) {
                continue;
            }
            $parts = explode('.', $version);
            $lower = $firstOfMajor[$parts[0]] === $index
                ? sprintf('>= %s.0.0', $parts[0])
                : sprintf('>= %s.%s.0', $parts[0], $parts[1] ?? '0');
            $ranges[$index] = $range === null ? $lower : $lower . ', ' . $range;
        }

        return $ranges;
    }

    /**
     * The range of the package that holds its version, null for every
     * version; false when none does, the advisory was withdrawn or names
     * other packages only. GitHub's ranges count where it reviewed the
     * advisory and named the package; it is asked for every advisory that
     * names the package or no package. An advisory that names no package
     * (no vulnerabilities, or none with an ecosystem and a name) holds every
     * version.
     *
     * @param array<mixed> $advisory
     * @param array{name: string, version: string, repositories: list<string>, dev: bool} $package
     * @param callable(string): (list<array<mixed>>|null) $reviewed
     */
    private static function affectingRange(array $advisory, array $package, callable $reviewed): string|null|false
    {
        if (($advisory['withdrawn_at'] ?? null) !== null) {
            return false;
        }
        $own = self::vulnerabilitiesOf($advisory['vulnerabilities'] ?? [], $package);
        $namesNone = !self::namesAPackage($advisory['vulnerabilities'] ?? []);
        if ($own === [] && !$namesNone) {
            return false;
        }
        $byGitHub = self::vulnerabilitiesOf($reviewed(self::idsOf($advisory)[0]) ?? [], $package);
        if ($byGitHub !== []) {
            return self::rangeHolding($byGitHub, $advisory, $package);
        }

        return $own === [] ? null : self::rangeHolding($own, $advisory, $package);
    }

    /**
     * The first range of the vulnerabilities, with the lower bounds of their
     * lines, that holds the package's version; false when none does.
     *
     * @param list<array<mixed>> $vulnerabilities of the package
     * @param array<mixed> $advisory
     * @param array{name: string, version: string, repositories: list<string>, dev: bool} $package
     */
    private static function rangeHolding(array $vulnerabilities, array $advisory, array $package): string|null|false
    {
        foreach (self::linesOf($vulnerabilities) as $range) {
            try {
                $holds = self::affects($range, $package['version']);
            } catch (\UnexpectedValueException) {
                throw new \UnexpectedValueException(sprintf(self::RANGE_UNREADABLE, self::idsOf($advisory)[0], $package['name'], (string)$range));
            }
            if ($holds) {
                return $range;
            }
        }

        return false;
    }

    /** Whether a vulnerability of the list names a package: an ecosystem and a name. */
    private static function namesAPackage(mixed $vulnerabilities): bool
    {
        foreach (self::listOf($vulnerabilities) as $vulnerability) {
            $affected = is_array($vulnerability['package'] ?? null) ? $vulnerability['package'] : [];
            if (self::text($affected['ecosystem'] ?? '') !== '' && self::text($affected['name'] ?? '') !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The vulnerabilities that name the package, in the ecosystem composer;
     * a name may list several packages, separated by commas
     * ("symfony/http-kernel, symfony/symfony").
     *
     * @param array{name: string, version: string, repositories: list<string>, dev: bool} $package
     * @return list<array<mixed>>
     */
    private static function vulnerabilitiesOf(mixed $vulnerabilities, array $package): array
    {
        return array_values(array_filter(
            self::listOf($vulnerabilities),
            static function (array $vulnerability) use ($package): bool {
                $affected = is_array($vulnerability['package'] ?? null) ? $vulnerability['package'] : [];

                $names = array_map(static fn (string $name): string => strtolower(trim($name)), explode(',', self::text($affected['name'] ?? '')));

                return strtolower(self::text($affected['ecosystem'] ?? '')) === 'composer'
                    && in_array(strtolower($package['name']), $names, true);
            }
        ));
    }

    /**
     * The first patched release of a vulnerability: GitHub's
     * first_patched_version (a version, or an object with its identifier),
     * or the first version a repository advisory's patched_versions names.
     *
     * @param array<mixed> $vulnerability
     */
    private static function firstPatched(array $vulnerability): ?string
    {
        $first = $vulnerability['first_patched_version'] ?? $vulnerability['patched_versions'] ?? null;
        if (is_array($first)) {
            $first = $first['identifier'] ?? null;
        }

        return is_string($first) && preg_match('/\d+(?:\.\d+)*/', $first, $match) === 1 ? $match[0] : null;
    }

    /** Whether a range has a lower bound: a condition with >, >= or =, or a version without an operator. */
    private static function hasLowerBound(?string $range): bool
    {
        foreach (explode(',', (string)$range) as $condition) {
            if (preg_match('/^\s*(>=|>|=)?\s*[0-9]/', $condition) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The GHSA ID of the advisory in upper case, then its CVE when it has one.
     *
     * @param array<mixed> $advisory
     * @return array{0: string, 1?: string}
     */
    private static function idsOf(array $advisory): array
    {
        $ids = [strtoupper(self::text($advisory['ghsa_id'] ?? '')) ?: 'GHSA WITHOUT ID'];
        $cve = self::text($advisory['cve_id'] ?? '');
        if ($cve !== '') {
            $ids[1] = strtoupper($cve);
        }

        return $ids;
    }

    /**
     * One line for an advisory that affects a package: the package, its
     * version, the advisory's IDs, severity, the range that holds the
     * version, its summary and address.
     *
     * @param array<mixed> $advisory
     * @param array{name: string, version: string, repositories: list<string>, dev: bool} $package
     * @param string|null $range the range that holds its version, null for every version
     */
    private static function describe(array $advisory, array $package, ?string $range): string
    {
        return sprintf(
            '%s %s%s: %s (%s, affected %s) %s; %s',
            $package['name'],
            $package['version'],
            $package['dev'] ? ' (require-dev)' : '',
            implode(', ', self::idsOf($advisory)),
            self::text($advisory['severity'] ?? '') ?: 'no severity',
            $range ?? 'every version',
            rtrim(self::text($advisory['summary'] ?? ''), '.'),
            self::text($advisory['html_url'] ?? '')
        );
    }

    /** A value of GitHub's answer as one line of plain text: no control characters reach the terminal. */
    private static function text(mixed $value): string
    {
        return trim((string)preg_replace('/[[:cntrl:]]+/u', ' ', is_scalar($value) ? (string)$value : ''));
    }

    /**
     * The arrays of a list, the rest left out.
     *
     * @return list<array<mixed>>
     */
    private static function listOf(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}

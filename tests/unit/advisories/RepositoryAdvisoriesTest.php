<?php

declare(strict_types=1);

namespace app\tests\unit\advisories;

use app\tests\advisories\RepositoryAdvisories;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The matching of tests/repository-advisories.php, which the lint suite
 * runs: the repository advisories of GitHub against the packages of
 * composer.lock. The advisories are those GitHub's API gave on 2026-12-09,
 * cut to the fields the check reads.
 */
class RepositoryAdvisoriesTest extends TestCase
{
    /** Nobody reviewed anything. */
    private const NOT_REVIEWED = [self::class, 'notReviewed'];

    /**
     * Regression: composer audit, OSV and GitHub's advisory database knew
     * none of the seven advisories that the maintainers of phpdotenv,
     * egulias/email-validator, predis and pdepend had published in their
     * repositories, and 2.16.4 locked the affected versions. The check of
     * that lock finds all seven, require-dev included.
     */
    public function testRegressionTheAdvisoriesComposerAuditMissedAreFound(): void
    {
        $packages = [
            self::package('vlucas/phpdotenv', 'v5.6.3', 'vlucas/phpdotenv'),
            self::package('egulias/email-validator', '4.0.4', 'egulias/EmailValidator'),
            self::package('predis/predis', 'v3.7.0', 'predis/predis'),
            self::package('pdepend/pdepend', '3.0.0', 'pdepend/pdepend', true),
        ];

        $result = RepositoryAdvisories::findings($packages, self::advisories(), [], self::NOT_REVIEWED);

        $this->assertSame([
            'vlucas/phpdotenv v5.6.3: GHSA-V37R-475V-C294 (low, affected >=3.0.0, <5.8.1) Multiline values can consume excessive CPU time in vlucas/phpdotenv; https://github.com/vlucas/phpdotenv/security/advisories/GHSA-v37r-475v-c294',
            'vlucas/phpdotenv v5.6.3: GHSA-3JFQ-76J9-QMGG (low, affected >=4.0.0, <5.8.1) Nested variable references can consume excessive CPU time in vlucas/phpdotenv; https://github.com/vlucas/phpdotenv/security/advisories/GHSA-3jfq-76j9-qmgg',
            'vlucas/phpdotenv v5.6.3: GHSA-CJ75-HRG2-RF88 (low, affected >=3.3.0, <5.7.0) Large or crafted values can consume excessive CPU time in vlucas/phpdotenv; https://github.com/vlucas/phpdotenv/security/advisories/GHSA-cj75-hrg2-rf88',
            'vlucas/phpdotenv v5.6.3: GHSA-9WQ6-FMXC-F5RF (medium, affected >=5.5.0, <5.7.0) Invalid UTF-8 in a variable name can crash PHP in vlucas/phpdotenv; https://github.com/vlucas/phpdotenv/security/advisories/GHSA-9wq6-fmxc-f5rf',
            'egulias/email-validator 4.0.4: GHSA-9H5M-6MJ8-8R36 (high, affected >= 1.0.0, <= 4.0.4) RFCValidation accepts any bytes after a domain-literal, including CRLF that reaches SMTP commands; https://github.com/egulias/EmailValidator/security/advisories/GHSA-9h5m-6mj8-8r36',
            'predis/predis v3.7.0: GHSA-8HXW-46GV-QCM9 (medium, affected >= 0.7.2, <= 3.7.0) Quadratic-time regex in MONITOR event parsing allows CPU exhaustion; https://github.com/predis/predis/security/advisories/GHSA-8hxw-46gv-qcm9',
            'predis/predis v3.7.0: GHSA-9GPG-4H23-3W4Q (medium, affected >= 3.0.0-RC1) Cluster transaction abort leaves MULTI open: a GET on any missing key turns truthy, writes are dropped; https://github.com/predis/predis/security/advisories/GHSA-9gpg-4h23-3w4q',
            'pdepend/pdepend 3.0.0 (require-dev): GHSA-3V6P-9FW4-W68R (low, affected = 3.0.0) Repository-controlled cache symlink lets a contributor delete files outside the cache root; https://github.com/pdepend/pdepend/security/advisories/GHSA-3v6p-9fw4-w68r',
        ], $result['findings']);
        $this->assertSame([], $result['ignored']);
    }

    /**
     * The releases that fixed them affect nothing, but predis's advisory
     * without a fix, which config.audit.ignore names with its reason.
     */
    public function testTheFixedReleasesLeaveOnlyTheIgnoredAdvisory(): void
    {
        $packages = [
            self::package('vlucas/phpdotenv', 'v5.8.1', 'vlucas/phpdotenv'),
            self::package('egulias/email-validator', '4.0.5', 'egulias/EmailValidator'),
            self::package('predis/predis', 'v3.8.0', 'predis/predis'),
            self::package('pdepend/pdepend', '3.1.0', 'pdepend/pdepend', true),
        ];

        $result = RepositoryAdvisories::findings($packages, self::advisories(), ['GHSA-9GPG-4H23-3W4Q' => 'No cluster.'], self::NOT_REVIEWED);

        $this->assertSame([], $result['findings']);
        $this->assertSame(
            ['predis/predis v3.8.0: GHSA-9GPG-4H23-3W4Q (medium, affected >= 3.0.0-RC1) Cluster transaction abort leaves MULTI open: a GET on any missing key turns truthy, writes are dropped; https://github.com/predis/predis/security/advisories/GHSA-9gpg-4h23-3w4q Ignored: No cluster.'],
            $result['ignored']
        );
    }

    public function testAnAdvisoryIsIgnoredByItsCveToo(): void
    {
        $advisory = self::advisory('GHSA-W6F5-V2H6-G786', '>= 3.0.0-RC1, < 3.3.0', 'predis/predis', 'predis/predis');
        $advisory['cve_id'] = 'CVE-2026-84372';

        $result = RepositoryAdvisories::findings(
            [self::package('predis/predis', 'v3.2.0', 'predis/predis')],
            ['predis/predis' => [$advisory]],
            ['CVE-2026-84372' => 'Reason.'],
            self::NOT_REVIEWED
        );

        $this->assertSame([], $result['findings']);
        $this->assertCount(1, $result['ignored']);
        $this->assertStringContainsString('GHSA-W6F5-V2H6-G786, CVE-2026-84372', $result['ignored'][0]);
    }

    /**
     * Regression: PHPUnit's repository advisory names a range for each
     * release line without its lower bound ("<= 10.5.61", "<= 11.5.49",
     * "<= 12.5.7"), so "<= 12.5.7" held 10.5.67, which 10.5.62 fixed. Each
     * line but the lowest gets the lower bound of its major version.
     */
    public function testRegressionALineWithoutLowerBoundHoldsOnlyItsOwnLine(): void
    {
        $advisory = self::phpunitAdvisory();
        $findings = static fn (string $version): array => RepositoryAdvisories::findings(
            [self::package('phpunit/phpunit', $version, 'sebastianbergmann/phpunit', true)],
            ['sebastianbergmann/phpunit' => [$advisory]],
            [],
            self::NOT_REVIEWED
        )['findings'];

        $this->assertSame([], $findings('10.5.67'));
        $this->assertSame([], $findings('12.5.8'));
        $this->assertStringContainsString('(high, affected >= 10.0.0, <= 10.5.61)', $findings('10.5.61')[0] ?? '');
        $this->assertStringContainsString('(high, affected >= 12.0.0, <= 12.5.7)', $findings('12.0.0')[0] ?? '');
        $this->assertStringContainsString('(high, affected <= 8.5.51)', $findings('7.5.0')[0] ?? '', 'the lowest line keeps its range');
    }

    public function testLinesThatShareAMajorVersionAreBoundedByTheMinorVersion(): void
    {
        $this->assertSame(
            ['< 2.0.52', '>= 2.1.0, < 2.1.9', '>= 3.0.0, < 3.0.4'],
            RepositoryAdvisories::linesOf([
                ['vulnerable_version_range' => '< 2.0.52', 'patched_versions' => '2.0.52'],
                ['vulnerable_version_range' => '< 2.1.9', 'patched_versions' => '2.1.9'],
                ['vulnerable_version_range' => '< 3.0.4', 'first_patched_version' => ['identifier' => '3.0.4']],
            ])
        );
    }

    /**
     * Regression: of a major version with several patched lines only the
     * lowest got the lower bound of the major, the others that of their
     * minor version, so "< 7.3.8" held 7.0 to 7.2 of no line: the lowest
     * line of each major starts at the major.
     */
    public function testRegressionTheLowestLineOfEachMajorStartsAtTheMajor(): void
    {
        $this->assertSame(
            ['< 5.4.57', '>= 6.0.0, < 6.4.50', '>= 7.0.0, < 7.3.8', '>= 7.4.0, < 7.4.2'],
            RepositoryAdvisories::linesOf([
                ['vulnerable_version_range' => '< 5.4.57', 'patched_versions' => '5.4.57'],
                ['vulnerable_version_range' => '< 6.4.50', 'patched_versions' => '6.4.50'],
                ['vulnerable_version_range' => '< 7.3.8', 'patched_versions' => '7.3.8'],
                ['vulnerable_version_range' => '< 7.4.2', 'patched_versions' => '7.4.2'],
            ])
        );
        $findings = static fn (string $version): array => RepositoryAdvisories::findings(
            [self::package('acme/lib', $version, 'acme/lib')],
            ['acme/lib' => [self::advisoryOfLines(['< 5.4.57' => '5.4.57', '< 6.4.50' => '6.4.50', '< 7.3.8' => '7.3.8', '< 7.4.2' => '7.4.2'])]],
            [],
            self::NOT_REVIEWED
        )['findings'];
        $this->assertStringContainsString('affected >= 7.0.0, < 7.3.8', $findings('7.1.0')[0] ?? '');
        $this->assertSame([], $findings('7.3.8'));
    }

    public function testRangesWithALowerBoundOrWithoutAFixStayAsTheyAre(): void
    {
        $this->assertSame(
            ['<= 1.2', '>= 2.0, < 2.3', '= 4.0.0', null, '< 6.0'],
            RepositoryAdvisories::linesOf([
                ['vulnerable_version_range' => '<= 1.2', 'patched_versions' => '1.3'],
                ['vulnerable_version_range' => '>= 2.0, < 2.3', 'patched_versions' => '2.3'],
                ['vulnerable_version_range' => '= 4.0.0', 'patched_versions' => '4.0.1'],
                ['vulnerable_version_range' => '', 'patched_versions' => null],
                ['vulnerable_version_range' => '< 6.0'],
            ])
        );
        $this->assertSame(['< 5.0'], RepositoryAdvisories::linesOf([['vulnerable_version_range' => '< 5.0', 'patched_versions' => '5.0']]));
    }

    /**
     * Where GitHub reviewed the advisory, its ranges decide: those of the
     * repository held the version, GitHub's do not.
     */
    public function testGitHubsReviewedRangesDecide(): void
    {
        $package = self::package('acme/lib', '2.5.0', 'acme/lib');
        $advisories = ['acme/lib' => [self::advisory('GHSA-2222-3333-4444', '<= 3.0.0', 'acme/lib')]];
        $asked = [];
        $reviewed = static function (string $id) use (&$asked): array {
            $asked[] = $id;
            return [
                ['package' => ['ecosystem' => 'composer', 'name' => 'acme/lib'], 'vulnerable_version_range' => '>= 3.0.0, <= 3.0.0', 'first_patched_version' => '3.0.1'],
            ];
        };

        $this->assertSame([], RepositoryAdvisories::findings([$package], $advisories, [], $reviewed)['findings']);
        $this->assertSame(['GHSA-2222-3333-4444'], $asked);
        $this->assertCount(1, RepositoryAdvisories::findings([$package], $advisories, [], self::NOT_REVIEWED)['findings']);
    }

    /** A review that names the package in another ecosystem only leaves the repository's ranges. */
    public function testAReviewWithoutThePackageLeavesTheRepositorysRanges(): void
    {
        $reviewed = static fn (string $id): array => [
            ['package' => ['ecosystem' => 'npm', 'name' => 'acme/lib'], 'vulnerable_version_range' => '< 0.1'],
        ];

        $result = RepositoryAdvisories::findings(
            [self::package('acme/lib', '2.5.0', 'acme/lib')],
            ['acme/lib' => [self::advisory('GHSA-2222-3333-4444', '<= 3.0.0', 'acme/lib')]],
            [],
            $reviewed
        );

        $this->assertCount(1, $result['findings']);
    }

    /**
     * Regression: GitHub's ranges counted only where those of the
     * repository held the version, so a review that widened the range
     * ("< 1.3.0" for the repository's "< 1.2.3") found nothing for 1.2.5.
     * composer audit reads reviewed advisories only of the packages of
     * require, so require-dev depends on this check for them.
     */
    public function testRegressionGitHubsReviewedRangesCountWhereTheRepositorysMissTheVersion(): void
    {
        $reviewed = static fn (string $id): array => [
            ['package' => ['ecosystem' => 'composer', 'name' => 'acme/lib'], 'vulnerable_version_range' => '< 1.3.0', 'first_patched_version' => '1.3.0'],
        ];

        $result = RepositoryAdvisories::findings(
            [self::package('acme/lib', '1.2.5', 'acme/lib', true)],
            ['acme/lib' => [self::advisory('GHSA-2222-3333-4444', '< 1.2.3', 'acme/lib')]],
            [],
            $reviewed
        );

        $this->assertStringContainsString('(medium, affected < 1.3.0)', $result['findings'][0] ?? '');
    }

    /**
     * Regression: an advisory whose vulnerabilities name no package (none,
     * or one without a name or an ecosystem) affected nothing, so a
     * maintainer's advisory without the package field was never reported.
     * It affects every version of the packages of its repository, unless
     * GitHub's review names the package with its ranges.
     */
    public function testRegressionAnAdvisoryThatNamesNoPackageAffectsEveryVersion(): void
    {
        $none = self::advisory('GHSA-2222-3333-4444', '< 2', 'acme/lib');
        $none['vulnerabilities'] = [];
        $missing = self::advisory('GHSA-2222-3333-5555', '< 2', 'acme/lib');
        unset($missing['vulnerabilities']);
        $unnamed = self::advisory('GHSA-2222-3333-6666', '< 2', 'acme/lib', '');
        $unnamed['vulnerabilities'][0]['package']['ecosystem'] = '';
        $package = self::package('acme/lib', '9.0.0', 'acme/lib');

        $findings = RepositoryAdvisories::findings([$package], ['acme/lib' => [$none, $missing, $unnamed]], [], self::NOT_REVIEWED)['findings'];

        $this->assertCount(3, $findings);
        $this->assertStringContainsString('(medium, affected every version)', $findings[0]);
        $byGitHub = static fn (string $id): array => [
            ['package' => ['ecosystem' => 'composer', 'name' => 'acme/lib'], 'vulnerable_version_range' => '< 2.0.0', 'first_patched_version' => '2.0.0'],
        ];
        $this->assertSame([], RepositoryAdvisories::findings([$package], ['acme/lib' => [$none]], [], $byGitHub)['findings']);
    }

    /**
     * Regression: Symfony's and Yii's packages come from read-only split
     * repositories (symfony/yaml, yiisoft/yii2-framework) that publish no
     * advisories: the maintainers publish them in symfony/symfony,
     * symfony/polyfill, symfony/contracts and yiisoft/yii2, so the check
     * read nothing for them. A package is checked against both.
     */
    public function testRegressionSplitRepositoriesAreCheckedWhereTheirAdvisoriesArePublished(): void
    {
        $lock = ['packages' => [
            ['name' => 'symfony/yaml', 'version' => 'v7.4.20', 'source' => ['url' => 'https://github.com/symfony/yaml.git']],
            ['name' => 'symfony/polyfill-ctype', 'version' => 'v1.37.0', 'source' => ['url' => 'https://github.com/symfony/polyfill-ctype.git']],
            ['name' => 'symfony/deprecation-contracts', 'version' => 'v3.8.1', 'source' => ['url' => 'https://github.com/symfony/deprecation-contracts.git']],
            ['name' => 'yiisoft/yii2', 'version' => '2.0.53', 'source' => ['url' => 'https://github.com/yiisoft/yii2-framework.git']],
            ['name' => 'phpstan/phpstan', 'version' => '1.12.0', 'dist' => ['url' => 'https://api.github.com/repos/phpstan/phpstan/zipball/37982d6fc7cbb746dda7773530cda557cdf119e1']],
            ['name' => 'symfony/symfony', 'version' => 'v7.4.0', 'source' => ['url' => 'https://github.com/symfony/symfony.git']],
        ]];

        $packages = RepositoryAdvisories::packagesOf($lock);

        $this->assertSame([
            'symfony/yaml' => ['symfony/yaml', 'symfony/symfony'],
            'symfony/polyfill-ctype' => ['symfony/polyfill-ctype', 'symfony/polyfill'],
            'symfony/deprecation-contracts' => ['symfony/deprecation-contracts', 'symfony/contracts'],
            'yiisoft/yii2' => ['yiisoft/yii2-framework', 'yiisoft/yii2'],
            'phpstan/phpstan' => ['phpstan/phpstan', 'phpstan/phpstan-src'],
            'symfony/symfony' => ['symfony/symfony'],
        ], array_combine(array_column($packages, 'name'), array_column($packages, 'repositories')));

        $yaml = self::advisory('GHSA-2222-3333-4444', '>= 7.4.0, < 7.4.21', 'symfony/symfony', 'symfony/yaml, symfony/symfony');
        $yii = self::advisory('GHSA-5vpg-rj7q-qpw2', '< 2.0.54', 'yiisoft/yii2', 'yiisoft/yii2');
        $findings = RepositoryAdvisories::findings(
            [$packages[0], $packages[3]],
            ['symfony/yaml' => [], 'symfony/symfony' => [$yaml], 'yiisoft/yii2-framework' => [], 'yiisoft/yii2' => [$yii, $yii]],
            [],
            self::NOT_REVIEWED
        )['findings'];

        $this->assertCount(2, $findings, 'one finding each, though an advisory is listed twice');
        $this->assertStringStartsWith('symfony/yaml v7.4.20: GHSA-2222-3333-4444', $findings[0]);
        $this->assertStringStartsWith('yiisoft/yii2 2.0.53: GHSA-5VPG-RJ7Q-QPW2', $findings[1]);
    }

    public function testAWithdrawnAdvisoryAndOneOfAnotherPackageAffectNothing(): void
    {
        $withdrawn = self::advisory('GHSA-2222-3333-4444', '<= 3.0.0', 'acme/lib');
        $withdrawn['withdrawn_at'] = '2026-11-30T10:00:00Z';
        $npm = self::advisory('GHSA-5555-6666-7777', '<= 3.0.0', 'acme/lib');
        $npm['vulnerabilities'][0]['package']['ecosystem'] = 'npm';
        $other = self::advisory('GHSA-5555-6666-8888', '<= 3.0.0', 'acme/lib', 'acme/other');

        $result = RepositoryAdvisories::findings(
            [self::package('acme/lib', '2.5.0', 'acme/lib')],
            ['acme/lib' => [$withdrawn, $npm, $other]],
            [],
            self::NOT_REVIEWED
        );

        $this->assertSame(['findings' => [], 'ignored' => []], $result);
    }

    /** A package's name is matched without case, as Packagist names are lower case and GitHub's need not be. */
    public function testThePackageNameIsMatchedWithoutCase(): void
    {
        $result = RepositoryAdvisories::findings(
            [self::package('acme/lib', '1.0.0', 'Acme/Lib')],
            ['Acme/Lib' => [self::advisory('GHSA-2222-3333-4444', '< 2', 'Acme/Lib')]],
            [],
            self::NOT_REVIEWED
        );

        $this->assertCount(1, $result['findings']);
    }

    public function testAnAdvisoryWithoutARangeAffectsEveryVersion(): void
    {
        $result = RepositoryAdvisories::findings(
            [self::package('acme/lib', '9.9.9', 'acme/lib')],
            ['acme/lib' => [self::advisory('GHSA-2222-3333-4444', null, 'acme/lib')]],
            [],
            self::NOT_REVIEWED
        );

        $this->assertStringContainsString('(medium, affected every version)', $result['findings'][0] ?? '');
    }

    /**
     * GitHub's answer reaches the terminal of whoever runs the suite: an
     * escape sequence or a line break of a summary never does.
     */
    public function testControlCharactersOfTheAnswerNeverReachTheOutput(): void
    {
        $advisory = self::advisory('GHSA-2222-3333-4444', '< 2', 'acme/lib');
        $advisory['summary'] = "Red \e[31mtext\nand a second line\r";
        $advisory['severity'] = "high\e]0;title\x07";

        $line = RepositoryAdvisories::findings(
            [self::package('acme/lib', '1.0.0', 'acme/lib')],
            ['acme/lib' => [$advisory]],
            [],
            self::NOT_REVIEWED
        )['findings'][0] ?? '';

        $this->assertDoesNotMatchRegularExpression('/[[:cntrl:]]/', $line);
        $this->assertStringContainsString('Red  [31mtext and a second line;', $line);
    }

    /**
     * @return array<string, array{0: string|null, 1: string, 2: bool}>
     */
    public static function rangeProvider(): array
    {
        return [
            'inside a range' => ['>= 1.0.0, < 1.2.3', '1.2.2', true],
            'at its upper bound' => ['>= 1.0.0, < 1.2.3', '1.2.3', false],
            'below its lower bound' => ['>= 1.0.0, < 1.2.3', '0.9', false],
            'at an inclusive upper bound' => ['<= 4.0.4', '4.0.4', true],
            'the version a v names' => ['<= 4.0.4', 'v4.0.4', true],
            'an exact version' => ['= 3.0.0', '3.0.0', true],
            'another version' => ['= 3.0.0', '3.0.1', false],
            'a version without an operator' => ['3.0.0', '3.0.0', true],
            'without spaces' => ['>=3.0.0,<5.8.1', 'v5.6.3', true],
            'a pre-release below the release' => ['>= 3.0.0-RC1', '3.0.0-RC1', true],
            'the release after a pre-release' => ['< 3.0.0', '3.0.0-RC1', true],
            'a greater-than' => ['> 2.0', '2.0', false],
            'a pre-release of the fixed release' => ['>= 3.0.0-RC1, < 3.3.0', '3.3.0-RC1', true],
            'four parts' => ['< 2.0.53', '2.0.52.1', true],
            'no range' => [null, '1.0.0', true],
            'an empty range' => [' ', '1.0.0', true],
        ];
    }

    #[DataProvider('rangeProvider')]
    public function testAffects(?string $range, string $version, bool $affects): void
    {
        $this->assertSame($affects, RepositoryAdvisories::affects($range, $version));
    }

    public function testARangeThatCannotBeReadStopsTheCheck(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage(sprintf(RepositoryAdvisories::RANGE_UNREADABLE, 'GHSA-2222-3333-4444', 'acme/lib', '~> 1.0 || ^2'));

        RepositoryAdvisories::findings(
            [self::package('acme/lib', '1.0.0', 'acme/lib')],
            ['acme/lib' => [self::advisory('GHSA-2222-3333-4444', '~> 1.0 || ^2', 'acme/lib')]],
            [],
            self::NOT_REVIEWED
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function branchProvider(): array
    {
        return [
            'a branch' => ['dev-main'],
            'a branch alias' => ['2.x-dev'],
            'no version' => ['dev-main with spaces'],
        ];
    }

    /** A locked version that is no version, such as a branch, cannot be compared: the check stops. */
    #[DataProvider('branchProvider')]
    public function testABranchThatCannotBeComparedStopsTheCheck(string $version): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage(sprintf(RepositoryAdvisories::RANGE_UNREADABLE, 'GHSA-2222-3333-4444', 'acme/lib', '< 2'));

        RepositoryAdvisories::findings(
            [self::package('acme/lib', $version, 'acme/lib')],
            ['acme/lib' => [self::advisory('GHSA-2222-3333-4444', '< 2', 'acme/lib')]],
            [],
            self::NOT_REVIEWED
        );
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string|null}>
     */
    public static function repositoryProvider(): array
    {
        return [
            'an https source' => [['source' => ['url' => 'https://github.com/vlucas/phpdotenv.git']], 'vlucas/phpdotenv'],
            'an https source without .git' => [['source' => ['url' => 'https://github.com/yiisoft/yii2-framework']], 'yiisoft/yii2-framework'],
            'an ssh source' => [['source' => ['url' => 'git@github.com:jquery/jquery-dist.git']], 'jquery/jquery-dist'],
            'a dot in the name' => [['source' => ['url' => 'git@github.com:bestiejs/punycode.js.git']], 'bestiejs/punycode.js'],
            'only a dist on the API' => [['dist' => ['url' => 'https://api.github.com/repos/RobinHerbots/Inputmask/zipball/abc']], 'RobinHerbots/Inputmask'],
            'a source elsewhere, a dist on GitHub' => [
                ['source' => ['url' => 'https://gitlab.com/a/b.git'], 'dist' => ['url' => 'https://api.github.com/repos/a/b/zipball/1']],
                'a/b',
            ],
            'not on GitHub' => [['source' => ['url' => 'https://gitlab.com/a/b.git'], 'dist' => ['url' => 'https://example.com/b.zip']], null],
            'a host that only starts like GitHub' => [['source' => ['url' => 'https://github.com.example.com/a/b.git']], null],
            'a path below the repository' => [['source' => ['url' => 'https://github.com/a/b/c.git']], null],
            'nothing' => [[], null],
        ];
    }

    /**
     * @param array<string, mixed> $package
     */
    #[DataProvider('repositoryProvider')]
    public function testRepositoryOf(array $package, ?string $repository): void
    {
        $this->assertSame($repository, RepositoryAdvisories::repositoryOf($package));
    }

    public function testThePackagesOfTheLockIncludeRequireDev(): void
    {
        $lock = [
            'packages' => [['name' => 'vlucas/phpdotenv', 'version' => 'v5.8.1', 'source' => ['url' => 'https://github.com/vlucas/phpdotenv.git']]],
            'packages-dev' => [['name' => 'pdepend/pdepend', 'version' => '3.1.0', 'source' => ['url' => 'https://github.com/pdepend/pdepend.git']]],
        ];

        $this->assertSame([
            ['name' => 'vlucas/phpdotenv', 'version' => 'v5.8.1', 'repositories' => ['vlucas/phpdotenv'], 'dev' => false],
            ['name' => 'pdepend/pdepend', 'version' => '3.1.0', 'repositories' => ['pdepend/pdepend'], 'dev' => true],
        ], RepositoryAdvisories::packagesOf($lock));
    }

    /** A package whose advisories cannot be read is no package without advisories: the check stops. */
    public function testAPackageThatIsNotOnGitHubStopsTheCheck(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage(sprintf(RepositoryAdvisories::NOT_ON_GITHUB, 'acme/lib', 'https://gitlab.com/acme/lib.git'));

        RepositoryAdvisories::packagesOf(['packages' => [['name' => 'acme/lib', 'version' => '1.0', 'source' => ['url' => 'https://gitlab.com/acme/lib.git']]]]);
    }

    /**
     * Every package that composer.lock holds today is on GitHub, and the
     * advisories composer.json ignores each have their reason.
     */
    public function testTheLockAndTheIgnoreListOfTheRepositoryCanBeRead(): void
    {
        $root = dirname(__DIR__, 3);
        $lock = json_decode((string)file_get_contents($root . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
        $composerJson = json_decode((string)file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($lock);
        $this->assertIsArray($composerJson);

        $this->assertCount(count($lock['packages']) + count($lock['packages-dev']), RepositoryAdvisories::packagesOf($lock));
        foreach (RepositoryAdvisories::ignoredOf($composerJson) as $id => $reason) {
            $this->assertMatchesRegularExpression('/^(GHSA(-[0-9A-Z]{4}){3}|CVE-\d{4}-\d+)$/', $id);
            $this->assertGreaterThan(40, strlen($reason), "{$id}: say why it does not concern Ansilume");
        }
    }

    public function testIgnoredAdvisoriesComeWithTheirReason(): void
    {
        $this->assertSame(
            ['GHSA-2222-3333-4444' => 'Not used.', 'CVE-2026-1' => 'No cluster.'],
            RepositoryAdvisories::ignoredOf(['config' => ['audit' => ['ignore' => [
                'ghsa-2222-3333-4444' => ' Not used. ',
                'CVE-2026-1' => ['apply' => 'audit', 'reason' => 'No cluster.'],
            ]]]])
        );
        $this->assertSame([], RepositoryAdvisories::ignoredOf(['config' => []]));
        $this->assertSame([], RepositoryAdvisories::ignoredOf([]));
    }

    /**
     * @return array<string, array{0: array<mixed>, 1: string}>
     */
    public static function ignoreWithoutReasonProvider(): array
    {
        return [
            'a list of IDs' => [['GHSA-2222-3333-4444'], 'GHSA-2222-3333-4444'],
            'an empty reason' => [['GHSA-2222-3333-4444' => '  '], 'GHSA-2222-3333-4444'],
            'an object without a reason' => [['GHSA-2222-3333-4444' => ['apply' => 'audit']], 'GHSA-2222-3333-4444'],
        ];
    }

    /**
     * @param array<mixed> $ignore
     */
    #[DataProvider('ignoreWithoutReasonProvider')]
    public function testAnIgnoredAdvisoryWithoutAReasonStopsTheCheck(array $ignore, string $id): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage(sprintf(RepositoryAdvisories::IGNORE_WITHOUT_REASON, $id));

        RepositoryAdvisories::ignoredOf(['config' => ['audit' => ['ignore' => $ignore]]]);
    }

    /**
     * @return list<array<mixed>>|null
     */
    public static function notReviewed(string $id): ?array
    {
        return null;
    }

    /**
     * @return array{name: string, version: string, repository: string, dev: bool}
     */
    private static function package(string $name, string $version, string $repository, bool $dev = false): array
    {
        return ['name' => $name, 'version' => $version, 'repositories' => [$repository], 'dev' => $dev];
    }

    /**
     * A repository advisory of one package.
     *
     * @return array<string, mixed>
     */
    private static function advisory(string $id, ?string $range, string $repository, string $package = 'acme/lib'): array
    {
        return [
            'ghsa_id' => $id,
            'cve_id' => null,
            'html_url' => "https://github.com/{$repository}/security/advisories/{$id}",
            'summary' => 'Something is wrong.',
            'severity' => 'medium',
            'withdrawn_at' => null,
            'vulnerabilities' => [
                ['package' => ['ecosystem' => 'composer', 'name' => $package], 'vulnerable_version_range' => $range, 'patched_versions' => null],
            ],
        ];
    }

    /**
     * The repository advisories of 2026-12-09, by repository.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function advisories(): array
    {
        $of = static function (string $repository, string $package, array $list): array {
            $advisories = [];
            foreach ($list as [$id, $severity, $ranges, $summary]) {
                $vulnerabilities = [];
                foreach ($ranges as [$range, $patched]) {
                    $vulnerabilities[] = ['package' => ['ecosystem' => 'composer', 'name' => $package], 'vulnerable_version_range' => $range, 'patched_versions' => $patched];
                }
                $advisories[] = [
                    'ghsa_id' => $id,
                    'cve_id' => null,
                    'html_url' => 'https://github.com/' . $repository . '/security/advisories/' . $id,
                    'summary' => $summary,
                    'severity' => $severity,
                    'withdrawn_at' => null,
                    'vulnerabilities' => $vulnerabilities,
                ];
            }
            return $advisories;
        };

        return [
            'vlucas/phpdotenv' => $of('vlucas/phpdotenv', 'vlucas/phpdotenv', [
                ['GHSA-v37r-475v-c294', 'low', [['>=3.0.0, <5.8.1', '5.8.1']], 'Multiline values can consume excessive CPU time in vlucas/phpdotenv'],
                ['GHSA-3jfq-76j9-qmgg', 'low', [['>=4.0.0, <5.8.1', '5.8.1']], 'Nested variable references can consume excessive CPU time in vlucas/phpdotenv'],
                ['GHSA-cj75-hrg2-rf88', 'low', [['>=2.6.0, <3.0.0', '2.6.11'], ['>=3.3.0, <5.7.0', '5.7.0']], 'Large or crafted values can consume excessive CPU time in vlucas/phpdotenv'],
                ['GHSA-9wq6-fmxc-f5rf', 'medium', [['>=5.5.0, <5.7.0', '5.7.0']], 'Invalid UTF-8 in a variable name can crash PHP in vlucas/phpdotenv'],
            ]),
            'egulias/EmailValidator' => $of('egulias/EmailValidator', 'egulias/email-validator', [
                ['GHSA-9h5m-6mj8-8r36', 'high', [['>= 1.0.0, <= 4.0.4', '4.0.5']], 'RFCValidation accepts any bytes after a domain-literal, including CRLF that reaches SMTP commands'],
            ]),
            'predis/predis' => $of('predis/predis', 'predis/predis', [
                ['GHSA-8hxw-46gv-qcm9', 'medium', [['>= 0.7.2, <= 3.7.0', '3.8.0']], 'Quadratic-time regex in MONITOR event parsing allows CPU exhaustion'],
                ['GHSA-9gpg-4h23-3w4q', 'medium', [['>= 3.0.0-RC1', null]], 'Cluster transaction abort leaves MULTI open: a GET on any missing key turns truthy, writes are dropped'],
                ['GHSA-v32q-pmmw-cf38', 'critical', [['<= 3.6.0', '3.6.1']], 'AbstractAggregateConnection::write() Re-Parses Its Buffer on `\r\n`, Enabling Redis Command Injection on Cluster/Replication Connections'],
            ]),
            'pdepend/pdepend' => $of('pdepend/pdepend', 'pdepend/pdepend', [
                ['GHSA-3v6p-9fw4-w68r', 'low', [['= 3.0.0', '3.0.1']], 'Repository-controlled cache symlink lets a contributor delete files outside the cache root'],
            ]),
        ];
    }

    /**
     * An advisory of acme/lib with one vulnerability per range, each with its first patched release.
     *
     * @param array<string, string> $lines range => first patched release
     * @return array<string, mixed>
     */
    private static function advisoryOfLines(array $lines): array
    {
        $advisory = self::advisory('GHSA-2222-3333-4444', null, 'acme/lib');
        $advisory['vulnerabilities'] = [];
        foreach ($lines as $range => $patched) {
            $advisory['vulnerabilities'][] = ['package' => ['ecosystem' => 'composer', 'name' => 'acme/lib'], 'vulnerable_version_range' => $range, 'patched_versions' => $patched];
        }

        return $advisory;
    }

    /**
     * PHPUnit's repository advisory GHSA-vvj3-c3rp-c85p as its repository
     * gives it: a range for each line, none with a lower bound.
     *
     * @return array<string, mixed>
     */
    private static function phpunitAdvisory(): array
    {
        $vulnerabilities = [];
        foreach ([['8.5.51', '8.5.52'], ['9.6.32', '9.6.33'], ['10.5.61', '10.5.62'], ['11.5.49', '11.5.50'], ['12.5.7', '12.5.8']] as [$last, $patched]) {
            $vulnerabilities[] = ['package' => ['ecosystem' => 'composer', 'name' => 'phpunit/phpunit'], 'vulnerable_version_range' => '<= ' . $last, 'patched_versions' => $patched];
        }

        return [
            'ghsa_id' => 'GHSA-vvj3-c3rp-c85p',
            'cve_id' => 'CVE-2026-24765',
            'html_url' => 'https://github.com/sebastianbergmann/phpunit/security/advisories/GHSA-vvj3-c3rp-c85p',
            'summary' => 'Unsafe Deserialization in PHPT Code Coverage Handling',
            'severity' => 'high',
            'withdrawn_at' => null,
            'vulnerabilities' => $vulnerabilities,
        ];
    }
}

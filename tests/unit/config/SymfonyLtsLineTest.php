<?php

declare(strict_types=1);

namespace app\tests\unit\config;

use PHPUnit\Framework\TestCase;

/**
 * Every Symfony component that composer.lock holds, require-dev included,
 * stays on the LTS line LINE, and composer.json's conflict keeps it there.
 *
 * Regression: composer.json named only symfony/yaml (^7.4). symfony/mailer,
 * php-cs-fixer, phpmd, pdepend and yii2-queue allow 8.x of the others, so a
 * plain `composer update` of 2026-12-09 moved symfony/console, process,
 * event-dispatcher and eight more to 8.2.0, a line with fixes until July
 * 2027 only; the updates of 2.16.5 kept them on 7.4 only by hand
 * (`--with symfony/<pkg>:^7.4`).
 *
 * The contracts (symfony/*-contracts, 3.x for 7.4 and 8.x alike) and the
 * polyfills (symfony/polyfill-*, 1.x) have lines of their own.
 */
class SymfonyLtsLineTest extends TestCase
{
    /** The LTS line every component stays on. */
    public const LINE = '7.4';

    /** The constraint of composer.json's conflict that keeps a component below the next major. */
    public const CONFLICT = '>=8.0';

    /**
     * The end of bug fixes of each LTS line (symfony.com/releases, checked
     * 2026-12-09: 7.4 gets bug fixes until November 2028 and security fixes
     * until November 2029; 8.4 LTS comes in November 2027).
     */
    private const END_OF_BUG_FIXES = [
        '7.4' => '2028-11-30',
    ];

    public function testEveryComponentOfTheLockIsOnTheLtsLine(): void
    {
        $components = $this->lockedComponents();

        $this->assertNotSame([], $components, 'composer.lock holds no Symfony component: the test reads the wrong file');
        foreach ($components as $name => $version) {
            $this->assertMatchesRegularExpression(
                '/^v?' . preg_quote(self::LINE, '/') . '\.\d+$/',
                $version,
                "{$name} {$version} is not on Symfony " . self::LINE . ' LTS: update it with'
                    . " `composer update {$name} --with {$name}:^" . self::LINE . '`.'
            );
        }
    }

    /**
     * composer.json's conflict names each component of the lock with
     * CONFLICT, so that no update, by hand or by Dependabot, resolves it to
     * the next major.
     */
    public function testRegressionTheConflictOfComposerJsonKeepsEveryComponentOnTheLine(): void
    {
        $conflict = $this->composerJson()['conflict'] ?? [];
        $this->assertIsArray($conflict);

        foreach (array_keys($this->lockedComponents()) as $name) {
            $this->assertSame(
                self::CONFLICT,
                $conflict[$name] ?? null,
                "composer.json's conflict does not keep {$name} below the next major:"
                    . " add \"{$name}\": \"" . self::CONFLICT . '", and run `composer update --lock`.'
            );
        }
    }

    /** A component that composer.json requires stays within the line too. */
    public function testWhatComposerJsonRequiresOfSymfonyIsTheLine(): void
    {
        $json = $this->composerJson();
        $required = array_merge((array)($json['require'] ?? []), (array)($json['require-dev'] ?? []));
        $checked = 0;
        foreach ($required as $name => $constraint) {
            if (self::isComponent((string)$name)) {
                $this->assertSame('^' . self::LINE, $constraint, "composer.json requires {$name} {$constraint}");
                $checked++;
            }
        }

        $this->assertGreaterThan(0, $checked, 'composer.json requires no Symfony component: symfony/yaml went missing');
    }

    /** The line still gets bug fixes; after that, move to the next LTS line with this test. */
    public function testTheLineStillGetsBugFixes(): void
    {
        $this->assertArrayHasKey(self::LINE, self::END_OF_BUG_FIXES, 'Add the end of bug fixes of Symfony ' . self::LINE . ' (symfony.com/releases).');
        $this->assertLessThan(
            self::END_OF_BUG_FIXES[self::LINE],
            gmdate('Y-m-d'),
            'Symfony ' . self::LINE . ' gets no more bug fixes: move every component to the next LTS line'
                . ' (LINE, CONFLICT and END_OF_BUG_FIXES of this test, composer.json\'s require and conflict).'
        );
    }

    /** The contracts and the polyfills are no components of the line. */
    public function testOnlyTheComponentsAreHeldToTheLine(): void
    {
        $this->assertTrue(self::isComponent('symfony/console'));
        $this->assertTrue(self::isComponent('symfony/var-exporter'));
        $this->assertFalse(self::isComponent('symfony/service-contracts'));
        $this->assertFalse(self::isComponent('symfony/deprecation-contracts'));
        $this->assertFalse(self::isComponent('symfony/polyfill-mbstring'));
        $this->assertFalse(self::isComponent('symfonycasts/reset-password-bundle'));
        $this->assertFalse(self::isComponent('yiisoft/yii2-symfonymailer'));
    }

    private static function isComponent(string $name): bool
    {
        return preg_match('~^symfony/(?!polyfill-)[a-z0-9-]+$~', $name) === 1
            && !str_ends_with($name, '-contracts');
    }

    /**
     * @return array<string, string> the version of each component, by name
     */
    private function lockedComponents(): array
    {
        $lock = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($lock);

        $components = [];
        foreach (['packages', 'packages-dev'] as $section) {
            foreach ((array)($lock[$section] ?? []) as $package) {
                $name = is_array($package) ? (string)($package['name'] ?? '') : '';
                if (self::isComponent($name)) {
                    $components[$name] = (string)($package['version'] ?? '');
                }
            }
        }
        ksort($components);

        return $components;
    }

    /**
     * @return array<mixed>
     */
    private function composerJson(): array
    {
        $json = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($json);

        return $json;
    }
}

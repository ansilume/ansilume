<?php

declare(strict_types=1);

namespace app\tests\unit\components;

use app\components\ProjectFileLanguage;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The language the reader page highlights a project file in: the name of a
 * CodeMirror mode that the page loads, or '' for plain text.
 */
class ProjectFileLanguageTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function languageProvider(): array
    {
        return [
            'playbook .yml' => ['site.yml', 'yaml'],
            'vars .yaml' => ['group_vars/all.yaml', 'yaml'],
            'upper-case extension' => ['roles/web/tasks/MAIN.YML', 'yaml'],
            'template .j2' => ['roles/web/templates/nginx.conf.j2', 'jinja2'],
            'template .jinja' => ['templates/motd.jinja', 'jinja2'],
            'template .jinja2' => ['templates/motd.jinja2', 'jinja2'],
            'module .py' => ['library/my_module.py', 'python'],
            'script .sh' => ['scripts/deploy.sh', 'shell'],
            'script .bash' => ['scripts/deploy.bash', 'shell'],
            'ini inventory' => ['inventories/prod/hosts.ini', 'properties'],
            'ansible.cfg' => ['ansible.cfg', 'properties'],
            'a .cfg elsewhere' => ['files/app.cfg', 'properties'],
            'a .conf file' => ['files/nginx.conf', 'properties'],
            'toml' => ['pyproject.toml', 'toml'],
            'markdown' => ['README.md', 'markdown'],
            'json' => ['files/settings.json', 'application/json'],
            'no extension' => ['inventories/prod/hosts', ''],
            'unknown extension' => ['files/archive.tar.gz', ''],
            'a dot in a directory only' => ['roles.d/Makefile', ''],
            'empty path' => ['', ''],
        ];
    }

    #[DataProvider('languageProvider')]
    public function testTheLanguageFollowsTheFileName(string $path, string $language): void
    {
        $this->assertSame($language, ProjectFileLanguage::of($path));
    }
}

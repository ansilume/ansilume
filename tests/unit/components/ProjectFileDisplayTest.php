<?php

declare(strict_types=1);

namespace app\tests\unit\components;

use app\components\ProjectFileDisplay;
use app\components\ProjectFileLanguage;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * How the reader page shows a project file's text: its lines next to their
 * numbers, highlighted in the browser only while the text is small enough
 * (a 500 KiB single-line file must not freeze the browser), with the
 * CodeMirror scripts of its language, and its commit shortened.
 */
class ProjectFileDisplayTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function linesProvider(): array
    {
        return [
            'an empty file' => ['', []],
            'one line without a line end' => ['a', ['a']],
            'one line with its line end' => ["a\n", ['a']],
            'two lines' => ["a\nb\n", ['a', 'b']],
            'an empty last line' => ["a\n\n", ['a', '']],
            'only a line end' => ["\n", ['']],
            'an empty first line' => ["\nb", ['', 'b']],
            'a line of spaces and tabs' => ["\t  x  \n", ["\t  x  "]],
        ];
    }

    /**
     * The text's lines as the page numbers them: a final line end ends the
     * last line and starts none.
     *
     * @param list<string> $expected
     */
    #[DataProvider('linesProvider')]
    public function testTheLinesOfTheText(string $content, array $expected): void
    {
        $this->assertSame($expected, ProjectFileDisplay::lines($content));
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: int, 3: bool}>
     */
    public static function highlightProvider(): array
    {
        $bytes = ProjectFileDisplay::HIGHLIGHT_MAX_BYTES;
        $lines = ProjectFileDisplay::HIGHLIGHT_MAX_LINES;

        return [
            'a small YAML file' => ['yaml', 120, 6, true],
            'at the byte limit' => ['yaml', $bytes, 1, true],
            'one byte above it' => ['yaml', $bytes + 1, 1, false],
            'at the line limit' => ['yaml', 10000, $lines, true],
            'one line above it' => ['yaml', 10000, $lines + 1, false],
            'JSON' => ['application/json', 40, 1, true],
            'plain text' => ['', 40, 1, false],
            'a language without a mode' => ['cobol', 40, 1, false],
        ];
    }

    /**
     * Highlighting is skipped above 200000 bytes or 5000 lines, and for text
     * without a language; the text is shown either way.
     */
    #[DataProvider('highlightProvider')]
    public function testHighlightsOnlyTextOfALanguageWithinTheLimits(string $language, int $bytes, int $lines, bool $expected): void
    {
        $this->assertSame(200000, ProjectFileDisplay::HIGHLIGHT_MAX_BYTES);
        $this->assertSame(5000, ProjectFileDisplay::HIGHLIGHT_MAX_LINES);
        $this->assertSame($expected, ProjectFileDisplay::highlights($language, $bytes, $lines));
    }

    public function testTheScriptsOfALanguageComeAfterCodeMirrorAndItsRunmodeAddon(): void
    {
        $this->assertSame([
            '/js/vendor/codemirror/codemirror.js',
            '/js/vendor/codemirror/addon/runmode/runmode.js',
            '/js/vendor/codemirror/mode/yaml/yaml.js',
        ], ProjectFileDisplay::scripts('yaml'));
        $this->assertSame([
            '/js/vendor/codemirror/codemirror.js',
            '/js/vendor/codemirror/addon/runmode/runmode.js',
            '/js/vendor/codemirror/mode/xml/xml.js',
            '/js/vendor/codemirror/mode/markdown/markdown.js',
        ], ProjectFileDisplay::scripts('markdown'), 'markdown needs the xml mode first');
        $this->assertSame([
            '/js/vendor/codemirror/codemirror.js',
            '/js/vendor/codemirror/addon/runmode/runmode.js',
            '/js/vendor/codemirror/mode/javascript/javascript.js',
        ], ProjectFileDisplay::scripts('application/json'), 'JSON is the javascript mode');
        $this->assertSame([], ProjectFileDisplay::scripts(''), 'plain text loads nothing');
        $this->assertSame([], ProjectFileDisplay::scripts('cobol'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function fileOfEachLanguageProvider(): array
    {
        $files = [];
        foreach (['site.yml', 'x.yaml', 'motd.j2', 'x.jinja', 'x.jinja2', 'filter.py', 'run.sh', 'run.bash', 'hosts.ini', 'ansible.cfg', 'x.conf', 'pyproject.toml', 'README.md', 'vars.json'] as $path) {
            $files[$path] = [$path];
        }

        return $files;
    }

    /**
     * Every language ProjectFileLanguage gives a file is highlighted with
     * scripts the repository ships under web/.
     */
    #[DataProvider('fileOfEachLanguageProvider')]
    public function testEveryLanguageOfTheReaderHasItsModeVendored(string $path): void
    {
        $language = ProjectFileLanguage::of($path);
        $this->assertNotSame('', $language, $path);

        $scripts = ProjectFileDisplay::scripts($language);

        $this->assertCount(3 + ($language === 'markdown' ? 1 : 0), $scripts, $path);
        $this->assertTrue(ProjectFileDisplay::highlights($language, 10, 1), $path);
        foreach ($scripts as $script) {
            $this->assertFileExists(dirname(__DIR__, 3) . '/web' . $script, "{$path}: {$script}");
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function commitProvider(): array
    {
        return [
            'SHA-1' => ['c59644280db0b2ea2792d572f8ba1843ff8c625f', 'c596442'],
            'SHA-256' => [str_repeat('ab', 32), 'abababa'],
            'already short' => ['abc', 'abc'],
        ];
    }

    #[DataProvider('commitProvider')]
    public function testTheShortCommitIsItsFirstSevenCharacters(string $commit, string $expected): void
    {
        $this->assertSame($expected, ProjectFileDisplay::shortCommit($commit));
    }
}

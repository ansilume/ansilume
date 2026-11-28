<?php

declare(strict_types=1);

namespace app\tests\unit\views;

use app\components\ProjectFileDisplay;
use PHPUnit\Framework\TestCase;

/**
 * Guard: the reader page highlights a project file in the browser without
 * ever handling its text as markup.
 *
 * The page sends the file's text encoded (Html::encode) in a <code>
 * element. web/js/project-file-view.js hands that element's textContent to
 * CodeMirror.runMode() (addon/runmode) with a callback, which writes each
 * token as it is, tabs included, as a text node into a fragment that
 * replaces the element's text: the content never enters innerHTML. The
 * page keeps no inline script, and loads its script and stylesheet with the
 * version of their content.
 *
 * The CodeMirror files the reader added are those of the npm package
 * codemirror@5.65.18, whose tarball was checked against the registry's
 * shasum and integrity (d7146e4271135a9b4adcd023a270185457c9c428): each is
 * pinned by its SHA-256, with its license header, so a change to a vendored
 * file is a deliberate update.
 */
final class ProjectFileViewScriptTest extends TestCase
{
    private const SCRIPT = 'web/js/project-file-view.js';

    private const VIEW = 'views/project-file/view.php';

    private const VENDOR = 'web/js/vendor/codemirror/';

    /** The files of codemirror@5.65.18 the reader added, by their SHA-256. */
    private const VENDORED = [
        'addon/runmode/runmode.js' => '920d8eee55e987468236ba7ed2886de0bb8b2fed9d7060383a39ea29924ae885',
        'mode/jinja2/jinja2.js' => '037860e24dfa4c5a27ccc3d4a0383ac500332955aa336947f4133cffa57e4e13',
        'mode/markdown/markdown.js' => '8fe7b11848f79cc9119b2a239f38a00944f6f2bb764a00bc837ecf8d34cf7690',
        'mode/properties/properties.js' => '3f85f36e32edf82eba526ad56edadf04c33864d72bf0cfae2592a490530a4966',
        'mode/python/python.js' => '19a59ca387addb04e95002c9adbe2b8c231427ce49369ac537107e3088a6947c',
        'mode/shell/shell.js' => '24f77cb162ea9d9e9fc79b95ba547a7cc10a0767e3a5a52c786d4c24253736fe',
        'mode/toml/toml.js' => '67bbbc2696788633071f2a2b8a1cf6ca4f4ac82213e3d85b7cd183d60b117679',
        'mode/xml/xml.js' => 'dc7e44d410399326f802e2924573cbf6f942a79f647fd0b97f0b607973bc9a09',
    ];

    /** The license header every CodeMirror file starts with. */
    private const LICENSE_HEADER = "// CodeMirror, copyright (c) by Marijn Haverbeke and others\n// Distributed under an MIT license: https://codemirror.net/5/LICENSE\n";

    /** Ways to turn text into markup, or to run it. */
    private const HTML_SINKS = [
        'innerHTML' => '/\binnerHTML\b/i',
        'outerHTML' => '/\bouterHTML\b/i',
        'insertAdjacentHTML' => '/\binsertAdjacentHTML\b/i',
        'document.write' => '/\bdocument\s*\.\s*write(?:ln)?\b/i',
        'createContextualFragment' => '/\bcreateContextualFragment\b/i',
        'DOMParser' => '/\bDOMParser\b/',
        'eval' => '/\beval\s*\(/',
        'Function constructor' => '/\bnew\s+Function\b/',
    ];

    public function testTheScriptWritesNoTextAsMarkup(): void
    {
        $this->assertSame([], self::found(self::read(self::SCRIPT), self::HTML_SINKS));
    }

    /**
     * The guard is only as good as its patterns.
     */
    public function testThePatternsFindEverySink(): void
    {
        foreach (
            [
                'el.innerHTML = x;', 'el.outerHTML = x;', "el.insertAdjacentHTML('beforeend', x);", 'document.write(x);',
                'range.createContextualFragment(x);', 'new DOMParser()',
                // Split, because the eval scan of bin/tests-lint.sh reads the tests too.
                'ev' . 'al(x);', 'new Function(x)',
            ] as $line
        ) {
            $this->assertNotSame([], self::found($line, self::HTML_SINKS), $line);
        }
        $this->assertSame([], self::found('code.textContent = text;', self::HTML_SINKS));
    }

    /**
     * It highlights only when the page asks (data-highlight="1"), the text
     * of the <code> element as text, with the language of data-language,
     * each token written by its own callback as a text node, in a span with
     * class names only.
     *
     * regression (final review): the script handed runMode the fragment,
     * and runmode.js turned every tab into spaces, so a copied line was no
     * longer the file's (tests/e2e/tests/projects/file-reader.spec.ts reads
     * the tab back in a browser).
     */
    public function testTheScriptHighlightsTheTextOfTheCodeElementWhenThePageAsks(): void
    {
        $script = self::read(self::SCRIPT);

        $this->assertStringContainsString("getAttribute('data-highlight') !== '1'", $script);
        $this->assertStringContainsString("getAttribute('data-language')", $script);
        $this->assertStringContainsString('.runMode(code.textContent, mode, function (text, style) {', $script);
        $this->assertStringContainsString('document.createTextNode(text)', $script);
        $this->assertStringContainsString("span.className = 'cm-' + style.replace(/ +/g, ' cm-');", $script);
        $this->assertStringContainsString('document.createDocumentFragment()', $script);
        $this->assertStringNotContainsString('mode, tokens)', $script, 'never the fragment as runMode\'s target, which expands tabs');
    }

    /**
     * runMode clears the element it writes into: in 5.65.18 with
     * textContent, never with innerHTML.
     */
    public function testTheRunmodeAddonWritesTextNodesOnly(): void
    {
        $addon = self::read(self::VENDOR . 'addon/runmode/runmode.js');

        $this->assertSame([], self::found($addon, self::HTML_SINKS));
        $this->assertStringContainsString('node.textContent = "";', $addon);
        $this->assertStringContainsString('document.createTextNode(content)', $addon);
    }

    public function testTheVendoredFilesAreThoseOfCodeMirror56518(): void
    {
        $this->assertStringContainsString('CodeMirror.version = "5.65.18";', self::read(self::VENDOR . 'codemirror.js'));
        foreach (self::VENDORED as $file => $sha256) {
            $content = self::read(self::VENDOR . $file);
            $this->assertSame($sha256, hash('sha256', $content), $file);
            $this->assertStringStartsWith(self::LICENSE_HEADER, $content, $file);
        }
    }

    /**
     * Every script the page loads for a language is a vendored file.
     */
    public function testEveryModeScriptOfTheReaderIsVendored(): void
    {
        foreach (array_keys(ProjectFileDisplay::MODE_SCRIPTS) as $language) {
            foreach (ProjectFileDisplay::scripts($language) as $script) {
                $this->assertFileExists(dirname(__DIR__, 3) . '/web' . $script, "{$language}: {$script}");
            }
        }
    }

    public function testThePageKeepsNoInlineScriptAndVersionsItsOwnFiles(): void
    {
        $view = self::read(self::VIEW);

        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $view);
        $this->assertStringContainsString("Html::jsFile(VersionedAssetUrl::of('/js/project-file-view.js'))", $view);
        $this->assertStringContainsString("Html::cssFile(VersionedAssetUrl::of('/css/project-file.css'))", $view);
        // In the branch of a text only, before the text: a refusal, a vault badge and an empty file load none.
        $stylesheet = strpos($view, "Html::cssFile(VersionedAssetUrl::of('/css/project-file.css'))");
        $this->assertGreaterThan(strpos($view, 'data-testid="project-file-empty"'), $stylesheet);
        $this->assertLessThan(strpos($view, 'data-project-file-content'), $stylesheet);
    }

    /**
     * @param array<string, string> $patterns
     * @return list<string>
     */
    private static function found(string $source, array $patterns): array
    {
        $found = [];
        foreach ($patterns as $what => $pattern) {
            if (preg_match($pattern, $source) === 1) {
                $found[] = $what;
            }
        }

        return $found;
    }

    private static function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string)file_get_contents($path);
    }
}

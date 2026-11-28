<?php

declare(strict_types=1);

namespace app\tests\unit\views;

use PHPUnit\Framework\TestCase;

/**
 * Guard: the reader page's text is readable on the dark layout.
 *
 * The layout always renders data-bs-theme="dark" (DarkThemeColoursTest),
 * and the reader page colours the tokens of a file's text itself
 * (web/css/project-file.css), without a CodeMirror theme: CodeMirror's own
 * token colours are made for a light background. Every text colour of the
 * stylesheet has a contrast of at least 4.5:1 (WCAG AA for normal text)
 * against every background it declares.
 */
final class ProjectFileColoursTest extends TestCase
{
    private const STYLESHEET = 'web/css/project-file.css';

    /** The lowest contrast ratio a text colour may have (WCAG 2.1, 1.4.3, AA). */
    private const MIN_CONTRAST = 4.5;

    /** The token classes CodeMirror's modes of the reader write most, each of which has a colour. */
    private const TOKENS = ['keyword', 'string', 'number', 'comment', 'atom', 'def', 'variable', 'variable-2', 'property', 'meta', 'tag', 'header'];

    public function testEveryTextColourIsReadableOnEveryBackground(): void
    {
        $css = self::stylesheet();
        $texts = self::colours($css, 'color');
        $backgrounds = self::colours($css, 'background');
        $this->assertNotSame([], $texts);
        $this->assertContains('#1e1e1e', $backgrounds, 'the background of the text');

        $unreadable = [];
        foreach ($texts as $text) {
            foreach ($backgrounds as $background) {
                $ratio = self::contrast($text, $background);
                if ($ratio < self::MIN_CONTRAST) {
                    $unreadable[] = sprintf('%s on %s: %.2f:1', $text, $background, $ratio);
                }
            }
        }

        $this->assertSame([], $unreadable, "Text colours below 4.5:1:\n" . implode("\n", $unreadable));
    }

    public function testTheCommonTokensHaveAColour(): void
    {
        $css = self::stylesheet();

        foreach (self::TOKENS as $token) {
            $this->assertMatchesRegularExpression('/\.project-file-text \.cm-' . preg_quote($token, '/') . '\b[^{]*\{[^}]*\bcolor:\s*#[0-9a-f]{6}/i', $css, $token);
        }
    }

    /**
     * The guard is only as good as its measure: CodeMirror's default comment
     * colour (#aa5500) and the theme's own grey (#6c757d) are too dark on
     * the text's background, its default text colour is readable.
     */
    public function testTheMeasureTellsReadableFromUnreadable(): void
    {
        $this->assertLessThan(self::MIN_CONTRAST, self::contrast('#aa5500', '#1e1e1e'));
        $this->assertLessThan(self::MIN_CONTRAST, self::contrast('#6c757d', '#1e1e1e'));
        $this->assertGreaterThan(self::MIN_CONTRAST, self::contrast('#d4d4d4', '#1e1e1e'));
        $this->assertEqualsWithDelta(21.0, self::contrast('#ffffff', '#000000'), 0.01);
        $this->assertSame(['#abcdef'], self::colours("a { color: #ABCDEF; border-color: #000000; }\nb { background-color: #111111; }", 'color'));
        $this->assertSame(['#111111', '#222222'], self::colours("b { background-color: #111111; }\nc { background: #222222; }", 'background'));
    }

    /**
     * The distinct six-digit hex colours of the declarations of $property
     * ('color': the text colours, not border-color or background-color;
     * 'background': background and background-color), lower case.
     *
     * @return list<string>
     */
    private static function colours(string $css, string $property): array
    {
        $pattern = $property === 'color'
            ? '/(?<![\w-])color:\s*(#[0-9a-f]{6})\b/i'
            : '/(?<![\w-])background(?:-color)?:\s*(#[0-9a-f]{6})\b/i';
        preg_match_all($pattern, $css, $matches);

        return array_values(array_unique(array_map('strtolower', $matches[1])));
    }

    /** The WCAG contrast ratio of two hex colours. */
    private static function contrast(string $first, string $second): float
    {
        $lighter = max(self::luminance($first), self::luminance($second));
        $darker = min(self::luminance($first), self::luminance($second));

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    /** The relative luminance of a six-digit hex colour (WCAG 2.1). */
    private static function luminance(string $hex): float
    {
        $channels = [];
        foreach ([1, 3, 5] as $offset) {
            $value = hexdec(substr($hex, $offset, 2)) / 255;
            $channels[] = $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    private static function stylesheet(): string
    {
        $path = dirname(__DIR__, 3) . '/' . self::STYLESHEET;
        self::assertFileExists($path);

        return (string)file_get_contents($path);
    }
}

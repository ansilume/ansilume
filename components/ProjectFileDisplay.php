<?php

declare(strict_types=1);

namespace app\components;

/**
 * How the reader page (views/project-file/view.php) shows the text of a
 * project file (ProjectFile): its lines next to their numbers, highlighted
 * in the browser (web/js/project-file-view.js, CodeMirror's runMode) only
 * while the text is small enough not to hold up the browser, with the
 * CodeMirror scripts of its language (ProjectFileLanguage), and its commit
 * shortened as git shortens it.
 */
final class ProjectFileDisplay
{
    /** The most bytes of text the page highlights; above it shows the text plain. */
    public const HIGHLIGHT_MAX_BYTES = 200000;

    /** The most lines of text the page highlights; above it shows the text plain. */
    public const HIGHLIGHT_MAX_LINES = 5000;

    /** How many characters of a commit the page shows, as git's short form; the full one is in its title. */
    public const SHORT_COMMIT_LENGTH = 7;

    /** Where the vendored CodeMirror 5.65.18 is served. */
    private const CODEMIRROR = '/js/vendor/codemirror/';

    /**
     * The mode scripts each language of ProjectFileLanguage needs, under
     * CODEMIRROR, in the order they load: the markdown mode needs the xml
     * mode, and JSON is the javascript mode's application/json.
     */
    public const MODE_SCRIPTS = [
        'yaml' => ['mode/yaml/yaml.js'],
        'jinja2' => ['mode/jinja2/jinja2.js'],
        'python' => ['mode/python/python.js'],
        'shell' => ['mode/shell/shell.js'],
        'properties' => ['mode/properties/properties.js'],
        'toml' => ['mode/toml/toml.js'],
        'markdown' => ['mode/xml/xml.js', 'mode/markdown/markdown.js'],
        'application/json' => ['mode/javascript/javascript.js'],
    ];

    /**
     * The lines of the text (ProjectFile::$content, its line ends LF), as
     * the page numbers them: a final line end ends the last line and starts
     * none; none for an empty text.
     *
     * @return list<string>
     */
    public static function lines(#[\SensitiveParameter] string $content): array
    {
        if ($content === '') {
            return [];
        }

        return explode("\n", str_ends_with($content, "\n") ? substr($content, 0, -1) : $content);
    }

    /**
     * Whether the page highlights a text of $bytes bytes and $lines lines in
     * $language: a language with a mode, at most HIGHLIGHT_MAX_BYTES and
     * HIGHLIGHT_MAX_LINES. A 500 KiB file on one line (minified JSON) is
     * shown plain.
     */
    public static function highlights(string $language, int $bytes, int $lines): bool
    {
        return isset(self::MODE_SCRIPTS[$language])
            && $bytes <= self::HIGHLIGHT_MAX_BYTES
            && $lines <= self::HIGHLIGHT_MAX_LINES;
    }

    /**
     * The URLs of the scripts that highlight $language, in the order they
     * load: CodeMirror, its runmode addon, the mode; none for a language
     * without a mode.
     *
     * @return list<string>
     */
    public static function scripts(string $language): array
    {
        if (!isset(self::MODE_SCRIPTS[$language])) {
            return [];
        }
        $scripts = [self::CODEMIRROR . 'codemirror.js', self::CODEMIRROR . 'addon/runmode/runmode.js'];
        foreach (self::MODE_SCRIPTS[$language] as $mode) {
            $scripts[] = self::CODEMIRROR . $mode;
        }

        return $scripts;
    }

    /**
     * The first SHORT_COMMIT_LENGTH characters of a commit (40 or 64 hex
     * characters).
     */
    public static function shortCommit(string $commit): string
    {
        return substr($commit, 0, self::SHORT_COMMIT_LENGTH);
    }
}

<?php

declare(strict_types=1);

namespace app\tests\unit\components;

use app\components\ProjectFile;
use app\components\ProjectFileText;
use app\components\VaultEnvelopeMasker;
use app\components\VaultValueMasker;
use app\tests\unit\components\vault\TemporaryTree;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * regression (final review: vault ciphertext outside `!vault |` and
 * `!vault >` blocks was shown): the reader masks every `$ANSIBLE_VAULT;`
 * envelope that the block masking does not reach, in a quoted scalar of YAML
 * or JSON (flow mappings and sequences included) up to its closing quote,
 * and at the start of a plain value to the end of its line with the lines
 * of hex digits after it; every line keeps its number, and no run of the
 * ciphertext is left. A mention of ANSIBLE_VAULT without the envelope stays.
 */
class VaultEnvelopeMaskerTest extends TestCase
{
    use TemporaryTree;

    private const MARKER = VaultValueMasker::MARKER;

    /**
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function maskedFormsProvider(): array
    {
        $header = '$ANSIBLE_VAULT;1.1;AES256';
        [$a, $b, $c] = self::hexLines();
        $escaped = $header . '\n' . $a . '\n' . $b . '\n' . $c;

        return [
            'a double-quoted YAML value on one line' => [
                "x: 1\na: !vault \"{$escaped}\"  # the db password\nb: 2\n",
                "x: 1\na: !vault \"" . self::MARKER . "\"  # the db password\nb: 2\n",
                1,
            ],
            'a double-quoted YAML value over several lines' => [
                "a: !vault \"{$header}\n  {$a}\n  {$b}\n  {$c}\"\nb: 2\n",
                "a: !vault \"" . self::MARKER . "\n\n\n  \"\nb: 2\n",
                1,
            ],
            'a single-quoted YAML value over several lines' => [
                "a: !vault '{$header}\n  {$a}\n\n  {$b}\n  {$c}'\nb: 2\n",
                "a: !vault '" . self::MARKER . "\n\n\n\n  '\nb: 2\n",
                1,
            ],
            'a quote opened on the line before the envelope' => [
                "a: !vault \"\n  {$header}\n  {$a}\n  {$b}\"\nb: 2\n",
                "a: !vault \"\n  " . self::MARKER . "\n\n  \"\nb: 2\n",
                1,
            ],
            'a flow mapping' => [
                "a: {b: !vault \"{$escaped}\", c: 1}\n",
                "a: {b: !vault \"" . self::MARKER . "\", c: 1}\n",
                1,
            ],
            'a flow sequence' => [
                "a: [!vault '{$escaped}', 2]\n",
                "a: [!vault '" . self::MARKER . "', 2]\n",
                1,
            ],
            'a JSON vars file' => [
                "{\n  \"db\": {\n    \"__ansible_vault\": \"{$escaped}\"\n  },\n  \"plain\": \"x\"\n}\n",
                "{\n  \"db\": {\n    \"__ansible_vault\": \"" . self::MARKER . "\"\n  },\n  \"plain\": \"x\"\n}\n",
                1,
            ],
            'two JSON values on one line' => [
                "{\"a\": {\"__ansible_vault\": \"{$escaped}\"}, \"b\": {\"__ansible_vault\": \"{$escaped}\"}}",
                "{\"a\": {\"__ansible_vault\": \"" . self::MARKER . "\"}, \"b\": {\"__ansible_vault\": \"" . self::MARKER . "\"}}",
                2,
            ],
            'an escaped quote and a doubled quote do not close the value' => [
                "a: \"{$header}\\\"{$a}\"\nb: '{$header}''{$b}'\n",
                "a: \"" . self::MARKER . "\"\nb: '" . self::MARKER . "'\n",
                2,
            ],
            'a verbatim tag' => [
                "a: !<!vault> |\n  {$header}\n  {$a}\n  {$b}\n  {$c}\nb: 2\n",
                "a: !<!vault> |\n  " . self::MARKER . "\n\n\n\nb: 2\n",
                1,
            ],
            'a plain value after a key and a tag' => [
                "a: !vault {$header}\n  {$a}\n  {$b}\nb: 2\n",
                "a: !vault " . self::MARKER . "\n\n\nb: 2\n",
                1,
            ],
            'a plain list item with an anchor and a blank line' => [
                "- &pw {$header}\n  {$a}\n\n  {$b}\n- 2\n",
                "- &pw " . self::MARKER . "\n\n\n\n- 2\n",
                1,
            ],
            'a quoted key and a block indicator' => [
                "\"a b\": > {$header}\n  {$a}\nc: 3\n",
                "\"a b\": > " . self::MARKER . "\n\nc: 3\n",
                1,
            ],
            'a plain envelope whose last line closes a quote in a flow sequence' => [
                "a: [!vault '\n  {$header}\n  {$a}', 2]\n",
                "a: [!vault '\n  " . self::MARKER . "\n  ', 2]\n",
                1,
            ],
            'regression (fix-wave re-review): a plain key with a # inside' => [
                "a#b: {$header}\n  {$a}\n  {$b}\nc: 3\n",
                "a#b: " . self::MARKER . "\n\n\nc: 3\n",
                1,
            ],
            'a plain key with a blank inside' => [
                "my key: !vault {$header}\n  {$a}\nc: 3\n",
                "my key: !vault " . self::MARKER . "\n\nc: 3\n",
                1,
            ],
            'an envelope at the start of the file' => [
                "{$header}\n{$a}\n{$b}\n",
                self::MARKER . "\n\n\n",
                1,
            ],
            'a quote that is never closed masks the rest' => [
                "a: \"{$header}\n  {$a}\nb: 2\n",
                "a: \"" . self::MARKER . "\n\n\n",
                1,
            ],
        ];
    }

    #[DataProvider('maskedFormsProvider')]
    public function testEveryEnvelopeIsMaskedAndEveryLineKeepsItsNumber(string $text, string $expected, int $count): void
    {
        $masked = VaultEnvelopeMasker::masked($text);

        $this->assertSame($expected, $masked['text']);
        $this->assertSame($count, $masked['masked']);
        $this->assertSame(substr_count($text, "\n"), substr_count($masked['text'], "\n"), 'every line keeps its number');
        $this->assertStringNotContainsString('$ANSIBLE_VAULT', $masked['text']);
        $this->assertNoCiphertext($masked['text']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function mentionsProvider(): array
    {
        return [
            'the word in a comment' => ["# ANSIBLE_VAULT_PASSWORD_FILE is set by the CI\na: 1\n"],
            'a variable of the shell' => ["- shell: echo \$ANSIBLE_VAULT_PASSWORD_FILE\n"],
            'the header without its dollar' => ["# the header ANSIBLE_VAULT;1.1;AES256 starts a vault file\n"],
            'the envelope inside a sentence' => ["msg: the header is \$ANSIBLE_VAULT;1.1;AES256 as usual\n"],
            'the envelope after a word in a quoted text' => ["msg: \"see \$ANSIBLE_VAULT;1.1;AES256\"\n"],
            'no envelope at all' => ["a: 1\n"],
        ];
    }

    #[DataProvider('mentionsProvider')]
    public function testAMentionWithoutAnEnvelopeAtTheStartOfAValueIsLeftAlone(string $text): void
    {
        $this->assertSame(['text' => $text, 'masked' => 0], VaultEnvelopeMasker::masked($text));
    }

    /**
     * A file with a `!vault |` block and a quoted value: the block masking
     * takes the block, this one the quoted value, and both are counted.
     */
    public function testAFileWithBothABlockAndAQuotedValueMasksBoth(): void
    {
        [$a, $b] = self::hexLines();
        $text = "a: !vault |\n  \$ANSIBLE_VAULT;1.1;AES256\n  {$a}\n  {$b}\nb: !vault \"\$ANSIBLE_VAULT;1.1;AES256\\n{$a}\\n{$b}\"\nc: 3\n";

        $masked = ProjectFileText::masked($text);

        $this->assertSame("a: !vault |\n  " . self::MARKER . "\n\n\nb: !vault \"" . self::MARKER . "\"\nc: 3\n", $masked['text']);
        $this->assertSame(2, $masked['masked']);
    }

    /**
     * A JSON file has no `!vault` tag: its envelopes are masked all the same.
     */
    public function testAJsonFileWithoutAVaultTagIsMasked(): void
    {
        [$a] = self::hexLines();

        $masked = ProjectFileText::masked("{\"__ansible_vault\": \"\$ANSIBLE_VAULT;1.1;AES256\\n{$a}\"}\n");

        $this->assertSame("{\"__ansible_vault\": \"" . self::MARKER . "\"}\n", $masked['text']);
        $this->assertSame(1, $masked['masked']);
    }

    /**
     * CRLF line ends: ProjectFileText::of() makes them LF first, so the
     * lines of a quoted value over several lines are masked and keep their
     * numbers.
     */
    public function testCrlfLineEndsAreMaskedAsLf(): void
    {
        [$a, $b] = self::hexLines();
        $text = ProjectFileText::of("a: 1\r\nb: !vault \"\$ANSIBLE_VAULT;1.1;AES256\r\n  {$a}\r\n  {$b}\"\r\nc: 3\r\n");

        $masked = ProjectFileText::masked($text);

        $this->assertSame("a: 1\nb: !vault \"" . self::MARKER . "\n\n  \"\nc: 3\n", $masked['text']);
        $this->assertSame(1, $masked['masked']);
    }

    /**
     * Linear in the size of the text: a line of a repository file of the
     * reader's limit (ProjectFile::MAX_BYTES) with an envelope every few
     * bytes, mentioned or quoted, costs one pass, not one for each envelope.
     * The first version of the masker copied the line before each envelope
     * and rewrote it for each one it masked: 1.4 s for these two lines in
     * the dev stack, against 0.03 s; the bound leaves room for a slow or
     * busy runner and for coverage.
     */
    public function testALineWithManyEnvelopesCostsOnePass(): void
    {
        $mentions = 'a: ' . str_repeat('x $ANSIBLE_VAULT; ', 28000);
        $quoted = '[' . str_repeat('"$ANSIBLE_VAULT;",', 29000) . '1]';
        $this->assertLessThanOrEqual(ProjectFile::MAX_BYTES, strlen($mentions));
        $this->assertLessThanOrEqual(ProjectFile::MAX_BYTES, strlen($quoted));

        $started = microtime(true);
        $left = VaultEnvelopeMasker::masked($mentions);
        $masked = VaultEnvelopeMasker::masked($quoted);
        $seconds = microtime(true) - $started;

        $this->assertSame(['text' => $mentions, 'masked' => 0], $left, 'an envelope within a text is left alone');
        $this->assertSame(29000, $masked['masked']);
        $this->assertSame('[' . str_repeat('"' . self::MARKER . '",', 29000) . '1]', $masked['text']);
        $this->assertLessThan(0.5, $seconds, 'one pass over each line');
    }

    /**
     * The hex lines of the first value of the fixture inline.yml, real
     * ciphertext of ansible-vault.
     *
     * @return list<string>
     */
    private static function hexLines(): array
    {
        $lines = array_map('trim', explode("\n", self::fixtureContent('inline.yml')));
        $start = array_search('$ANSIBLE_VAULT;1.1;AES256', $lines, true);
        self::assertIsInt($start);

        return array_slice($lines, $start + 1, 3);
    }

    private function assertNoCiphertext(string $text): void
    {
        $this->assertDoesNotMatchRegularExpression('/[0-9a-fA-F]{32}/', $text, 'no run of the ciphertext is left');
    }
}

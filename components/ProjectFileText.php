<?php

declare(strict_types=1);

namespace app\components;

use app\components\vault\InlineVaultExtractor;
use app\components\vault\VaultFileInspector;
use app\components\vault\VaultScanEntry;

/**
 * The text of a project file as the reader shows it, made from the file's
 * bytes without decrypting anything: valid UTF-8 with LF line ends (of()),
 * a whole-file vault told apart (isWholeFileVault()), and the ciphertext of
 * inline vault values masked line by line (masked(): `!vault` blocks, and
 * every other `$ANSIBLE_VAULT;` envelope with VaultEnvelopeMasker), so that
 * every line keeps the number Ansible and git give it.
 *
 * The text can hold plaintext secrets committed to the repository: every
 * parameter that carries it is marked #[\SensitiveParameter].
 */
final class ProjectFileText
{
    private const BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    /**
     * The file's bytes as text: invalid UTF-8 scrubbed (mb_scrub()), a UTF-8
     * byte order mark left out, CRLF and CR line ends made LF, as
     * InlineVaultExtractor counts lines.
     */
    public static function of(#[\SensitiveParameter] string $raw): string
    {
        $text = mb_scrub($raw, 'UTF-8');
        if (str_starts_with($text, self::BYTE_ORDER_MARK)) {
            $text = substr($text, strlen(self::BYTE_ORDER_MARK));
        }

        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * Whether the text is a whole encrypted file (VaultFileInspector), shown
     * without its content.
     *
     * @param string $path relative to the checkout
     */
    public static function isWholeFileVault(string $path, #[\SensitiveParameter] string $text): bool
    {
        $entries = VaultFileInspector::inspect($path, $text);

        return $entries !== [] && $entries[0]->kind === VaultScanEntry::KIND_FILE;
    }

    /**
     * The text with its vault ciphertext masked, every line kept: each
     * `!vault |` or `!vault >` block (maskedBlocks()), then every envelope
     * left in a quoted scalar, YAML or JSON, or at the start of a plain
     * value (VaultEnvelopeMasker).
     *
     * @return array{text: string, masked: int} the text, and how many values it masked
     */
    public static function masked(#[\SensitiveParameter] string $text): array
    {
        $blocks = self::maskedBlocks($text);
        $envelopes = VaultEnvelopeMasker::masked($blocks['text']);

        return ['text' => $envelopes['text'], 'masked' => $blocks['masked'] + $envelopes['masked']];
    }

    /**
     * The text with each inline vault block (InlineVaultExtractor) masked:
     * the first line of its block that holds anything becomes
     * VaultValueMasker::MARKER at that line's indentation, its other lines
     * become empty, so the text keeps its lines. A value whose block holds
     * nothing is not counted.
     *
     * @return array{text: string, masked: int} the text, and how many values it masked
     */
    private static function maskedBlocks(#[\SensitiveParameter] string $text): array
    {
        if (!str_contains($text, '!vault')) {
            return ['text' => $text, 'masked' => 0];
        }
        $lines = explode("\n", $text);
        $masked = 0;
        foreach (InlineVaultExtractor::extract($text) as $value) {
            // The block's lines follow the tag's line: 0-based indexes line .. last - 1.
            $block = self::maskedBlock(array_slice($lines, $value['line'], $value['last'] - $value['line']));
            if ($block !== null) {
                array_splice($lines, $value['line'], count($block), $block);
                $masked++;
            }
        }

        return ['text' => implode("\n", $lines), 'masked' => $masked];
    }

    /**
     * The lines of one block masked, or null when none holds anything.
     *
     * @param list<string> $lines
     * @return list<string>|null
     */
    private static function maskedBlock(#[\SensitiveParameter] array $lines): ?array
    {
        $masked = [];
        $marked = false;
        foreach ($lines as $line) {
            if (trim($line) === '') {
                $masked[] = $line;
                continue;
            }
            $masked[] = $marked ? '' : str_repeat(' ', strspn($line, ' ')) . VaultValueMasker::MARKER;
            $marked = true;
        }

        return $marked ? $masked : null;
    }
}

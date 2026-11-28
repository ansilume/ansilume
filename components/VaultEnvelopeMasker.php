<?php

declare(strict_types=1);

namespace app\components;

/**
 * Masks the vault ciphertext of a project file that the masking of
 * `!vault |` and `!vault >` blocks (ProjectFileText::masked()) does not
 * reach: every `$ANSIBLE_VAULT;` envelope
 *
 * - at the start of a single- or double-quoted scalar, YAML or JSON, in flow
 *   mappings and sequences too (`a: !vault "$ANSIBLE_VAULT;1.1;AES256\n…"`,
 *   `{"__ansible_vault": "$ANSIBLE_VAULT;…"}`), up to its closing quote,
 *   on a later line too;
 * - where the value of its line starts (after indentation, `- `, a `key:`,
 *   tags such as the verbatim `!<!vault>`, anchors or a block indicator), to
 *   the end of its line, with the lines after it that hold only hex digits
 *   and blanks (and the hex digits before a quote that closes on such a
 *   line).
 *
 * Each masked line keeps its place, as the block masking does it: the
 * envelope becomes VaultValueMasker::MARKER, the lines after it empty (a
 * closing quote keeps its line's indentation), so every line keeps its
 * number. A mention of ANSIBLE_VAULT without the envelope, or an envelope
 * within a text, is left alone; a quote that is never closed masks the rest
 * of the file, as YAML reads it into the value.
 *
 * Linear in the size of the text: each line is read once, left to right,
 * and its masked form is built as it goes; repository files are untrusted,
 * and a line with many envelopes must not cost a pass for each.
 *
 * The text can hold plaintext secrets committed to the repository: every
 * parameter that carries it is marked #[\SensitiveParameter].
 */
final class VaultEnvelopeMasker
{
    /** What starts the ciphertext of a vault value. */
    private const ENVELOPE = '$ANSIBLE_VAULT;';

    /**
     * Where the value of a line starts: after indentation, sequence dashes,
     * an optional mapping key (quoted, or plain up to the first ': ', with a
     * '#' that follows no blank, as YAML starts a comment only after one), node
     * properties (tags, anchors) and a block indicator. Every quantifier is
     * possessive, as in InlineVaultExtractor::BLOCK_HEADER, so a crafted
     * line costs no backtracking.
     */
    private const VALUE_START = '/^ *+(?:-[ \t]++)*+'
        . '(?:(?:"(?:[^"\\\\]++|\\\\.)*+"|\'(?:[^\']++|\'\')*+\'|[^#\s](?:[^\s:]++|:(?![ \t])|[ \t]++(?!#))*+)[ \t]*+:[ \t]++)?'
        . '(?:(?:[!&]\S*+|[|>][-+1-9]{0,2}+)[ \t]++)*+/';

    /** The rest of a double-quoted scalar up to its closing quote: a backslash escapes the next character. */
    private const DOUBLE_QUOTED_REST = '/(?:[^"\\\\]++|\\\\.)*+"/A';

    /** The rest of a single-quoted scalar up to its closing quote: '' is a quote within it. */
    private const SINGLE_QUOTED_REST = '/(?:[^\']++|\'\')*+\'/A';

    /** What a line that goes on with a plain envelope holds. */
    private const HEX_OR_BLANK = "0123456789abcdefABCDEF \t";

    /** What the lines after a plain envelope are inside of. */
    private const IN_HEX = 'hex';

    /**
     * What the scan is inside of when a line ends: nothing (null), a quoted
     * value that the line did not close (its quote), or the hex lines of a
     * plain value (IN_HEX).
     */
    private ?string $inside = null;

    /** How many envelopes the scan masked. */
    private int $masked = 0;

    /**
     * The text with every envelope that starts a quoted or a plain value
     * masked.
     *
     * @param string $text with LF line ends (ProjectFileText::of())
     * @return array{text: string, masked: int} the text, and how many envelopes it masked
     */
    public static function masked(#[\SensitiveParameter] string $text): array
    {
        if (!str_contains($text, self::ENVELOPE)) {
            return ['text' => $text, 'masked' => 0];
        }
        $masker = new self();
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $lines[] = $masker->line($line);
        }

        return ['text' => implode("\n", $lines), 'masked' => $masker->masked];
    }

    /**
     * $line masked, as far as a value that the lines before it opened
     * reaches into it, and every envelope after that.
     */
    private function line(#[\SensitiveParameter] string $line): string
    {
        if ($this->inside === null) {
            return $this->scan($line, 0);
        }
        if ($this->inside === self::IN_HEX) {
            return $this->hexLine($line);
        }

        return $this->quotedLine($line, $this->inside);
    }

    /**
     * A line inside a quoted value that an earlier line opened: empty up to
     * the $quote that closes it, its indentation kept, and scanned on from
     * there.
     */
    private function quotedLine(#[\SensitiveParameter] string $line, string $quote): string
    {
        $close = self::closingQuote($line, 0, $quote);
        if ($close === null) {
            return self::emptied($line);
        }
        $this->inside = null;

        return self::indentation($line, $close) . $this->scan($line, $close);
    }

    /**
     * A line after a plain envelope: empty while it holds only hex digits
     * and blanks; hex digits that a quote closes are left out up to it, as
     * in a quoted value whose envelope starts on the line after the quote;
     * any other line is a line of its own.
     */
    private function hexLine(#[\SensitiveParameter] string $line): string
    {
        $hex = strspn($line, self::HEX_OR_BLANK);
        if ($hex === strlen($line)) {
            return self::emptied($line);
        }
        $this->inside = null;
        if ($line[$hex] === '"' || $line[$hex] === "'") {
            return self::indentation($line, $hex) . $this->scan($line, $hex);
        }

        return $this->scan($line, 0);
    }

    /**
     * $line from $offset, with every envelope that starts a quoted value or
     * the line's value masked; what it leaves open goes on with the next
     * line (inside).
     */
    private function scan(#[\SensitiveParameter] string $line, int $offset): string
    {
        $masked = '';
        $search = $offset;
        $valueStart = null;
        while (($position = strpos($line, self::ENVELOPE, $search)) !== false) {
            $search = $position + strlen(self::ENVELOPE);
            $quote = self::quoteBefore($line, $position);
            if ($quote === null && $position !== ($valueStart ??= self::valueStart($line))) {
                continue;
            }
            $this->masked++;
            $masked .= substr($line, $offset, $position - $offset) . VaultValueMasker::MARKER;
            $close = $quote === null ? null : self::closingQuote($line, $position, $quote);
            if ($close === null) {
                $this->inside = $quote ?? self::IN_HEX;

                return $masked;
            }
            $offset = $close;
            $search = $close;
        }

        return $masked . substr($line, $offset);
    }

    /**
     * The quote right before the envelope at $position, blanks between
     * them skipped, or null: then it starts no quoted value. It looks back
     * only over the blanks before this envelope.
     */
    private static function quoteBefore(#[\SensitiveParameter] string $line, int $position): ?string
    {
        $before = $position - 1;
        while ($before >= 0 && ($line[$before] === ' ' || $line[$before] === "\t")) {
            $before--;
        }
        $char = $before >= 0 ? $line[$before] : '';

        return $char === '"' || $char === "'" ? $char : null;
    }

    /**
     * Where the value of $line starts (VALUE_START); -1 when PCRE gives up,
     * which then masks no plain envelope of the line.
     */
    private static function valueStart(#[\SensitiveParameter] string $line): int
    {
        return preg_match(self::VALUE_START, $line, $match) === 1 ? strlen($match[0]) : -1;
    }

    /**
     * Where the $quote that closes a scalar is on $line, searched from
     * $from; null when the line does not close it.
     */
    private static function closingQuote(#[\SensitiveParameter] string $line, int $from, string $quote): ?int
    {
        $pattern = $quote === '"' ? self::DOUBLE_QUOTED_REST : self::SINGLE_QUOTED_REST;
        if (preg_match($pattern, $line, $match, 0, $from) !== 1) {
            return null;
        }

        return $from + strlen($match[0]) - 1;
    }

    /**
     * The indentation of $line, no further than $upTo, which keeps a
     * closing quote at its place.
     */
    private static function indentation(#[\SensitiveParameter] string $line, int $upTo): string
    {
        return str_repeat(' ', min(strspn($line, ' '), $upTo));
    }

    /**
     * A line of a masked value: empty, a blank one as it is.
     */
    private static function emptied(#[\SensitiveParameter] string $line): string
    {
        return trim($line) === '' ? $line : '';
    }
}

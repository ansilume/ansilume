<?php

declare(strict_types=1);

namespace app\tests\unit;

/**
 * Reads the string constants a TypeScript file of the E2E specs exports, for
 * the tests that hold them to the PHP constants they quote
 * (RunnerGroupPageTextsTest, AnsiblePathRulesE2eTextsTest): a change of one
 * without the other fails PHPUnit, not only a browser run.
 */
trait QuotesTypeScriptConstants
{
    /**
     * The string constants $file (relative to the repository) exports in
     * single quotes, by name, unescaped.
     *
     * @return array<string, string>
     */
    private function typeScriptConstants(string $file): array
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        $this->assertIsString($source, "{$file} cannot be read.");
        preg_match_all("/^export const ([A-Z_]+) = '((?:[^'\\\\]|\\\\.)*)';$/m", $source, $matches, PREG_SET_ORDER);
        $constants = [];
        foreach ($matches as $match) {
            $constants[$match[1]] = stripcslashes($match[2]);
        }

        return $constants;
    }
}

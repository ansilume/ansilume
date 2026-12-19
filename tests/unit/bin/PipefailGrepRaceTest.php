<?php

declare(strict_types=1);

namespace app\tests\unit\bin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rule for the scripts in bin/, the docker entrypoints and the run steps of
 * the workflows, which run with `set -o pipefail` (GitHub runs a bash step
 * with -eo pipefail): no command is piped into grep with -q, -m, -l or -L,
 * which stops reading at its first match. The command writing into the pipe
 * then dies of SIGPIPE, the pipeline fails although grep matched, and the
 * check takes a match for none. The output is captured first and handed to
 * grep as a here-string: `grep -q ok <<< "$probe"`, or
 * `grep -q . <<< "$(cmd || true)"`.
 *
 * ShellCheck 0.12.0 reports the shape as SC2337 in a script that sets
 * pipefail, and the lint suite runs that version (LintSuiteFindingsTest).
 * This test covers what ShellCheck does not read: the run steps of the
 * workflows, and bin/tests-common.sh, which the suites source after setting
 * pipefail.
 *
 * Regression: up to 2.16.3 bin/diagnose checked vendor/autoload.php and the
 * Redis connection with `docker exec … | grep -q "ok"`, bin/tests-common.sh
 * found the stack with `docker compose ps app --quiet | grep -q .` and the
 * release workflow found the bundled database with
 * `… ps --services --status running | grep -qx db`; ShellCheck 0.9.0, which
 * CI ran, did not know SC2337, and the development machines skipped it.
 * PipefailCapturedOutputTest covers `echo "$OUT" | grep -q`, `head` and
 * `awk` with `exit`.
 */
class PipefailGrepRaceTest extends TestCase
{
    public function testRegressionNoScriptPipesACommandIntoAGrepThatStopsReadingEarly(): void
    {
        $root = dirname(__DIR__, 3);
        $files = array_merge(
            glob($root . '/bin/*') ?: [],
            glob($root . '/docker/*/*.sh') ?: [],
            glob($root . '/.github/workflows/*.y*ml') ?: []
        );
        $this->assertContains($root . '/bin/diagnose', $files);
        $this->assertContains($root . '/bin/tests-common.sh', $files);
        $this->assertContains($root . '/.github/workflows/release.yml', $files);
        // ci.yaml too: up to 2.18.0 the glob *.yml missed it.
        $this->assertContains($root . '/.github/workflows/ci.yaml', $files);

        $found = [];
        foreach ($files as $file) {
            foreach (explode("\n", (string)file_get_contents($file)) as $number => $line) {
                if (self::pipesIntoAnEarlyGrep($line)) {
                    $found[] = substr($file, strlen($root) + 1) . ':' . ($number + 1) . ': ' . trim($line);
                }
            }
        }

        $this->assertSame([], $found, "Capture the output and hand it to grep as a here-string (grep -q ok <<< \"\$probe\"):\n" . implode("\n", $found));
    }

    #[DataProvider('shapeProvider')]
    public function testTheRuleKnowsTheShapes(string $line, bool $pipesIntoAnEarlyGrep): void
    {
        $this->assertSame($pipesIntoAnEarlyGrep, self::pipesIntoAnEarlyGrep($line), $line);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function shapeProvider(): array
    {
        return [
            'grep -q, the diagnose probe' => ['        if docker exec "$app_container" php -r "echo \'ok\';" 2>/dev/null | grep -q "ok"; then', true],
            'grep -qx, the release workflow' => ['          if ${compose} ps --services --status running | grep -qx db; then', true],
            'grep -m1, the quickstart' => ['        | grep -m1 \'"tag_name"\' | sed \'s/x/y/\' || true', true],
            'grep -q after grep -v' => ['    if grep -v \'^\s*#\' "$dockerfile" | grep -q -- \'--break-system-packages\'; then', true],
            'grep -l' => ['find . -name "*.php" | xargs cat | grep -l x', true],
            'grep --quiet' => ['cmd | grep --quiet OK', true],
            'grep --max-count' => ['cmd | grep --max-count=1 OK', true],
            'a here-string' => ['    if grep -q "ok" <<< "$probe"; then', false],
            'a here-string of a substitution' => ['if command -v docker &>/dev/null && grep -q . <<< "$(docker compose ps app --quiet 2>/dev/null || true)"; then', false],
            'grep without a stop flag' => ['    if grep -v \'^\s*#\' "$dockerfile" | grep -- \'--break-system-packages\' >/dev/null; then', false],
            'grep -c reads everything' => ['n=$(cmd | grep -c ok)', false],
            'grep -o reads everything' => ['x=$(cmd | grep -oP \'A \K\d+\' || true)', false],
            'a pattern with -q in it' => ['cmd | grep -- "-q"', false],
            'or, not a pipe' => ['cmd || grep -q ok file', false],
            'a comment' => ['# never cmd | grep -q ok', false],
        ];
    }

    /**
     * Whether the line pipes into grep with -q, -m, -l or -L (or their long
     * names), which stops reading at its first match.
     */
    private static function pipesIntoAnEarlyGrep(string $line): bool
    {
        if (preg_match('/^\s*#/', $line) === 1) {
            return false;
        }
        $options = '(?:\s+(?!--\s)-[^\s]*)*?';
        $stopFlag = '\s+(?:-[a-zA-Z]*[qmlL][a-zA-Z0-9]*|--(?:quiet|silent|max-count|files-with(?:out)?-match(?:es)?)\b)';

        return preg_match('/(?<!\|)\|(?!\|)\s*grep' . $options . $stopFlag . '/', $line) === 1;
    }
}

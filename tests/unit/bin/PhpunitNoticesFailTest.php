<?php

declare(strict_types=1);

namespace app\tests\unit\bin;

use app\helpers\FileHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real PHPUnit with the repository's phpunit.xml on a test class
 * of its own, outside tests/, and checks that a PHPUnit notice and a
 * PHPUnit deprecation fail the run with the test that raised them, as a
 * PHPUnit warning does.
 *
 * Regression: PHPUnit 13.5 reports a mock object without expectations as a
 * PHPUnit notice and the any() matcher as a PHPUnit deprecation, and exits 0
 * for both under "OK, but there were issues!", naming no test: the suite
 * (bin/tests-phpunit.sh), which judges PHPUnit by its exit code, passed
 * them. phpunit.xml sets failOnPhpunitNotice, failOnPhpunitDeprecation and
 * displayDetailsOnPhpunitNotices and displayDetailsOnPhpunitDeprecations.
 */
class PhpunitNoticesFailTest extends TestCase
{
    /** A test class with one test of each kind; its namespace keeps it apart from the suite's. */
    private const TEST_CLASS = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace app\tests\scratch\phpunitnotices;

        use PHPUnit\Framework\TestCase;

        interface Counter
        {
            public function count(): int;
        }

        final class ScratchTest extends TestCase
        {
            public function testClean(): void
            {
                $this->assertSame(1, 1);
            }

            public function testMockWithoutExpectations(): void
            {
                $counter = $this->createMock(Counter::class);
                $counter->method('count')->willReturn(3);
                $this->assertSame(3, $counter->count());
            }

            public function testDeprecatedMatcher(): void
            {
                $counter = $this->createMock(Counter::class);
                $counter->expects($this->any())->method('count')->willReturn(3);
                $this->assertSame(3, $counter->count());
            }
        }

        PHP;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phpunit-notices-' . uniqid('', true);
        mkdir($this->directory, 0o700, true);
        file_put_contents($this->directory . '/ScratchTest.php', self::TEST_CLASS);
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->directory);
    }

    public function testPhpunitXmlIsValidForThePhpunitItRunsWith(): void
    {
        $document = new \DOMDocument();
        $this->assertTrue($document->load(self::root() . '/phpunit.xml'));

        $previous = libxml_use_internal_errors(true);
        try {
            $valid = $document->schemaValidate(self::root() . '/vendor/phpunit/phpunit/phpunit.xsd');
            $errors = array_map(static fn (\LibXMLError $error): string => trim($error->message), libxml_get_errors());
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previous);
        }

        $this->assertTrue($valid, implode("\n", $errors));
    }

    public function testACleanTestPasses(): void
    {
        [$status, $output] = $this->runPhpunit('testClean');

        $this->assertStringContainsString("\nOK (1 test, 1 assertion)\n", $output);
        $this->assertSame(0, $status, $output);
    }

    #[DataProvider('issueProvider')]
    public function testRegressionAPhpunitIssueFailsTheRunAndNamesItsTest(string $test, string $heading, string $message): void
    {
        [$status, $output] = $this->runPhpunit($test);

        $this->assertStringContainsString($heading, $output);
        $this->assertStringContainsString('1) app\\tests\\scratch\\phpunitnotices\\ScratchTest::' . $test . "\n" . $message, $output);
        $this->assertStringContainsString('OK, but there were issues!', $output);
        $this->assertSame(1, $status, $output);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function issueProvider(): array
    {
        return [
            'a PHPUnit notice: a mock object without expectations' => [
                'testMockWithoutExpectations',
                '1 test triggered 1 PHPUnit notice:',
                'No expectations were configured for the mock object for app\\tests\\scratch\\phpunitnotices\\Counter.',
            ],
            'a PHPUnit deprecation: the any() matcher' => [
                'testDeprecatedMatcher',
                '1 test triggered 1 PHPUnit deprecation:',
                'The any() invoked count expectation is deprecated',
            ],
        ];
    }

    /**
     * Runs PHPUnit with the repository's phpunit.xml on one test of the
     * scratch class.
     *
     * @return array{0: int, 1: string} exit code, output
     */
    private function runPhpunit(string $test): array
    {
        $process = proc_open(
            [
                PHP_BINARY, '-d', 'memory_limit=512M', self::root() . '/vendor/bin/phpunit',
                '--configuration', self::root() . '/phpunit.xml',
                '--no-coverage', '--colors=never',
                '--filter', '/::' . $test . '$/',
                $this->directory . '/ScratchTest.php',
            ],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            self::root()
        );
        $this->assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }
}

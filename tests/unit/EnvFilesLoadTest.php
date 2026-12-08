<?php

declare(strict_types=1);

namespace app\tests\unit;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use PHPUnit\Framework\TestCase;

/**
 * The .env files that Ansilume ships or writes load with the phpdotenv of
 * composer.lock, which `yii` and web/index.php use (safeLoad(), which stops
 * on a file it cannot parse as load() does): every variable they set
 * arrives with its value.
 *
 * Since phpdotenv 5.8.0 a value with an opening double quote and no closing
 * one stops the load with an error. Up to 5.7 that line and every line after
 * it vanished without an error. Docker Compose refuses such a .env itself,
 * so this matters where only phpdotenv reads it: a runner installed without
 * Docker (docs/runners.md), whose `yii` loads /var/www/.env; the update
 * notes of the release after 2.16.4 say so. These tests make sure that no .env of ours is such
 * a file: .env.example, from which an installation from source starts, the
 * one bin/quickstart writes, and the runner's of docs/runners.md.
 */
class EnvFilesLoadTest extends TestCase
{
    /** A variable assignment of a .env file, at the start of a line. */
    private const ASSIGNMENT = '/^([A-Z_][A-Z0-9_]*)=/m';

    /** The .env that bin/quickstart writes: its here-document. */
    private const QUICKSTART_ENV = '/^cat > \.env <<EOF\n(.*?)^EOF$/ms';

    /** The .env of a runner without Docker, as docs/runners.md writes it: its here-document. */
    private const RUNNER_ENV = '~^sudo tee \.env > /dev/null <<\'EOF\'\n(.*?)^EOF$~ms';

    /**
     * The values bin/quickstart puts into its .env, as it generates them:
     * the secrets of gen_secret (openssl rand -hex 32, cut to 32 for the
     * database), the defaults of its questions; COMPOSE_PROFILES and
     * DB_ROOT_PASSWORD are empty with an external database.
     */
    private const QUICKSTART_VALUES = [
        'NGINX_PORT' => '8080',
        'APP_URL' => 'https://ansilume.example.com',
        'DB_HOST' => 'db',
        'DB_PORT' => '3306',
        'DB_NAME' => 'ansilume',
        'DB_USER' => 'ansilume',
        'DB_PASSWORD' => '0f3a9c2e7b5d4a1f8e6c0b9d2a7f4e1c',
        'DB_ROOT_PASSWORD' => '',
        'COMPOSE_PROFILES' => '',
        'COOKIE_KEY' => '5e0c8b7a2d4f6e1a9c3b8d0f7e2a4c6b1d9f3e5a7c0b2d4f6e8a1c3b5d7f9e0a',
        'APP_SECRET' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90',
        'RUNNER_SECRET' => '9f8e7d6c5b4a39281706f5e4d3c2b1a09f8e7d6c5b4a39281706f5e4d3c2b1a0',
    ];

    public function testEnvExampleLoadsEveryVariableItSets(): void
    {
        $text = $this->read('.env.example');

        $values = Dotenv::parse($text);

        $this->assertSame(self::assignedIn($text), array_keys($values));
        $this->assertNotSame([], $values);
    }

    public function testTheEnvOfTheQuickstartLoadsWithEveryValueItWrites(): void
    {
        $this->assertSame(1, preg_match(self::QUICKSTART_ENV, $this->read('bin/quickstart'), $heredoc), 'bin/quickstart writes .env with cat > .env <<EOF');
        $text = (string)preg_replace('/\$\(date [^)]*\)/', '2026-12-08 10:00 UTC', $heredoc[1]);
        $text = (string)preg_replace_callback(
            '/\$\{([A-Z_]+)\}/',
            function (array $name): string {
                $this->assertArrayHasKey($name[1], self::QUICKSTART_VALUES, "a value for \${{$name[1]}} of the quickstart's .env");
                return self::QUICKSTART_VALUES[$name[1]];
            },
            $text
        );

        $values = Dotenv::parse($text);

        $this->assertSame(self::assignedIn($text), array_keys($values));
        $this->assertSame(self::QUICKSTART_VALUES['DB_PASSWORD'], $values['DB_PASSWORD']);
        $this->assertSame(self::QUICKSTART_VALUES['COOKIE_KEY'], $values['COOKIE_VALIDATION_KEY']);
        $this->assertSame(self::QUICKSTART_VALUES['APP_SECRET'], $values['APP_SECRET_KEY']);
        $this->assertSame(self::QUICKSTART_VALUES['RUNNER_SECRET'], $values['RUNNER_BOOTSTRAP_SECRET']);
        $this->assertSame(self::QUICKSTART_VALUES['APP_URL'], $values['APP_URL']);
        $this->assertSame('', $values['COMPOSE_PROFILES']);
        $this->assertSame('0', $values['YII_DEBUG']);
    }

    public function testTheEnvOfARunnerWithoutDockerLoads(): void
    {
        $this->assertSame(
            1,
            preg_match(self::RUNNER_ENV, $this->read('docs/runners.md'), $heredoc),
            "docs/runners.md writes the runner's .env with sudo tee .env <<'EOF'"
        );

        $values = Dotenv::parse($heredoc[1]);

        $this->assertSame(self::assignedIn($heredoc[1]), array_keys($values));
        $this->assertSame('https://ansilume.example.com', $values['API_URL']);
        $this->assertSame('your-bootstrap-secret-here', $values['RUNNER_BOOTSTRAP_SECRET']);
    }

    /**
     * Regression (phpdotenv 5.6.3, locked up to 2.16.4): a value with an
     * opening double quote and no closing one made that line and every line
     * after it vanish without an error, so the application started without
     * them. Since 5.8.0 the load stops with an error that names the line;
     * the update notes quote it.
     */
    public function testRegressionAnUnterminatedQuoteStopsTheLoadInsteadOfDroppingTheRest(): void
    {
        $this->expectException(InvalidFileException::class);
        $this->expectExceptionMessage('Failed to parse dotenv file. Encountered a missing closing quote at ["unterminated].');

        Dotenv::parse("DB_USER=ansilume\nDB_PASSWORD=\"unterminated\nAPP_SECRET_KEY=abc\n");
    }

    /**
     * The names of the variables $text assigns, in their order, each once.
     *
     * @return list<string>
     */
    private static function assignedIn(string $text): array
    {
        preg_match_all(self::ASSIGNMENT, $text, $names);

        return array_values(array_unique($names[1]));
    }

    private function read(string $file): string
    {
        $text = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        $this->assertIsString($text, "{$file} is readable");

        return $text;
    }
}

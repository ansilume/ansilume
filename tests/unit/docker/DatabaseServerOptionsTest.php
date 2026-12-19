<?php

declare(strict_types=1);

namespace app\tests\unit\docker;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The bundled MariaDB runs with the same server options in every stack: the
 * development stack and the deploy role mount a my.cnf (docker/mysql/my.cnf,
 * the role's templates/my.cnf), and docker-compose.prebuilt.yml, which
 * mounts none, passes them as flags of its db service.
 *
 * - utf8mb4_unicode_ci for the server, every new table and every
 *   connection: SET NAMES utf8mb4, which Yii sends, takes its collation from
 *   character-set-collations, not from collation-server, and a DDL that
 *   names only the charset does too; MariaDB 12.3's default is
 *   utf8mb4_uca1400_ai_ci. Regression: the prebuilt stack set no collation,
 *   so the tables created without options took the server's
 *   (utf8mb4_general_ci on 10.11, uca1400_ai_ci on 12.3) next to the
 *   unicode_ci of the others, and a comparison of their strings failed
 *   with "Illegal mix of collations" (1267).
 * - innodb_snapshot_isolation off: ON by default since MariaDB 11.6.2,
 *   it fails a write in a transaction whose row changed after the
 *   transaction's first read (1020), where 10.11 wrote the newest row
 *   (DbSessionSettings turns it off per session too).
 *
 * The options that MariaDB 10.11 does not know (character-set-collations;
 * innodb_snapshot_isolation up to 10.11.7, and 10.6.17 of the line before:
 * it came in 10.11.8 and 10.6.18) carry the loose- prefix: a
 * MariaDB that does not know an option without it refuses to start
 * ("unknown variable"), and going back to 10.11 from a backup runs the
 * newer files. innodb_file_per_table, deprecated in 12.3 and ON by
 * default, is set nowhere: 12.3 warns about it at every start.
 */
final class DatabaseServerOptionsTest extends TestCase
{
    use RendersDeployRole;

    /** The server options every stack sets, by their name with dashes. */
    private const OPTIONS = [
        'character-set-server' => 'utf8mb4',
        'collation-server' => 'utf8mb4_unicode_ci',
        'character-set-collations' => 'utf8mb4=utf8mb4_unicode_ci',
        'innodb-snapshot-isolation' => 'OFF',
    ];

    /** The options a MariaDB of the line before (10.11) may not know: each with the loose- prefix. */
    private const LOOSE = ['character-set-collations', 'innodb-snapshot-isolation'];

    /** How each task of the role names its installation directory in a dest. */
    private const INSTALL_DIR = '{{ ansilume_install_dir }}/';

    /** Options that none sets. */
    private const UNSET = ['innodb-file-per-table'];

    /** Where the db service of the development stack and the deploy role mounts the file. */
    private const MOUNT = './docker/mysql/my.cnf:/etc/mysql/conf.d/my.cnf';

    /** The services of the role that read the files they mount as another user than root, by that user and why. */
    private const NON_ROOT_READERS = [
        'app' => 'www-data (the health check, the migrations of the entrypoint and every php yii run as www-data)',
        'schedule-runner' => 'www-data (the entrypoint starts every command but php-fpm with gosu www-data)',
        'queue-worker' => 'www-data (the entrypoint starts every command but php-fpm with gosu www-data)',
        'notification-worker' => 'www-data (the entrypoint starts every command but php-fpm with gosu www-data)',
        'db' => 'mysql, uid 999 (mariadbd)',
    ];

    /** The services of the role that read the files they mount as root, and why. */
    private const ROOT_READERS = [
        'nginx' => 'the master process reads its configuration as root before it starts its workers',
    ];

    /** The files the role writes into its installation directory that no service mounts as a file, and why no container reads them. */
    private const NOT_MOUNTED = [
        './.env' => 'holds the secrets (0600): Compose reads it on the host and hands its values to the containers (env_file)',
        './docker-compose.yaml' => 'holds the database passwords as defaults (0640): Compose reads it on the host',
        './release.tar.gz' => 'the release archive, unpacked on the host',
    ];

    public function testRegressionEveryStackSetsTheSameServerOptions(): void
    {
        foreach ($this->stacks() as $stack => $options) {
            foreach (self::OPTIONS as $name => $value) {
                $this->assertSame($value, $options[$name]['value'] ?? null, "{$stack}: {$name}");
            }
            foreach (self::LOOSE as $name) {
                $this->assertTrue($options[$name]['loose'] ?? false, "{$stack}: loose-{$name}, so that MariaDB 10.11 starts with it");
            }
            foreach (self::UNSET as $name) {
                $this->assertArrayNotHasKey($name, $options, "{$stack}: {$name}");
            }
        }
    }

    /**
     * The files reach the server: docker-compose.yml and the role's
     * compose template mount ./docker/mysql/my.cnf, which the role writes
     * from its template.
     */
    public function testTheStacksWithAFileMountIt(): void
    {
        $compose = $this->compose('docker-compose.yml');
        $this->assertContains(self::MOUNT, $compose['services']['db']['volumes'] ?? [], 'docker-compose.yml');
        foreach ([false, true] as $prebuilt) {
            $role = $this->renderDeployTemplate($prebuilt, ['ansilume_db_local' => true]);
            $this->assertContains(self::MOUNT, $role['services']['db']['volumes'] ?? [], 'the deploy role' . ($prebuilt ? ', prebuilt' : ''));
        }

        $this->assertSame('{{ ansilume_install_dir }}/docker/mysql/my.cnf', $this->roleTemplates()['my.cnf']['dest'] ?? null, 'the role writes its my.cnf where its compose file mounts it from');
    }

    /**
     * Regression: the role wrote its my.cnf and its php.ini with mode 0640,
     * owned by its system user, and a container reads each as another user:
     * mariadbd its my.cnf as uid 999, and every PHP process but php-fpm's
     * master (the workers, the schedule-runner, the health check, the
     * migrations) its php.ini as www-data (the uid of ansilume_uid). Both skip
     * a configuration file they cannot read without a word: MariaDB 12.3.4
     * ran with utf8mb4_uca1400_ai_ci, innodb_snapshot_isolation 1 and 151
     * connections, and the workers without the role's memory_limit,
     * date.timezone, display_errors=Off and zend.exception_ignore_args=On.
     *
     * Every file the role writes into its installation directory that a
     * service of its compose template mounts as a file (in either mode) is
     * readable by others, unless that service reads it as root; a service
     * that mounts one names its reader (NON_ROOT_READERS, ROOT_READERS), and
     * a file no service mounts names why no container reads it
     * (NOT_MOUNTED). Neither file holds a secret.
     */
    public function testRegressionEveryFileOfTheRoleThatAContainerReadsAsAnotherUserIsReadableByOthers(): void
    {
        $mounts = $this->roleFileMounts();
        $checked = [];
        foreach ($this->roleWrites() as $path => $mode) {
            if (!isset($mounts[$path])) {
                $this->assertArrayHasKey($path, self::NOT_MOUNTED, "the role writes {$path}, which no service mounts: name in NOT_MOUNTED why no container reads it, or mount it");
                continue;
            }
            $this->assertArrayNotHasKey($path, self::NOT_MOUNTED, "{$path} is mounted");
            foreach ($mounts[$path] as $service) {
                if ($this->readsAsAnotherUser($service, $path)) {
                    $this->assertMatchesRegularExpression('/^0?[0-7]{3}$/', $mode, "the role names the mode of {$path} as an octal string");
                    $this->assertSame(4, (int)octdec($mode) & 4, "the role writes {$path} with mode {$mode}, but {$service} reads it as " . self::NON_ROOT_READERS[$service] . ', and skips a file it cannot read');
                    $checked[$path] = true;
                }
            }
        }
        $this->assertSame(['./docker/ldap/ca.pem', './docker/mysql/my.cnf', './docker/php/php.ini'], self::sorted(array_keys($checked)), 'the files that containers read as another user');
    }

    /**
     * The check itself: a file that sets an option without loose-, one
     * that sets another value, and a deprecated option are found.
     */
    public function testTheParsingOfAFileFindsEachOption(): void
    {
        $options = self::optionsOfFile("# a comment\n[mysqld]\ncharacter-set-collations = utf8mb4=utf8mb4_uca1400_ai_ci\nloose-innodb_snapshot_isolation=ON\ninnodb_file_per_table = 1\n\n[client]\ndefault-character-set = utf8mb4\n");

        $this->assertSame([
            'character-set-collations' => ['value' => 'utf8mb4=utf8mb4_uca1400_ai_ci', 'loose' => false],
            'innodb-snapshot-isolation' => ['value' => 'ON', 'loose' => true],
            'innodb-file-per-table' => ['value' => '1', 'loose' => false],
        ], $options);
        $this->assertSame(['collation-server' => ['value' => 'x', 'loose' => false], 'innodb-snapshot-isolation' => ['value' => 'OFF', 'loose' => true]], self::optionsOfFlags(['--collation-server=x', '--loose-innodb-snapshot-isolation=OFF', 'mariadbd']));
    }

    /**
     * The server options of each stack.
     *
     * @return array<string, array<string, array{value: string, loose: bool}>>
     */
    private function stacks(): array
    {
        $file = file_get_contents(dirname(__DIR__, 3) . '/docker/mysql/my.cnf');
        $this->assertIsString($file);
        $command = $this->compose('docker-compose.prebuilt.yml')['services']['db']['command'] ?? null;
        $this->assertIsArray($command, 'docker-compose.prebuilt.yml: the db service passes the server options as flags');

        return [
            'docker/mysql/my.cnf' => self::optionsOfFile($file),
            'the deploy role' => self::optionsOfFile($this->renderDeployFile('my.cnf')),
            'docker-compose.prebuilt.yml' => self::optionsOfFlags(array_map('strval', $command)),
        ];
    }

    /**
     * The options of the [mysqld] section of a my.cnf.
     *
     * @return array<string, array{value: string, loose: bool}>
     */
    private static function optionsOfFile(string $text): array
    {
        $options = [];
        $section = '';
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^\[(.+)\]$/', $line, $match) === 1) {
                $section = $match[1];
                continue;
            }
            if ($section === 'mysqld') {
                $options += self::option($line);
            }
        }

        return $options;
    }

    /**
     * The options of the flags of the server's command line.
     *
     * @param list<string> $flags
     * @return array<string, array{value: string, loose: bool}>
     */
    private static function optionsOfFlags(array $flags): array
    {
        $options = [];
        foreach ($flags as $flag) {
            if (str_starts_with($flag, '--')) {
                $options += self::option(substr($flag, 2));
            }
        }

        return $options;
    }

    /**
     * One option, `name = value`, by its name with dashes.
     *
     * @return array<string, array{value: string, loose: bool}>
     */
    private static function option(string $text): array
    {
        $parts = explode('=', $text, 2);
        $name = str_replace('_', '-', trim($parts[0]));
        $loose = str_starts_with($name, 'loose-');
        if ($loose) {
            $name = substr($name, strlen('loose-'));
        }

        return [$name => ['value' => trim($parts[1] ?? ''), 'loose' => $loose]];
    }

    /**
     * The template tasks of the role's config.yaml, by their source.
     *
     * @return array<string, array<mixed, mixed>>
     */
    private function roleTemplates(): array
    {
        $templates = [];
        foreach (self::fileTasks(Yaml::parseFile(dirname(__DIR__, 3) . '/deploy/roles/ansilume/tasks/config.yaml')) as $task) {
            if ($task['module'] === 'ansible.builtin.template') {
                $templates[(string)($task['args']['src'] ?? '')] = $task['args'];
            }
        }

        return $templates;
    }

    /**
     * The files every task of the role templates or copies into its
     * installation directory, by their path there ('./docker/php/php.ini'),
     * with their mode.
     *
     * @return array<string, string>
     */
    private function roleWrites(): array
    {
        $files = glob(dirname(__DIR__, 3) . '/deploy/roles/ansilume/tasks/*.yaml') ?: [];
        $this->assertNotSame([], $files);
        $writes = [];
        foreach ($files as $file) {
            foreach (self::fileTasks(Yaml::parseFile($file)) as $task) {
                $dest = (string)($task['args']['dest'] ?? '');
                $this->assertStringStartsWith(self::INSTALL_DIR, $dest, basename($file) . ': the role writes into its installation directory');
                $writes['./' . substr($dest, strlen(self::INSTALL_DIR))] = (string)($task['args']['mode'] ?? '');
            }
        }

        return $writes;
    }

    /**
     * The template and copy tasks of a task list, those of its blocks too.
     *
     * @return list<array{module: string, args: array<mixed, mixed>}>
     */
    private static function fileTasks(mixed $tasks): array
    {
        $found = [];
        foreach (is_array($tasks) ? $tasks : [] as $task) {
            if (!is_array($task)) {
                continue;
            }
            foreach (['ansible.builtin.template', 'ansible.builtin.copy'] as $module) {
                if (is_array($task[$module] ?? null)) {
                    $found[] = ['module' => $module, 'args' => $task[$module]];
                }
            }
            array_push($found, ...self::fileTasks($task['block'] ?? []));
        }

        return $found;
    }

    /**
     * The services of the role's compose template, in both modes, that
     * mount a file of the installation directory, by its path there.
     *
     * @return array<string, list<string>>
     */
    private function roleFileMounts(): array
    {
        $mounts = [];
        foreach ([false, true] as $prebuilt) {
            // With every file it can mount: the CA of the directory too.
            $compose = $this->renderDeployTemplate($prebuilt, ['ansilume_db_local' => true, 'ansilume_redis_local' => true, 'ansilume_ldap_ca_cert_file' => '/srv/pki/corp-ca.pem']);
            foreach ($compose['services'] ?? [] as $service => $definition) {
                foreach ($definition['volumes'] ?? [] as $volume) {
                    $source = explode(':', (string)$volume)[0];
                    if (str_starts_with($source, './') && !in_array((string)$service, $mounts[$source] ?? [], true)) {
                        $mounts[$source][] = (string)$service;
                    }
                }
            }
        }

        return $mounts;
    }

    /**
     * Whether $service reads the files it mounts as another user than root;
     * a service of neither list fails the test.
     */
    private function readsAsAnotherUser(string $service, string $path): bool
    {
        if (isset(self::ROOT_READERS[$service])) {
            return false;
        }
        $this->assertArrayHasKey($service, self::NON_ROOT_READERS, "{$service} mounts {$path}: name the user it reads the file as (NON_ROOT_READERS or ROOT_READERS)");

        return true;
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function compose(string $file): array
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 3) . '/' . $file);
        $this->assertIsArray($compose);

        return $compose;
    }
}

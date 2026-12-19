<?php

declare(strict_types=1);

namespace app\tests\unit\docker;

use app\components\ProcessStarter;
use app\services\ldap\LdapConfig;
use app\services\LoginRateLimiter;
use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use yii\helpers\FileHelper;

/**
 * The deploy role writes .env anew at every run (tasks/config.yaml), so a
 * setting it has no variable of cannot be kept on a host it manages.
 *
 * Regression (AD campaign, critic N4): the role's .env had no LDAP_* and no
 * LOGIN_* key and no way to add one. An operator who set LDAP up in .env by
 * hand lost it at the next run: LDAP turned off without a word, and the
 * nightly ldap/sync exited 78. The role now writes every LDAP_* and LOGIN_*
 * setting from a variable whose default is Ansilume's own, copies and
 * mounts the CA of the directory, and writes any other key of
 * ansilume_extra_env; tasks/validate.yaml refuses what .env cannot hold.
 */
final class DeployRoleSettingsTest extends TestCase
{
    use RendersDeployRole;

    private const ROLE = __DIR__ . '/../../../deploy/roles/ansilume';

    /** Where the role mounts the CA of ansilume_ldap_ca_cert_file, and LDAP_CA_CERT names it. */
    private const CA_MOUNT = './docker/ldap/ca.pem:/etc/ssl/ldap/ca.pem:ro';

    /** The services of the app image, which sign users in or may run php yii ldap/*. */
    private const APP_SERVICES = ['app', 'queue-worker', 'notification-worker', 'schedule-runner'];

    /**
     * The keys of .env.prod.example that the role has no variable of, which
     * ansilume_extra_env sets. A new key of the example fails this test
     * until it gets a variable of the role or goes on this list.
     */
    private const LEFT_TO_EXTRA_ENV = [
        // Compose's own (the role names the images and has no profiles).
        'ANSILUME_IMAGE_TAG',
        'ARTIFACT_MAX_BYTES_PER_JOB',
        'ARTIFACT_MAX_JOBS_WITH_ARTIFACTS',
        'ARTIFACT_MAX_TOTAL_BYTES',
        'ARTIFACT_RETENTION_DAYS',
        'COMPOSE_PROFILES',
        'JOB_LOG_PATH',
        'JOB_PROGRESS_TIMEOUT',
        'JOB_QUEUE_TIMEOUT',
        'JOB_RECLAIM_MODE',
        'JOB_WORKSPACE_PATH',
        'MAINTENANCE_ARTIFACT_CLEANUP_INTERVAL',
        'RUNNER_TRUSTED_NETWORKS',
        'SESSION_COOKIE_SECURE',
        'SESSION_TIMEOUT',
    ];

    /** @var array<string, string> */
    private array $savedEnv = [];

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            $_ENV[$name] = $value;
        }
        $this->savedEnv = [];
        parent::tearDown();
    }

    public function testRegressionTheEnvWritesEveryLdapAndSignInSetting(): void
    {
        $written = $this->keysOf($this->renderDeployFile('env'));
        $wanted = ['TRUSTED_PROXIES'];
        foreach (['.env.prod.example', '.env.example'] as $example) {
            foreach ($this->keysOf((string)file_get_contents(dirname(__DIR__, 3) . '/' . $example), true) as $key) {
                if (str_starts_with($key, 'LDAP_') || str_starts_with($key, 'LOGIN_')) {
                    $wanted[] = $key;
                }
            }
        }
        // What the code reads, whether or not an example shows it.
        preg_match_all("/\\\$_ENV\\['(LDAP_[A-Z_]+)'\\]/", (string)file_get_contents(dirname(__DIR__, 3) . '/config/params.php'), $params);
        preg_match_all("/LoginRateLimiter::setting\\('(LOGIN_[A-Z_]+)'/", (string)file_get_contents(dirname(__DIR__, 3) . '/config/services.php'), $services);
        $wanted = array_merge($wanted, $params[1], $services[1]);
        $this->assertGreaterThanOrEqual(25, count(array_unique($wanted)));

        foreach (array_unique($wanted) as $key) {
            $this->assertContains($key, $written, "The role's .env writes {$key}.");
        }
    }

    public function testEveryOtherKeyOfTheProductionExampleIsLeftToExtraEnv(): void
    {
        $example = $this->keysOf((string)file_get_contents(dirname(__DIR__, 3) . '/.env.prod.example'), true);
        // APP_URL is written once ansilume_app_url is set (DeployRoleAppUrlTest).
        $written = $this->keysOf($this->renderDeployFile('env', ['ansilume_app_url' => 'https://ansilume.example.com']));
        $missing = array_values(array_diff($example, $written));
        sort($missing);

        $this->assertSame(self::LEFT_TO_EXTRA_ENV, $missing);
    }

    /**
     * Rendered with the role's defaults, .env configures LDAP and the
     * throttle as an .env without any of their keys does: the defaults are
     * Ansilume's own, LDAP off. An empty value is no default:
     * LDAP_USER_FILTER='' would search with an empty filter,
     * LDAP_AUTO_PROVISION='' turns provisioning off, LDAP_PORT='' is 0.
     */
    public function testTheDefaultsAreThoseOfAnsilume(): void
    {
        $env = Dotenv::parse($this->renderDeployFile('env'));

        $this->assertEquals($this->ldapConfigWith([]), $this->ldapConfigWith($env));
        $this->assertFalse($this->ldapConfigWith($env)->enabled);
        foreach (['LOGIN_MAX_FAILURES' => 5, 'LOGIN_MAX_FAILURES_PER_IP' => 100, 'LOGIN_FAILURE_WINDOW' => 900] as $name => $default) {
            putenv($name . '=' . $env[$name]);
            try {
                $this->assertSame($default, LoginRateLimiter::setting($name, -1), $name);
            } finally {
                putenv($name);
            }
        }
    }

    /**
     * Each value reaches PHP as it was set: $, #, blanks, %1$s, a backslash
     * and a double quote inside single quotes, a list of hosts, booleans,
     * and a role mapping whose group holds a single quote (written as
     * \u0027 in its JSON). Compose reads single-quoted values alike
     * (checked with docker compose config: it has no escape in single
     * quotes but a backslash before the closing quote, which validate.yaml
     * refuses).
     */
    public function testTheValuesReachThePhpProcessesAsTheyWereSet(): void
    {
        $mapping = [
            'CN=Ansilume Admins,OU=Groups,DC=corp,DC=example,DC=com' => 'admin',
            "CN=O'Brien\\, IT,OU=Groups,DC=corp,DC=example,DC=com" => 'operator',
        ];
        $env = Dotenv::parse($this->renderDeployFile('env', [
            'ansilume_ldap_enabled' => true,
            'ansilume_ldap_host' => ['dc01.corp.example.com', 'dc02.corp.example.com'],
            'ansilume_ldap_encryption' => 'ldaps',
            'ansilume_ldap_port' => 636,
            'ansilume_ldap_verify_peer' => false,
            'ansilume_ldap_bind_dn' => 'CN=svc ansilume,OU=Service Accounts,DC=corp,DC=example,DC=com',
            'ansilume_ldap_bind_password' => 'p$ss #w\\rd%1$s"x',
            'ansilume_ldap_user_filter' => '(&(objectCategory=person)(|(sAMAccountName=%s)(userPrincipalName=%1$s)))',
            'ansilume_ldap_role_mapping' => $mapping,
            'ansilume_ldap_auto_provision' => false,
            'ansilume_login_max_failures' => 3,
            'ansilume_trusted_proxies' => '172.18.0.1, 10.0.0.0/8',
            'ansilume_extra_env' => ['SESSION_COOKIE_SECURE' => true, 'RUNNER_TRUSTED_NETWORKS' => '127.0.0.0/8 #x'],
        ]));

        $this->assertSame('true', $env['LDAP_ENABLED']);
        $this->assertSame('dc01.corp.example.com dc02.corp.example.com', $env['LDAP_HOST']);
        $this->assertSame('636', $env['LDAP_PORT']);
        $this->assertSame('false', $env['LDAP_VERIFY_PEER']);
        $this->assertSame('false', $env['LDAP_AUTO_PROVISION']);
        $this->assertSame('CN=svc ansilume,OU=Service Accounts,DC=corp,DC=example,DC=com', $env['LDAP_BIND_DN']);
        $this->assertSame('p$ss #w\\rd%1$s"x', $env['LDAP_BIND_PASSWORD']);
        $this->assertSame('(&(objectCategory=person)(|(sAMAccountName=%s)(userPrincipalName=%1$s)))', $env['LDAP_USER_FILTER']);
        $this->assertSame('3', $env['LOGIN_MAX_FAILURES']);
        $this->assertSame('172.18.0.1, 10.0.0.0/8', $env['TRUSTED_PROXIES']);
        $this->assertSame('true', $env['SESSION_COOKIE_SECURE']);
        $this->assertSame('127.0.0.0/8 #x', $env['RUNNER_TRUSTED_NETWORKS']);

        $config = $this->ldapConfigWith($env);
        $this->assertNull($config->settingsError);
        $this->assertNull($config->roleMappingError);
        $this->assertTrue($config->enabled);
        $this->assertFalse($config->verifyPeer);
        $this->assertFalse($config->autoProvision);
        $this->assertSame('ldaps://dc01.corp.example.com:636 ldaps://dc02.corp.example.com:636', $config->uri());
        $this->assertSame(array_change_key_case($mapping), array_change_key_case($config->roleMapping));
    }

    /**
     * ansilume_ldap_ca_cert_file is copied to docker/ldap/ca.pem and mounted
     * read-only into the four services of the app image, with the prebuilt
     * images and when building, and LDAP_CA_CERT names the mount. Without it
     * nothing is mounted, and LDAP_CA_CERT is ansilume_ldap_ca_cert.
     */
    public function testTheCaFileIsMountedWhereLdapCaCertNamesIt(): void
    {
        foreach ([true, false] as $prebuilt) {
            $compose = $this->renderDeployTemplate($prebuilt, ['ansilume_ldap_ca_cert_file' => '/srv/pki/corp-ca.pem']);
            foreach ($compose['services'] as $name => $service) {
                $mounted = in_array(self::CA_MOUNT, $service['volumes'] ?? [], true);
                $this->assertSame(in_array($name, self::APP_SERVICES, true), $mounted, "{$name}, prebuilt: " . var_export($prebuilt, true));
            }
            $bare = $this->renderDeployTemplate($prebuilt);
            foreach ($bare['services'] as $name => $service) {
                $this->assertNotContains(self::CA_MOUNT, $service['volumes'] ?? [], $name);
            }
        }
        $target = explode(':', self::CA_MOUNT)[1];
        $this->assertSame($target, Dotenv::parse($this->renderDeployFile('env', ['ansilume_ldap_ca_cert_file' => '/srv/pki/corp-ca.pem']))['LDAP_CA_CERT']);
        $this->assertSame('/etc/ssl/own/ca.pem', Dotenv::parse($this->renderDeployFile('env', ['ansilume_ldap_ca_cert' => '/etc/ssl/own/ca.pem']))['LDAP_CA_CERT']);
        $this->assertSame('', Dotenv::parse($this->renderDeployFile('env'))['LDAP_CA_CERT']);
    }

    /**
     * The copy is readable by www-data (a CA certificate is no secret) and
     * restarts the stack, as a container keeps the inode it mounted; the
     * .env task never prints the file's secrets with --diff.
     */
    public function testTheConfigTasksCopyTheCaAndKeepEnvOutOfTheDiff(): void
    {
        $tasks = Yaml::parse((string)file_get_contents(self::ROLE . '/tasks/config.yaml'));
        $copy = $this->taskWith($tasks, 'ansible.builtin.copy');
        $this->assertSame('{{ ansilume_ldap_ca_cert_file }}', $copy['ansible.builtin.copy']['src']);
        $this->assertSame('{{ ansilume_install_dir }}/docker/ldap/ca.pem', $copy['ansible.builtin.copy']['dest']);
        $this->assertSame('0644', $copy['ansible.builtin.copy']['mode']);
        $this->assertSame('Restart ansilume stack', $copy['notify']);
        $this->assertSame('ansilume_ldap_ca_cert_file | length > 0', $copy['when']);

        foreach ($tasks as $task) {
            if (($task['ansible.builtin.template']['src'] ?? null) === 'env') {
                $this->assertFalse($task['diff'], 'The .env task prints no diff.');
                $this->assertSame('0600', $task['ansible.builtin.template']['mode']);
            }
        }
        $directories = $this->taskWith($tasks, 'ansible.builtin.file')['loop'];
        $this->assertContains('docker/ldap', $directories);
    }

    /**
     * validate.yaml checks every variable that templates/env writes in
     * quotes (but the role mapping, whose quotes the template escapes),
     * and main.yaml runs it before anything changes on the host.
     */
    public function testTheValidationCoversEveryQuotedVariable(): void
    {
        preg_match_all('/quoted\((ansilume_[a-z_]+)/', (string)file_get_contents(self::ROLE . '/templates/env'), $calls);
        $quoted = array_values(array_diff(array_unique($calls[1]), ['ansilume_ldap_role_mapping']));
        $validate = Yaml::parse((string)file_get_contents(self::ROLE . '/tasks/validate.yaml'));
        $checked = array_keys($validate[0]['vars']['ansilume_env_quoted']);
        sort($quoted);
        sort($checked);

        // LDAP_CA_CERT is either the fixed mount or ansilume_ldap_ca_cert.
        $expected = array_values(array_unique([...$quoted, 'ansilume_ldap_ca_cert']));
        sort($expected);
        $this->assertSame($expected, $checked);

        $main = (string)file_get_contents(self::ROLE . '/tasks/main.yaml');
        $this->assertLessThan(strpos($main, 'include_tasks: system.yaml'), strpos($main, 'include_tasks: validate.yaml'));
    }

    /**
     * The validation, run by Ansible: it refuses a value .env cannot hold,
     * a key of ansilume_extra_env the role writes itself, a throttle limit
     * that is no whole number and a setting given twice, and names the
     * variables, never a value.
     */
    public function testTheValidationRefusesWhatEnvCannotHold(): void
    {
        $ok = $this->validate([
            'ansilume_ldap_bind_password' => 'S3cret $#%1$s "x" \\y',
            'ansilume_ldap_role_mapping' => ["CN=O'Brien,DC=x" => 'admin'],
            'ansilume_extra_env' => ['SESSION_COOKIE_SECURE' => true, 'JOB_QUEUE_TIMEOUT' => 1800],
        ]);
        $this->assertSame(0, $ok['rc'], $ok['out']);

        $cases = [
            'quotes' => [
                ['ansilume_ldap_bind_password' => "S3cret-it's", 'ansilume_ldap_base_dn' => "DC=a\nDC=b", 'ansilume_extra_env' => ['SESSION_TIMEOUT' => 'S3cret-ends\\']],
                'ansilume_extra_env.SESSION_TIMEOUT, ansilume_ldap_base_dn, ansilume_ldap_bind_password cannot be written to .env',
            ],
            'keys' => [
                ['ansilume_extra_env' => ['DB_PASSWORD' => 'S3cret', '1BAD' => 'x', 'LDAP_HOST' => 'y']],
                'Invalid keys: 1BAD. Keys of the role, set them with their variables: DB_PASSWORD, LDAP_HOST.',
            ],
            'numbers' => [
                ['ansilume_login_failure_window' => '15m'],
                'ansilume_login_failure_window are whole numbers',
            ],
            'twice' => [
                ['ansilume_ldap_bind_password' => 'S3cret', 'ansilume_ldap_bind_password_file' => '/run/secrets/ldap'],
                'ansilume_ldap_bind_password or ansilume_ldap_bind_password_file, not both',
            ],
        ];
        foreach ($cases as $name => [$variables, $message]) {
            $result = $this->validate($variables);
            $this->assertNotSame(0, $result['rc'], $name);
            $this->assertStringContainsString($message, $result['out'], $name);
            $this->assertStringNotContainsString('S3cret', $result['out'], "{$name}: no value in the output");
        }
    }

    /**
     * @param array<string, mixed> $variables
     * @return array{rc: int, out: string}
     */
    private function validate(array $variables): array
    {
        $playbook = $this->ansiblePlaybook();
        $dir = sys_get_temp_dir() . '/deploy-role-validate-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents($dir . '/play.yaml', implode("\n", [
                '- hosts: localhost',
                '  gather_facts: false',
                '  connection: local',
                '  tasks:',
                '    - ansible.builtin.include_role:',
                '        name: ansilume',
                '        tasks_from: validate.yaml',
                '',
            ]));
            file_put_contents($dir . '/vars.json', (string)json_encode((object)$variables));
            $process = ProcessStarter::open(
                [$playbook, '-i', 'localhost,', $dir . '/play.yaml', '-e', '@' . $dir . '/vars.json'],
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                $dir,
                [
                    'PATH' => (string)getenv('PATH'),
                    'HOME' => $dir,
                    'ANSIBLE_ROLES_PATH' => dirname(self::ROLE),
                    'ANSIBLE_LOCALHOST_WARNING' => '0',
                    'ANSIBLE_NOCOLOR' => '1',
                    'ANSIBLE_LOCAL_TEMP' => $dir . '/tmp',
                ],
            );
            $this->assertNotNull($process);
            $out = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);

            return ['rc' => proc_close($process), 'out' => $out];
        } finally {
            FileHelper::removeDirectory($dir);
        }
    }

    private function ansiblePlaybook(): string
    {
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $dir) {
            if ($dir !== '' && is_file($dir . '/ansible-playbook')) {
                return $dir . '/ansible-playbook';
            }
        }
        $this->markTestSkipped('ansible-playbook is needed to run the role\'s validation.');
    }

    /**
     * @param array<string, string> $env the .env as Dotenv reads it; [] for none
     */
    private function ldapConfigWith(array $env): LdapConfig
    {
        foreach (array_keys($_ENV) as $name) {
            if (str_starts_with((string)$name, 'LDAP_')) {
                $this->savedEnv[(string)$name] ??= (string)$_ENV[$name];
                unset($_ENV[$name]);
            }
        }
        foreach ($env as $name => $value) {
            if (str_starts_with($name, 'LDAP_')) {
                $_ENV[$name] = $value;
            }
        }
        try {
            $params = require dirname(__DIR__, 3) . '/config/params.php';
        } finally {
            foreach (array_keys($_ENV) as $name) {
                if (str_starts_with((string)$name, 'LDAP_')) {
                    unset($_ENV[$name]);
                }
            }
        }
        $this->assertIsArray($params['ldap']);

        return LdapConfig::fromArray($params['ldap']);
    }

    /**
     * The keys of an .env text; with $commented also those of lines that
     * show a setting commented out (#KEY=, # KEY=).
     *
     * @return list<string>
     */
    private function keysOf(string $text, bool $commented = false): array
    {
        $pattern = $commented ? '/^#? ?([A-Z][A-Z0-9_]*)=/m' : '/^([A-Z][A-Z0-9_]*)=/m';
        preg_match_all($pattern, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * The first task of $tasks that calls $module.
     *
     * @param array<int, array<string, mixed>> $tasks
     * @return array<string, mixed>
     */
    private function taskWith(array $tasks, string $module): array
    {
        foreach ($tasks as $task) {
            if (isset($task[$module])) {
                return $task;
            }
        }
        self::fail("No task calls {$module}.");
    }
}

<?php

declare(strict_types=1);

namespace app\tests\unit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The project file reader shows what the checkout holds and nothing more:
 * it never decrypts (no stored secret, no credential, no vault password) and
 * never runs anything (no process, no Ansible). Its code, its page's and its
 * API's never name what would: the code of each file is read with its
 * comments left out, so a docblock may say what the reader does not do.
 */
class ProjectFileReaderNeverDecryptsTest extends TestCase
{
    /**
     * The reader and the controllers of its page and its API, relative to
     * the repository root. The controllers are checked once they exist.
     */
    private const FILES = [
        'services/ProjectFileReader.php',
        'controllers/ProjectFileController.php',
        'controllers/api/v1/ProjectFilesController.php',
    ];

    /** The value object, the language and the helpers of the reader. */
    private const COMPONENTS = 'components/ProjectFile*.php';

    /** Files that must be there, so the guard never passes on nothing. */
    private const REQUIRED = [
        'services/ProjectFileReader.php',
        'components/ProjectFile.php',
        'components/ProjectFileLanguage.php',
    ];

    /**
     * What the code may not name, with why. Credential and SecretCipher by
     * their class names, the credential service by its component ID too (a
     * reason may say "credentials"); opens() is
     * VaultEnvelope's decryption; Ansible as a command (ansible,
     * ansible-vault, ...) or a class that runs it (AnsibleInventoryRunner),
     * while ansible.cfg, which the reader reads for the vault password
     * sources, and AnsibleCfgVaultReader, which reads it, are allowed.
     */
    private const FORBIDDEN = [
        '/SecretCipher/' => 'decrypts stored secrets',
        '/Credential|credentialService/' => 'reads credentials',
        '/\bopens\b/' => 'VaultEnvelope::opens() decrypts a vault',
        '/ProcessStarter|\bproc_open\b|\b(?:shell_)?exec\b|\b(?:system|passthru|popen|pcntl_exec)\s*\(|`/' => 'runs a process',
        '/\bansible(?:-[a-z]+)?\b(?!\.cfg)|\bAnsible(?!Cfg)\w/' => 'runs Ansible',
    ];

    public function testTheReaderItsPageAndItsApiNeverDecryptOrRun(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (self::REQUIRED as $required) {
            $this->assertFileExists($root . '/' . $required);
        }
        $checked = 0;
        foreach (self::files($root) as $file) {
            $this->assertSame([], self::findings((string)file_get_contents($root . '/' . $file)), $file);
            $checked++;
        }
        $this->assertGreaterThanOrEqual(count(self::REQUIRED), $checked);
    }

    /**
     * The names of the shell functions are split, so that the lint suite's
     * scan for their calls (bin/tests-lint.sh) does not take this data for one.
     *
     * @return array<string, array{0: string}>
     */
    public static function forbiddenCodeProvider(): array
    {
        return [
            'the cipher' => ['$plain = (new SecretCipher())->decrypt($blob);'],
            'a credential' => ['use app\models\Credential;'],
            'the credential service' => ['$service = CredentialService::class;'],
            'the credential service by its component ID' => ['\Yii::$app->get(\'credentialService\');'],
            'a vault opened' => ['$envelope->opens($password);'],
            'VaultEnvelope::opens' => ['VaultEnvelope::parse($text)->opens($password);'],
            'proc_open' => ['proc_open($command, [], $pipes);'],
            'exec' => ['ex' . 'ec(\'ls\');'],
            'shell_exec' => ['shell_ex' . 'ec(\'ls\');'],
            'system' => ['sys' . 'tem (\'ls\');'],
            'passthru' => ['pass' . 'thru(\'ls\');'],
            'popen' => ['popen(\'ls\', \'r\');'],
            'backticks' => ['$out = `ls`;'],
            'the process starter' => ['ProcessStarter::open($command, $env);'],
            'ansible-vault' => ['$command = [\'ansible-vault\', \'view\', $path];'],
            'ansible-playbook' => ['$command = "ansible-playbook site.yml";'],
            'ansible' => ['$command = [\'ansible\', \'all\', \'-m\', \'ping\'];'],
            'a class that runs Ansible' => ['new AnsibleInventoryRunner();'],
        ];
    }

    /**
     * The guard catches each kind of call it is for.
     */
    #[DataProvider('forbiddenCodeProvider')]
    public function testTheGuardFindsWhatItIsFor(string $code): void
    {
        $this->assertNotSame([], self::findings("<?php\n" . $code . "\n"), $code);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function allowedCodeProvider(): array
    {
        return [
            'a comment' => ["// proc_open(), SecretCipher, Credential and ansible-vault are never used\n\$x = 1;"],
            'a docblock' => ["/** It never opens a vault or runs ansible. */\n\$x = 1;"],
            'ansible.cfg' => ['$name = \'ansible.cfg\';'],
            'the reader of ansible.cfg' => ['$cfg = AnsibleCfgVaultReader::read($root);'],
            'its settings' => ['function f(AnsibleCfgVaultSettings $cfg): void {}'],
            'Ansible Vault in a message' => ['$reason = \'The whole file is encrypted with Ansible Vault.\';'],
            'credentials in a message' => ['$reason = \'.git holds the remote URL with its credentials.\';'],
            'a file opened' => ['$file = $this->open($path);'],
            'executable' => ['$x = \'executable\';'],
        ];
    }

    #[DataProvider('allowedCodeProvider')]
    public function testTheGuardLetsTheReaderDoItsWork(string $code): void
    {
        $this->assertSame([], self::findings("<?php\n" . $code . "\n"), $code);
    }

    /**
     * @return list<string>
     */
    private static function files(string $root): array
    {
        $files = array_values(array_filter(self::FILES, static fn (string $file): bool => is_file($root . '/' . $file)));
        foreach (glob($root . '/' . self::COMPONENTS) ?: [] as $path) {
            $files[] = substr($path, strlen($root) + 1);
        }

        return $files;
    }

    /**
     * What the code of $source names that it may not, as "<match> (<why>)".
     *
     * @return list<string>
     */
    private static function findings(string $source): array
    {
        $code = self::withoutComments($source);
        $found = [];
        foreach (self::FORBIDDEN as $pattern => $why) {
            if (preg_match($pattern, $code, $match) === 1) {
                $found[] = sprintf('%s (%s)', $match[0], $why);
            }
        }

        return $found;
    }

    private static function withoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $code .= ' ';
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}

<?php

declare(strict_types=1);

namespace app\components;

/**
 * Build the environment variable set the runner needs for its git
 * subprocesses (a clone, or the commands that update a checkout),
 * including SSH-key materialisation and HTTPS credential-helper injection.
 *
 * Extracted from RunnerController so the ~100-LOC credential-handling
 * logic lives in one focused unit rather than bloating the CLI command.
 * This class takes the runner-payload shape (already-decrypted secret
 * arrays) so the runner doesn't need DB access. The server-side
 * ProjectService decrypts its project's credential (ActiveRecord +
 * CredentialService) and hands it over in that shape to
 * applyHttpsCredentialEnv(), so that both paths inject the same HTTPS
 * credential helper.
 *
 * Security: private keys are written to a 0600 temp file, and the
 * tempfile path is returned via an out-parameter so the caller can
 * unlink it in a `finally` block after the git command completes.
 */
final class GitEnvBuilder
{
    /**
     * Writable HOME for the runner-side git subprocess. Same rationale as
     * ProjectService::GIT_HOME on the server side: the default www-data
     * home (`/var/www`) is root-owned, so any tool that probes `~/.gitconfig`
     * or SSH's `~/.ssh/known_hosts` blows up with EACCES. The matching
     * directory is created and chowned in docker/runner/entrypoint.sh.
     */
    public const GIT_HOME = '/var/www/runtime/git-home';

    /**
     * @param array{credential_type: string, username: string|null, env_var_name?: string|null, secrets: array<string, string>}|null $scmCredential
     * @param string|null $sshKeyFile Filled in with the temp path when an SSH key was materialised.
     * @return array<string, string>
     */
    public function build(
        #[\SensitiveParameter] string $scmUrl,
        #[\SensitiveParameter] ?array $scmCredential,
        ?string &$sshKeyFile
    ): array {
        $env = $this->baseEnv();

        if ($scmCredential === null || $scmUrl === '') {
            return $env;
        }

        if ($this->isSshUrl($scmUrl)) {
            $keyFile = $this->writeSshKeyFile($scmCredential);
            if ($keyFile !== null) {
                $sshKeyFile = $keyFile;
                $env['GIT_SSH_COMMAND'] = 'ssh -i ' . escapeshellarg($keyFile)
                    . ' -o StrictHostKeyChecking=accept-new'
                    . ' -o UserKnownHostsFile=/dev/null'
                    . ' -o BatchMode=yes';
            }
        } elseif ($this->isHttpsUrl($scmUrl)) {
            $this->applyHttpsCredentialEnv($scmCredential, $env);
        }

        return $env;
    }

    /**
     * @return array<string, string>
     */
    private function baseEnv(): array
    {
        return [
            'HOME' => self::GIT_HOME,
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => 'safe.directory',
            'GIT_CONFIG_VALUE_0' => '*',
        ];
    }

    /**
     * SSH URL detection (scp-style `git@host:path` or `ssh://`).
     */
    public function isSshUrl(#[\SensitiveParameter] string $url): bool
    {
        return str_starts_with($url, 'ssh://')
            || (str_contains($url, '@') && str_contains($url, ':') && !str_starts_with($url, 'http'));
    }

    public function isHttpsUrl(#[\SensitiveParameter] string $url): bool
    {
        return str_starts_with($url, 'https://') || str_starts_with($url, 'http://');
    }

    /**
     * @param array{credential_type: string, username: string|null, env_var_name?: string|null, secrets: array<string, string>} $scmCredential
     */
    private function writeSshKeyFile(#[\SensitiveParameter] array $scmCredential): ?string
    {
        if ($scmCredential['credential_type'] !== 'ssh_key') {
            return null;
        }
        $key = $scmCredential['secrets']['private_key'] ?? '';
        if ($key === '') {
            return null;
        }

        $oldUmask = umask(0o177); // create files as 0600
        $keyFile = tempnam(sys_get_temp_dir(), 'ansilume_ssh_');
        file_put_contents($keyFile, $key);
        umask($oldUmask);
        return $keyFile;
    }

    /**
     * Append a credential helper to the GIT_CONFIG_* entries of $env for a
     * token or username/password credential: git reads the username and the
     * password from it, so neither is written to disk or into a URL. A
     * credential of another type, or one without a username or a secret,
     * adds nothing. Used by build() on the runner and by ProjectService on
     * the server.
     *
     * @param array{credential_type: string, username: string|null, env_var_name?: string|null, secrets: array<string, string>} $scmCredential
     * @param array<string, string> $env
     */
    public function applyHttpsCredentialEnv(
        #[\SensitiveParameter] array $scmCredential,
        #[\SensitiveParameter] array &$env
    ): void {
        $username = '';
        $password = '';
        if ($scmCredential['credential_type'] === 'token') {
            $username = !empty($scmCredential['username']) ? (string)$scmCredential['username'] : 'x-access-token';
            $password = $scmCredential['secrets']['token'] ?? '';
        } elseif ($scmCredential['credential_type'] === 'username_password') {
            $username = (string)($scmCredential['username'] ?? '');
            $password = $scmCredential['secrets']['password'] ?? '';
        }
        if ($username === '' || $password === '') {
            return;
        }
        $count = (int)($env['GIT_CONFIG_COUNT'] ?? '0');
        $env['GIT_CONFIG_KEY_' . $count] = 'credential.helper';
        $env['GIT_CONFIG_VALUE_' . $count] = $this->buildCredentialHelperScript($username, $password);
        $env['GIT_CONFIG_COUNT'] = (string)($count + 1);
    }

    private function buildCredentialHelperScript(string $user, #[\SensitiveParameter] string $secret): string
    {
        $safeUser = escapeshellarg('username=' . $user);
        $safePass = escapeshellarg('password=' . $secret); // noqa: not a hardcoded secret
        return '!f() { printf "%s\n" ' . $safeUser . ' ' . $safePass . '; }; f';
    }
}

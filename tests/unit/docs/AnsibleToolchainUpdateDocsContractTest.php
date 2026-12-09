<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\helpers\FileHelper;
use PHPUnit\Framework\TestCase;

/**
 * Contract: the update notes of the release after 2.16.5 (docs/updating.md)
 * say that the images run Ansible 15.1.0 on ansible-core 2.22.1 from PyPI
 * instead of Debian's ansible 12.0.0 on 2.19.11, and why; which collections
 * the package no longer has; that 2.22 masks vault values and passwords,
 * with the output of a short vaulted value; what else stops jobs; that every
 * runner must be updated, with the commands of a runner without Docker; and
 * how to go back.
 *
 * The notes are history: the versions they name are fixed text, checked
 * only to be no newer than what the lock pins. The messages they quote are
 * checked against the ansible-core the tests run, and the masked output is
 * that of a real run.
 */
final class AnsibleToolchainUpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.16.5 or older: Ansible 15 on ansible-core 2.22';

    private const SECTION_ANCHOR = 'after-updating-from-2165-or-older-ansible-15-on-ansible-core-222';

    private const UPDATING = 'docs/updating.md';

    private const LOCK = 'docker/ansible/requirements.txt';

    /** The packages the notes name, with the version and the words they name it with. */
    private const VERSIONS = [
        'ansible' => ['15.1.0', 'the community package `ansible` 15.1.0 with its 92 collections'],
        'ansible-core' => ['2.22.1', 'ansible-core 2.22.1'],
        'ansible-lint' => ['26.11.1', 'ansible-lint 26.11.1'],
    ];

    /** The collections of Ansible 12.0.0 that Ansible 15.1.0 no longer has. */
    private const REMOVED = [
        'awx.awx', 'cisco.dnac', 'junipernetworks.junos', 'community.digitalocean', 'ibm.qradar', 'cyberark.pas', 'netapp.cloudmanager',
    ];

    /**
     * Messages of ansible-core that the notes quote, each with the file of
     * ansible-core that writes it and what that file holds of it (basic.py
     * builds the version from _PY_MIN).
     */
    private const MESSAGES = [
        "couldn't resolve module/action" => ['parsing/mod_args.py', ["couldn't resolve module/action"]],
        'Ansible requires Python 3.9 or newer on the target.' => ['module_utils/basic.py', ['_PY_MIN = (3, 9)', ' or newer on the target. ']],
    ];

    /** The task of the masking example and the line the notes show for it. */
    private const MASKED_TASK = 'connect to 10.22.1.1 on port {{ db_port }}';

    private const MASKED_LINE = 'connect to 10.$REDACTED$.1.1 on port $REDACTED$';

    public function testTheSectionFollowsTheReleaseAfter2170(): void
    {
        $this->assertUpdateSectionBetween(DevelopmentStackUpdateDocsContractTest::UPDATE_SECTION, self::UPDATE_SECTION, Composer211UpdateDocsContractTest::UPDATE_SECTION);
        $this->assertSame(self::SECTION_ANCHOR, str_replace(' ', '-', (string)preg_replace('/[^a-z0-9 -]/', '', strtolower(ltrim(self::UPDATE_SECTION, '# ')))));
        $this->assertMentions(
            'To roll back from the update to Ansible 15 on ansible-core 2.22 (no migration), pin 2.16.5: it needs nothing else; runners without Docker go back to the distribution\'s Ansible. See **Going back** at the end of [After updating from 2.16.5 or older](#' . self::SECTION_ANCHOR . ').',
            $this->flat(self::UPDATING, '## Rollback'),
            'the rollback'
        );
        $this->assertMentions('(updating.md#' . self::SECTION_ANCHOR . ')', $this->flat('docs/credentials.md', '## Bundled Ansible collections'), 'docs/credentials.md');
    }

    /**
     * The notes name the toolchain the lock pins, at most as new as it, the
     * toolchain before and the advisories of 2.19.11 and its ansible.posix.
     */
    public function testTheSectionNamesTheToolchainAndWhy(): void
    {
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $lock = (string)file_get_contents(dirname(__DIR__, 3) . '/' . self::LOCK);

        foreach (self::VERSIONS as $package => [$version, $named]) {
            $this->assertMentions($named, $flat, self::UPDATE_SECTION);
            $this->assertSame(1, preg_match('/^' . preg_quote($package, '/') . '==(\S+)/m', $lock, $locked), self::LOCK . " pins {$package}.");
            $this->assertTrue(version_compare($locked[1], $version, '>='), self::LOCK . " has {$package} {$locked[1]}, older than {$version}.");
        }
        foreach (
            [
                "Debian 13's `ansible` 12.0.0 on ansible-core 2.19.11",
                'ansible-core 2.19 reached its end of life in November 2026',
                'CVE-2026-89091, CVE-2026-105929 and CVE-2026-84503 (2.19.15) and of CVE-2026-130644 (2.20.12, 2.21.7, 2.22.1)',
                'CVE-2026-11837',
                'every package pinned with its hash in `docker/ansible/requirements.txt`',
                'a localhost that its inventory names, as the Selftest\'s does, still run on the image\'s `/usr/bin/python3.13`',
                'A play on `hosts: localhost` whose inventory does not name localhost (Ansible\'s implicit localhost) runs its modules on the Python that runs `ansible-playbook`, as before: that is now the one of `/opt/ansible` instead of `/usr/bin/python3`.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $flat, self::UPDATE_SECTION);
        }
    }

    public function testTheSectionNamesTheCollectionsThePackageNoLongerHas(): void
    {
        $section = $this->section(self::UPDATING, self::UPDATE_SECTION);

        foreach (self::REMOVED as $collection) {
            $this->assertStringContainsString("`{$collection}`", $section);
        }
        $this->assertMentions('`middleware_automation.keycloak`, which the package does not have', $this->flat(self::UPDATING, self::UPDATE_SECTION), self::UPDATE_SECTION);
        $this->assertMentions('`stdout_callback = community.general.yaml` stops every job at its start', $this->flat(self::UPDATING, self::UPDATE_SECTION), self::UPDATE_SECTION);
    }

    /**
     * Every message the notes quote is one the ansible-core of the tests
     * writes.
     */
    public function testTheQuotedMessagesAreThoseOfAnsibleCore(): void
    {
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $core = glob('/opt/ansible/lib/python3.*/site-packages/ansible') ?: [];
        $this->assertCount(1, $core, 'ansible-core is installed in /opt/ansible.');

        foreach (self::MESSAGES as $message => [$file, $needles]) {
            $this->assertStringContainsString($message, $flat);
            $source = (string)file_get_contents($core[0] . '/' . $file);
            foreach ($needles as $needle) {
                $this->assertStringContainsString($needle, $source, "{$file} of ansible-core writes: {$message}");
            }
        }
    }

    /**
     * The masked line the notes show is what ansible-playbook prints for
     * their example: a vault file with db_port "22".
     */
    public function testTheMaskingExampleIsWhatAnsiblePrints(): void
    {
        $section = $this->section(self::UPDATING, self::UPDATE_SECTION);
        $this->assertStringContainsString('with `db_port: "22"` in a vault file, a task that prints `' . self::MASKED_TASK . '` shows', $this->flat(self::UPDATING, self::UPDATE_SECTION));
        $this->assertStringContainsString("```text\n" . self::MASKED_LINE . "\n```", $section);

        $dir = sys_get_temp_dir() . '/masking-example-' . bin2hex(random_bytes(4));
        $this->assertTrue(mkdir($dir));
        try {
            file_put_contents($dir . '/pw', "example\n");
            file_put_contents($dir . '/vault.yml', "db_port: \"22\"\n");
            $this->assertSame(0, $this->execute(['ansible-vault', 'encrypt', '--vault-password-file', $dir . '/pw', $dir . '/vault.yml'], $dir)[0]);
            file_put_contents(
                $dir . '/site.yml',
                "- hosts: localhost\n  gather_facts: false\n  vars_files: [vault.yml]\n  tasks:\n"
                . "    - ansible.builtin.debug:\n        msg: \"" . self::MASKED_TASK . "\"\n"
            );
            [$exitCode, $output] = $this->execute(['ansible-playbook', '--vault-password-file', $dir . '/pw', '-i', 'localhost,', '-c', 'local', $dir . '/site.yml'], $dir);
        } finally {
            FileHelper::removeDirectory($dir);
        }

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('"msg": "' . self::MASKED_LINE . '"', $output);
    }

    /**
     * The commands for a runner without Docker are those of its setup in
     * docs/runners.md.
     */
    public function testTheSectionHasTheCommandsOfARunnerWithoutDocker(): void
    {
        $section = $this->section(self::UPDATING, self::UPDATE_SECTION);
        $setup = $this->section('docs/runners.md', '### Setup');

        foreach (
            [
                'sudo python3 -m venv --system-site-packages /opt/ansible',
                'sudo /opt/ansible/bin/pip install --require-hashes -r docker/ansible/requirements.txt',
                'sudo ln -sf /opt/ansible/bin/ansible* /usr/local/bin/',
            ] as $command
        ) {
            $this->assertStringContainsString("\n{$command}\n", $section);
            $this->assertStringContainsString("\n{$command}\n", $setup);
        }
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        // Review findings: Debian's `ansible` kept the collections of Ansible
        // 12 in reach of the venv, and going back without it left no Ansible.
        $this->assertStringContainsString("\nsudo ln -sf /opt/ansible/bin/ansible* /usr/local/bin/\nsudo apt-get remove ansible\n```", $section);
        $this->assertMentions('ansible-core would still find that package\'s collections, those of Ansible 12 with the ones Ansible 15 removed', $flat, self::UPDATE_SECTION);
        $this->assertMentions('`sudo rm /usr/local/bin/ansible*` and `sudo apt-get install ansible`', $flat, self::UPDATE_SECTION);
        // Review finding: an installation the quickstart made from source
        // runs docker-compose.prebuilt.yml, and a source installation builds.
        $this->assertMentions('(an installation the quickstart made from source too: it runs `docker-compose.prebuilt.yml`), step 3 of [Manual update — source (git)](#manual-update--source-git) builds it', $flat, self::UPDATE_SECTION);
        $this->assertMentions('`ansible-playbook [core 2.22.1]`', $this->flat(self::UPDATING, self::UPDATE_SECTION), self::UPDATE_SECTION);
    }

    /**
     * @param list<string> $command
     * @return array{0: int, 1: string}
     */
    private function execute(array $command, string $dir): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $dir, ['PATH' => (string)getenv('PATH'), 'HOME' => $dir, 'ANSIBLE_HOME' => $dir . '/.ansible']);
        $this->assertIsResource($process, implode(' ', $command) . ' does not start.');
        $output = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }
}

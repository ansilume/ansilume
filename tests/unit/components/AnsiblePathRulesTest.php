<?php

declare(strict_types=1);

namespace app\tests\unit\components;

use app\components\AnsiblePathRules;
use PHPUnit\Framework\TestCase;

/**
 * The rules for the paths and host patterns a user chooses that Ansible
 * reads: the playbook of a job template, the source path of a file or
 * dynamic inventory, and the limit of a template or a launch.
 *
 * Regression: a playbook "../2/site.yml" ran the playbook of another
 * project's checkout with the job's inventory and credentials, a source
 * path "/var/www/.env" or "$HOME/x" made the runner read a file of its own,
 * and a limit "@/var/www/.env" printed the lines of that file into the job
 * log. Each was saved and launched as it was.
 *
 * Regression (review of 2.16.1): a source path "~/inventories/prod.yml",
 * which 2.16.0 handed to Ansible as stored and Ansible read from the home
 * directory of the runner's user, or a list of hosts "web1,web2,", which
 * Ansible read as hosts, was accepted and joined onto the job's directory:
 * the job succeeded with "no hosts matched", or ran on every host but the
 * first, and ansible-path/check listed neither.
 */
class AnsiblePathRulesTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function acceptedPlaybookProvider(): array
    {
        return [
            'a file name' => ['site.yml'],
            // The claim takes it from the project root, as before.
            'a leading slash' => ['/site.yml'],
            'a path in a directory' => ['playbooks/site.yml'],
            'two dots inside a segment' => ['a..b/x.yml'],
            'three dots' => ['...'],
            'two dots before a name' => ['..x'],
            'two dots after a name' => ['x..'],
            // A backslash is no separator on the Linux hosts that run Ansible.
            'two dots before a backslash' => ['..\\x'],
            'a backslash on both sides' => ['a\\..\\b'],
            'a current directory segment' => ['./site.yml'],
            'spaces in names' => ['my playbooks/site one.yml'],
            // The rules of a source path for "~" and "," are not the playbook's.
            'a leading tilde and a comma' => ['~play,books/site.yml'],
        ];
    }

    /**
     * @dataProvider acceptedPlaybookProvider
     */
    public function testAPlaybookInsideTheProjectIsAccepted(string $playbook): void
    {
        $this->assertNull(AnsiblePathRules::playbookRefusal($playbook));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusedPlaybookProvider(): array
    {
        return [
            'two dots alone' => ['..', AnsiblePathRules::PARENT_SEGMENT],
            'a leading parent segment' => ['../x', AnsiblePathRules::PARENT_SEGMENT],
            'another project' => ['../2/site.yml', AnsiblePathRules::PARENT_SEGMENT],
            'a parent segment inside' => ['a/../b', AnsiblePathRules::PARENT_SEGMENT],
            'a trailing parent segment' => ['a/..', AnsiblePathRules::PARENT_SEGMENT],
            'a parent segment after an empty one' => ['a//../b', AnsiblePathRules::PARENT_SEGMENT],
            'a parent segment after the root' => ['/../etc/passwd', AnsiblePathRules::PARENT_SEGMENT],
            'a file of the runner' => ['../../../../var/www/.env', AnsiblePathRules::PARENT_SEGMENT],
            'a NUL byte' => ["x\0", AnsiblePathRules::CONTROL_CHARACTER],
            'a line feed' => ["x\ny", AnsiblePathRules::CONTROL_CHARACTER],
            'a carriage return' => ["x\ry", AnsiblePathRules::CONTROL_CHARACTER],
            'a tab' => ["x\ty", AnsiblePathRules::CONTROL_CHARACTER],
            'an escape' => ["x\x1By", AnsiblePathRules::CONTROL_CHARACTER],
            'a delete' => ["x\x7F", AnsiblePathRules::CONTROL_CHARACTER],
        ];
    }

    /**
     * @dataProvider refusedPlaybookProvider
     */
    public function testRegressionAPlaybookThatLeadsOutOfTheProjectIsRefused(string $playbook, string $why): void
    {
        $this->assertSame($why, AnsiblePathRules::playbookRefusal($playbook));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function acceptedSourcePathProvider(): array
    {
        return [
            'a file in a directory' => ['inventories/prod.yml'],
            'a file name' => ['hosts.yml'],
            // Only a leading "~" names a home directory.
            'a tilde inside a name' => ['inv~/hosts'],
            'a tilde after a directory' => ['inventories/~prod.yml'],
            'two dots inside a name' => ['my..hosts.yml'],
            'two dots before a backslash' => ['..\\hosts'],
            'a current directory segment' => ['./hosts.yml'],
        ];
    }

    /**
     * @dataProvider acceptedSourcePathProvider
     */
    public function testASourcePathInsideTheProjectIsAccepted(string $sourcePath): void
    {
        $this->assertNull(AnsiblePathRules::sourcePathRefusal($sourcePath));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusedSourcePathProvider(): array
    {
        return [
            'an absolute path' => ['/etc/hosts', AnsiblePathRules::ABSOLUTE],
            'a file of the runner' => ['/var/www/.env', AnsiblePathRules::ABSOLUTE],
            'the root' => ['/', AnsiblePathRules::ABSOLUTE],
            'a parent segment inside' => ['inv/../x', AnsiblePathRules::PARENT_SEGMENT],
            'a leading parent segment' => ['../hosts.yml', AnsiblePathRules::PARENT_SEGMENT],
            'a trailing parent segment' => ['inventories/..', AnsiblePathRules::PARENT_SEGMENT],
            'two dots alone' => ['..', AnsiblePathRules::PARENT_SEGMENT],
            'an environment variable' => ['$HOME/x', AnsiblePathRules::VARIABLE],
            'an environment variable in braces' => ['inv/${X}', AnsiblePathRules::VARIABLE],
            'a dollar sign alone' => ['inv$', AnsiblePathRules::VARIABLE],
            'the home directory of the runner\'s user' => ['~/x', AnsiblePathRules::HOME],
            'the home directory of another user' => ['~root/x', AnsiblePathRules::HOME],
            'a tilde before a name' => ['~inv/hosts', AnsiblePathRules::HOME],
            'a tilde alone' => ['~', AnsiblePathRules::HOME],
            'a list of two hosts' => ['a,b', AnsiblePathRules::HOST_LIST],
            'a list of hosts with a trailing comma' => ['web1,web2,', AnsiblePathRules::HOST_LIST],
            'one host with a trailing comma' => ['web1,', AnsiblePathRules::HOST_LIST],
            'a comma in a file name' => ['inventories/prod,eu.yml', AnsiblePathRules::HOST_LIST],
            'a NUL byte' => ["hosts\0.yml", AnsiblePathRules::CONTROL_CHARACTER],
            'a line feed' => ["hosts\n.yml", AnsiblePathRules::CONTROL_CHARACTER],
            'a delete' => ["hosts\x7F", AnsiblePathRules::CONTROL_CHARACTER],
        ];
    }

    /**
     * @dataProvider refusedSourcePathProvider
     */
    public function testRegressionASourcePathThatLeadsOutOfTheProjectIsRefused(string $sourcePath, string $why): void
    {
        $this->assertSame($why, AnsiblePathRules::sourcePathRefusal($sourcePath));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function acceptedLimitProvider(): array
    {
        return [
            'a group' => ['web'],
            'an exclusion' => ['web:!db'],
            'a regular expression with a range' => ['~web[0-9]'],
            'all hosts' => ['all'],
            'an intersection and a list' => ['web:&prod,db1.example.com'],
            'a wildcard' => ['*.example.com'],
            'nothing' => [''],
        ];
    }

    /**
     * @dataProvider acceptedLimitProvider
     */
    public function testALimitOfHostPatternsIsAccepted(string $limit): void
    {
        $this->assertNull(AnsiblePathRules::limitRefusal($limit));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedLimitProvider(): array
    {
        return [
            'a file of the runner' => ['@/etc/passwd'],
            'a file after a comma' => ['web,@/x'],
            'a file after a colon' => ['web:@x'],
            'a file after a space' => [' @x'],
            'a relative file' => ['@hosts.txt'],
            // No host or group pattern needs one.
            'an at sign inside a pattern' => ['user@host'],
        ];
    }

    /**
     * @dataProvider refusedLimitProvider
     */
    public function testRegressionALimitThatNamesAFileIsRefused(string $limit): void
    {
        $this->assertSame(AnsiblePathRules::LIMIT_FILE, AnsiblePathRules::limitRefusal($limit));
    }

    /**
     * A value that breaks more than one rule gets the message of the first:
     * a control character, then a leading slash (source paths), then a
     * leading tilde (source paths), then a parent segment, then a dollar
     * sign, then a comma (source paths).
     *
     * @return array<string, array{0: 'playbook'|'source_path', 1: string, 2: string}>
     */
    public static function precedenceProvider(): array
    {
        return [
            'playbook: a control character before a parent segment' => ['playbook', "../x\n", AnsiblePathRules::CONTROL_CHARACTER],
            'source path: a control character before a leading slash' => ['source_path', "/x\0", AnsiblePathRules::CONTROL_CHARACTER],
            'source path: a control character before a dollar sign' => ['source_path', "\$X\n", AnsiblePathRules::CONTROL_CHARACTER],
            'source path: a leading slash before a parent segment' => ['source_path', '/../x', AnsiblePathRules::ABSOLUTE],
            'source path: a leading slash before a dollar sign' => ['source_path', '/$HOME', AnsiblePathRules::ABSOLUTE],
            'source path: a parent segment before a dollar sign' => ['source_path', '../$X', AnsiblePathRules::PARENT_SEGMENT],
            'source path: a control character before a leading tilde' => ['source_path', "~x\n", AnsiblePathRules::CONTROL_CHARACTER],
            'source path: a leading slash before a comma' => ['source_path', '/a,b', AnsiblePathRules::ABSOLUTE],
            'source path: a leading tilde before a parent segment' => ['source_path', '~/../x', AnsiblePathRules::HOME],
            'source path: a leading tilde before a dollar sign' => ['source_path', '~$X', AnsiblePathRules::HOME],
            'source path: a leading tilde before a comma' => ['source_path', '~a,b', AnsiblePathRules::HOME],
            'source path: a parent segment before a comma' => ['source_path', '../a,b', AnsiblePathRules::PARENT_SEGMENT],
            'source path: a dollar sign before a comma' => ['source_path', '$X,b', AnsiblePathRules::VARIABLE],
        ];
    }

    /**
     * @dataProvider precedenceProvider
     */
    public function testTheFirstRuleAValueBreaksNamesIt(string $kind, string $value, string $why): void
    {
        $refusal = $kind === 'playbook'
            ? AnsiblePathRules::playbookRefusal($value)
            : AnsiblePathRules::sourcePathRefusal($value);

        $this->assertSame($why, $refusal);
    }

    /**
     * Only "/" separates segments, and only a segment of exactly two dots
     * leads to the parent directory.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function parentSegmentProvider(): array
    {
        return [
            'two dots alone' => ['..', true],
            'a leading segment' => ['../x', true],
            'a segment inside' => ['a/../b', true],
            'a trailing segment' => ['a/..', true],
            'after an empty segment' => ['a//../b', true],
            'after the root' => ['/..', true],
            'with a trailing slash' => ['../', true],
            'nothing' => ['', false],
            'one dot' => ['.', false],
            'three dots' => ['...', false],
            'two dots inside a name' => ['a..b', false],
            'two dots before a name' => ['..x', false],
            'two dots after a name' => ['x..', false],
            'two dots before a backslash' => ['..\\x', false],
            'two dots after a backslash' => ['x\\..', false],
        ];
    }

    /**
     * @dataProvider parentSegmentProvider
     */
    public function testAParentSegmentIsASegmentOfTwoDots(string $path, bool $expected): void
    {
        $this->assertSame($expected, AnsiblePathRules::hasParentSegment($path));
    }
}

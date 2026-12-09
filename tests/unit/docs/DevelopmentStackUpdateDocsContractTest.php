<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Contract: the update notes of the release after 2.17.0 (docs/updating.md)
 * say that their tools run only in a development stack, which tools it runs now and
 * why, how Adminer logs in without its auto-login, what Mailpit keeps of
 * MailHog, the commands after git pull, the warning of bin/diagnose as it
 * prints it, what the lint suite's new check needs, and how to go back.
 *
 * The versions they name are those of docker-compose.yml and the
 * Playwright image; the warning is the one report_development_mode()
 * prints for nginx on 0.0.0.0:8080.
 */
final class DevelopmentStackUpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.17.0 or older: the tools of the development stack';

    private const SECTION_ANCHOR = 'after-updating-from-2170-or-older-the-tools-of-the-development-stack';

    private const UPDATING = 'docs/updating.md';

    public function testTheSectionFollowsTheDatabaseNotesAndRollsBack(): void
    {
        $this->assertUpdateSectionBetween(DatabaseHealthcheckUpdateDocsContractTest::UPDATE_SECTION, self::UPDATE_SECTION, AnsibleToolchainUpdateDocsContractTest::UPDATE_SECTION);
        $this->assertSame(self::SECTION_ANCHOR, str_replace(' ', '-', (string)preg_replace('/[^a-z0-9 -]/', '', strtolower(ltrim(self::UPDATE_SECTION, '# ')))));
        $this->assertMentions(
            'To roll back from the update after 2.17.0 (the tools of the development stack; no migration), installations of the prebuilt images change nothing, and a git checkout runs `git checkout v2.17.0`. See **Going back** at the end of [After updating from 2.17.0 or older](#' . self::SECTION_ANCHOR . ').',
            $this->flat(self::UPDATING, '## Rollback'),
            'the rollback'
        );
        $this->assertMentions('**Going back.** `git checkout v2.17.0`, then `docker compose up -d` and `docker compose --profile e2e build playwright`', $this->flat(self::UPDATING, self::UPDATE_SECTION), self::UPDATE_SECTION);
    }

    /** The versions the notes name are those the stack runs. */
    public function testTheNotesNameTheToolsTheStackRuns(): void
    {
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $services = Yaml::parse($this->read('docker-compose.yml'))['services'];
        $versions = [
            'adminer' => '/^adminer:(\d+\.\d+\.\d+)-standalone@/',
            'mailhog' => '/^axllent\/mailpit:v(\d+\.\d+\.\d+)@/',
            'swagger' => '/^swaggerapi\/swagger-ui:v(\d+\.\d+\.\d+)@/',
        ];
        $named = [];
        foreach ($versions as $service => $pattern) {
            $this->assertSame(1, preg_match($pattern, $services[$service]['image'], $match), $service);
            $named[$service] = $match[1];
        }
        $this->assertSame(1, preg_match('/^FROM mcr\.microsoft\.com\/playwright:v(\d+\.\d+\.\d+)-noble@/m', $this->read('docker/playwright/Dockerfile'), $playwright));

        $this->assertMentions("**Adminer {$named['adminer']} asks for the login.**", $flat, self::UPDATE_SECTION);
        $this->assertMentions("**Mailpit {$named['mailhog']} replaces MailHog.**", $flat, self::UPDATE_SECTION);
        $this->assertMentions("**swagger-ui {$named['swagger']} and Playwright {$playwright[1]}.**", $flat, self::UPDATE_SECTION);
    }

    public function testTheNotesSayHowAdminerAndMailpitDifferNow(): void
    {
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);

        $this->assertMentions('The tools of this section run only in a development stack, a git checkout started from `docker-compose.yml`: no prebuilt image ships them. The bundled database of every installation changes as the section above says.', $flat, self::UPDATE_SECTION);
        $this->assertMentions('Its login form names the server `db`; type the user, the password and the database of `.env` (`DB_USER`, `DB_PASSWORD`, `DB_NAME`).', $flat, self::UPDATE_SECTION);
        $this->assertMentions('Mailpit takes its place under the service name `mailhog`, so `SMTP_HOST=mailhog` and `SMTP_PORT=1025` of `.env` stay', $flat, self::UPDATE_SECTION);
        $this->assertMentions('Its API is `/api/v1`, not MailHog\'s `/api/v2`, and a POST to a page of its web port answers 405 where MailHog answered 404.', $flat, self::UPDATE_SECTION);
        $this->assertStringContainsString("```bash\ndocker compose up -d\ndocker compose --profile e2e build playwright\n```", $this->section(self::UPDATING, self::UPDATE_SECTION));
    }

    /** The warning the notes quote is the one diagnose prints. */
    public function testTheWarningOfDiagnoseIsQuotedAsItIsPrinted(): void
    {
        $diagnose = $this->read('bin/diagnose');
        $this->assertSame(1, preg_match('/dev_exposure_problem="(YII_ENV is dev and nginx is published on \$\{open\}: [^"]+)"/', $diagnose, $match));
        $printed = str_replace('${open}', 'every address of this host (0.0.0.0:8080)', $match[1]);

        $this->assertMentions("Mode warns while nginx is published on another address than loopback: `{$printed}`.", $this->flat(self::UPDATING, self::UPDATE_SECTION), self::UPDATE_SECTION);
        $this->assertStringContainsString('}every address of this host (${binding})" ;;', $diagnose);
    }

    public function testTheNotesSayWhatTheLintSuitesNewCheckNeeds(): void
    {
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);

        $this->assertMentions('`GITHUB_TOKEN`, or a signed-in GitHub CLI (`gh auth login`). Without one it fails with `Repository advisory check did not complete (exit 2)` once GitHub\'s limit of 60 requests an hour is reached', $flat, self::UPDATE_SECTION);
        $this->assertStringContainsString('fail "Repository advisory check did not complete (exit $ADVISORIES_RC)"', $this->read('bin/tests-lint.sh'));
    }
}

<?php

declare(strict_types=1);

namespace app\tests\unit\ad;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The AD test bed (tests/ad, run by hand with tests/ad/run.sh, no part of the
 * five suites) installs Ansilume as docs/ldap.md tells a customer. This test
 * keeps it so while nobody runs it: its installation is made from the files
 * a customer gets (docker-compose.prebuilt.yml, .env.prod.example), its LDAP
 * settings and its override are those of docs/ldap.md, its scenario runs the
 * phases its specs have, its specs sign in with users its seed creates, and
 * it keeps away from the development stack and holds no password.
 */
final class AdTestBedContractTest extends TestCase
{
    private const DIR = __DIR__ . '/../../ad';

    /** Names the specs sign in with that the seed does not create, with the reason. */
    private const NOT_SEEDED = [
        'admin' => 'the local admin that run.sh creates with setup/admin',
        'mia.multi' => 'multi after scenario.sh renamed it in AD',
        'jdoe@ad.ansilume.test' => 'the user principal name of jdoe, refused',
        'ansilume\\jdoe' => 'the down-level name of jdoe, refused',
    ];

    public function testTheInstallationIsTheComposeFileACustomerDownloadsWithTheImagesOfTheCheckout(): void
    {
        $prebuilt = $this->read(__DIR__ . '/../../../docker-compose.prebuilt.yml');
        $lib = $this->read(self::DIR . '/lib.sh');
        $rewritten = $prebuilt;
        foreach (['APP', 'NGINX', 'RUNNER'] as $kind) {
            $this->assertSame(1, preg_match("/^PREBUILT_{$kind}_IMAGE='([^']+)'$/m", $lib, $m), "lib.sh: PREBUILT_{$kind}_IMAGE");
            $this->assertStringContainsString($m[1], $prebuilt, "docker-compose.prebuilt.yml no longer names {$m[1]}: change lib.sh with it");
            $rewritten = str_replace($m[1], 'ansilume-ad:' . strtolower($kind), $rewritten);
        }
        $this->assertStringNotContainsString('ghcr.io/', $rewritten, 'an image of docker-compose.prebuilt.yml that run.sh does not build');
        $run = $this->read(self::DIR . '/run.sh');
        $this->assertStringContainsString("grep -v 'container_name:' \"\$AD_ROOT/docker-compose.prebuilt.yml\"", $run);
        foreach (['docker/php/Dockerfile.prod', 'docker/nginx/Dockerfile.prod', 'docker/runner/Dockerfile', 'docker/playwright/Dockerfile'] as $dockerfile) {
            $this->assertStringContainsString('$AD_ROOT/' . $dockerfile, $run);
            $this->assertFileExists(__DIR__ . '/../../../' . $dockerfile);
        }
    }

    public function testRunShFillsInEveryChangeMeOfTheProductionEnvExample(): void
    {
        preg_match_all('/^([A-Z_]+)=CHANGE-ME$/m', $this->read(__DIR__ . '/../../../.env.prod.example'), $m);
        $this->assertNotEmpty($m[1]);
        $this->assertSame(1, preg_match('/for key in ([A-Z_ ]+); do\n\s+ad_set_env "\$key"/', $this->read(self::DIR . '/run.sh'), $filled));
        $keys = explode(' ', trim($filled[1]));
        sort($keys);
        $want = $m[1];
        sort($want);
        $this->assertSame($want, $keys, 'run.sh must fill in exactly the CHANGE-ME values of .env.prod.example');
    }

    public function testTheLdapSettingsAreThoseOfTheActiveDirectoryExampleOfTheDocs(): void
    {
        $docs = $this->read(__DIR__ . '/../../../docs/ldap.md');
        $this->assertSame(1, preg_match('/### Minimum viable config \(Active Directory\)\s+```env\n(.*?)```/s', $docs, $block));
        $docKeys = $this->keysOf($block[1]);
        $bed = $this->read(self::DIR . '/install/ldap.env');
        $bedKeys = $this->keysOf($bed);
        // run.sh sets LDAP_ENABLED in place and appends the generated LDAP_BIND_PASSWORD;
        // LDAP_CA_CERT comes from "TLS and the CA of your directory".
        $this->assertSame(
            array_values(array_diff($docKeys, ['LDAP_ENABLED', 'LDAP_BIND_PASSWORD'])),
            array_values(array_diff($bedKeys, ['LDAP_CA_CERT'])),
        );
        $this->assertContains('LDAP_CA_CERT', $bedKeys);
        $example = $this->read(__DIR__ . '/../../../.env.prod.example');
        foreach (array_merge($bedKeys, ['LDAP_ENABLED', 'LDAP_BIND_PASSWORD']) as $key) {
            $this->assertMatchesRegularExpression('/^#?' . $key . '=/m', $example, "$key is no setting of .env.prod.example");
        }
        foreach (['LDAP_BIND_DN', 'LDAP_ROLE_MAPPING'] as $quoted) {
            $this->assertMatchesRegularExpression("/^$quoted='[^']+'$/m", $bed, "$quoted in single quotes, as docs/ldap.md says");
        }
        $this->assertDoesNotMatchRegularExpression('/^LDAP_BIND_PASSWORD=/m', $bed, 'run.sh generates the password; the repository holds none');
    }

    public function testTheOverrideMountsTheCaAsTheDocsSay(): void
    {
        $docs = $this->read(__DIR__ . '/../../../docs/ldap.md');
        $this->assertSame(1, preg_match('/### TLS and the CA of your directory.*?```yaml\n(.*?)```/s', $docs, $block));
        $docServices = Yaml::parse($this->unindent($block[1]))['services'];
        $bed = Yaml::parse($this->read(self::DIR . '/install/docker-compose.override.yml'));
        $this->assertSame(array_keys($docServices), array_keys($bed['services']));
        foreach ($docServices as $service => $definition) {
            $this->assertSame($definition['volumes'], $bed['services'][$service]['volumes'], $service);
            $this->assertContains('ansilume-ad', $bed['services'][$service]['networks'], $service);
            $this->assertContains('ansilume', $bed['services'][$service]['networks'], "$service keeps the stack's own network");
        }
        $mount = explode(':', $docServices['app']['volumes'][0]);
        $this->assertStringContainsString('LDAP_CA_CERT=' . $mount[1] . "\n", $this->read(self::DIR . '/install/ldap.env'));
        $this->assertTrue($bed['networks']['ansilume-ad']['external']);
        $dc = Yaml::parse($this->read(self::DIR . '/dc/docker-compose.yml'));
        $this->assertSame('ansilume-ad', $dc['networks']['ansilume-ad']['name']);
    }

    public function testTheDomainControllerImageIsPinnedByDigest(): void
    {
        $this->assertMatchesRegularExpression('/^FROM [a-z0-9.\/-]+:[a-z0-9.-]+@sha256:[0-9a-f]{64}$/m', $this->read(self::DIR . '/dc/Dockerfile'));
    }

    public function testTheScenarioRunsEveryPhaseOfTheSpecsAndNoOther(): void
    {
        preg_match_all('/\bad_phase ([A-Z0-9-]+)/', $this->read(self::DIR . '/scenario.sh'), $run);
        $tags = [];
        foreach (glob(self::DIR . '/specs/*.spec.ts') ?: [] as $spec) {
            preg_match_all("/test(?:\\.describe\\.serial)?\\('\\[([A-Z0-9-]+)\\]/", $this->read($spec), $m);
            $tags = array_merge($tags, $m[1]);
        }
        $this->assertNotEmpty($tags);
        $this->assertEqualsCanonicalizing(array_values(array_unique($tags)), array_values(array_unique($run[1])));
    }

    public function testTheSpecsSignInWithUsersTheSeedCreates(): void
    {
        $seed = $this->read(self::DIR . '/seed/seed.py');
        preg_match_all('/user\("([^"]+)",/', $seed, $m);
        $seeded = array_map(static fn (string $n): string => mb_strtolower(json_decode('"' . $n . '"')), $m[1]);
        preg_match_all('/newcomputer\("([^"]+)"/', $seed, $computers);
        foreach ($computers[1] as $computer) {
            $seeded[] = $computer . '$';
        }
        $named = [];
        foreach (glob(self::DIR . '/specs/*.spec.ts') ?: [] as $spec) {
            $named = array_merge($named, $this->usersNamedIn($this->read($spec)));
        }
        $this->assertGreaterThan(20, count($named));
        foreach (array_unique($named) as $user) {
            $user = mb_strtolower(trim($user));
            if (isset(self::NOT_SEEDED[$user])) {
                continue;
            }
            $this->assertContains($user, $seeded, "the specs sign in as $user, whom seed/seed.py does not create");
        }
        $this->assertStringContainsString('--samaccountname=mia.multi', $this->read(self::DIR . '/scenario.sh'));
    }

    public function testItKeepsAwayFromTheDevelopmentStackAndTheSuites(): void
    {
        $lib = $this->read(self::DIR . '/lib.sh');
        $this->assertStringContainsString('AD_INSTALL_PROJECT="ansilume-ad"', $lib);
        $this->assertStringContainsString('ad_set_env COMPOSE_PROJECT_NAME "$AD_INSTALL_PROJECT"', $this->read(self::DIR . '/run.sh'));
        $this->assertSame('ansilume-ad-dc', Yaml::parse($this->read(self::DIR . '/dc/docker-compose.yml'))['name']);
        foreach (['run.sh', 'lib.sh', 'scenario.sh'] as $script) {
            $this->assertDoesNotMatchRegularExpression('/ansilume_[a-z]/', $this->read(self::DIR . '/' . $script), "$script names a container of the development stack");
        }
        // Every php yii of the bed runs as www-data, as YiiExecUserTest requires elsewhere.
        $this->assertStringContainsString('exec -T -u www-data app php yii "$@"', $lib);
        $this->assertStringContainsString('exec -T -u www-data "${envs[@]}" app php yii "$@"', $lib);
        foreach (glob(__DIR__ . '/../../../bin/tests*.sh') ?: [] as $suite) {
            $this->assertStringNotContainsString('tests/ad', $this->read($suite), basename($suite) . ' runs the AD test bed');
        }
    }

    public function testTheRepositoryHoldsNoPasswordOfTheBed(): void
    {
        $seed = $this->read(self::DIR . '/seed/seed.py');
        $this->assertStringContainsString('PASSWORD = os.environ["AD_USER_PASSWORD"]', $seed);
        $this->assertStringContainsString('SVC_PASSWORD = os.environ["AD_SERVICE_PASSWORD"]', $seed);
        $this->assertStringContainsString('"${AD_ADMIN_PASSWORD:?', $this->read(self::DIR . '/dc/docker-compose.yml'));
        $this->assertStringContainsString("process.env.AD_USER_PASSWORD || ''", $this->read(self::DIR . '/specs/bed.ts'));
        $this->assertStringContainsString("process.env.LOCAL_ADMIN_PASSWORD || ''", $this->read(self::DIR . '/specs/bed.ts'));
    }

    public function testTheDocsNameTheBed(): void
    {
        $this->assertStringContainsString('tests/ad/run.sh', $this->read(__DIR__ . '/../../../docs/ldap.md'));
        $this->assertStringContainsString('tests/ad/run.sh', $this->read(__DIR__ . '/../../../docs/ci.md'));
    }

    /** @return list<string> */
    private function keysOf(string $env): array
    {
        preg_match_all('/^([A-Z_]+)=/m', $env, $m);
        return $m[1];
    }

    /** @return list<string> */
    private function usersNamedIn(string $spec): array
    {
        $names = [];
        preg_match_all("/(?:login|expectLoginRefused|submitLogin|userFacts|signInRemembered|sessionAlive|tokenOf)\\((?:page|admin|browser|p), '((?:[^'\\\\]|\\\\.)+)'/", $spec, $m);
        $names = array_merge($names, $m[1]);
        preg_match_all('/for \(const u of \[([^\]]+)\]\)/', $spec, $lists);
        foreach ($lists[1] as $list) {
            preg_match_all("/'((?:[^'\\\\]|\\\\.)+)'|\"([^\"]+)\"/", $list, $items);
            foreach ($items[1] as $i => $single) {
                $names[] = $single !== '' ? $single : $items[2][$i];
            }
        }
        preg_match_all("/const USER = '([^']+)'/", $spec, $m);
        $names = array_merge($names, $m[1]);
        return array_map(static fn (string $n): string => stripcslashes($n), $names);
    }

    private function unindent(string $yaml): string
    {
        preg_match('/^( *)/', $yaml, $m);
        return (string)preg_replace('/^' . $m[1] . '/m', '', $yaml);
    }

    private function read(string $path): string
    {
        $text = file_get_contents($path);
        $this->assertIsString($text, $path);
        return $text;
    }
}

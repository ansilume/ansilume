<?php

declare(strict_types=1);

namespace app\tests\unit\components;

use app\components\AnsiblePathRules;
use app\tests\unit\QuotesTypeScriptConstants;
use PHPUnit\Framework\TestCase;

/**
 * The E2E specs of refused playbooks, source paths and limits
 * (tests/e2e/tests/job-templates/crud.spec.ts and launch.spec.ts,
 * tests/e2e/tests/inventories/crud.spec.ts) quote the messages of
 * AnsiblePathRules through the constants of the same name in
 * tests/e2e/lib/ansible-paths.ts: a change of one without the other fails
 * here, not only in a browser run.
 */
class AnsiblePathRulesE2eTextsTest extends TestCase
{
    use QuotesTypeScriptConstants;

    private const LIB = 'tests/e2e/lib/ansible-paths.ts';

    public function testTheE2eLibQuotesEveryMessageAsTheRulesHaveIt(): void
    {
        $messages = (new \ReflectionClass(AnsiblePathRules::class))->getConstants(\ReflectionClassConstant::IS_PUBLIC);
        $quoted = $this->typeScriptConstants(self::LIB);
        ksort($messages);
        ksort($quoted);

        $this->assertNotSame([], $messages, 'AnsiblePathRules has messages.');
        $this->assertSame(
            $messages,
            $quoted,
            self::LIB . ' quotes each public constant of AnsiblePathRules, word for word, and nothing else.'
        );
    }
}

<?php

declare(strict_types=1);

namespace app\tests\integration\controllers\api\v1;

use app\components\AnsiblePathRules;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What web/openapi.yaml says about the playbook and the limit of a job
 * template, the limit of a launch and the source path of an inventory
 * quotes the messages of AnsiblePathRules word for word, each in a code
 * span, as the API answers them with 422.
 */
class OpenApiAnsiblePathContractTest extends TestCase
{
    private const SCHEMAS = ['components', 'schemas'];

    /**
     * The spec's own wording, no message of the application: what the
     * description of a field of an answer says about a stored value that
     * breaks the rules of its input field.
     */
    private const SAVES_AGAIN_ONLY_WITH = 'saves again only with';

    /** The messages of a refused source path, in the order the rules apply. */
    private const SOURCE_PATH_RULES = [
        AnsiblePathRules::CONTROL_CHARACTER,
        AnsiblePathRules::ABSOLUTE,
        AnsiblePathRules::HOME,
        AnsiblePathRules::PARENT_SEGMENT,
        AnsiblePathRules::VARIABLE,
        AnsiblePathRules::HOST_LIST,
    ];

    /** @var array<mixed>|null */
    private ?array $spec = null;

    /**
     * The schema, the property, the messages its description quotes.
     *
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function fieldProvider(): array
    {
        return [
            'the playbook of a job template' => ['JobTemplateInput', 'playbook', [
                AnsiblePathRules::PARENT_SEGMENT,
                AnsiblePathRules::CONTROL_CHARACTER,
            ]],
            'the limit of a job template' => ['JobTemplateInput', 'limit', [AnsiblePathRules::LIMIT_FILE]],
            'the limit of a launch' => ['JobLaunchInput', 'limit', [AnsiblePathRules::LIMIT_FILE]],
            'the limit of a job trigger' => ['TriggerJobInput', 'limit', [AnsiblePathRules::LIMIT_FILE]],
            'the source path of an inventory' => ['InventoryInput', 'source_path', self::SOURCE_PATH_RULES],
        ];
    }

    /**
     * @param list<string> $messages
     */
    #[DataProvider('fieldProvider')]
    public function testTheFieldQuotesTheMessagesItIsRefusedWith(string $schema, string $property, array $messages): void
    {
        $text = $this->description([...self::SCHEMAS, $schema, 'properties', $property]);

        $this->assertStringContainsString('422', $text);
        foreach ($messages as $message) {
            $this->assertStringContainsString('`' . $message . '`', $text, "{$schema}.{$property}");
        }
    }

    /**
     * The source path's messages come in the order the rules apply.
     */
    public function testTheSourcePathNamesItsRulesInTheOrderTheyApply(): void
    {
        $text = $this->description([...self::SCHEMAS, 'InventoryInput', 'properties', 'source_path']);
        $positions = array_map(
            static fn (string $message): int|false => strpos($text, $message),
            self::SOURCE_PATH_RULES
        );
        $sorted = $positions;
        sort($sorted);

        $this->assertNotContains(false, $positions);
        $this->assertSame($sorted, $positions);
    }

    /**
     * The fields of the answers say that a value stored before the rules
     * keeps its template or inventory from saving until it is changed.
     *
     * @return array<string, array{0: string, 1: list<string|int>, 2: string}>
     */
    public static function storedValueProvider(): array
    {
        return [
            'the playbook of a job template' => ['JobTemplate', ['properties', 'playbook'], 'JobTemplateInput.playbook'],
            'the limit of a job template' => ['JobTemplate', ['properties', 'limit'], 'JobTemplateInput.limit'],
            'the source path of an inventory' => ['InventoryDetail', ['allOf', 1, 'properties', 'source_path'], 'InventoryInput.source_path'],
        ];
    }

    /**
     * @param list<string|int> $keys
     */
    #[DataProvider('storedValueProvider')]
    public function testTheAnswerSaysAStoredValueMayBreakTheRules(string $schema, array $keys, string $rules): void
    {
        $text = $this->description([...self::SCHEMAS, $schema, ...$keys]);

        $this->assertStringContainsString('`' . $rules . '`', $text);
        $this->assertStringContainsString(self::SAVES_AGAIN_ONLY_WITH, $text);
    }

    /**
     * The description at $keys, with its whitespace as single spaces.
     *
     * @param list<string|int> $keys
     */
    private function description(array $keys): string
    {
        $node = $this->spec();
        foreach ([...$keys, 'description'] as $key) {
            $this->assertIsArray($node, 'web/openapi.yaml: ' . implode('.', $keys));
            $this->assertArrayHasKey($key, $node, 'web/openapi.yaml: ' . implode('.', $keys));
            $node = $node[$key];
        }
        $this->assertIsString($node);

        return trim((string)preg_replace('/\s+/', ' ', $node));
    }

    /**
     * @return array<mixed>
     */
    private function spec(): array
    {
        if ($this->spec === null) {
            $parsed = Yaml::parseFile(dirname(__DIR__, 5) . '/web/openapi.yaml');
            $this->assertIsArray($parsed);
            $this->spec = $parsed;
        }

        return $this->spec;
    }
}

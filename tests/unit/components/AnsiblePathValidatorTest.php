<?php

declare(strict_types=1);

namespace app\tests\unit\components;

use app\components\AnsiblePathRules;
use app\components\AnsiblePathValidator;
use PHPUnit\Framework\TestCase;
use yii\base\DynamicModel;
use yii\base\InvalidConfigException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The model rule of AnsiblePathRules: each kind adds the refusal of its
 * rule as the attribute's error, word for word, and leaves a value that is
 * no text to the string rule.
 */
class AnsiblePathValidatorTest extends TestCase
{
    /**
     * The kind, a refused value, its error.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function refusedValueProvider(): array
    {
        return [
            'a playbook with a parent segment' => [AnsiblePathValidator::KIND_PLAYBOOK, '../other/site.yml', AnsiblePathRules::PARENT_SEGMENT],
            'a playbook with a control character' => [AnsiblePathValidator::KIND_PLAYBOOK, "site\n.yml", AnsiblePathRules::CONTROL_CHARACTER],
            'an absolute source path' => [AnsiblePathValidator::KIND_SOURCE_PATH, '/etc/hosts', AnsiblePathRules::ABSOLUTE],
            'a source path with a variable' => [AnsiblePathValidator::KIND_SOURCE_PATH, '$HOME/hosts', AnsiblePathRules::VARIABLE],
            'a source path with a parent segment' => [AnsiblePathValidator::KIND_SOURCE_PATH, 'inv/../x', AnsiblePathRules::PARENT_SEGMENT],
            'a source path in a home directory' => [AnsiblePathValidator::KIND_SOURCE_PATH, '~/hosts', AnsiblePathRules::HOME],
            'a source path that lists hosts' => [AnsiblePathValidator::KIND_SOURCE_PATH, 'web1,web2,', AnsiblePathRules::HOST_LIST],
            'a limit that names a file' => [AnsiblePathValidator::KIND_LIMIT, '@/etc/passwd', AnsiblePathRules::LIMIT_FILE],
        ];
    }

    #[DataProvider('refusedValueProvider')]
    public function testEachKindAddsTheRefusalOfItsRule(string $kind, string $value, string $why): void
    {
        $model = self::validated($kind, $value);

        $this->assertSame(['value' => [$why]], $model->getErrors());
    }

    /**
     * The kinds differ: an absolute path is a playbook from the project
     * root, but no source path; "@" is no path rule; a leading "~" and a ","
     * are refused in a source path only.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function acceptedValueProvider(): array
    {
        return [
            'a playbook' => [AnsiblePathValidator::KIND_PLAYBOOK, 'playbooks/site.yml'],
            'a playbook from the project root' => [AnsiblePathValidator::KIND_PLAYBOOK, '/site.yml'],
            'a playbook with "@" and "$"' => [AnsiblePathValidator::KIND_PLAYBOOK, 'play@books/$site.yml'],
            'a playbook with a leading "~" and a ","' => [AnsiblePathValidator::KIND_PLAYBOOK, '~play,books/site.yml'],
            'a source path' => [AnsiblePathValidator::KIND_SOURCE_PATH, 'inventories/prod.yml'],
            'a limit' => [AnsiblePathValidator::KIND_LIMIT, 'web:!db'],
            'a limit with a slash and two dots' => [AnsiblePathValidator::KIND_LIMIT, '/../x'],
        ];
    }

    #[DataProvider('acceptedValueProvider')]
    public function testAnAcceptedValueGetsNoError(string $kind, string $value): void
    {
        $this->assertSame([], self::validated($kind, $value)->getErrors());
    }

    /**
     * A list, a number or a boolean is reported by the string rule only.
     *
     * @return array<string, array{0: mixed}>
     */
    public static function valueThatIsNoTextProvider(): array
    {
        return [
            'a list with a refused path' => [['../x']],
            'a number' => [5],
            'true' => [true],
        ];
    }

    #[DataProvider('valueThatIsNoTextProvider')]
    public function testAValueThatIsNoTextGetsOnlyTheErrorOfTheStringRule(mixed $value): void
    {
        // The string rule's own error, as the framework words it.
        $stringRuleErrors = DynamicModel::validateData(['value' => $value], [[['value'], 'string']])->getErrors();
        $this->assertCount(1, $stringRuleErrors['value'] ?? []);

        foreach ([AnsiblePathValidator::KIND_PLAYBOOK, AnsiblePathValidator::KIND_SOURCE_PATH, AnsiblePathValidator::KIND_LIMIT] as $kind) {
            $model = DynamicModel::validateData(['value' => $value], [
                [['value'], 'string'],
                [['value'], AnsiblePathValidator::class, 'kind' => $kind],
            ]);

            $this->assertSame($stringRuleErrors, $model->getErrors(), $kind);
        }
    }

    /**
     * Called directly, without the string rule, it adds nothing either.
     */
    public function testValidateAttributeLeavesAValueThatIsNoTextAlone(): void
    {
        $model = new DynamicModel(['value' => ['@/etc/passwd']]);

        (new AnsiblePathValidator(['kind' => AnsiblePathValidator::KIND_LIMIT]))->validateAttribute($model, 'value');

        $this->assertSame([], $model->getErrors());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unknownKindProvider(): array
    {
        return [
            'an unknown kind' => [['kind' => 'inventory']],
            'no kind' => [[]],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('unknownKindProvider')]
    public function testAnUnknownKindIsAConfigurationError(array $config): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(sprintf(AnsiblePathValidator::UNKNOWN_KIND, $config['kind'] ?? ''));

        new AnsiblePathValidator($config);
    }

    /**
     * A kind changed after the configuration was checked fails closed: the
     * value is not taken without a rule.
     */
    public function testAKindChangedToAnUnknownOneAfterItsCheckThrows(): void
    {
        $validator = new AnsiblePathValidator(['kind' => AnsiblePathValidator::KIND_LIMIT]);
        $validator->kind = 'inventory';
        $model = new DynamicModel(['value' => 'web']);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(sprintf(AnsiblePathValidator::UNKNOWN_KIND, 'inventory'));

        $validator->validateAttribute($model, 'value');
    }

    private static function validated(string $kind, string $value): DynamicModel
    {
        return DynamicModel::validateData(['value' => $value], [
            [['value'], 'string'],
            [['value'], AnsiblePathValidator::class, 'kind' => $kind],
        ]);
    }
}

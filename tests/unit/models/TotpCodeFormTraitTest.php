<?php

declare(strict_types=1);

namespace app\tests\unit\models;

use app\models\traits\TotpCodeFormTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use yii\base\Model;

/**
 * The format rules that the TOTP sign-in (TotpVerifyForm) and disabling TOTP
 * (TotpDisableForm) share: a code they refuse never reaches validateCode(),
 * so it uses up no time step and counts as no attempt
 * (TotpCodesAreSingleUseTest::testACodeOfTheWrongFormatUsesUpNothing()).
 */
class TotpCodeFormTraitTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedFormats(): array
    {
        return [
            'empty' => [''],
            'longer than 12 characters' => [str_repeat('1', 13)],
        ];
    }

    #[DataProvider('refusedFormats')]
    public function testACodeTheFormatRulesRefuseNeverReachesValidateCode(string $code): void
    {
        $form = $this->form($code);

        $this->assertFalse($form->validate());
        $this->assertTrue($form->hasErrors('code'));
        $this->assertSame([], $form->checked, 'validateCode() must not run');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function acceptedFormats(): array
    {
        return [
            'a TOTP code' => ['123456'],
            'a recovery code' => ['ABCD-EFGH'],
            '12 characters' => [str_repeat('1', 12)],
        ];
    }

    #[DataProvider('acceptedFormats')]
    public function testACodeOfTheRightFormatIsJudgedByValidateCode(string $code): void
    {
        $form = $this->form($code);

        $this->assertTrue($form->validate());
        $this->assertSame([$code], $form->checked);

        $form->refuse = true;
        $this->assertFalse($form->validate());
        $this->assertSame('refused', $form->getFirstError('code'));
    }

    /**
     * A form whose validateCode() records the codes it was asked about and
     * refuses them while $refuse is set.
     */
    private function form(string $code): Model
    {
        return new class (['code' => $code]) extends Model {
            use TotpCodeFormTrait;

            /** @var list<string> */
            public array $checked = [];

            public bool $refuse = false;

            public function validateCode(string $attribute): void
            {
                $this->checked[] = $this->code;
                if ($this->refuse) {
                    $this->addError($attribute, 'refused');
                }
            }
        };
    }
}

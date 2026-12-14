<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\controllers\AdminController;
use app\models\LeaguePrizeSettingsForm;
use Codeception\Test\Unit;
use Yii;

final class LeaguePrizeSettingsFormTest extends Unit
{
    public function testAcceptsZeroAndMaximumAmounts(): void
    {
        $model = $this->validModel();
        $model->t1p1 = 0;
        $model->achievement_reward = LeaguePrizeSettingsForm::MAX_AMOUNT;

        $this->assertTrue($model->validate());
    }

    /** @dataProvider invalidAmountProvider */
    public function testRejectsInvalidAmounts(mixed $value): void
    {
        $model = $this->validModel();
        $model->t2p2 = $value;

        $this->assertFalse($model->validate());
        $this->assertTrue($model->hasErrors('t2p2'));
    }

    public static function invalidAmountProvider(): array
    {
        return [
            'missing' => [null],
            'text' => ['not-a-number'],
            'decimal' => ['12.5'],
            'array payload' => [['1000']],
            'negative' => [-1],
            'above cap' => [100_000_001],
        ];
    }

    public function testAdminSaveEndpointAcceptsPostOnly(): void
    {
        $controller = new AdminController('admin', Yii::$app);
        $behaviors = $controller->behaviors();

        verify($behaviors['verbs']['actions']['prizes-save'])->equals(['post']);
    }

    private function validModel(): LeaguePrizeSettingsForm
    {
        $model = new LeaguePrizeSettingsForm();
        foreach ([1, 2, 3] as $tier) {
            foreach ([1, 2, 3] as $position) {
                $attribute = "t{$tier}p{$position}";
                $model->$attribute = 1000;
            }
        }
        $model->achievement_reward = 1000;

        return $model;
    }
}

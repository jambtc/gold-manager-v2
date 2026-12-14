<?php

declare(strict_types=1);

namespace app\models;

use app\components\LeaguePrizeService;
use Yii;
use yii\base\Model;

final class LeaguePrizeSettingsForm extends Model
{
    public const MAX_AMOUNT = 100_000_000;

    public mixed $t1p1 = null;
    public mixed $t1p2 = null;
    public mixed $t1p3 = null;
    public mixed $t2p1 = null;
    public mixed $t2p2 = null;
    public mixed $t2p3 = null;
    public mixed $t3p1 = null;
    public mixed $t3p2 = null;
    public mixed $t3p3 = null;
    public mixed $achievement_reward = null;

    public function rules(): array
    {
        $attributes = $this->amountAttributes();

        return [
            [$attributes, 'required'],
            [$attributes, 'integer', 'min' => 0, 'max' => self::MAX_AMOUNT],
        ];
    }

    public function attributeLabels(): array
    {
        $labels = ['achievement_reward' => Yii::t('app', 'Achievement reward')];
        foreach ([1, 2, 3] as $tier) {
            foreach ([1, 2, 3] as $position) {
                $labels["t{$tier}p{$position}"] = Yii::t('app', 'Division {tier}, position {position}', [
                    'tier' => $tier,
                    'position' => $position,
                ]);
            }
        }

        return $labels;
    }

    public static function fromCurrentSettings(): self
    {
        $model = new self();
        foreach ([1, 2, 3] as $tier) {
            foreach ([1, 2, 3] as $position) {
                $attribute = "t{$tier}p{$position}";
                $model->$attribute = LeaguePrizeService::positionPrize($tier, $position);
            }
        }
        $model->achievement_reward = LeaguePrizeService::achievementReward();

        return $model;
    }

    public function positionAmount(int $tier, int $position): int
    {
        $attribute = "t{$tier}p{$position}";

        return (int) $this->$attribute;
    }

    public function achievementAmount(): int
    {
        return (int) $this->achievement_reward;
    }

    /** @return list<string> */
    private function amountAttributes(): array
    {
        return [
            't1p1', 't1p2', 't1p3',
            't2p1', 't2p2', 't2p3',
            't3p1', 't3p2', 't3p3',
            'achievement_reward',
        ];
    }
}

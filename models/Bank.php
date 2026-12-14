<?php

declare(strict_types=1);

namespace app\models;

use Yii;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int    $id
 * @property string $name
 * @property string $type
 * @property float  $base_rate
 * @property float  $risk_spread_min
 * @property float  $risk_spread_max
 * @property float  $max_ltv
 * @property float  $collateral_haircut_stadium
 * @property float  $collateral_haircut_infra
 * @property float  $min_dscr
 * @property int    $max_term_weeks
 * @property float  $origination_fee_pct
 * @property int    $max_loan_amount
 * @property int    $is_active
 * @property int    $created_at
 * @property int    $updated_at
 */
class Bank extends ActiveRecord
{
    public const TYPE_CONSERVATIVE = 'conservative';
    public const TYPE_COMMERCIAL   = 'commercial';
    public const TYPE_AGGRESSIVE   = 'aggressive';
    public const TYPE_LOCAL        = 'local';

    public static function tableName(): string
    {
        return '{{%bank}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public static function active(): array
    {
        return static::find()->where(['is_active' => 1])->orderBy('base_rate ASC')->all();
    }

    /**
     * Longest term any active bank will actually originate. Zero when no bank
     * is active, so callers fail closed instead of falling back to a guess.
     */
    public static function maxActiveTermWeeks(): int
    {
        return (int) static::find()->where(['is_active' => 1])->max('max_term_weeks');
    }

    /**
     * Largest amount any active bank will actually approve. Zero when no bank
     * is active, so callers fail closed instead of falling back to a guess.
     */
    public static function maxActiveLoanAmount(): int
    {
        return (int) static::find()->where(['is_active' => 1])->max('max_loan_amount');
    }

    public function typeLabel(): string
    {
        return match ($this->type) {
            self::TYPE_CONSERVATIVE => Yii::t('app', 'Conservative'),
            self::TYPE_COMMERCIAL   => Yii::t('app', 'Commercial'),
            self::TYPE_AGGRESSIVE   => Yii::t('app', 'Aggressive lender'),
            self::TYPE_LOCAL        => Yii::t('app', 'Local bank'),
            default                 => $this->type,
        };
    }
}

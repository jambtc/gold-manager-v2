<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int    $id
 * @property int    $team_id
 * @property int    $bank_id
 * @property int    $requested_amount
 * @property int    $approved_amount
 * @property float  $nominal_annual_rate
 * @property float  $effective_annual_rate
 * @property int    $origination_fee
 * @property int    $term_weeks
 * @property int    $weekly_payment
 * @property string|null $collateral_asset_type
 * @property int|null    $collateral_asset_id
 * @property string|null $collateral_label
 * @property int|null    $collateral_value
 * @property float|null  $ltv
 * @property int    $risk_score
 * @property string|null $purpose
 * @property string $status
 * @property int|null $expires_at
 * @property int    $created_at
 * @property int    $updated_at
 *
 * @property Bank|null $bank
 */
class BankLoanOffer extends ActiveRecord
{
    public const STATUS_OFFERED  = 'offered';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_EXPIRED  = 'expired';

    public const OFFER_TTL_SECONDS = 604800; // 7 days

    public static function tableName(): string { return '{{%bank_loan_offer}}'; }

    public function behaviors(): array { return [TimestampBehavior::class]; }

    public function getBank(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Bank::class, ['id' => 'bank_id']);
    }

    public static function pendingForTeam(int $teamId): array
    {
        return static::find()
            ->where(['team_id' => $teamId, 'status' => self::STATUS_OFFERED])
            ->andWhere(['>', 'expires_at', time()])
            ->with('bank')
            ->orderBy(['nominal_annual_rate' => SORT_ASC])
            ->all();
    }
}

<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int    $id
 * @property int    $team_id
 * @property int    $bank_id
 * @property int|null $offer_id
 * @property int    $principal
 * @property int    $remaining_principal
 * @property float  $nominal_annual_rate
 * @property float  $effective_annual_rate
 * @property int    $origination_fee
 * @property int    $term_weeks
 * @property int    $weekly_payment
 * @property int    $installments_paid
 * @property int    $missed_installments
 * @property string|null $purpose
 * @property string $status
 * @property int|null $accepted_at
 * @property int|null $closed_at
 * @property int|null $defaulted_at
 * @property int    $created_at
 * @property int    $updated_at
 *
 * @property Bank|null   $bank
 * @property Team|null $team
 * @property BankLoanCollateral[] $collaterals
 * @property BankLoanInstallment[] $installments
 */
class BankLoan extends ActiveRecord
{
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_CLOSED    = 'closed';
    public const STATUS_DEFAULTED = 'defaulted';

    public const MAX_ACTIVE_LOANS      = 3;
    public const MAX_MISSED_BEFORE_DEFAULT = 3;

    public static function tableName(): string { return '{{%bank_loan}}'; }

    public function behaviors(): array { return [TimestampBehavior::class]; }

    public function getBank(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Bank::class, ['id' => 'bank_id']);
    }

    public function getTeam(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }

    public function getCollaterals(): \yii\db\ActiveQuery
    {
        return $this->hasMany(BankLoanCollateral::class, ['loan_id' => 'id']);
    }

    public function getInstallments(): \yii\db\ActiveQuery
    {
        return $this->hasMany(BankLoanInstallment::class, ['loan_id' => 'id'])
            ->orderBy(['installment_number' => SORT_ASC]);
    }

    public static function activeForTeam(int $teamId): array
    {
        return static::find()
            ->where(['team_id' => $teamId, 'status' => self::STATUS_ACTIVE])
            ->with(['bank', 'collaterals'])
            ->all();
    }

    public static function totalWeeklyPayment(int $teamId): int
    {
        return (int) static::find()
            ->where(['team_id' => $teamId, 'status' => self::STATUS_ACTIVE])
            ->sum('weekly_payment');
    }
}

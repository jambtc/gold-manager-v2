<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int    $id
 * @property int    $loan_id
 * @property int    $installment_number
 * @property int    $payment_amount
 * @property int    $principal_amount
 * @property int    $interest_amount
 * @property int    $remaining_principal_after
 * @property string $status
 * @property int|null $paid_at
 * @property int    $created_at
 * @property int    $updated_at
 */
class BankLoanInstallment extends ActiveRecord
{
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_PAID      = 'paid';
    public const STATUS_MISSED    = 'missed';

    public static function tableName(): string { return '{{%bank_loan_installment}}'; }

    public function behaviors(): array { return [TimestampBehavior::class]; }

    public static function nextDue(int $loanId): ?self
    {
        return static::find()
            ->where(['loan_id' => $loanId, 'status' => self::STATUS_SCHEDULED])
            ->orderBy(['installment_number' => SORT_ASC])
            ->one();
    }
}

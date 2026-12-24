<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * SIP-0317: weekly player wages a managed team has to pay within the window.
 *
 * @property int      $id
 * @property int      $team_id
 * @property string   $period_date  pay day, Y-m-d in the application time zone
 * @property int      $amount
 * @property string   $status       pending | paid | late
 * @property int      $due_at
 * @property int|null $settled_at
 * @property int|null $morale_delta applied to the first team when settled
 * @property int      $created_at
 */
class TeamWageDue extends ActiveRecord
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PAID = 'paid';
    public const STATUS_LATE = 'late';

    public static function tableName(): string
    {
        return '{{%team_wage_due}}';
    }

    public function rules(): array
    {
        return [
            [['team_id', 'period_date', 'amount', 'due_at', 'created_at'], 'required'],
            [['team_id', 'amount', 'due_at', 'settled_at', 'morale_delta', 'created_at'], 'integer'],
            [['period_date'], 'string', 'max' => 10],
            [['status'], 'in', 'range' => [self::STATUS_PENDING, self::STATUS_PAID, self::STATUS_LATE]],
        ];
    }
}

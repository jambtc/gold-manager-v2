<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * SIP-0101: persistent manager reputation snapshot.
 *
 * @property int $id
 * @property int $user_id
 * @property int $team_id
 * @property int $score
 * @property string $tier
 * @property int $wins
 * @property int $losses
 * @property int $draws
 * @property int $promotions
 * @property int $clean_sheets
 * @property int $updated_at
 */
class ManagerReputation extends ActiveRecord
{
    public const TIER_UNKNOWN = 'unknown';
    public const TIER_RISING = 'rising';
    public const TIER_RELIABLE = 'reliable';
    public const TIER_RESPECTED = 'respected';
    public const TIER_ELITE = 'elite';

    public static function tableName(): string
    {
        return '{{%manager_reputation}}';
    }

    public function rules(): array
    {
        return [
            [['user_id', 'team_id', 'score', 'tier', 'updated_at'], 'required'],
            [['user_id', 'team_id', 'score', 'wins', 'losses', 'draws', 'promotions', 'clean_sheets', 'updated_at'], 'integer'],
            [['tier'], 'string', 'max' => 30],
        ];
    }
}

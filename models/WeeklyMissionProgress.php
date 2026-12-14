<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;
use yii\behaviors\TimestampBehavior;

/**
 * SIP-0100: weekly missions progress for a manager.
 *
 * @property int    $id
 * @property int    $user_id
 * @property string $week_start  Monday YYYY-MM-DD
 * @property string $missions    JSON: [{code, target, current, completed}, ...]
 * @property string|null $rewarded JSON list of mission codes already rewarded
 * @property int $bonus_rewarded 1 when the perfect-week bonus was paid
 * @property int    $created_at
 * @property int    $updated_at
 */
class WeeklyMissionProgress extends ActiveRecord
{
    public static function tableName(): string { return '{{%weekly_mission_progress}}'; }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['user_id'], 'required'],
            [['user_id'], 'integer'],
            [['week_start'], 'date', 'format' => 'php:Y-m-d'],
            [['missions', 'rewarded'], 'string'],
            [['bonus_rewarded'], 'integer'],
        ];
    }

    /** @return array<int, array{code:string, target:int, current:int, completed:bool}> */
    public function getMissions(): array
    {
        return (array) json_decode($this->missions ?: '[]', true);
    }

    public function setMissions(array $missions): void
    {
        $this->missions = json_encode($missions, JSON_THROW_ON_ERROR);
    }

    /** @return string[] */
    public function getRewardedCodes(): array
    {
        return array_values(array_filter(
            (array) json_decode($this->rewarded ?: '[]', true),
            'is_string'
        ));
    }

    public function isRewarded(string $code): bool
    {
        return in_array($code, $this->getRewardedCodes(), true);
    }
}

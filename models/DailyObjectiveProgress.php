<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * SIP-0100: daily objective completion flags for a manager.
 *
 * @property int    $id
 * @property int    $user_id
 * @property string $date       YYYY-MM-DD
 * @property string $objectives JSON array of completed objective codes
 * @property string $rewarded   SIP-0213: JSON array of codes already paid today
 * @property int    $streak     SIP-0213: consecutive fully-completed days, as of $date
 * @property string|null $streak_rewarded JSON list of streak thresholds already rewarded
 */
class DailyObjectiveProgress extends ActiveRecord
{
    public static function tableName(): string { return '{{%daily_objective_progress}}'; }

    public function rules(): array
    {
        return [
            [['user_id', 'date'], 'required'],
            [['user_id'], 'integer'],
            [['date'], 'date', 'format' => 'php:Y-m-d'],
            [['objectives', 'rewarded', 'streak_rewarded'], 'string'],
            [['streak'], 'integer'],
        ];
    }

    /** @return string[] */
    public function getCompleted(): array
    {
        return (array) json_decode($this->objectives ?: '[]', true);
    }

    public function isDone(string $code): bool
    {
        return in_array($code, $this->getCompleted(), true);
    }

    /**
     * SIP-0213: codes already paid today. Tracked apart from getCompleted() so that
     * crediting stays idempotent — a code can be completed without being paid (e.g. it
     * was completed before rewards existed, or the payout failed).
     *
     * @return string[]
     */
    public function getRewardedCodes(): array
    {
        return (array) json_decode($this->rewarded ?: '[]', true);
    }

    public function isRewarded(string $code): bool
    {
        return in_array($code, $this->getRewardedCodes(), true);
    }

    /** @return int[] */
    public function getRewardedStreakThresholds(): array
    {
        return array_values(array_map(
            'intval',
            (array) json_decode($this->streak_rewarded ?: '[]', true)
        ));
    }

    public function isStreakRewarded(int $threshold): bool
    {
        return in_array($threshold, $this->getRewardedStreakThresholds(), true);
    }
}

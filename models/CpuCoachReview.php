<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $team_id
 * @property int $season
 * @property int $coach_id
 * @property int|null $candidate_id
 * @property int|null $bid_id
 * @property int $actual_position
 * @property int $expected_position
 * @property int $recent_points
 * @property int $coach_efficiency
 * @property int $candidate_efficiency
 * @property string $status
 * @property string $reason
 * @property int $created_at
 * @property int|null $resolved_at
 */
final class CpuCoachReview extends ActiveRecord
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    public static function tableName(): string
    {
        return '{{%cpu_coach_review}}';
    }

    public function rules(): array
    {
        return [
            [['team_id', 'season', 'coach_id', 'actual_position', 'expected_position', 'recent_points', 'coach_efficiency', 'candidate_efficiency', 'status', 'reason', 'created_at'], 'required'],
            [['team_id', 'season', 'coach_id', 'candidate_id', 'bid_id', 'actual_position', 'expected_position', 'recent_points', 'coach_efficiency', 'candidate_efficiency', 'created_at', 'resolved_at'], 'integer'],
            [['status'], 'in', 'range' => [self::STATUS_PENDING, self::STATUS_COMPLETED, self::STATUS_FAILED]],
            [['status'], 'string', 'max' => 20],
            [['reason'], 'string', 'max' => 255],
        ];
    }
}

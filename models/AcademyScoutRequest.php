<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $team_id
 * @property int $user_id
 * @property string $status
 * @property int $budget_spent
 * @property int|null $ready_at
 * @property int|null $expires_at
 * @property int|null $completed_at
 * @property string|null $candidates_json
 * @property string|null $error
 * @property int $created_at
 * @property int $updated_at
 *
 * @property Team|null $team
 * @property User|null $user
 */
final class AcademyScoutRequest extends ActiveRecord
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_READY = 'ready';
    public const STATUS_CLAIMED = 'claimed';
    public const STATUS_FAILED = 'failed';

    /** Bugfix F3: time window to claim a ready scout request before it's removed, like market bids. */
    public const READY_TTL_SECONDS = 48 * 3600;

    public static function tableName(): string
    {
        return '{{%academy_scout_request}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['team_id', 'user_id', 'status', 'budget_spent'], 'required'],
            [['team_id', 'user_id', 'budget_spent', 'ready_at', 'expires_at', 'completed_at', 'created_at', 'updated_at'], 'integer'],
            [['candidates_json', 'error'], 'string'],
            [['status'], 'string', 'max' => 20],
        ];
    }

    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }

    public function getUser()
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    /** Removes expired candidate pools; youth scouting has no archive. */
    public static function deleteExpired(): int
    {
        return self::deleteAll(['and',
            ['status' => [self::STATUS_READY, self::STATUS_CLAIMED]],
            ['not', ['expires_at' => null]],
            ['<=', 'expires_at', time()],
        ]);
    }
}

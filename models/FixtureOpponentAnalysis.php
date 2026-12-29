<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $fixture_id
 * @property int $team_id
 * @property int $user_id
 * @property string $side
 * @property string $ai_status
 * @property int|null $ai_requested_at
 * @property int|null $ai_completed_at
 * @property string|null $ai_model
 * @property string|null $ai_payload
 * @property string|null $ai_error
 * @property int $created_at
 * @property int $updated_at
 *
 * @property Fixture|null $fixture
 * @property Team|null $team
 * @property User|null $user
 */
class FixtureOpponentAnalysis extends ActiveRecord
{
    public const STATUS_IDLE = 'idle';
    public const STATUS_PENDING = 'pending';
    public const STATUS_READY = 'ready';
    public const STATUS_FAILED = 'failed';

    /** SIP-0211: analysis kind — pre-match opponent vs post-match (assistant coach). */
    public const KIND_OPPONENT = 'opponent';
    public const KIND_POST_MATCH = 'post_match';

    public static function tableName(): string
    {
        return '{{%fixture_opponent_analysis}}';
    }

    public function rules(): array
    {
        return [
            [['fixture_id', 'team_id', 'user_id', 'side'], 'required'],
            [['fixture_id', 'team_id', 'user_id', 'ai_requested_at', 'ai_completed_at', 'created_at', 'updated_at'], 'integer'],
            [['ai_payload', 'ai_error'], 'string'],
            [['side'], 'string', 'max' => 10],
            [['ai_status'], 'string', 'max' => 20],
            [['ai_model'], 'string', 'max' => 80],
        ];
    }

    public function getFixture()
    {
        return $this->hasOne(Fixture::class, ['id' => 'fixture_id']);
    }

    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }

    public function getUser()
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }
}

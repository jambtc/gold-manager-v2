<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $team_id
 * @property int $player_id
 * @property string $source_type
 * @property int|null $source_ref_id
 * @property int $score
 * @property int $confidence
 * @property int|null $ai_rank
 * @property int $ai_score
 * @property string|null $ai_reason
 * @property string|null $ai_payload_json
 * @property string|null $ai_model
 * @property string $ai_status
 * @property int|null $ai_ranked_at
 * @property string $reason_text
 * @property string|null $reason_json
 * @property int|null $asking_fee
 * @property int|null $salary_ask
 * @property int|null $expires_at
 * @property string $status
 * @property int $created_at
 * @property int $updated_at
 * @property Player|null $player
 * @property Team|null $team
 */
class ScoutingRecommendation extends ActiveRecord
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_DISMISSED = 'dismissed';
    public const STATUS_SCOUTED = 'scouted';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_ARCHIVED = 'archived';

    public const SOURCE_LISTED = 'listed';
    public const SOURCE_POOL = 'pool';
    public const SOURCE_CLUB = 'club';

    public static function tableName(): string
    {
        return '{{%scouting_recommendation}}';
    }

    public function behaviors(): array
    {
        return [
            TimestampBehavior::class,
        ];
    }

    public function rules(): array
    {
        return [
            [['team_id', 'player_id', 'source_type', 'score', 'confidence', 'reason_text'], 'required'],
            [['team_id', 'player_id', 'source_ref_id', 'score', 'confidence', 'ai_rank', 'ai_score', 'asking_fee', 'salary_ask', 'expires_at', 'ai_ranked_at', 'created_at', 'updated_at'], 'integer'],
            [['reason_json'], 'string'],
            [['ai_payload_json'], 'string'],
            [['source_type', 'status', 'ai_status'], 'string', 'max' => 20],
            [['ai_reason', 'ai_model'], 'string', 'max' => 255],
            [['reason_text'], 'string', 'max' => 255],
            [['status'], 'default', 'value' => self::STATUS_ACTIVE],
            [['ai_status'], 'default', 'value' => 'pending'],
            [['ai_score'], 'default', 'value' => 0],
        ];
    }

    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }

    public function getPlayer()
    {
        return $this->hasOne(Player::class, ['id' => 'player_id']);
    }
}

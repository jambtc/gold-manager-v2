<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * SIP-0165: wage increase demand raised by a Top Scorer / Top Assist award winner.
 *
 * @property int $id
 * @property int $player_id
 * @property int $team_id
 * @property int $competition_id
 * @property int $season
 * @property string $award_type      'top_scorer' | 'top_assist'
 * @property int $demanded_salary
 * @property string $status          'pending' | 'accepted' | 'expired'
 * @property int $expires_at
 * @property int $created_at
 * @property int $updated_at
 *
 * @property Player|null $player
 * @property Team|null $team
 * @property Competition|null $competition
 */
class WageDemand extends ActiveRecord
{
    public const STATUS_PENDING  = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_EXPIRED  = 'expired';

    public const AWARD_TOP_SCORER = 'top_scorer';
    public const AWARD_TOP_ASSIST = 'top_assist';

    /** Days a human manager has to renew before a morale penalty applies. */
    public const TTL_SECONDS = 14 * 24 * 3600;

    public static function tableName(): string
    {
        return '{{%wage_demand}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['player_id', 'team_id', 'competition_id', 'season', 'award_type', 'demanded_salary', 'expires_at'], 'required'],
            [['player_id', 'team_id', 'competition_id', 'season', 'demanded_salary', 'expires_at', 'created_at', 'updated_at'], 'integer'],
            [['award_type', 'status'], 'string', 'max' => 20],
            [['award_type'], 'in', 'range' => [self::AWARD_TOP_SCORER, self::AWARD_TOP_ASSIST]],
            [['status'], 'in', 'range' => [self::STATUS_PENDING, self::STATUS_ACCEPTED, self::STATUS_EXPIRED]],
            [['player_id'], 'exist', 'targetClass' => Player::class, 'targetAttribute' => ['player_id' => 'id']],
            [['team_id'], 'exist', 'targetClass' => Team::class, 'targetAttribute' => ['team_id' => 'id']],
            [['competition_id'], 'exist', 'targetClass' => Competition::class, 'targetAttribute' => ['competition_id' => 'id']],
        ];
    }

    public function getPlayer()
    {
        return $this->hasOne(Player::class, ['id' => 'player_id']);
    }

    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }

    public function getCompetition()
    {
        return $this->hasOne(Competition::class, ['id' => 'competition_id']);
    }
}

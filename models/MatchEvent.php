<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * @property int         $id
 * @property int         $fixture_id
 * @property int         $minute
 * @property int         $added_minute
 * @property int         $clock_period_end
 * @property int|null    $source_event_id
 * @property string      $type
 * @property string      $team_side
 * @property int|null    $player_id
 * @property string|null $detail
 * @property int         $created_at
 *
 * @property Fixture|null     $fixture
 * @property Player|null $player
 */
class MatchEvent extends ActiveRecord
{
    // Event types
    const TYPE_KICKOFF         = 'kickoff';
    const TYPE_GOAL_RESTART    = 'goal_restart';
    // The engine (Go and the PHP fallback) emits 'midfield_duel'; team_side is the side that
    // won that duel. The old constant value 'midfield_win' matched no real event, so the
    // post-match "midfield wins" stat was silently always 0-0.
    const TYPE_MIDFIELD_DUEL   = 'midfield_duel';
    const TYPE_ATTACK_ATTEMPT  = 'attack_attempt';
    const TYPE_SHOT_ON_GOAL    = 'shot_on_goal';
    const TYPE_NEAR_MISS       = 'near_miss';
    const TYPE_GK_SAVE         = 'gk_save';
    const TYPE_GOAL            = 'goal';
    const TYPE_HALF_TIME       = 'half_time';
    const TYPE_HALF_TIME_ANALYSIS = 'half_time_analysis';
    const TYPE_SECOND_HALF     = 'second_half_start';
    const TYPE_FULL_TIME       = 'full_time';
    const TYPE_FULL_TIME_ANALYSIS = 'full_time_analysis';
    const TYPE_SUBSTITUTION    = 'substitution';
    const TYPE_TACTIC_CHANGE   = 'tactic_change';

    public static function tableName(): string
    {
        return '{{%match_event}}';
    }

    public function rules(): array
    {
        return [
            [['fixture_id', 'minute', 'type', 'team_side'], 'required'],
            [['fixture_id', 'minute', 'player_id', 'created_at', 'added_minute', 'clock_period_end', 'source_event_id'], 'integer'],
            [['type'], 'string', 'max' => 30],
            [['team_side'], 'string', 'max' => 4],
            [['detail'], 'string'],
        ];
    }

    /**
     * Returns the decoded detail JSON as an array.
     */
    public function getDetailArray(): array
    {
        return $this->detail ? (array) json_decode($this->detail, true) : [];
    }

    public function getFixture()
    {
        return $this->hasOne(Fixture::class, ['id' => 'fixture_id']);
    }

    public function getPlayer()
    {
        return $this->hasOne(Player::class, ['id' => 'player_id']);
    }
}

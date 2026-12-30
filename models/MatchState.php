<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * Live state of a running fixture.
 * One row per fixture, created when the match starts.
 *
 * @property int         $id
 * @property int         $fixture_id
 * @property int         $current_minute
 * @property int         $clock_version
 * @property int         $tick_sequence Last committed scheduler checkpoint; internal, not mass assignable
 * @property int|null    $next_tick_at Unix seconds; NULL until the durable timeline is initialized
 * @property string|null $pending_tick_effects Internal durable gameplay plan; not mass assignable
 * @property int         $clock_period_end
 * @property int         $added_minute
 * @property int         $stoppage_seconds
 * @property int|null    $restart_goal_id
 * @property string|null $restart_side
 * @property string      $phase           not_started|first_half|half_time|second_half|extra_time|finished
 * @property int         $home_score
 * @property int         $away_score
 * @property int|null    $home_formation_id
 * @property int|null    $away_formation_id
 * @property string|null $pending_home_actions  JSON array of queued manager actions
 * @property string|null $pending_away_actions
 * @property int         $home_subs_used
 * @property int         $away_subs_used
 * @property int         $half_time_ticks
 * @property int         $home_ejected    1 when home team has a player sent off
 * @property int         $away_ejected    1 when away team has a player sent off
 * @property string|null $home_yellows    JSON {playerId: yellowsThisMatch}
 * @property string|null $away_yellows    JSON {playerId: yellowsThisMatch}
 * @property int         $home_effort_level  0|25|50|75|100, snapshotted from formation at kickoff
 * @property int         $away_effort_level
 * @property string|null $home_strength_profile JSON StrengthProfile v2 frozen at kickoff
 * @property string|null $away_strength_profile
 * @property string|null $kit_snapshot Raw home/away crest pairs and kit resolver version
 * @property int         $home_freshness_spent
 * @property int         $away_freshness_spent
 * @property int|null    $home_avg_freshness Average freshness of the XI frozen at the end of the match
 * @property int|null    $away_avg_freshness
 *
 * @property Fixture|null     $fixture
 * @property Formation|null $homeFormation
 * @property Formation|null $awayFormation
 */
class MatchState extends ActiveRecord
{
    const PHASE_NOT_STARTED  = 'not_started';
    const PHASE_FIRST_HALF   = 'first_half';
    const PHASE_HALF_TIME    = 'half_time';
    const PHASE_SECOND_HALF  = 'second_half';
    const PHASE_EXTRA_TIME_WAIT = 'extra_time_wait';
    const PHASE_EXTRA_TIME   = 'extra_time';
    const PHASE_EXTRA_TIME_HALF_TIME = 'extra_time_half_time';
    const PHASE_EXTRA_TIME_SECOND = 'extra_time_second';
    const PHASE_SHOOTOUT_WAIT = 'shootout_wait';
    const PHASE_SHOOTOUT      = 'shootout';
    const PHASE_FINISHED     = 'finished';

    public static function tableName(): string
    {
        return '{{%match_state}}';
    }

    public function rules(): array
    {
        return [
            [['fixture_id'], 'required'],
            [['fixture_id', 'current_minute', 'home_score', 'away_score',
              'home_formation_id', 'away_formation_id',
              'home_subs_used', 'away_subs_used', 'half_time_ticks',
              'home_ejected', 'away_ejected',
              'home_effort_level', 'away_effort_level', 'clock_version', 'clock_period_end',
              'added_minute', 'stoppage_seconds', 'restart_goal_id'], 'integer'],
            [['restart_side'], 'in', 'range' => ['home', 'away']],
            [['phase'], 'string', 'max' => 20],
            [['pending_home_actions', 'pending_away_actions',
              'home_yellows', 'away_yellows',
              'home_strength_profile', 'away_strength_profile', 'kit_snapshot'], 'string'],
        ];
    }

    public function getFixture()
    {
        return $this->hasOne(Fixture::class, ['id' => 'fixture_id']);
    }

    public function getHomeFormation()
    {
        return $this->hasOne(Formation::class, ['id' => 'home_formation_id']);
    }

    public function getAwayFormation()
    {
        return $this->hasOne(Formation::class, ['id' => 'away_formation_id']);
    }
}

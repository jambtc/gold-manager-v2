<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $competition_id
 * @property string $scope
 * @property string $country_code
 * @property int $season
 * @property string $status
 * @property int $current_round
 * @property int $total_rounds
 * @property int|null $winner_team_id
 * @property int|null $runner_up_team_id
 * @property int $prize_paid
 * @property int $created_at
 * @property int $updated_at
 *
 * @property Competition|null $competition
 * @property CupParticipant[] $participants
 * @property CupTie[] $ties
 * @property Team|null $winnerTeam
 * @property Team|null $runnerUpTeam
 */
final class CupTournament extends ActiveRecord
{
    public const COUNTRY_INTERNATIONAL = 'XX';
    public const SCOPE_NATIONAL = 'national';
    public const SCOPE_CHAMPIONS = 'champions';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';

    public static function tableName(): string
    {
        return '{{%cup_tournament}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['competition_id', 'scope', 'country_code', 'season', 'total_rounds'], 'required'],
            [['competition_id', 'season', 'current_round', 'total_rounds', 'winner_team_id', 'runner_up_team_id', 'prize_paid'], 'integer'],
            [['scope', 'status'], 'string', 'max' => 20],
            [['country_code'], 'string', 'max' => 2],
        ];
    }

    public function getCompetition()
    {
        return $this->hasOne(Competition::class, ['id' => 'competition_id']);
    }

    public function getParticipants()
    {
        return $this->hasMany(CupParticipant::class, ['cup_id' => 'id'])->orderBy(['seed' => SORT_ASC]);
    }

    public function getTies()
    {
        return $this->hasMany(CupTie::class, ['cup_id' => 'id'])->orderBy(['round_no' => SORT_ASC, 'tie_order' => SORT_ASC]);
    }

    public function getWinnerTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'winner_team_id']);
    }

    public function getRunnerUpTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'runner_up_team_id']);
    }
}

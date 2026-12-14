<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $cup_id
 * @property int $round_no
 * @property int $tie_order
 * @property int|null $home_team_id
 * @property int|null $away_team_id
 * @property int|null $fixture_id
 * @property int|null $winner_team_id
 * @property string $status
 * @property int $created_at
 * @property int $updated_at
 *
 * @property Fixture|null $fixture
 * @property Team|null $homeTeam
 * @property Team|null $awayTeam
 * @property Team|null $winnerTeam
 */
final class CupTie extends ActiveRecord
{
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_BYE = 'bye';

    public static function tableName(): string
    {
        return '{{%cup_tie}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['cup_id', 'round_no', 'tie_order', 'status'], 'required'],
            [['cup_id', 'round_no', 'tie_order', 'home_team_id', 'away_team_id', 'fixture_id', 'winner_team_id'], 'integer'],
            [['status'], 'string', 'max' => 20],
        ];
    }

    public function getFixture()
    {
        return $this->hasOne(Fixture::class, ['id' => 'fixture_id']);
    }

    public function getHomeTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'home_team_id']);
    }

    public function getAwayTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'away_team_id']);
    }

    public function getWinnerTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'winner_team_id']);
    }
}

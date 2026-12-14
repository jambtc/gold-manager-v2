<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * SIP-0101: persistent rivalry score between two clubs.
 *
 * @property int $id
 * @property int $team_a_id
 * @property int $team_b_id
 * @property int $score
 * @property int $matches_played
 * @property int $team_a_wins
 * @property int $team_b_wins
 * @property int $draws
 * @property int $goals_total
 * @property int $last_fixture_id
 * @property int $updated_at
 */
class ClubRivalry extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%club_rivalry}}';
    }

    /**
     * The rivalry between two teams, whatever order they are given.
     *
     * A rivalry is one row per unordered pair. The only writer (ReputationService) stores it
     * normalized with LEAST/GREATEST, so team_a_id is always the smaller id — which lets this
     * hit the row with a direct lookup instead of the OR-both-ways query that was copied into
     * every caller. SIP-0217 §9.
     */
    public static function findBetween(int $teamA, int $teamB): ?self
    {
        return self::findOne([
            'team_a_id' => min($teamA, $teamB),
            'team_b_id' => max($teamA, $teamB),
        ]);
    }

    public function rules(): array
    {
        return [
            [['team_a_id', 'team_b_id', 'score', 'updated_at'], 'required'],
            [['team_a_id', 'team_b_id', 'score', 'matches_played', 'team_a_wins', 'team_b_wins', 'draws', 'goals_total', 'last_fixture_id', 'updated_at'], 'integer'],
        ];
    }
}

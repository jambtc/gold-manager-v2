<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * SIP-0101: head-to-head rivalry record between two human managers.
 *
 * @property int $id
 * @property int $user_a_id
 * @property int $user_b_id
 * @property int $score
 * @property int $matches_played
 * @property int $user_a_wins
 * @property int $user_b_wins
 * @property int $draws
 * @property int $goals_total
 * @property int|null $last_fixture_id
 * @property int $updated_at
 */
class ManagerRivalry extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%manager_rivalry}}';
    }

    public function rules(): array
    {
        return [
            [['user_a_id', 'user_b_id', 'score', 'updated_at'], 'required'],
            [['user_a_id', 'user_b_id', 'score', 'matches_played', 'user_a_wins', 'user_b_wins', 'draws', 'goals_total', 'last_fixture_id', 'updated_at'], 'integer'],
        ];
    }

    /** Wins for $userId in this rivalry record. */
    public function winsFor(int $userId): int
    {
        return $userId === (int) $this->user_a_id ? (int) $this->user_a_wins : (int) $this->user_b_wins;
    }

    /** Losses for $userId in this rivalry record. */
    public function lossesFor(int $userId): int
    {
        return $userId === (int) $this->user_a_id ? (int) $this->user_b_wins : (int) $this->user_a_wins;
    }

    /** Opponent user_id from the perspective of $userId. */
    public function opponentId(int $userId): int
    {
        return $userId === (int) $this->user_a_id ? (int) $this->user_b_id : (int) $this->user_a_id;
    }
}

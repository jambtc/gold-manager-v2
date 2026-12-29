<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $team_id
 * @property string $name
 * @property bool $is_active
 * @property int $is_youth
 * @property string|null $tactic
 * @property string|null $marking
 * @property int|null $offside_trap
 * @property string|null $trained_tactic
 * @property int $effort
 * @property int $effort_level
 * @property int|null $captain_player_id
 * @property int|null $penalty_player_id
 * @property int|null $freekick_player_id
 * @property int|null $corner_player_id
 * @property int|null $custom_module_id
 * @property int $is_snapshot
 * @property int $updated_at
 *
 * @property Team|null $team
 * @property FormationSlot[] $slots
 * @property Player|null $captainPlayer
 * @property Player|null $penaltyPlayer
 * @property Player|null $freekickPlayer
 * @property Player|null $cornerPlayer
 */
class Formation extends ActiveRecord
{
    public static function tableName(): string { return '{{%formation}}'; }

    /**
     * A team's active SENIOR formation — the one the game plays with.
     *
     * The lookup was copied ~14 times in three shapes: bare `is_active=1`, `is_active=1` +
     * `is_youth=0`, and a defensive `is_youth 0-or-NULL`. Verified on real data (VPS + local):
     * youth formations are never active and `is_youth` is never NULL, so the three agreed —
     * but only by luck. This is the one definition: active, senior, oldest-id-first so it stays
     * deterministic even if a team ever held two. SIP-0217 §11.
     */
    public static function activeForTeam(int $teamId): ?self
    {
        return self::find()
            ->where(['team_id' => $teamId, 'is_active' => 1, 'is_youth' => 0])
            ->orderBy(['id' => SORT_ASC])
            ->one();
    }

    public function behaviors(): array { return [TimestampBehavior::class]; }

    public function rules(): array
    {
        return [
            [['team_id'], 'required'],
            [['team_id', 'effort', 'captain_player_id', 'penalty_player_id', 'freekick_player_id', 'corner_player_id', 'offside_trap', 'effort_level', 'is_youth'], 'integer'],
            ['effort_level', 'in', 'range' => [0, 25, 50, 75, 100]],
            ['effort_level', 'default', 'value' => 50],
            [['is_active'], 'boolean'],
            [['custom_module_id'], 'integer'],
            [['is_youth'], 'default', 'value' => 0],
            [['name', 'tactic', 'marking', 'trained_tactic'], 'string'],
        ];
    }

    public function getTeam() { return $this->hasOne(Team::class, ['id' => 'team_id']); }
    public function getSlots() { return $this->hasMany(FormationSlot::class, ['formation_id' => 'id']); }
    public function getCaptainPlayer() { return $this->hasOne(Player::class, ['id' => 'captain_player_id']); }
    public function getPenaltyPlayer() { return $this->hasOne(Player::class, ['id' => 'penalty_player_id']); }
    public function getFreekickPlayer() { return $this->hasOne(Player::class, ['id' => 'freekick_player_id']); }
    public function getCornerPlayer()   { return $this->hasOne(Player::class, ['id' => 'corner_player_id']); }
}

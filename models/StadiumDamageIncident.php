<?php

declare(strict_types=1);

namespace app\models;

use Yii;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * SIP-0289 DEP-10: one row per fixture that rolled a post-match seat damage event.
 * fixture_id is unique: the roll happens exactly once (MatchRewardService's claim).
 *
 * @property int      $id
 * @property int      $team_id
 * @property int      $fixture_id
 * @property int      $seats_damaged
 * @property string   $status
 * @property string|null $repair_mode
 * @property int|null $repair_cost
 * @property int|null $repair_started_at
 * @property int|null $repair_ends_at
 * @property int      $created_at
 * @property int      $updated_at
 *
 * @property Team|null $team
 */
class StadiumDamageIncident extends ActiveRecord
{
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_REPAIRING = 'repairing';
    public const STATUS_REPAIRED  = 'repaired';

    public const REPAIR_MODE_ECONOMY  = 'economy';
    public const REPAIR_MODE_STANDARD = 'standard';
    public const REPAIR_MODE_URGENT   = 'urgent';

    public const REPAIR_MODES = [self::REPAIR_MODE_ECONOMY, self::REPAIR_MODE_STANDARD, self::REPAIR_MODE_URGENT];

    public static function tableName(): string
    {
        return '{{%stadium_damage_incident}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['team_id', 'fixture_id', 'seats_damaged'], 'required'],
            [['team_id', 'fixture_id', 'seats_damaged', 'repair_cost', 'repair_started_at', 'repair_ends_at'], 'integer'],
            [['status'], 'in', 'range' => [self::STATUS_ACTIVE, self::STATUS_REPAIRING, self::STATUS_REPAIRED]],
            [['repair_mode'], 'in', 'range' => self::REPAIR_MODES, 'skipOnEmpty' => true],
        ];
    }

    public function getTeam(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }

    /** Active (not yet repaired, repair not yet started) seats still unusable. */
    public static function activeDamagedSeats(int $teamId): int
    {
        return (int) self::find()
            ->where(['team_id' => $teamId])
            ->andWhere(['in', 'status', [self::STATUS_ACTIVE, self::STATUS_REPAIRING]])
            ->sum('seats_damaged') ?: 0;
    }

    /**
     * @return self[] Incidents not yet repaired, oldest first. A team can accumulate
     *                 more than one if a new home loss rolls damage before an earlier
     *                 incident is fixed.
     */
    public static function findUnresolvedForTeam(int $teamId): array
    {
        return self::find()
            ->where(['team_id' => $teamId])
            ->andWhere(['in', 'status', [self::STATUS_ACTIVE, self::STATUS_REPAIRING]])
            ->orderBy(['created_at' => SORT_ASC])
            ->all();
    }

    public function isUnderRepair(): bool
    {
        return $this->status === self::STATUS_REPAIRING
            && $this->repair_ends_at !== null
            && (int) $this->repair_ends_at > time();
    }

    public function isRepairComplete(): bool
    {
        return $this->status === self::STATUS_REPAIRING
            && $this->repair_ends_at !== null
            && (int) $this->repair_ends_at <= time();
    }

    public static function getRepairModeLabel(string $mode): string
    {
        return match ($mode) {
            self::REPAIR_MODE_ECONOMY  => Yii::t('app', 'Economy'),
            self::REPAIR_MODE_STANDARD => Yii::t('app', 'Standard'),
            self::REPAIR_MODE_URGENT   => Yii::t('app', 'Urgent'),
            default                    => $mode,
        };
    }
}

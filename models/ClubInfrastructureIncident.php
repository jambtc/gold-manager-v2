<?php

declare(strict_types=1);

namespace app\models;

use Yii;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * SIP-0289 DEP-11.B: one row per rolled extraordinary event on a non-stadium
 * ClubInfrastructure building (weather damage, equipment failure, water/structural
 * infiltration). Mirrors StadiumDamageIncident's status/repair-mode lifecycle.
 *
 * @property int      $id
 * @property int      $club_infrastructure_id
 * @property int      $team_id
 * @property string   $category
 * @property string   $status
 * @property int      $base_cost
 * @property int      $base_days
 * @property string|null $repair_mode
 * @property int|null $repair_cost
 * @property int|null $repair_started_at
 * @property int|null $repair_ends_at
 * @property int      $created_at
 * @property int      $updated_at
 *
 * @property Team|null $team
 * @property ClubInfrastructure|null $building
 */
class ClubInfrastructureIncident extends ActiveRecord
{
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_REPAIRING = 'repairing';
    public const STATUS_REPAIRED  = 'repaired';

    public const REPAIR_MODE_ECONOMY  = 'economy';
    public const REPAIR_MODE_STANDARD = 'standard';
    public const REPAIR_MODE_URGENT   = 'urgent';

    public const REPAIR_MODES = [self::REPAIR_MODE_ECONOMY, self::REPAIR_MODE_STANDARD, self::REPAIR_MODE_URGENT];

    public const CATEGORY_WEATHER   = 'weather';
    public const CATEGORY_EQUIPMENT = 'equipment';
    public const CATEGORY_WATER     = 'water';

    public const CATEGORIES = [self::CATEGORY_WEATHER, self::CATEGORY_EQUIPMENT, self::CATEGORY_WATER];

    // SIP-0289 DEP-11.B: each non-stadium type gets exactly one category, assigned by
    // physical coherence with the building (outdoor/weather-exposed, equipment-heavy,
    // or building/structure-heavy). The stadium itself is out of scope (DEP-10 covers it
    // separately); training_fields/heated_pitch are the only two outdoor types.
    private const CATEGORY_BY_TYPE = [
        ClubInfrastructure::TYPE_TRAINING_FIELDS => self::CATEGORY_WEATHER,
        ClubInfrastructure::TYPE_HEATED_PITCH    => self::CATEGORY_WEATHER,
        ClubInfrastructure::TYPE_MEDICAL_CENTER   => self::CATEGORY_EQUIPMENT,
        ClubInfrastructure::TYPE_PHYSIO_ROOM      => self::CATEGORY_EQUIPMENT,
        ClubInfrastructure::TYPE_PERFORMANCE_LAB  => self::CATEGORY_EQUIPMENT,
        ClubInfrastructure::TYPE_MEDIA_ROOM       => self::CATEGORY_EQUIPMENT,
        ClubInfrastructure::TYPE_SCREEN_UPGRADE   => self::CATEGORY_EQUIPMENT,
        ClubInfrastructure::TYPE_MUSEUM        => self::CATEGORY_WATER,
        ClubInfrastructure::TYPE_SHOPPING_MALL => self::CATEGORY_WATER,
        ClubInfrastructure::TYPE_PARKING       => self::CATEGORY_WATER,
        ClubInfrastructure::TYPE_GATES         => self::CATEGORY_WATER,
        ClubInfrastructure::TYPE_ROOF_UPGRADE  => self::CATEGORY_WATER,
        ClubInfrastructure::TYPE_ACADEMY_SUPPORT => self::CATEGORY_WATER,
    ];

    public static function categoryForType(string $type): ?string
    {
        return self::CATEGORY_BY_TYPE[$type] ?? null;
    }

    public static function tableName(): string
    {
        return '{{%club_infrastructure_incident}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['club_infrastructure_id', 'team_id', 'category', 'base_cost', 'base_days'], 'required'],
            [['club_infrastructure_id', 'team_id', 'base_cost', 'base_days', 'repair_cost', 'repair_started_at', 'repair_ends_at'], 'integer'],
            [['category'], 'in', 'range' => self::CATEGORIES],
            [['status'], 'in', 'range' => [self::STATUS_ACTIVE, self::STATUS_REPAIRING, self::STATUS_REPAIRED]],
            [['repair_mode'], 'in', 'range' => self::REPAIR_MODES, 'skipOnEmpty' => true],
        ];
    }

    public function getTeam(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }

    public function getBuilding(): \yii\db\ActiveQuery
    {
        return $this->hasOne(ClubInfrastructure::class, ['id' => 'club_infrastructure_id']);
    }

    /**
     * @return self[] Incidents not yet repaired for this team, oldest first.
     */
    public static function findUnresolvedForTeam(int $teamId): array
    {
        return self::find()
            ->where(['team_id' => $teamId])
            ->andWhere(['in', 'status', [self::STATUS_ACTIVE, self::STATUS_REPAIRING]])
            ->orderBy(['created_at' => SORT_ASC])
            ->all();
    }

    public function isRepairComplete(): bool
    {
        return $this->status === self::STATUS_REPAIRING
            && $this->repair_ends_at !== null
            && (int) $this->repair_ends_at <= time();
    }

    public static function getCategoryLabel(string $category): string
    {
        return match ($category) {
            self::CATEGORY_WEATHER   => Yii::t('app', 'Weather damage'),
            self::CATEGORY_EQUIPMENT => Yii::t('app', 'Equipment failure'),
            self::CATEGORY_WATER     => Yii::t('app', 'Water infiltration'),
            default                  => $category,
        };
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

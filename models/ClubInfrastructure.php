<?php

declare(strict_types=1);

namespace app\models;

use Yii;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;
use app\components\SeasonHelper;
use app\models\TeamTransaction;

/**
 * SIP-0122: Club Infrastructure Expansion System.
 *
 * @property int      $id
 * @property int      $team_id
 * @property string   $type
 * @property int      $level
 * @property int|null $build_started_at
 * @property int|null $build_ends_at
 * @property int      $build_next_cost
 * @property int|null $demolition_ends_at
 * @property int      $created_at
 * @property int      $updated_at
 *
 * SIP-0164: maintenance, condition decay and random failures
 * @property int      $condition                 0-100, degrades when maintenance is unpaid
 * @property int      $maintenance_unpaid_weeks  consecutive weeks the maintenance went unpaid
 * @property int      $failure_active            1 if a random failure is currently active
 * @property int|null $last_maintenance_at       unix timestamp of the last maintenance tick
 *
 * @property Team|null $team
 */
class ClubInfrastructure extends ActiveRecord
{
    public const TYPE_MEDICAL_CENTER   = 'medical_center';
    public const TYPE_PHYSIO_ROOM      = 'physio_room';
    public const TYPE_TRAINING_FIELDS  = 'training_fields';
    public const TYPE_PERFORMANCE_LAB  = 'performance_lab';
    public const TYPE_ACADEMY_SUPPORT  = 'academy_support';
    public const TYPE_MEDIA_ROOM       = 'media_room';

    // SIP-0279: stadium amenities — same build/upgrade/demolish/condition/repair economy as the
    // technical facilities above, but shown on /stadium/view (not /club-infrastructure/index, see
    // STADIUM_AMENITY_TYPES) and counted against their own seasonal upgrade cap (Team::
    // UPGRADE_GROUP_STADIUM_AMENITY), not "Impianti tecnici". Parking/museum/shopping_mall give
    // passive weekly revenue (StadiumAmenityService); gates/roof_upgrade/screen_upgrade feed a
    // shared matchday attendance bonus (SIP-0289 DEP-09, see getTeamBonuses() below). heated_pitch
    // halves the rain and cold penalties on the home side's trained tactic (SIP-0315 phase 2/3,
    // MatchWeather::tacticMultiplier and worker-go/engine/weather.go); any built level counts,
    // a structure in failure gives no mitigation.
    public const TYPE_PARKING        = 'parking';
    public const TYPE_MUSEUM         = 'museum';
    public const TYPE_SHOPPING_MALL  = 'shopping_mall';
    public const TYPE_GATES          = 'gates';
    public const TYPE_ROOF_UPGRADE   = 'roof_upgrade';
    public const TYPE_HEATED_PITCH   = 'heated_pitch';
    public const TYPE_SCREEN_UPGRADE = 'screen_upgrade';

    public const STADIUM_AMENITY_TYPES = [
        self::TYPE_PARKING,
        self::TYPE_MUSEUM,
        self::TYPE_SHOPPING_MALL,
        self::TYPE_GATES,
        self::TYPE_ROOF_UPGRADE,
        self::TYPE_HEATED_PITCH,
        self::TYPE_SCREEN_UPGRADE,
    ];

    public const ALL_TYPES = [
        self::TYPE_MEDICAL_CENTER,
        self::TYPE_PHYSIO_ROOM,
        self::TYPE_TRAINING_FIELDS,
        self::TYPE_PERFORMANCE_LAB,
        self::TYPE_ACADEMY_SUPPORT,
        self::TYPE_MEDIA_ROOM,
        self::TYPE_PARKING,
        self::TYPE_MUSEUM,
        self::TYPE_SHOPPING_MALL,
        self::TYPE_GATES,
        self::TYPE_ROOF_UPGRADE,
        self::TYPE_HEATED_PITCH,
        self::TYPE_SCREEN_UPGRADE,
    ];

    // costs[type][level_index] → cost to build level (level_index+1).
    // SIP-0289 DEP-09: levels 1-5 (or 1-3) are the original values, untouched.
    // Levels beyond that follow the same convergent growth already present in
    // this data (early jumps ~x2.5, settling toward x2.0). SIP-0289 DEP-11.C
    // (user decision 2026-12-19, "opzione B"): the level 6-10 taper was pulled
    // in further (x1.70..x1.30 for the 5-level types, x1.65..x1.30 for the
    // 3-level types) after verifying against real production budgets — the
    // original taper (x1.9..x1.35) put level 10 above the combined budget +
    // max-loan ceiling for every type; this one keeps every type's level 10
    // under that ceiling.
    private const COSTS = [
        self::TYPE_MEDICAL_CENTER  => [50000,  120000, 250000,  500000, 1000000,
            1700000, 2720000, 4080000, 5710000, 7430000],
        self::TYPE_PHYSIO_ROOM     => [40000,   90000, 180000,  350000,  700000,
            1190000, 1900000, 2860000, 4000000, 5200000],
        self::TYPE_TRAINING_FIELDS => [80000,  200000, 450000,  900000, 1800000,
            3060000, 4900000, 7340000, 10280000, 13370000],
        self::TYPE_PERFORMANCE_LAB => [100000, 250000, 600000, 1200000, 2500000,
            4250000, 6800000, 10200000, 14280000, 18560000],
        self::TYPE_ACADEMY_SUPPORT => [150000, 400000, 1000000,
            1650000, 2610000, 3960000, 5790000, 8100000, 10930000, 14210000],
        self::TYPE_MEDIA_ROOM      => [30000,   80000,  200000,
            330000, 520000, 790000, 1160000, 1620000, 2190000, 2840000],
        self::TYPE_PARKING         => [60000,  150000,  350000,
            580000, 910000, 1390000, 2020000, 2830000, 3830000, 4970000],
        self::TYPE_MUSEUM          => [120000, 300000,  700000,
            1160000, 1820000, 2770000, 4050000, 5670000, 7650000, 9950000],
        self::TYPE_SHOPPING_MALL   => [200000, 500000, 1200000,
            1980000, 3130000, 4760000, 6940000, 9720000, 13120000, 17060000],
        self::TYPE_GATES           => [40000,  100000,  220000,
            360000, 570000, 870000, 1270000, 1780000, 2410000, 3130000],
        self::TYPE_ROOF_UPGRADE    => [150000, 400000,  900000,
            1490000, 2350000, 3570000, 5210000, 7290000, 9840000, 12790000],
        self::TYPE_HEATED_PITCH    => [80000,  200000,  450000,
            740000, 1170000, 1780000, 2600000, 3640000, 4920000, 6400000],
        self::TYPE_SCREEN_UPGRADE  => [90000,  220000,  500000,
            830000, 1300000, 1980000, 2890000, 4050000, 5470000, 7110000],
    ];

    // SIP-0289 DEP-11.A: seasonal maintenance rate per type, replacing the old single
    // global GM_INFRA_MAINTENANCE_RATE (which was 1% PER WEEK — about 12.9% per season,
    // identical for all 13 types). A parking lot costs less to keep up than a medical
    // lab; see SIP-0289 for the per-type rationale. academy_support (3%) and physio_room
    // (5%) were assigned by analogy (building-heavy vs equipment-heavy) and confirmed by
    // the user on 2026-12-20.
    private const MAINTENANCE_RATE_SEASONAL = [
        self::TYPE_PARKING         => 0.01,
        self::TYPE_MUSEUM         => 0.02,
        self::TYPE_MEDIA_ROOM     => 0.02,
        self::TYPE_SHOPPING_MALL  => 0.03,
        self::TYPE_GATES          => 0.03,
        self::TYPE_ROOF_UPGRADE   => 0.03,
        self::TYPE_ACADEMY_SUPPORT => 0.03,
        self::TYPE_TRAINING_FIELDS => 0.04,
        self::TYPE_SCREEN_UPGRADE => 0.05,
        self::TYPE_HEATED_PITCH   => 0.05,
        self::TYPE_PHYSIO_ROOM    => 0.05,
        self::TYPE_MEDICAL_CENTER => 0.06,
        self::TYPE_PERFORMANCE_LAB => 0.06,
    ];

    // days[type][level_index] → construction days to reach that level.
    // Display/estimate only: MAX_BUILD_SECONDS below already caps every real
    // wait at 24h regardless of this value. Extended levels continue the same
    // progression shown today, for visual consistency with the cost table.
    private const DAYS = [
        self::TYPE_MEDICAL_CENTER  => [3,  5,  7, 10, 14,  16, 18, 20, 22, 24],
        self::TYPE_PHYSIO_ROOM     => [2,  4,  6,  9, 12,  14, 16, 18, 20, 22],
        self::TYPE_TRAINING_FIELDS => [5,  7, 10, 14, 21,  24, 27, 30, 33, 36],
        self::TYPE_PERFORMANCE_LAB => [7, 10, 14, 21, 30,  34, 38, 42, 46, 50],
        self::TYPE_ACADEMY_SUPPORT => [14, 21, 30,  34, 38, 42, 46, 50, 54, 58],
        self::TYPE_MEDIA_ROOM      => [3,   5,  7,   8,  9, 10, 11, 12, 13, 14],
        self::TYPE_PARKING         => [3,   5,  8,   9, 10, 11, 12, 13, 14, 15],
        self::TYPE_MUSEUM          => [5,   9, 14,  16, 18, 20, 22, 24, 26, 28],
        self::TYPE_SHOPPING_MALL   => [7,  12, 18,  21, 24, 27, 30, 33, 36, 39],
        self::TYPE_GATES           => [2,   4,  7,   8,  9, 10, 11, 12, 13, 14],
        self::TYPE_ROOF_UPGRADE    => [6,  10, 16,  18, 20, 22, 24, 26, 28, 30],
        self::TYPE_HEATED_PITCH    => [4,   7, 12,  14, 16, 18, 20, 22, 24, 26],
        self::TYPE_SCREEN_UPGRADE  => [3,   6, 10,  12, 14, 16, 18, 20, 22, 24],
    ];

    /** SIP-0210 #1: hard cap on any construction/upgrade duration (24 hours). */
    private const MAX_BUILD_SECONDS = 86400;

    public static function tableName(): string
    {
        return '{{%club_infrastructure}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['team_id', 'type'], 'required'],
            [['team_id', 'level', 'build_started_at', 'build_ends_at', 'build_next_cost', 'demolition_ends_at'], 'integer'],
            [['condition', 'maintenance_unpaid_weeks', 'failure_active', 'last_maintenance_at'], 'integer'],
            [['type'], 'string', 'max' => 40],
            [['type'], 'in', 'range' => self::ALL_TYPES],
        ];
    }

    // ── Static config ─────────────────────────────────────────────────────────

    public static function getMaxLevel(string $type): int
    {
        return count(self::COSTS[$type] ?? []);
    }

    public static function getCost(string $type, int $nextLevel): int
    {
        return self::COSTS[$type][$nextLevel - 1] ?? 0;
    }

    public static function getDays(string $type, int $nextLevel): int
    {
        return self::DAYS[$type][$nextLevel - 1] ?? 0;
    }

    // SIP-0279: weekly passive revenue per level, parking/museum/shopping_mall only — the single
    // source of truth read by both getDescription() below and StadiumAmenityService::weeklyInstallment(),
    // so the number shown to the manager and the number actually paid can never drift apart.
    public const WEEKLY_REVENUE_PER_LEVEL = [
        self::TYPE_PARKING       => 2000,
        self::TYPE_MUSEUM        => 3500,
        self::TYPE_SHOPPING_MALL => 6000,
    ];

    public static function getLabel(string $type): string
    {
        return match ($type) {
            self::TYPE_MEDICAL_CENTER   => Yii::t('app', 'Medical Center'),
            self::TYPE_PHYSIO_ROOM      => Yii::t('app', 'Physio Room'),
            self::TYPE_TRAINING_FIELDS  => Yii::t('app', 'Training Fields'),
            self::TYPE_PERFORMANCE_LAB  => Yii::t('app', 'Performance Lab'),
            self::TYPE_ACADEMY_SUPPORT  => Yii::t('app', 'Academy Support'),
            self::TYPE_MEDIA_ROOM       => Yii::t('app', 'Media Room'),
            self::TYPE_PARKING          => Yii::t('app', 'Parking'),
            self::TYPE_MUSEUM           => Yii::t('app', 'Museum'),
            self::TYPE_SHOPPING_MALL    => Yii::t('app', 'Shopping Mall'),
            self::TYPE_GATES            => Yii::t('app', 'Gates'),
            self::TYPE_ROOF_UPGRADE     => Yii::t('app', 'Roof'),
            self::TYPE_HEATED_PITCH     => Yii::t('app', 'Heated Pitch'),
            self::TYPE_SCREEN_UPGRADE   => Yii::t('app', 'Big Screen'),
            default                     => $type,
        };
    }

    public static function getIcon(string $type): string
    {
        return match ($type) {
            self::TYPE_MEDICAL_CENTER   => 'bi-hospital',
            self::TYPE_PHYSIO_ROOM      => 'bi-heart-pulse',
            self::TYPE_TRAINING_FIELDS  => 'bi-flag',
            self::TYPE_PERFORMANCE_LAB  => 'bi-bar-chart-line',
            self::TYPE_ACADEMY_SUPPORT  => 'bi-mortarboard',
            self::TYPE_MEDIA_ROOM       => 'bi-camera-video',
            self::TYPE_PARKING          => 'bi-p-square',
            self::TYPE_MUSEUM           => 'bi-bank2',
            self::TYPE_SHOPPING_MALL    => 'bi-shop',
            self::TYPE_GATES            => 'bi-door-open',
            self::TYPE_ROOF_UPGRADE     => 'bi-cloud-rain',
            self::TYPE_HEATED_PITCH     => 'bi-thermometer-sun',
            self::TYPE_SCREEN_UPGRADE   => 'bi-display',
            default                     => 'bi-building',
        };
    }

    public static function getDescription(string $type): string
    {
        return match ($type) {
            self::TYPE_MEDICAL_CENTER   => Yii::t('app', 'Accelerates injury recovery. −10% of remaining injury time per level (up to −90%).'),
            self::TYPE_PHYSIO_ROOM      => Yii::t('app', 'Restores daily freshness (+0.5/player/day per level) and lowers training injury risk (−10% per level, up to −80%).'),
            self::TYPE_TRAINING_FIELDS  => Yii::t('app', 'Amplifies training quality. +2% training efficiency per level.'),
            self::TYPE_PERFORMANCE_LAB  => Yii::t('app', 'Advanced analysis for growth and tactics. +1.5% training efficiency + talent bonuses per level.'),
            self::TYPE_ACADEMY_SUPPORT  => Yii::t('app', 'Infrastructure for young player development. Increases talent progression speed by 5% per level.'),
            self::TYPE_MEDIA_ROOM       => Yii::t('app', 'Increases club prestige and visibility. +1% TV rights share per level (up to +10%).'),
            self::TYPE_PARKING          => Yii::t('app', 'Passive revenue: +€{amount}/week per level.', ['amount' => number_format(self::WEEKLY_REVENUE_PER_LEVEL[self::TYPE_PARKING], 0, ',', '.')]),
            self::TYPE_MUSEUM           => Yii::t('app', 'Passive revenue: +€{amount}/week per level.', ['amount' => number_format(self::WEEKLY_REVENUE_PER_LEVEL[self::TYPE_MUSEUM], 0, ',', '.')]),
            self::TYPE_SHOPPING_MALL    => Yii::t('app', 'Passive revenue: +€{amount}/week per level.', ['amount' => number_format(self::WEEKLY_REVENUE_PER_LEVEL[self::TYPE_SHOPPING_MALL], 0, ',', '.')]),
            self::TYPE_GATES,
            self::TYPE_ROOF_UPGRADE,
            self::TYPE_SCREEN_UPGRADE   => Yii::t('app', 'Improves matchday attendance. Small shared bonus per level (capped across gates, roof and screen).'),
            self::TYPE_HEATED_PITCH     => Yii::t('app', 'Halves the rain and cold penalties on your trained tactic in home matches. No effect while the structure is broken.'),
            default                     => '',
        };
    }

    // ── Effect calculation ────────────────────────────────────────────────────

    /**
     * Returns aggregated gameplay bonuses for a team from all its built infrastructure.
     *
     * Keys:
     *   staffMod            float  bonus added to the training staffMod multiplier
     *   freshBonus          float  added to each player's freshness recovery per day
     *   medicalRecoveryPct  float  proportional cut to remaining injury weeks (capped 0.90)
     *   injuryPreventionMod float  cut to training injury risk (capped 0.80)
     *   talentThresholdReduction int  legacy-compatible raw talent bonus points
     *   talentGrowthMod          float XP multiplier (capped at +70%)
     *   attendanceBonus          float added to the matchday attendance factor (capped 0.15)
     *   mediaRightsBonus         float added to the TV rights position multiplier (capped 0.10)
     *
     * SIP-0289 DEP-09: talentGrowthMod/injuryPreventionMod/medicalRecoveryPct caps and the
     * attendanceBonus/mediaRightsBonus fields were introduced so levels 6-10 (see COSTS above)
     * are not a no-op on types whose old cap already saturated at the pre-DEP-09 max level, or
     * that had no gameplay consumer at all. Proposed and reasoned in SIP-0289.
     */
    public static function getTeamBonuses(int $teamId): array
    {
        $rows = self::find()
            ->where(['team_id' => $teamId])
            ->andWhere(['>', 'level', 0])
            ->all();

        $staffMod = 0.0;
        $freshBonus = 0.0;
        $medicalRecoveryPct = 0.0;
        $injuryPreventionMod = 0.0;
        $talentThresholdReduction = 0;
        $attendanceBonus = 0.0;
        $mediaRightsBonus = 0.0;

        foreach ($rows as $row) {
            $level = (int) $row->level;
            // SIP-0164: a failed structure contributes only half its usual bonus until repaired.
            $factor = ((int) $row->failure_active) ? 0.5 : 1.0;
            switch ($row->type) {
                case self::TYPE_TRAINING_FIELDS:
                    $staffMod += $level * 0.02 * $factor;
                    break;
                case self::TYPE_PERFORMANCE_LAB:
                    $staffMod += $level * 0.015 * $factor;
                    $talentThresholdReduction += (int) round($level * 2 * $factor);
                    break;
                case self::TYPE_PHYSIO_ROOM:
                    $freshBonus += $level * 0.5 * $factor;
                    // SIP-0209 #4: the physio also lowers training injury risk.
                    $injuryPreventionMod += $level * 0.10 * $factor;
                    break;
                case self::TYPE_MEDICAL_CENTER:
                    // SIP-0289: percentage of remaining injury weeks, not a flat weekly
                    // count — a flat bonus saturated well before level 10 since injuries
                    // never exceed 4 weeks of severity.
                    $medicalRecoveryPct += $level * 0.10 * $factor;
                    break;
                case self::TYPE_ACADEMY_SUPPORT:
                    $talentThresholdReduction += (int) round($level * 5 * $factor);
                    break;
                case self::TYPE_GATES:
                case self::TYPE_ROOF_UPGRADE:
                case self::TYPE_SCREEN_UPGRADE:
                    // SIP-0289: shared attendance-factor pool, same cap rule as talentGrowthMod
                    // (exactly what all three reach maxed to level 10: 3 x 10 x 0.005 = 0.15).
                    $attendanceBonus += $level * 0.005 * $factor;
                    break;
                case self::TYPE_MEDIA_ROOM:
                    $mediaRightsBonus += $level * 0.01 * $factor;
                    break;
            }
        }

        // Each cap below is exactly what maxing every contributing building to level 10
        // would reach, except where a lower ceiling was explicitly decided (see SIP-0289):
        // injuryPreventionMod and medicalRecoveryPct deliberately always leave a residual.
        $injuryPreventionMod = min(0.80, $injuryPreventionMod);
        $medicalRecoveryPct  = min(0.90, $medicalRecoveryPct);
        $attendanceBonus     = min(0.15, $attendanceBonus);
        $mediaRightsBonus    = min(0.10, $mediaRightsBonus);

        $talentGrowthMod = 1.0 + min(0.70, max(0, $talentThresholdReduction) / 100.0);

        return compact(
            'staffMod',
            'freshBonus',
            'medicalRecoveryPct',
            'injuryPreventionMod',
            'talentThresholdReduction',
            'talentGrowthMod',
            'attendanceBonus',
            'mediaRightsBonus'
        );
    }

    // ── Construction timer ────────────────────────────────────────────────────

    public function isUnderConstruction(): bool
    {
        return $this->build_ends_at !== null && (int)$this->build_ends_at > time();
    }

    public function isConstructionComplete(): bool
    {
        return $this->build_ends_at !== null && (int)$this->build_ends_at <= time();
    }

    public function constructionProgressPct(): int
    {
        if ($this->build_started_at === null || $this->build_ends_at === null) {
            return 0;
        }
        $total   = (int)$this->build_ends_at - (int)$this->build_started_at;
        $elapsed = time() - (int)$this->build_started_at;
        if ($total <= 0) {
            return 100;
        }
        return min(100, max(0, (int)round($elapsed / $total * 100)));
    }

    public function constructionDaysLeft(): int
    {
        if (!$this->isUnderConstruction()) {
            return 0;
        }
        return max(0, (int)ceil(((int)$this->build_ends_at - time()) / 86400));
    }

    public function nextLevel(): int
    {
        return (int)$this->level + 1;
    }

    public function isAtMaxLevel(): bool
    {
        return (int)$this->level >= self::getMaxLevel((string)$this->type);
    }

    public function nextUpgradeCost(): int
    {
        if ($this->isAtMaxLevel()) {
            return 0;
        }
        return self::getCost((string)$this->type, $this->nextLevel());
    }

    public function nextUpgradeDays(): int
    {
        if ($this->isAtMaxLevel()) {
            return 0;
        }
        return self::getDays((string)$this->type, $this->nextLevel());
    }

    public static function demolitionRefundRate(): float
    {
        $raw = getenv('GM_INFRA_DEMOLITION_REFUND_RATE');
        $rate = is_numeric($raw) ? (float) $raw : 0.40;
        return max(0.0, min(1.0, $rate));
    }

    public function demolishedLevelValue(): int
    {
        $level = (int) $this->level;
        if ($level <= 0) {
            return 0;
        }
        return self::getCost((string) $this->type, $level);
    }

    public function demolitionRefund(): int
    {
        return (int) round($this->demolishedLevelValue() * self::demolitionRefundRate());
    }

    /** SIP-0318: pledged to a defaulted loan; only the sale is allowed. */
    public function isForeclosed(): bool
    {
        return BankLoanCollateral::isAssetForeclosed((int) $this->team_id, BankLoanCollateral::ASSET_INFRA, (int) $this->id);
    }

    public function isMortgaged(): bool
    {
        return BankLoanCollateral::isAssetMortgaged(
            (int) $this->team_id,
            BankLoanCollateral::ASSET_INFRA,
            (int) $this->id
        );
    }

    public function isDemolishing(): bool
    {
        return $this->demolition_ends_at !== null && (int) $this->demolition_ends_at > time();
    }

    public function isDemolitionComplete(): bool
    {
        return $this->demolition_ends_at !== null && (int) $this->demolition_ends_at <= time();
    }

    public function demolitionDaysLeft(): int
    {
        if (!$this->isDemolishing()) {
            return 0;
        }
        return max(0, (int) ceil(((int) $this->demolition_ends_at - time()) / 86400));
    }

    public function demolitionProgressPct(): int
    {
        if ($this->demolition_ends_at === null) {
            return 0;
        }
        $total   = (int) $this->demolition_ends_at - ((int) $this->demolition_ends_at - $this->demolitionDurationSeconds());
        $elapsed = time() - ((int) $this->demolition_ends_at - $this->demolitionDurationSeconds());
        if ($total <= 0) {
            return 100;
        }
        return min(100, max(0, (int) round($elapsed / $total * 100)));
    }

    public function demolitionDurationSeconds(): int
    {
        return $this->demolitionDays() * 86400;
    }

    public function demolitionDays(): int
    {
        $level = (int) $this->level;
        if ($level <= 0) {
            return 0;
        }
        $constructionDays = self::getDays((string) $this->type, $level);
        return max(1, (int) round($constructionDays * self::demolitionRefundRate()));
    }

    public function canDemolish(?string &$reason = null): bool
    {
        if ((int) $this->level <= 0) {
            $reason = Yii::t('app', 'Structure is already at level zero.');
            return false;
        }
        if ($this->isUnderConstruction()) {
            $reason = Yii::t('app', 'Structure under construction cannot be demolished.');
            return false;
        }
        if ($this->isDemolishing()) {
            $reason = Yii::t('app', 'Demolition already in progress.');
            return false;
        }
        if ($this->isMortgaged()) {
            $reason = Yii::t('app', 'Mortgaged structures cannot be demolished until the loan is repaid.');
            return false;
        }

        return true;
    }

    public function startDemolition(): bool
    {
        // DEP-06: lock the building so a concurrent repair/construction/demolition
        // start on the same row cannot race this instance's stale canDemolish() read.
        $building = self::getDb()->transaction(function (): ?self {
            $building = self::findBySql('SELECT * FROM {{%club_infrastructure}} WHERE id = :id FOR UPDATE', [':id' => $this->id])->one();
            if ($building === null) {
                return null;
            }
            $reason = null;
            if (!$building->canDemolish($reason)) {
                return null;
            }
            $days = $building->demolitionDays();
            $building->demolition_ends_at = time() + $days * 86400;
            if (!$building->save(false)) {
                throw new \RuntimeException('Unable to persist demolition start.');
            }
            return $building;
        });
        if ($building === null) {
            return false;
        }
        $this->setAttributes($building->attributes, false);
        $this->setOldAttributes($building->getOldAttributes());
        return true;
    }

    public function checkAndCompleteDemolition(): int|false
    {
        if (!$this->isDemolitionComplete()) {
            return false;
        }

        // DEP-06: lock team then building (same order as repair()/
        // checkAndCompleteConstruction()) so two concurrent completions of the
        // same demolition cannot both refund and both decrement the level.
        $result = self::getDb()->transaction(function (): ?array {
            $team = Team::findBySql('SELECT * FROM {{%team}} WHERE id = :id FOR UPDATE', [':id' => $this->team_id])->one();
            if ($team === null) {
                return null;
            }
            $building = self::findBySql('SELECT * FROM {{%club_infrastructure}} WHERE id = :id AND team_id = :team FOR UPDATE', [':id' => $this->id, ':team' => $team->id])->one();
            if ($building === null || !$building->isDemolitionComplete()) {
                return null;
            }

            $refund   = $building->demolitionRefund();
            $oldLevel = (int) $building->level;
            $building->level              = max(0, $oldLevel - 1);
            $building->demolition_ends_at = null;
            $building->build_next_cost    = self::getCost((string) $building->type, $building->nextLevel());
            if (!$building->save(false)) {
                throw new \RuntimeException('Unable to persist demolition completion.');
            }

            $team->budget = (int) $team->budget + $refund;
            if (!$team->save(false)) {
                throw new \RuntimeException('Unable to persist demolition refund.');
            }
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_INFRASTRUCTURE, $refund, sprintf('Demolizione %s: rimborso', self::getLabel((string) $building->type)));

            $building->populateRelation('team', $team);
            return ['building' => $building, 'refund' => $refund];
        });
        if ($result === null) {
            return false;
        }
        $this->setAttributes($result['building']->attributes, false);
        $this->setOldAttributes($result['building']->getOldAttributes());
        $this->populateRelation('team', $result['building']->team);
        return $result['refund'];
    }

    public function startConstruction(): bool
    {
        $building = self::getDb()->transaction(function (): ?self {
            // Always lock the wallet before its asset; use locking reads, not cached relations.
            $team = Team::findBySql('SELECT * FROM {{%team}} WHERE id = :id FOR UPDATE', [':id' => $this->team_id])->one();
            if ($team === null) {
                return null;
            }
            $building = self::findBySql('SELECT * FROM {{%club_infrastructure}} WHERE id = :id AND team_id = :team FOR UPDATE', [':id' => $this->id, ':team' => $team->id])->one();
            if ($building === null || $building->isAtMaxLevel() || $building->build_ends_at !== null || $building->demolition_ends_at !== null || $building->isForeclosed()) {
                return null;
            }
            $cost = $building->nextUpgradeCost();
            $days = $building->nextUpgradeDays();
            if ($cost <= 0 || $days <= 0 || (int) $team->budget < $cost) {
                return null;
            }
            if (!$team->consumeSeasonUpgrade(\app\components\SeasonHelper::currentSeason(), Team::upgradeGroupForType((string) $building->type))) {
                return null;
            }
            $team->budget -= $cost;
            if (!$team->save(false, ['budget', 'updated_at'])) {
                throw new \RuntimeException('Unable to persist infrastructure upgrade debit.');
            }
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_INFRASTRUCTURE, -$cost, Yii::t('app', 'Infrastructure upgrade: {name}, level {level}', ['name' => self::getLabel((string) $building->type), 'level' => $building->nextLevel()]));
            $building->build_started_at = time();
            $building->build_ends_at = $building->build_started_at + min($days * 86400, self::MAX_BUILD_SECONDS);
            $building->build_next_cost = self::getCost((string) $building->type, $building->nextLevel() + 1);
            if (!$building->save()) {
                throw new \RuntimeException('Unable to persist infrastructure construction.');
            }
            $building->populateRelation('team', $team);
            return $building;
        });
        if ($building === null) {
            return false;
        }
        $this->setAttributes($building->attributes, false);
        $this->setOldAttributes($building->getOldAttributes());
        $this->populateRelation('team', $building->team);
        return true;
    }

    public function checkAndCompleteConstruction(): bool
    {
        if (!$this->isConstructionComplete()) {
            return false;
        }
        $building = self::getDb()->transaction(function (): ?self {
            $team = Team::findBySql('SELECT * FROM {{%team}} WHERE id = :id FOR UPDATE', [':id' => $this->team_id])->one();
            if ($team === null) {
                return null;
            }
            $building = self::findBySql('SELECT * FROM {{%club_infrastructure}} WHERE id = :id AND team_id = :team FOR UPDATE', [':id' => $this->id, ':team' => $team->id])->one();
            if ($building === null || !$building->isConstructionComplete()) {
                return null;
            }
            $building->level++;
            $building->build_started_at = null;
            $building->build_ends_at = null;
            if (!$building->save()) {
                throw new \RuntimeException('Unable to persist infrastructure completion.');
            }
            return $building;
        });
        if ($building === null) {
            return false;
        }
        $this->setAttributes($building->attributes, false);
        $this->setOldAttributes($building->getOldAttributes());
        \app\components\WeeklyMissionService::incrementTeam((int) $this->team_id, 'infrastructure');
        return true;
    }

    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }

    // ── SIP-0164: Maintenance, condition decay and random failures ───────────

    /**
     * SIP-0289 DEP-11.A: weekly maintenance cost = invested capital * a per-type seasonal
     * rate, prorated to one week by real days (WAGE_PERIOD_DAYS / SeasonHelper::seasonDays())
     * rather than a cycle count — stays correct regardless of GM_SEASON_DAYS, with no risk of
     * assuming 12 or 13 maintenance installments per season (the SIP warns against both).
     */
    public function maintenanceCost(): int
    {
        if ($this->level <= 0) {
            return 0;
        }

        $costs        = self::COSTS[$this->type] ?? [];
        $invested     = array_sum(array_slice($costs, 0, (int) $this->level));
        $seasonalRate = self::MAINTENANCE_RATE_SEASONAL[$this->type] ?? 0.03;
        $weeklyRate   = $seasonalRate * (SeasonHelper::WAGE_PERIOD_DAYS / SeasonHelper::seasonDays());

        return (int) round($invested * $weeklyRate);
    }

    /** Human-readable label for transactions/news. */
    public function typeLabel(): string
    {
        return self::getLabel((string) $this->type);
    }

    /**
     * SIP-0164: charges the weekly maintenance cost (or accumulates decay if unpaid),
     * rolls a random failure, and persists the updated condition/failure state.
     */
    public function applyWeeklyMaintenance(Team $team): void
    {
        if ($this->level <= 0) {
            return;
        }

        // SIP-0174 #10: upkeep during a build is already covered by the
        // construction cost, so skip charge/decay/failure rolls while
        // under construction.
        if ($this->isUnderConstruction()) {
            return;
        }

        $cost = $this->maintenanceCost();

        if ($team->budget >= $cost) {
            $team->budget -= $cost;
            $team->save(false, ['budget']);
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_MAINTENANCE, -$cost, sprintf('Manutenzione %s', $this->typeLabel()));

            $this->maintenance_unpaid_weeks = 0;
            $this->condition = min(100, (int) $this->condition + (int) (getenv('GM_INFRA_CONDITION_RECOVERY_PAID') ?: 5));
        } else {
            $this->maintenance_unpaid_weeks++;
            $this->condition = max(0, (int) $this->condition - (int) (getenv('GM_INFRA_CONDITION_DECAY_UNPAID') ?: 15));
        }

        $this->maybeRollIncident();
        $this->maybeRollFailure();
        $this->last_maintenance_at = time();
        $this->save(false);
    }

    /**
     * SIP-0289 DEP-11.B: independent weekly risk of an extraordinary event (weather
     * damage, equipment failure, water infiltration), separate from maybeRollFailure()'s
     * neglect-only risk below — this one has a nonzero base chance even at good condition,
     * which the SIP calls out as a real gap in the existing neglect-only mechanic. Shares
     * the SAME failure_active flag as the mutex (never two concurrent incidents, never a
     * double bonus-halving): if this fires, failure_active is set here and the immediately
     * following maybeRollFailure() call becomes a no-op for this same tick.
     */
    private function maybeRollIncident(): void
    {
        if ($this->failure_active) {
            return;
        }
        $category = ClubInfrastructureIncident::categoryForType((string) $this->type);
        if ($category === null) {
            return;
        }

        $chance = min(0.05, 0.02 + max(0, 80 - (int) $this->condition) * 0.0003);
        if (mt_rand() / mt_getrandmax() >= $chance) {
            return;
        }

        // SIP-0289 DEP-11.B: severity rolled ONCE here and stored, not re-derived from a
        // live maintenanceCost() later (see migration comment) — cost/days for any repair
        // mode are ClubInfrastructureIncidentService::quoteRepair()'s job, from these two.
        $severity = 3 + (mt_rand() / mt_getrandmax()) * 5; // random(3, 8)
        $incident = new ClubInfrastructureIncident([
            'club_infrastructure_id' => (int) $this->id,
            'team_id'                => (int) $this->team_id,
            'category'               => $category,
            'status'                 => ClubInfrastructureIncident::STATUS_ACTIVE,
            'base_cost'              => (int) round($this->maintenanceCost() * $severity),
            'base_days'              => max(1, (int) round($severity)),
        ]);
        if ($incident->save(false)) {
            $this->failure_active = 1;
        }
    }

    /** Rolls a chance of random failure, increasing as condition drops below the threshold. */
    private function maybeRollFailure(): void
    {
        $threshold = (int) (getenv('GM_INFRA_FAILURE_CONDITION_THRESHOLD') ?: 50);

        if ($this->failure_active || $this->condition >= $threshold) {
            return;
        }

        $pointsBelow = $threshold - (int) $this->condition;
        $chance = $pointsBelow * (float) (getenv('GM_INFRA_FAILURE_CHANCE_PER_POINT') ?: 0.02);

        if (mt_rand() / mt_getrandmax() < $chance) {
            $this->failure_active = 1;
        }
    }

    /** Cost to repair an active failure: GM_INFRA_REPAIR_COST_RATE * maintenanceCost(). */
    public function repairCost(): int
    {
        $rate = (float) (getenv('GM_INFRA_REPAIR_COST_RATE') ?: 0.5);

        return (int) round($this->maintenanceCost() * $rate);
    }

    /**
     * SIP-0164: pays to fix an active failure, restoring condition to at least the
     * failure threshold and clearing failure_active.
     */
    public function repair(Team $team): bool
    {
        if ((int) $team->id !== (int) $this->team_id) {
            return false;
        }
        $building = self::getDb()->transaction(function () use ($team): ?self {
            $wallet = Team::findBySql('SELECT * FROM {{%team}} WHERE id = :id FOR UPDATE', [':id' => $team->id])->one();
            if ($wallet === null) {
                return null;
            }
            $building = self::findBySql('SELECT * FROM {{%club_infrastructure}} WHERE id = :id AND team_id = :team FOR UPDATE', [':id' => $this->id, ':team' => $wallet->id])->one();
            if ($building === null || !$building->failure_active || $building->isForeclosed()) {
                return null;
            }
            // SIP-0289 DEP-11.B: failure_active is now a shared mutex with
            // ClubInfrastructureIncident (weather/equipment/water events). If an incident
            // owns this flag, it must be repaired through ClubInfrastructureIncidentService
            // (category-appropriate cost/duration, manager-chosen mode) — not through this
            // flat 50%-of-maintenance neglect repair, which would otherwise be a much
            // cheaper unintended bypass of the new repair flow.
            if (ClubInfrastructureIncident::find()
                ->where(['club_infrastructure_id' => $building->id])
                ->andWhere(['in', 'status', [ClubInfrastructureIncident::STATUS_ACTIVE, ClubInfrastructureIncident::STATUS_REPAIRING]])
                ->exists()
            ) {
                return null;
            }
            $cost = $building->repairCost();
            if ($cost < 0 || (int) $wallet->budget < $cost) {
                return null;
            }
            $wallet->budget -= $cost;
            if (!$wallet->save(false, ['budget', 'updated_at'])) {
                throw new \RuntimeException('Unable to persist infrastructure repair debit.');
            }
            TeamTransaction::log((int) $wallet->id, TeamTransaction::CAT_MAINTENANCE, -$cost, Yii::t('app', 'Repair: {name}', ['name' => $building->typeLabel()]));
            $building->failure_active = 0;
            $building->condition = max((int) $building->condition, (int) (getenv('GM_INFRA_FAILURE_CONDITION_THRESHOLD') ?: 50));
            if (!$building->save(false, ['failure_active', 'condition', 'updated_at'])) {
                throw new \RuntimeException('Unable to persist infrastructure repair.');
            }
            $building->populateRelation('team', $wallet);
            return $building;
        });
        if ($building === null) {
            return false;
        }
        $this->setAttributes($building->attributes, false);
        $this->setOldAttributes($building->getOldAttributes());
        $team->setAttributes($building->team->attributes, false);
        $team->setOldAttributes($building->team->getOldAttributes());
        $this->populateRelation('team', $team);
        return true;
    }

    // ── Ensure all building slots exist for a team ────────────────────────────

    public static function ensureForTeam(int $teamId): void
    {
        $existing = self::find()
            ->select('type')
            ->where(['team_id' => $teamId])
            ->column();

        $now = time();
        foreach (self::ALL_TYPES as $type) {
            if (!in_array($type, $existing, true)) {
                $row = new self();
                $row->team_id       = $teamId;
                $row->type          = $type;
                $row->level         = 0;
                $row->build_next_cost = self::getCost($type, 1);
                $row->created_at    = $now;
                $row->updated_at    = $now;
                $row->save(false);
            }
        }
    }
}

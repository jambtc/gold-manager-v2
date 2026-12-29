<?php

declare(strict_types=1);

namespace app\models;

use Yii;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int      $id
 * @property int      $team_id
 * @property string   $name
 * @property string   $nationality
 * @property string   $role            head_coach|assistant_coach|goalkeeping_coach|fitness_coach|doctor|scout|match_analyst
 * @property int      $ability         1-100
 * @property int      $experience
 * @property int      $age
 * @property int      $motivation      1-100
 * @property int      $contract_ends
 * @property int      $contract_start
 * @property string|null $philosophy   offensivo|difensivo|bilanciato|contropiede|possesso
 * @property int      $salary
 * @property int      $termination_fee
 * @property int      $efficiency
 * @property string   $specialisation
 * @property string|null $playing_style
 *
 * @property string|null $trait
 * @property int $created_at
 * @property int $updated_at
 * @property Team|null $team
 */
class Staff extends ActiveRecord
{
    public const ROLE_HEAD_COACH        = 'head_coach';
    public const ROLE_ASSISTANT_COACH   = 'assistant_coach';
    public const ROLE_GOALKEEPING_COACH = 'goalkeeping_coach';
    public const ROLE_FITNESS_COACH     = 'fitness_coach';
    public const ROLE_DOCTOR            = 'doctor';
    public const ROLE_SCOUT             = 'scout';
    public const ROLE_MATCH_ANALYST     = 'match_analyst';
    public const ROLE_YOUTH_COACH       = 'youth_coach';

    public const STYLE_DEFENSIVE      = 'defensive';
    public const STYLE_BALANCED       = 'balanced';
    public const STYLE_OFFENSIVE      = 'offensive';
    public const STYLE_WING_PLAY      = 'wing_play';
    public const STYLE_TACTICAL       = 'tactical';
    public const STYLE_COUNTER_ATTACK = 'counter_attack';
    public const STYLE_PRESSING       = 'pressing_master';

    public const PLAYING_STYLES = [
        self::STYLE_DEFENSIVE, self::STYLE_BALANCED, self::STYLE_OFFENSIVE,
        self::STYLE_WING_PLAY, self::STYLE_TACTICAL,
        self::STYLE_COUNTER_ATTACK, self::STYLE_PRESSING,
    ];

    // ── SIP-0211 Part B: head-coach traits (one fixed per head coach) ──────────
    public const TRAIT_REST_DAY      = 'rest_day';       // active: rest day after a win
    public const TRAIT_MOTIVATOR     = 'motivator';      // active: pre-match morale boost
    public const TRAIT_FITNESS_GURU  = 'fitness_guru';   // passive: lower training injury risk
    public const TRAIT_DRESSING_ROOM = 'dressing_room';  // passive: slower bench morale decay
    public const TRAIT_TACTICIAN     = 'tactician';      // passive: faster tactic training

    public const COACH_TRAITS = [
        self::TRAIT_REST_DAY, self::TRAIT_MOTIVATOR, self::TRAIT_FITNESS_GURU,
        self::TRAIT_DRESSING_ROOM, self::TRAIT_TACTICIAN,
    ];

    /** Traits the manager activates on demand (the rest are passive/always-on). */
    public const ACTIVE_TRAITS = [self::TRAIT_REST_DAY, self::TRAIT_MOTIVATOR];

    public static function randomTrait(): string
    {
        return self::COACH_TRAITS[array_rand(self::COACH_TRAITS)];
    }

    public static function isActiveTrait(?string $trait): bool
    {
        return $trait !== null && in_array($trait, self::ACTIVE_TRAITS, true);
    }

    /**
     * @param string|null $language explicit target language; null follows the app language.
     *                              The analysis report is written in the MANAGER's language,
     *                              which is not always the one the request runs in.
     */
    public static function traitLabel(?string $trait, ?string $language = null): string
    {
        return match ($trait) {
            self::TRAIT_REST_DAY      => Yii::t('app', 'Rest Day', [], $language),
            self::TRAIT_MOTIVATOR     => Yii::t('app', 'Motivator', [], $language),
            self::TRAIT_FITNESS_GURU  => Yii::t('app', 'Fitness Guru', [], $language),
            self::TRAIT_DRESSING_ROOM => Yii::t('app', 'Dressing-room Leader', [], $language),
            self::TRAIT_TACTICIAN     => Yii::t('app', 'Tactician', [], $language),
            default                   => '',
        };
    }

    public static function traitDescription(?string $trait): string
    {
        return match ($trait) {
            self::TRAIT_REST_DAY      => Yii::t('app', 'After a win, grant the squad a rest day to recover freshness.'),
            self::TRAIT_MOTIVATOR     => Yii::t('app', 'Give the squad a temporary morale boost before an important match.'),
            self::TRAIT_FITNESS_GURU  => Yii::t('app', 'Reduces the risk of injuries during training.'),
            self::TRAIT_DRESSING_ROOM => Yii::t('app', 'Slows morale decay for players on the bench.'),
            self::TRAIT_TACTICIAN     => Yii::t('app', 'Speeds up tactical training.'),
            default                   => '',
        };
    }

    public static function randomPlayingStyle(): string
    {
        $weights = [
            self::STYLE_DEFENSIVE => 18, self::STYLE_BALANCED => 16,
            self::STYLE_OFFENSIVE => 18, self::STYLE_WING_PLAY => 14,
            self::STYLE_TACTICAL => 14, self::STYLE_COUNTER_ATTACK => 10,
            self::STYLE_PRESSING => 10,
        ];
        $roll = mt_rand(1, 100);
        $cum = 0;
        foreach ($weights as $style => $w) {
            $cum += $w;
            if ($roll <= $cum) {
                return $style;
            }
        }
        return self::STYLE_BALANCED;
    }

    /**
     * Canonical staff quality tier used by UI, reports and CPU decisions.
     */
    public static function efficiencyTier(int $efficiency): int
    {
        if ($efficiency <= 0) {
            return 0;
        }
        if ($efficiency < 35) {
            return 1;
        }
        if ($efficiency < 60) {
            return 2;
        }
        if ($efficiency < 80) {
            return 3;
        }
        return 4;
    }

    /**
     * Human name of a coach's playing style.
     *
     * It used to return raw English while its sibling traitLabel() translated: the badges
     * said "Counter Attack" to an Italian manager, and the analysis prompt was handed the
     * `counter_attack` CODE, which the model duly quoted back at him.
     *
     * @param string|null $language explicit target language; null follows the app language.
     */
    public static function styleLabel(string $style, ?string $language = null): string
    {
        return match ($style) {
            self::STYLE_DEFENSIVE      => Yii::t('app', 'Defensive', [], $language),
            self::STYLE_BALANCED       => Yii::t('app', 'Balanced', [], $language),
            self::STYLE_OFFENSIVE      => Yii::t('app', 'Offensive', [], $language),
            self::STYLE_WING_PLAY      => Yii::t('app', 'Wing Play', [], $language),
            self::STYLE_TACTICAL       => Yii::t('app', 'Tactical', [], $language),
            self::STYLE_COUNTER_ATTACK => Yii::t('app', 'Counter Attack', [], $language),
            self::STYLE_PRESSING       => Yii::t('app', 'Pressing Master', [], $language),
            default                    => $style,
        };
    }

    public static function styleIcon(string $style): string
    {
        return match ($style) {
            self::STYLE_DEFENSIVE      => '🛡️',
            self::STYLE_BALANCED       => '⚖️',
            self::STYLE_OFFENSIVE      => '⚔️',
            self::STYLE_WING_PLAY      => '🦅',
            self::STYLE_TACTICAL       => '🧠',
            self::STYLE_COUNTER_ATTACK => '⚡',
            self::STYLE_PRESSING       => '🔥',
            default                    => '⚙️',
        };
    }

    public static function styleColor(string $style): string
    {
        return match ($style) {
            self::STYLE_DEFENSIVE      => '#3b82f6',
            self::STYLE_BALANCED       => '#f59e0b',
            self::STYLE_OFFENSIVE      => '#ef4444',
            self::STYLE_WING_PLAY      => '#22c55e',
            self::STYLE_TACTICAL       => '#a855f7',
            self::STYLE_COUNTER_ATTACK => '#f97316',
            self::STYLE_PRESSING       => '#dc2626',
            default                    => '#6b7280',
        };
    }

    public static function tableName(): string
    {
        return '{{%staff}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['team_id', 'name', 'role'], 'required'],
            [['team_id', 'ability', 'experience', 'age', 'motivation', 'contract_ends', 'contract_start', 'salary', 'termination_fee', 'efficiency', 'expiry_notified_season'], 'integer'],
            [['name', 'philosophy'], 'string'],
            [['nationality'], 'string', 'max' => 3],
            [['role'], 'string', 'max' => 30],
            [['specialisation'], 'string', 'max' => 20],
            [['playing_style'], 'string', 'max' => 20],
            [['playing_style'], 'in', 'range' => self::PLAYING_STYLES, 'skipOnEmpty' => true],
            [['role'], 'in', 'range' => [
                self::ROLE_HEAD_COACH, self::ROLE_ASSISTANT_COACH,
                self::ROLE_GOALKEEPING_COACH, self::ROLE_FITNESS_COACH,
                self::ROLE_DOCTOR, self::ROLE_SCOUT,
                self::ROLE_MATCH_ANALYST, self::ROLE_YOUTH_COACH,
            ]],
        ];
    }

    public function attributeLabels(): array
    {
        return [
            'id'          => 'ID',
            'team_id'     => 'Team',
            'name'        => 'Name',
            'nationality' => 'Nationality',
            'role'        => 'Role',
            'ability'     => 'Ability',
            'experience'  => 'Experience',
            'age'         => 'Age',
            'motivation'  => 'Motivation',
            'contract_ends' => 'Contract Ends (Season)',
            'philosophy'  => 'Philosophy',
            'salary'      => 'Salary (€/season)',
            'efficiency'  => 'Efficiency',
            'specialisation' => 'Specialisation',
        ];
    }

    /**
     * Computes the coach efficiency bonus (ported from legacy 1vs1.php formula).
     * Returns a float factor applied to department totals.
     */
    public function getEfficiencyBonus(): float
    {
        return (0.9 * $this->ability * $this->motivation) / 100 + $this->experience / 8;
    }

    public function recomputeEfficiency(): int
    {
        $value = round((0.9 * $this->ability * $this->motivation / 100) + ($this->experience / 8), 1);
        $this->efficiency = (int) round($value);
        return $this->efficiency;
    }

    /**
     * SIP-0252: stipendio/stagione suggerito per rinnovare questo membro per N stagioni.
     * Riusa lo sconto multi-stagione di SIP-0091 (contratti più lunghi = meno per stagione).
     */
    public function renewalSalary(int $seasons): int
    {
        $seasons = max(1, min(3, $seasons));
        return (int) max(1000, round((int) $this->salary * self::durationSalaryMultiplier($seasons), -2));
    }

    /**
     * SIP-0252: true se il contratto scade alla fine della stagione corrente (o prima), quindi il
     * membro andrebbe perso al prossimo rollover se non rinnovato.
     */
    public function isExpiring(int $currentSeason): bool
    {
        return (int) $this->contract_ends <= $currentSeason;
    }

    /**
     * Returns the impact this staff member has on each department (for MatchEngine).
     * Keys: po, df, cn, at  Values: bonus points
     */
    public function getDepartmentBonus(): array
    {
        $eff = $this->getEfficiencyBonus();

        return match ($this->role) {
            self::ROLE_HEAD_COACH        => ['po' => 0,             'df' => $eff * 0.3, 'cn' => $eff * 0.3, 'at' => $eff * 0.3],
            self::ROLE_ASSISTANT_COACH   => ['po' => 0,             'df' => $eff / 30,  'cn' => $eff / 30,  'at' => $eff / 30],
            self::ROLE_GOALKEEPING_COACH => ['po' => $eff * 0.035,  'df' => 0,          'cn' => 0,          'at' => 0],
            self::ROLE_FITNESS_COACH     => ['po' => $eff * 0.01,   'df' => $eff * 0.01,'cn' => $eff * 0.01,'at' => $eff * 0.01],
            default                      => ['po' => 0,             'df' => 0,          'cn' => 0,          'at' => 0],
        };
    }

    /**
     * SIP-0091: Pro-rata termination fee based on remaining contract.
     * fee_due = base_fee × (seasons_left / original_length)
     *
     * Issue #115: same rule as player contracts (#112). Seasons left count the current one,
     * so the last season pays its share instead of being free; capped at the full fee.
     */
    public function currentTerminationFee(int $currentSeason): int
    {
        if ($this->termination_fee <= 0) {
            return 0;
        }
        $originalLength = max(1, $this->contract_ends - $this->contract_start + 1);
        $seasonsLeft    = min($originalLength, max(0, $this->contract_ends - $currentSeason + 1));
        return (int) round($this->termination_fee * ($seasonsLeft / $originalLength));
    }

    /**
     * SIP-0091: Salary discount multiplier for multi-season contracts.
     * 1 season = 1.00, 2 = 0.90, 3 = 0.82
     */
    public static function durationSalaryMultiplier(int $seasons): float
    {
        return match ($seasons) {
            2  => 0.90,
            3  => 0.82,
            default => 1.00,
        };
    }

    /**
     * SIP-0091: Calculate termination fee at signing.
     * factor = random in [0.25, 0.50]
     */
    public static function calcTerminationFee(int $salary, int $contractLength, float $factor): int
    {
        return (int) max(5000, round($salary * $contractLength * $factor, -3));
    }

    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }
}

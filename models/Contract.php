<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int    $id
 * @property int    $player_id
 * @property int    $team_id
 * @property int    $salary         € per season
 * @property int|null $release_clause
 * @property int    $termination_fee
 * @property int    $season_start
 * @property int    $season_end
 * @property string $status         active|expired|terminated|transferred
 *
 * @property Player|null $player
 * @property Team|null   $team
 */
class Contract extends ActiveRecord
{
    public const STATUS_ACTIVE      = 'active';
    public const STATUS_EXPIRED     = 'expired';
    public const STATUS_TERMINATED  = 'terminated';
    public const STATUS_TRANSFERRED = 'transferred';
    public const STATUS_ON_LOAN     = 'on_loan'; // parent club contract suspended during loan

    public static function tableName(): string
    {
        return '{{%contract}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['player_id', 'team_id', 'season_start', 'season_end'], 'required'],
            [['player_id', 'team_id', 'salary', 'release_clause', 'termination_fee', 'season_start', 'season_end'], 'integer'],
            [['status'], 'string', 'max' => 20],
            [['status'], 'in', 'range' => [
                self::STATUS_ACTIVE, self::STATUS_EXPIRED,
                self::STATUS_TERMINATED, self::STATUS_TRANSFERRED, self::STATUS_ON_LOAN,
            ]],
            [['player_id'], 'exist', 'targetClass' => Player::class, 'targetAttribute' => ['player_id' => 'id']],
            [['team_id'],   'exist', 'targetClass' => Team::class,   'targetAttribute' => ['team_id'   => 'id']],
        ];
    }

    public function attributeLabels(): array
    {
        return [
            'id'             => 'ID',
            'player_id'      => 'Player',
            'team_id'        => 'Team',
            'salary'         => 'Salary (€/season)',
            'release_clause' => 'Release Clause (€)',
            'season_start'   => 'Season Start',
            'season_end'     => 'Season End',
            'status'         => 'Status',
        ];
    }

    /**
     * SIP-0091: Pro-rata termination fee due today.
     *
     * Issue #112: season_end is the contract's last season, so both the length and the
     * seasons left count the current one. The ratio never exceeds 1 (a renewal signed
     * before it starts costs the full fee, not more), the last season pays its share,
     * and the fee is 0 only once the contract has ended.
     */
    public function currentTerminationFee(int $currentSeason): int
    {
        if ($this->termination_fee <= 0) {
            return 0;
        }
        $originalLength = max(1, $this->season_end - $this->season_start + 1);
        $remaining = min($originalLength, max(0, $this->season_end - $currentSeason + 1));
        return (int) round($this->termination_fee * ($remaining / $originalLength));
    }

    /**
     * SIP-0091: Salary discount multiplier for multi-season contracts.
     * 1=1.00, 2=0.92, 3=0.85, 4=0.80, 5=0.75
     */
    public static function durationSalaryMultiplier(int $seasons): float
    {
        return match ($seasons) {
            2 => 0.92,
            3 => 0.85,
            4 => 0.80,
            5 => 0.75,
            default => 1.00,
        };
    }

    /**
     * SIP-0091: Calculate termination fee at signing.
     */
    public static function calcTerminationFee(int $salary, int $durationSeasons, float $factor): int
    {
        return (int) max(5000, round($salary * $durationSeasons * $factor, -3));
    }

    /**
     * Minimum salary a player will accept, considering morale and any pending wage demand.
     *
     * Morale tiers (floor on market salary):
     *   morale < 25  → 90% (very unhappy, holds firm)
     *   morale 25-49 → 85% (unhappy)
     *   morale 50+   → 80% (normal)
     * Prolonged unhappiness: morale_low_weeks >= 3 adds +5% on top.
     * WageDemand: active pending demand is treated as a hard floor —
     *   the player has already declared their price.
     *
     * Returns [minSalary, reason] where reason is one of:
     *   'base' | 'morale_unhappy' | 'morale_very_unhappy' | 'morale_chronic' | 'wage_demand'
     *
     * @param Player           $player
     * @param int              $marketSalary   skill*500 + exp*100
     * @param int|null         $wageDemandSalary  demanded_salary from active WageDemand, null if none
     * @return array{0:int,1:string}
     */
    public static function calcMinAccepted(Player $player, int $marketSalary, ?int $wageDemandSalary): array
    {
        $morale = (int) $player->morale;
        $lowWeeks = (int) $player->morale_low_weeks;

        if ($morale < 25) {
            $floorPct = 0.90;
            $reason   = 'morale_very_unhappy';
        } elseif ($morale < 50) {
            $floorPct = 0.85;
            $reason   = 'morale_unhappy';
        } else {
            $floorPct = 0.80;
            $reason   = 'base';
        }

        if ($lowWeeks >= 3) {
            $floorPct = min(1.0, $floorPct + 0.05);
            $reason   = 'morale_chronic';
        }

        $minFromMorale = (int) floor($marketSalary * $floorPct);

        if ($wageDemandSalary !== null && $wageDemandSalary > $minFromMorale) {
            return [$wageDemandSalary, 'wage_demand'];
        }

        return [$minFromMorale, $reason];
    }

    /** Market salary per season: skill x 500 + experience x 100. Single source for pages and checks. */
    public static function marketSalary(Player $player): int
    {
        return (int) ($player->general_skill * 500 + $player->experience * 100);
    }

    /**
     * Issue #78 (Sergio, option 2): a renewal can at most multiply the previous salary by
     * this factor (GM_RENEWAL_MAX_RAISE_FACTOR, default 2). Contracts far below market reach
     * it over a few renewals instead of in one jump.
     */
    public static function maxRaiseFactor(): float
    {
        $factor = (float) (getenv('GM_RENEWAL_MAX_RAISE_FACTOR') ?: 2.0);

        return max(1.0, $factor);
    }

    /**
     * Salary of the player's most recent contract with this team (any status), or null.
     * Used as the base of the raise cap when a contract has already expired.
     */
    public static function lastSalaryFor(int $playerId, int $teamId): ?int
    {
        $salary = self::find()
            ->select('salary')
            ->where(['player_id' => $playerId, 'team_id' => $teamId])
            ->orderBy(['season_end' => SORT_DESC, 'id' => SORT_DESC])
            ->scalar();

        return $salary === false || $salary === null ? null : (int) $salary;
    }

    /**
     * Renewal terms shown on the pages and enforced on submit: the same numbers everywhere.
     * Minimum = calcMinAccepted() (morale floor or wage demand), capped at
     * previous salary x maxRaiseFactor() when there is a previous salary (reason 'raise_cap').
     * Suggested = market x 2-season multiplier, kept between minimum and cap.
     *
     * @return array{market:int, min:int, reason:string, cap:?int, suggested:int}
     */
    public static function renewalTerms(Player $player, ?int $previousSalary, ?int $wageDemandSalary): array
    {
        $market = self::marketSalary($player);
        [$min, $reason] = self::calcMinAccepted($player, $market, $wageDemandSalary);

        $cap = null;
        if ($previousSalary !== null && $previousSalary > 0) {
            $cap = (int) floor($previousSalary * self::maxRaiseFactor());
            if ($min > $cap) {
                $min = $cap;
                $reason = 'raise_cap';
            }
        }

        $suggested = (int) round(($market * self::durationSalaryMultiplier(2)) / 100) * 100;
        if ($cap !== null) {
            $suggested = min($suggested, $cap);
        }
        $suggested = max($suggested, $min);

        return ['market' => $market, 'min' => $min, 'reason' => $reason, 'cap' => $cap, 'suggested' => $suggested];
    }

    /** Salary inputs move in steps of this many euro. */
    public const SALARY_INPUT_STEP = 100;

    /**
     * Issue #78: attributes for the salary field built from renewalTerms(). Minimum and value
     * are multiples of the step, so the prefilled field is valid when the page opens (an
     * arbitrary minimum with step 500 made the browser flag it as invalid).
     *
     * @param array{min:int, suggested:int} $terms
     * @return array{min:int, value:int, step:int}
     */
    public static function salaryInput(array $terms): array
    {
        $step = self::SALARY_INPUT_STEP;
        $min = (int) (ceil($terms['min'] / $step) * $step);
        $value = max($min, (int) (round($terms['suggested'] / $step) * $step));

        return ['min' => $min, 'value' => $value, 'step' => $step];
    }

    /** The raise-cap factor for display: "2", "1,5". */
    public static function maxRaiseFactorLabel(): string
    {
        return rtrim(rtrim(number_format(self::maxRaiseFactor(), 2, ',', ''), '0'), ',');
    }

    /** Is this contract currently binding? */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Issue #108: last season of a contract that lasts exactly $seasons seasons from
     * $startSeason, both counted (season_end is inclusive, as in the squad seeder).
     */
    public static function endSeasonFor(int $startSeason, int $seasons): int
    {
        return $startSeason + max(1, $seasons) - 1;
    }

    /** Seasons remaining on this contract. */
    public function seasonsRemaining(int $currentSeason): int
    {
        return max(0, $this->season_end - $currentSeason);
    }

    public function getPlayer()
    {
        return $this->hasOne(Player::class, ['id' => 'player_id']);
    }
    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }
}

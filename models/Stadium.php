<?php

declare(strict_types=1);

namespace app\models;

use Yii;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;
use app\models\TeamTransaction;

/**
 * @property int    $id
 * @property int    $team_id
 * @property string $name
 * @property int    $capacity
 * @property int    $level
 * @property int    $upgrade_cost   € to reach next level
 * @property int    $ticket_price           € per spectator, competitive matches
 * @property int    $friendly_ticket_price  € per spectator, friendlies
 * @property int    $season_revenue running total this season
 *
 * SIP-0121: construction timer fields
 * @property int|null $construction_started_at  unix timestamp when works began
 * @property int|null $construction_ends_at     unix timestamp when works complete
 * @property int      $construction_capacity_delta   capacity to add on completion
 * @property int      $construction_level_delta      level to add on completion
 * @property int      $construction_next_upgrade_cost upgrade_cost to set on completion
 *
 * SIP-0293: expansion size choice for the next upgrade step
 * @property int|null $pending_expansion_size  5,000 (default/null) or 10,000 seats
 * @property int|null $pending_expansion_cost  discounted price locked in for 10,000, null otherwise
 *
 * SIP-0163: paid stadium rename
 * @property int|null $name_changed_at unix timestamp of the last paid rename
 *
 * SIP-0164: maintenance, condition decay and random failures
 * @property int      $condition                 0-100, degrades when maintenance is unpaid
 * @property int      $maintenance_unpaid_weeks  consecutive weeks the maintenance went unpaid
 * @property int      $failure_active            1 if a random failure is currently active
 * @property int|null $last_maintenance_at       unix timestamp of the last maintenance tick
 *
 * @property Team|null $team
 */
class Stadium extends ActiveRecord
{
    /** Capacity added per upgrade level */
    public const CAPACITY_PER_LEVEL = 5000;

    /** Factor by which upgrade cost grows each level */
    public const UPGRADE_COST_FACTOR = 1.4;

    /** Days of construction per current level (min 3) */
    public const DAYS_PER_LEVEL = 3;

    /** SIP-0210 #1: hard cap on any construction/upgrade duration (24 hours). */
    public const MAX_BUILD_SECONDS = 86400;

    /** SIP-0293: the two selectable expansion sizes for the next upgrade step. */
    public const EXPANSION_SIZE_STANDARD = 5000;
    public const EXPANSION_SIZE_LARGE = 10000;

    /** SIP-0293: max random discount off double price when picking the large expansion. */
    public const EXPANSION_LARGE_MAX_DISCOUNT_PCT = 30;

    public static function tableName(): string
    {
        return '{{%stadium}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['team_id', 'name'], 'required'],
            [['team_id', 'capacity', 'level', 'upgrade_cost', 'ticket_price', 'friendly_ticket_price', 'season_revenue'], 'integer'],
            [['construction_started_at', 'construction_ends_at', 'construction_capacity_delta', 'construction_level_delta', 'construction_next_upgrade_cost', 'name_changed_at'], 'integer'],
            [['pending_expansion_size', 'pending_expansion_cost'], 'integer'],
            [['condition', 'maintenance_unpaid_weeks', 'failure_active', 'last_maintenance_at'], 'integer'],
            [['name'], 'string', 'max' => 255],
        ];
    }

    public function attributeLabels(): array
    {
        return [
            'id'             => 'ID',
            'team_id'        => 'Team',
            'name'           => 'Stadium Name',
            'capacity'       => 'Capacity',
            'level'          => 'Level',
            'upgrade_cost'   => 'Upgrade Cost (€)',
            'ticket_price'   => 'Ticket Price (€)',
            'season_revenue' => 'Season Revenue (€)',
        ];
    }

    /**
     * SIP-0289 DEP-10: built capacity minus seats currently unusable to a
     * post-match damage incident (active or under repair). Revenue/attendance
     * calculations use this instead of the raw built capacity; maintenanceCost()
     * deliberately does not — damage reduces income, not the upkeep obligation
     * for the structure that is still physically there.
     */
    public function operativeCapacity(): int
    {
        return max(0, (int) $this->capacity - \app\models\StadiumDamageIncident::activeDamagedSeats((int) $this->team_id));
    }

    /**
     * Revenue multiplier applied on top of capacity x attendance x ticket price:
     * 1.0 normally, reduced by GM_STADIUM_FAILURE_REVENUE_PENALTY while a failure is active.
     * Issue #77: shared by calculateMatchRevenue() and the ticket-price preview (stadium.js),
     * so both quote the same estimate.
     */
    public function revenueMultiplier(): float
    {
        if (!$this->failure_active) {
            return 1.0;
        }

        $penalty = (float) (getenv('GM_STADIUM_FAILURE_REVENUE_PENALTY') ?: 0.25);

        return 1 - $penalty;
    }

    /**
     * Calculates match-day revenue based on:
     * - current operative capacity (built capacity minus active seat damage)
     * - ticket price
     * - attendance factor (0.0-1.0, driven by team form / competition importance)
     */
    public function calculateMatchRevenue(float $attendanceFactor = 0.7): int
    {
        $attendanceFactor = max(0.0, min(1.0, $attendanceFactor));
        $revenue = (int)($this->operativeCapacity() * $attendanceFactor * $this->ticket_price);

        return (int) round($revenue * $this->revenueMultiplier());
    }

    // ── SIP-0121: Construction timer ─────────────────────────────────────────

    /** Seconds the current upgrade takes based on level at time of start (capped 24h). */
    public function constructionDuration(): int
    {
        // SIP-0210 #1: never exceed 24 hours regardless of level.
        return min(self::MAX_BUILD_SECONDS, max(3, $this->level) * self::DAYS_PER_LEVEL * 86400);
    }

    /** True while the countdown is running (not yet complete). */
    /** SIP-0318: pledged to a defaulted loan; only the sale is allowed. */
    public function isForeclosed(): bool
    {
        return BankLoanCollateral::isAssetForeclosed((int) $this->team_id, BankLoanCollateral::ASSET_STADIUM, (int) $this->id);
    }

    public function isUnderConstruction(): bool
    {
        return $this->construction_ends_at !== null && (int)$this->construction_ends_at > time();
    }

    /** True if construction time has elapsed but fields haven't been applied yet. */
    public function isConstructionComplete(): bool
    {
        return $this->construction_ends_at !== null && (int)$this->construction_ends_at <= time();
    }

    /** Progress percentage 0–100 while under construction. */
    public function constructionProgressPct(): int
    {
        if ($this->construction_started_at === null || $this->construction_ends_at === null) {
            return 0;
        }
        $total   = (int)$this->construction_ends_at - (int)$this->construction_started_at;
        $elapsed = time() - (int)$this->construction_started_at;
        if ($total <= 0) {
            return 100;
        }
        return min(100, max(0, (int)round($elapsed / $total * 100)));
    }

    /** Days remaining until construction completes (ceil). */
    public function constructionDaysLeft(): int
    {
        if (!$this->isUnderConstruction()) {
            return 0;
        }
        return max(0, (int)ceil(((int)$this->construction_ends_at - time()) / 86400));
    }

    /**
     * SIP-0293: capacity the next upgrade step adds — 5,000 by default, or
     * 10,000 if the manager has chosen (and not reverted) the large expansion.
     */
    public function pendingCapacityDelta(): int
    {
        return $this->pending_expansion_size === self::EXPANSION_SIZE_LARGE
            ? self::EXPANSION_SIZE_LARGE
            : self::CAPACITY_PER_LEVEL;
    }

    /**
     * SIP-0293: price of the next upgrade step given the current size choice —
     * upgrade_cost for the standard 5,000, or the discounted price already
     * locked in for 10,000.
     */
    public function pendingUpgradeCost(): int
    {
        if ($this->pending_expansion_size === self::EXPANSION_SIZE_LARGE && (int) $this->pending_expansion_cost > 0) {
            return (int) $this->pending_expansion_cost;
        }
        return (int) $this->upgrade_cost;
    }

    /**
     * SIP-0293: record the manager's expansion-size choice for the next
     * upgrade step. Picking 10,000 rolls a 0-30% discount off double the
     * standard price ONCE and locks it until construction starts or the
     * manager switches back to 5,000 (which clears the choice — no discount
     * applies to the standard step). Re-selecting the same size already
     * chosen is a no-op (does not re-roll the discount).
     */
    public function chooseExpansionSize(int $size): bool
    {
        if ($this->isUnderConstruction() || !in_array($size, [self::EXPANSION_SIZE_STANDARD, self::EXPANSION_SIZE_LARGE], true)) {
            return false;
        }
        if ($size === self::EXPANSION_SIZE_STANDARD) {
            if ($this->pending_expansion_size === null) {
                return true;
            }
            $this->pending_expansion_size = null;
            $this->pending_expansion_cost = null;
            return $this->save(false, ['pending_expansion_size', 'pending_expansion_cost', 'updated_at']);
        }
        if ($this->pending_expansion_size === self::EXPANSION_SIZE_LARGE && (int) $this->pending_expansion_cost > 0) {
            return true;
        }
        $discountPct = random_int(0, self::EXPANSION_LARGE_MAX_DISCOUNT_PCT);
        $fullPrice = (int) $this->upgrade_cost * 2;
        $this->pending_expansion_size = self::EXPANSION_SIZE_LARGE;
        $this->pending_expansion_cost = (int) round($fullPrice * (1 - $discountPct / 100));
        return $this->save(false, ['pending_expansion_size', 'pending_expansion_cost', 'updated_at']);
    }

    /**
     * SIP-0121: start timed construction instead of instant upgrade.
     * Deducts cost, records start/end timestamps. Capacity grows only on completion.
     */
    public function startConstruction(): bool
    {
        $stadium = self::getDb()->transaction(function (): ?self {
            $team = Team::findBySql('SELECT * FROM {{%team}} WHERE id = :id FOR UPDATE', [':id' => $this->team_id])->one();
            if ($team === null) {
                return null;
            }
            $stadium = self::findBySql('SELECT * FROM {{%stadium}} WHERE id = :id AND team_id = :team FOR UPDATE', [':id' => $this->id, ':team' => $team->id])->one();
            $cost = $stadium !== null ? $stadium->pendingUpgradeCost() : 0;
            if ($stadium === null || $stadium->construction_ends_at !== null || $cost <= 0 || (int) $team->budget < $cost || $stadium->isForeclosed()) {
                return null;
            }
            if (!$team->consumeSeasonUpgrade(\app\components\SeasonHelper::currentSeason(), Team::UPGRADE_GROUP_STADIUM)) {
                return null;
            }
            $team->budget -= $cost;
            if (!$team->save(false, ['budget', 'updated_at'])) {
                throw new \RuntimeException('Unable to persist stadium upgrade debit.');
            }
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_STADIUM_UPGRADE, -$cost, Yii::t('app', 'Stadium construction started: level {level}', ['level' => $stadium->level + 1]));
            $stadium->construction_started_at = time();
            $stadium->construction_ends_at = $stadium->construction_started_at + $stadium->constructionDuration();
            $stadium->construction_capacity_delta = $stadium->pendingCapacityDelta();
            $stadium->construction_level_delta = 1;
            $stadium->construction_next_upgrade_cost = (int) ($stadium->upgrade_cost * self::UPGRADE_COST_FACTOR);
            // SIP-0293: the size choice is consumed once construction starts.
            $stadium->pending_expansion_size = null;
            $stadium->pending_expansion_cost = null;
            if (!$stadium->save()) {
                throw new \RuntimeException('Unable to persist stadium construction.');
            }
            $stadium->populateRelation('team', $team);
            return $stadium;
        });
        if ($stadium === null) {
            return false;
        }
        $this->setAttributes($stadium->attributes, false);
        $this->setOldAttributes($stadium->getOldAttributes());
        $this->populateRelation('team', $stadium->team);
        return true;
    }

    /**
     * If construction is complete, apply the results and clear the timer.
     * Returns true if something was applied.
     */
    public function checkAndCompleteConstruction(): bool
    {
        if (!$this->isConstructionComplete()) {
            return false;
        }
        $stadium = self::getDb()->transaction(function (): ?self {
            $team = Team::findBySql('SELECT * FROM {{%team}} WHERE id = :id FOR UPDATE', [':id' => $this->team_id])->one();
            if ($team === null) {
                return null;
            }
            $stadium = self::findBySql('SELECT * FROM {{%stadium}} WHERE id = :id AND team_id = :team FOR UPDATE', [':id' => $this->id, ':team' => $team->id])->one();
            if ($stadium === null || !$stadium->isConstructionComplete()) {
                return null;
            }
            $stadium->capacity += (int) $stadium->construction_capacity_delta;
            $stadium->level += (int) $stadium->construction_level_delta;
            $stadium->upgrade_cost = (int) $stadium->construction_next_upgrade_cost;
            $stadium->construction_started_at = null;
            $stadium->construction_ends_at = null;
            $stadium->construction_capacity_delta = 0;
            $stadium->construction_level_delta = 0;
            $stadium->construction_next_upgrade_cost = 0;
            if (!$stadium->save()) {
                throw new \RuntimeException('Unable to persist stadium completion.');
            }
            return $stadium;
        });
        if ($stadium === null) {
            return false;
        }
        $this->setAttributes($stadium->attributes, false);
        $this->setOldAttributes($stadium->getOldAttributes());
        \app\components\WeeklyMissionService::incrementTeam((int) $this->team_id, 'infrastructure');
        return true;
    }

    // ── SIP-0163: Paid stadium rename ─────────────────────────────────────────

    public function renameCost(): int
    {
        return (int) (getenv('GM_STADIUM_RENAME_COST') ?: 50000);
    }

    public function renameCooldownDays(): int
    {
        return (int) (getenv('GM_STADIUM_RENAME_COOLDOWN_DAYS') ?: 30);
    }

    /** True if the cooldown since the last paid rename has elapsed (or never renamed). */
    public function canRename(): bool
    {
        if ($this->name_changed_at === null) {
            return true;
        }
        return time() >= ((int) $this->name_changed_at + $this->renameCooldownDays() * 86400);
    }

    /** Days remaining before the next rename is allowed (0 if allowed now). */
    public function renameCooldownRemainingDays(): int
    {
        if ($this->canRename()) {
            return 0;
        }
        $availableAt = (int) $this->name_changed_at + $this->renameCooldownDays() * 86400;
        return max(0, (int) ceil(($availableAt - time()) / 86400));
    }

    /**
     * SIP-0163: rename the stadium for a fee, subject to a cooldown.
     * Deducts renameCost() from the team budget and records the change timestamp.
     */
    public function rename(string $newName, Team $team): bool
    {
        // DEP-06: lock team then stadium (same order as startConstruction()/
        // repair()) so two concurrent renames cannot both pass the stale
        // cooldown/budget check and both deduct the fee.
        if ((int) $team->id !== (int) $this->team_id) {
            return false;
        }
        $stadium = self::getDb()->transaction(function () use ($newName): ?self {
            $wallet = Team::findBySql('SELECT * FROM {{%team}} WHERE id = :id FOR UPDATE', [':id' => $this->team_id])->one();
            if ($wallet === null) {
                return null;
            }
            $stadium = self::findBySql('SELECT * FROM {{%stadium}} WHERE id = :id AND team_id = :team FOR UPDATE', [':id' => $this->id, ':team' => $wallet->id])->one();
            if ($stadium === null || !$stadium->canRename() || (int) $wallet->budget < $stadium->renameCost()) {
                return null;
            }

            $cost = $stadium->renameCost();
            $wallet->budget -= $cost;
            if (!$wallet->save(false, ['budget', 'updated_at'])) {
                throw new \RuntimeException('Unable to persist stadium rename debit.');
            }
            TeamTransaction::log((int) $wallet->id, TeamTransaction::CAT_STADIUM_RENAME, -$cost, sprintf('Stadio rinominato in "%s"', $newName));

            $stadium->name            = $newName;
            $stadium->name_changed_at = time();
            if (!$stadium->save()) {
                throw new \RuntimeException('Unable to persist stadium rename.');
            }
            $stadium->populateRelation('team', $wallet);
            return $stadium;
        });
        if ($stadium === null) {
            return false;
        }
        $this->setAttributes($stadium->attributes, false);
        $this->setOldAttributes($stadium->getOldAttributes());
        $team->setAttributes($stadium->team->attributes, false);
        $team->setOldAttributes($stadium->team->getOldAttributes());
        $this->populateRelation('team', $team);
        return true;
    }

    // ── SIP-0164: Maintenance, condition decay and random failures ───────────

    /** Weekly maintenance cost: capacity * GM_STADIUM_MAINTENANCE_PER_SEAT. */
    public function maintenanceCost(): int
    {
        $perSeat = (float) (getenv('GM_STADIUM_MAINTENANCE_PER_SEAT') ?: 2);

        return (int) round($this->capacity * $perSeat);
    }

    /** Human-readable label for transactions/news (the stadium's own name). */
    public function typeLabel(): string
    {
        return $this->name;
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
            $this->condition = $this->conditionAfterPaidMaintenance();
        } else {
            $this->maintenance_unpaid_weeks++;
            $this->condition = max(0, (int) $this->condition - (int) (getenv('GM_INFRA_CONDITION_DECAY_UNPAID') ?: 15));
        }

        $this->maybeRollFailure();
        $this->last_maintenance_at = time();
        $this->save(false);
    }

    /** Condition below which random failures can occur; also the level a repair restores. */
    public static function failureConditionThreshold(): int
    {
        return (int) (getenv('GM_INFRA_FAILURE_CONDITION_THRESHOLD') ?: 50);
    }

    /**
     * Condition after a paid maintenance week. Issue #77 (Sergio, option 3): while a
     * failure is active the condition does not climb above the failure threshold; only
     * the paid repair clears the failure and lets it recover further.
     */
    public function conditionAfterPaidMaintenance(): int
    {
        $next = min(100, (int) $this->condition + (int) (getenv('GM_INFRA_CONDITION_RECOVERY_PAID') ?: 5));

        return $this->failure_active ? min($next, self::failureConditionThreshold()) : $next;
    }

    /** Rolls a chance of random failure, increasing as condition drops below the threshold. */
    private function maybeRollFailure(): void
    {
        $threshold = self::failureConditionThreshold();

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
        $stadium = self::getDb()->transaction(function () use ($team): ?self {
            $wallet = Team::findBySql('SELECT * FROM {{%team}} WHERE id = :id FOR UPDATE', [':id' => $team->id])->one();
            if ($wallet === null) {
                return null;
            }
            $stadium = self::findBySql('SELECT * FROM {{%stadium}} WHERE id = :id AND team_id = :team FOR UPDATE', [':id' => $this->id, ':team' => $wallet->id])->one();
            if ($stadium === null || !$stadium->failure_active || $stadium->isForeclosed()) {
                return null;
            }
            $cost = $stadium->repairCost();
            if ($cost < 0 || (int) $wallet->budget < $cost) {
                return null;
            }
            $wallet->budget -= $cost;
            if (!$wallet->save(false, ['budget', 'updated_at'])) {
                throw new \RuntimeException('Unable to persist stadium repair debit.');
            }
            TeamTransaction::log((int) $wallet->id, TeamTransaction::CAT_MAINTENANCE, -$cost, Yii::t('app', 'Repair: {name}', ['name' => $stadium->typeLabel()]));
            $stadium->failure_active = 0;
            $stadium->condition = max((int) $stadium->condition, self::failureConditionThreshold());
            if (!$stadium->save(false, ['failure_active', 'condition', 'updated_at'])) {
                throw new \RuntimeException('Unable to persist stadium repair.');
            }
            $stadium->populateRelation('team', $wallet);
            return $stadium;
        });
        if ($stadium === null) {
            return false;
        }
        $this->setAttributes($stadium->attributes, false);
        $this->setOldAttributes($stadium->getOldAttributes());
        $team->setAttributes($stadium->team->attributes, false);
        $team->setOldAttributes($stadium->team->getOldAttributes());
        $this->populateRelation('team', $team);
        return true;
    }

    // ── Legacy instant upgrade (kept for admin/seeder use) ───────────────────

    /**
     * Attempt to upgrade the stadium instantly. Deducts upgrade_cost from team budget.
     * Returns true on success, false if budget is insufficient.
     */
    public function upgrade(): bool
    {
        $team = $this->team;
        if (!$team || $team->budget < $this->upgrade_cost) {
            return false;
        }

        $team->budget -= $this->upgrade_cost;
        $team->save();
        TeamTransaction::log((int) $team->id, TeamTransaction::CAT_STADIUM_UPGRADE, -$this->upgrade_cost, sprintf('Ampliamento stadio a livello %d', $this->level + 1));

        $this->level        += 1;
        $this->capacity     += self::CAPACITY_PER_LEVEL;
        $this->upgrade_cost  = (int)($this->upgrade_cost * self::UPGRADE_COST_FACTOR);
        $this->save();

        return true;
    }

    /**
     * Credit match-day revenue to the team and accumulate season total.
     */
    public function creditMatchRevenue(float $attendanceFactor = 0.7): int
    {
        $revenue = $this->calculateMatchRevenue($attendanceFactor);

        $team = $this->team;
        if ($team) {
            $team->budget         += $revenue;
            $this->season_revenue += $revenue;
            $team->save();
            $this->save();
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_MATCH_REVENUE, $revenue, 'Incasso partita (accredito manuale)');
        }

        return $revenue;
    }

    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }
}

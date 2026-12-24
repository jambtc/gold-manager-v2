<?php

declare(strict_types=1);

namespace app\components;

use app\models\ClubRivalry;
use app\models\Fixture;
use app\models\Stadium;
use app\models\StadiumDamageIncident;
use app\models\Team;
use app\models\TeamTransaction;
use Yii;

/**
 * SIP-0289 DEP-10: random post-match seat damage after a home defeat.
 *
 * Probability and quantities are a first draft, deliberately built only from data
 * the codebase already has (fixture result, margin, ClubRivalry.score) rather than
 * an invented "discontent" score — see SIP-0289. Repair cost/duration have
 * no existing precedent to anchor to and are a fresh proposal, explicitly flagged
 * as such there.
 */
final class StadiumDamageService
{
    private const BASE_PROBABILITY   = 0.04;
    private const MARGIN_PER_GOAL    = 0.015;
    private const MARGIN_CAP         = 0.06;
    private const RIVALRY_CAP        = 0.05;
    private const PROBABILITY_CAP    = 0.15;

    private const MIN_SEATS_FRACTION = 0.01;
    private const MAX_SEATS_FRACTION = 0.04;

    private const BASE_CALLOUT_COST  = 1500;
    private const UNIT_COST_PER_SEAT = 80;
    private const MIN_REPAIR_DAYS    = 2;
    private const SEATS_PER_DAY      = 40;

    private const MODE_COST_MULTIPLIER = [
        StadiumDamageIncident::REPAIR_MODE_ECONOMY  => 1.0,
        StadiumDamageIncident::REPAIR_MODE_STANDARD => 1.3,
        StadiumDamageIncident::REPAIR_MODE_URGENT   => 1.8,
    ];

    private const MODE_DURATION_MULTIPLIER = [
        StadiumDamageIncident::REPAIR_MODE_ECONOMY  => 1.0,
        StadiumDamageIncident::REPAIR_MODE_STANDARD => 0.6,
        StadiumDamageIncident::REPAIR_MODE_URGENT   => 0.35,
    ];

    /** SIP-0210-style hard cap: never make a manager wait more than 24 real hours. */
    private const MAX_REPAIR_SECONDS = 86400;

    private const EXCLUDED_TYPES = ['friendly', 'youth', 'admin_test'];

    /**
     * Rolls a chance of seat damage for the fixture's home stadium. Called once
     * per fixture from MatchRewardService::applyForFixture's existing claim — this
     * method does not re-check idempotency itself, but the unique index on
     * stadium_damage_incident.fixture_id makes a duplicate insert fail loudly
     * rather than silently double-roll if it is ever called twice regardless.
     */
    public static function rollForFixture(Fixture $fixture): ?StadiumDamageIncident
    {
        $type = (string) ($fixture->competition->type ?? '');
        if (in_array($type, self::EXCLUDED_TYPES, true)) {
            return null;
        }
        $homeScore = $fixture->home_score;
        $awayScore = $fixture->away_score;
        if ($homeScore === null || $awayScore === null || (int) $homeScore >= (int) $awayScore) {
            return null; // Only a home defeat can trigger this.
        }

        $teamId = (int) $fixture->home_team_id;
        $margin = (int) $awayScore - (int) $homeScore;
        $rivalryScore = ClubRivalry::findBetween($teamId, (int) $fixture->away_team_id)->score ?? 0;

        $probability = self::BASE_PROBABILITY
            + min(self::MARGIN_CAP, $margin * self::MARGIN_PER_GOAL)
            + (max(0, min(100, (int) $rivalryScore)) / 100.0) * self::RIVALRY_CAP;
        $probability = min(self::PROBABILITY_CAP, $probability);

        if (mt_rand() / mt_getrandmax() >= $probability) {
            return null;
        }

        $stadium = Stadium::findOne(['team_id' => $teamId]);
        if ($stadium === null) {
            return null;
        }
        $operative = $stadium->operativeCapacity();
        if ($operative <= 0) {
            return null;
        }

        $fraction = self::MIN_SEATS_FRACTION
            + (mt_rand() / mt_getrandmax()) * (self::MAX_SEATS_FRACTION - self::MIN_SEATS_FRACTION);
        $seats = max(1, min($operative, (int) round($operative * $fraction)));

        $incident = new StadiumDamageIncident([
            'team_id'       => $teamId,
            'fixture_id'    => (int) $fixture->id,
            'seats_damaged' => $seats,
            'status'        => StadiumDamageIncident::STATUS_ACTIVE,
        ]);
        if (!$incident->save(false)) {
            return null;
        }

        return $incident;
    }

    /**
     * @return array{cost:int, days:int}
     */
    public static function quoteRepair(StadiumDamageIncident $incident, string $mode): array
    {
        $costMultiplier = self::MODE_COST_MULTIPLIER[$mode] ?? null;
        $durationMultiplier = self::MODE_DURATION_MULTIPLIER[$mode] ?? null;
        if ($costMultiplier === null || $durationMultiplier === null) {
            return ['cost' => 0, 'days' => 0];
        }

        $seats = (int) $incident->seats_damaged;
        $baseCost = self::BASE_CALLOUT_COST + $seats * self::UNIT_COST_PER_SEAT;
        $baseDays = max(self::MIN_REPAIR_DAYS, (int) ceil($seats / self::SEATS_PER_DAY));

        return [
            'cost' => (int) round($baseCost * $costMultiplier),
            'days' => max(1, (int) round($baseDays * $durationMultiplier)),
        ];
    }

    /**
     * Starts the chosen repair mode for an active incident: locks the team, re-reads
     * the incident under lock, charges the quoted cost and schedules completion.
     * Mirrors ClubInfrastructure::startDemolition()/Stadium::rename()'s lock order
     * and checked-save pattern (SIP-0289/DEP-06).
     */
    public static function startRepair(StadiumDamageIncident $incident, string $mode): bool
    {
        if (!in_array($mode, StadiumDamageIncident::REPAIR_MODES, true)) {
            return false;
        }

        $result = StadiumDamageIncident::getDb()->transaction(static function () use ($incident, $mode): ?array {
            $wallet = Team::findBySql('SELECT * FROM {{%team}} WHERE id = :id FOR UPDATE', [':id' => $incident->team_id])->one();
            if ($wallet === null) {
                return null;
            }
            $locked = StadiumDamageIncident::findBySql(
                'SELECT * FROM {{%stadium_damage_incident}} WHERE id = :id AND team_id = :team FOR UPDATE',
                [':id' => $incident->id, ':team' => $wallet->id]
            )->one();
            if ($locked === null || $locked->status !== StadiumDamageIncident::STATUS_ACTIVE) {
                return null;
            }
            $stadium = \app\models\Stadium::findOne(['team_id' => (int) $wallet->id]);
            if ($stadium !== null && $stadium->isForeclosed()) {
                return null; // SIP-0318
            }

            $quote = self::quoteRepair($locked, $mode);
            if ($quote['cost'] <= 0 || (int) $wallet->budget < $quote['cost']) {
                return null;
            }

            $wallet->budget -= $quote['cost'];
            if (!$wallet->save(false, ['budget', 'updated_at'])) {
                throw new \RuntimeException('Unable to persist stadium damage repair debit.');
            }
            TeamTransaction::log(
                (int) $wallet->id,
                TeamTransaction::CAT_MAINTENANCE,
                -$quote['cost'],
                Yii::t('app', 'Seat repair ({mode})', ['mode' => StadiumDamageIncident::getRepairModeLabel($mode)])
            );

            $now = time();
            $locked->status             = StadiumDamageIncident::STATUS_REPAIRING;
            $locked->repair_mode        = $mode;
            $locked->repair_cost        = $quote['cost'];
            $locked->repair_started_at  = $now;
            $locked->repair_ends_at     = $now + min(self::MAX_REPAIR_SECONDS, $quote['days'] * 86400);
            if (!$locked->save(false)) {
                throw new \RuntimeException('Unable to persist stadium damage repair start.');
            }

            return ['incident' => $locked, 'team' => $wallet];
        });

        if ($result === null) {
            return false;
        }
        $incident->setAttributes($result['incident']->attributes, false);
        $incident->setOldAttributes($result['incident']->getOldAttributes());
        return true;
    }

    /**
     * If the repair timer is up, clears the incident (seats return to operative
     * capacity). No wallet write here: the cost was already charged at start.
     */
    public static function checkAndCompleteRepair(StadiumDamageIncident $incident): bool
    {
        if (!$incident->isRepairComplete()) {
            return false;
        }

        $locked = StadiumDamageIncident::getDb()->transaction(static function () use ($incident): ?StadiumDamageIncident {
            $row = StadiumDamageIncident::findBySql(
                'SELECT * FROM {{%stadium_damage_incident}} WHERE id = :id FOR UPDATE',
                [':id' => $incident->id]
            )->one();
            if ($row === null || !$row->isRepairComplete()) {
                return null;
            }
            $row->status = StadiumDamageIncident::STATUS_REPAIRED;
            if (!$row->save(false)) {
                throw new \RuntimeException('Unable to persist stadium damage repair completion.');
            }
            return $row;
        });

        if ($locked === null) {
            return false;
        }
        $incident->setAttributes($locked->attributes, false);
        $incident->setOldAttributes($locked->getOldAttributes());
        return true;
    }
}

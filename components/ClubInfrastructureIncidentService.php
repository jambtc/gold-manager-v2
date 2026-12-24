<?php

declare(strict_types=1);

namespace app\components;

use app\models\ClubInfrastructureIncident;
use app\models\Team;
use app\models\TeamTransaction;
use Yii;

/**
 * SIP-0289 DEP-11.B: repair workflow for a rolled ClubInfrastructureIncident. The roll
 * itself lives in ClubInfrastructure::maybeRollIncident() (weekly maintenance tick, same
 * as maybeRollFailure()); this service only handles quoting and paying for the repair,
 * mirroring StadiumDamageService's lock order and checked-save pattern (SIP-0289/DEP-06).
 * Reuses the SAME repair-mode multipliers already approved for the stadium (DEP-10) —
 * no new numbers invented where an approved pattern already exists.
 */
final class ClubInfrastructureIncidentService
{
    private const MODE_COST_MULTIPLIER = [
        ClubInfrastructureIncident::REPAIR_MODE_ECONOMY  => 1.0,
        ClubInfrastructureIncident::REPAIR_MODE_STANDARD => 1.3,
        ClubInfrastructureIncident::REPAIR_MODE_URGENT   => 1.8,
    ];

    private const MODE_DURATION_MULTIPLIER = [
        ClubInfrastructureIncident::REPAIR_MODE_ECONOMY  => 1.0,
        ClubInfrastructureIncident::REPAIR_MODE_STANDARD => 0.6,
        ClubInfrastructureIncident::REPAIR_MODE_URGENT   => 0.35,
    ];

    /** SIP-0210-style hard cap: never make a manager wait more than 24 real hours. */
    private const MAX_REPAIR_SECONDS = 86400;

    /**
     * @return array{cost:int, days:int}
     */
    public static function quoteRepair(ClubInfrastructureIncident $incident, string $mode): array
    {
        $costMultiplier = self::MODE_COST_MULTIPLIER[$mode] ?? null;
        $durationMultiplier = self::MODE_DURATION_MULTIPLIER[$mode] ?? null;
        if ($costMultiplier === null || $durationMultiplier === null) {
            return ['cost' => 0, 'days' => 0];
        }

        return [
            'cost' => (int) round((int) $incident->base_cost * $costMultiplier),
            'days' => max(1, (int) round((int) $incident->base_days * $durationMultiplier)),
        ];
    }

    /**
     * Starts the chosen repair mode for an active incident: locks the team, re-reads
     * the incident under lock, charges the quoted cost and schedules completion.
     */
    public static function startRepair(ClubInfrastructureIncident $incident, string $mode): bool
    {
        if (!in_array($mode, ClubInfrastructureIncident::REPAIR_MODES, true)) {
            return false;
        }

        $result = ClubInfrastructureIncident::getDb()->transaction(static function () use ($incident, $mode): ?array {
            $wallet = Team::findBySql('SELECT * FROM {{%team}} WHERE id = :id FOR UPDATE', [':id' => $incident->team_id])->one();
            if ($wallet === null) {
                return null;
            }
            $locked = ClubInfrastructureIncident::findBySql(
                'SELECT * FROM {{%club_infrastructure_incident}} WHERE id = :id AND team_id = :team FOR UPDATE',
                [':id' => $incident->id, ':team' => $wallet->id]
            )->one();
            if ($locked === null || $locked->status !== ClubInfrastructureIncident::STATUS_ACTIVE) {
                return null;
            }
            if (\app\models\BankLoanCollateral::isAssetForeclosed((int) $wallet->id, \app\models\BankLoanCollateral::ASSET_INFRA, (int) $locked->club_infrastructure_id)) {
                return null; // SIP-0318
            }

            $quote = self::quoteRepair($locked, $mode);
            if ($quote['cost'] <= 0 || (int) $wallet->budget < $quote['cost']) {
                return null;
            }

            $wallet->budget -= $quote['cost'];
            if (!$wallet->save(false, ['budget', 'updated_at'])) {
                throw new \RuntimeException('Unable to persist club infrastructure incident repair debit.');
            }
            TeamTransaction::log(
                (int) $wallet->id,
                TeamTransaction::CAT_MAINTENANCE,
                -$quote['cost'],
                Yii::t('app', 'Building repair ({mode})', ['mode' => ClubInfrastructureIncident::getRepairModeLabel($mode)])
            );

            $now = time();
            $locked->status             = ClubInfrastructureIncident::STATUS_REPAIRING;
            $locked->repair_mode        = $mode;
            $locked->repair_cost        = $quote['cost'];
            $locked->repair_started_at  = $now;
            $locked->repair_ends_at     = $now + min(self::MAX_REPAIR_SECONDS, $quote['days'] * 86400);
            if (!$locked->save(false)) {
                throw new \RuntimeException('Unable to persist club infrastructure incident repair start.');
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
     * If the repair timer is up, clears the incident and the building's failure_active
     * flag (the one mutex shared with maybeRollFailure(), see ClubInfrastructure). No
     * wallet write here: the cost was already charged at start.
     */
    public static function checkAndCompleteRepair(ClubInfrastructureIncident $incident): bool
    {
        if (!$incident->isRepairComplete()) {
            return false;
        }

        $locked = ClubInfrastructureIncident::getDb()->transaction(static function () use ($incident): ?ClubInfrastructureIncident {
            $row = ClubInfrastructureIncident::findBySql(
                'SELECT * FROM {{%club_infrastructure_incident}} WHERE id = :id FOR UPDATE',
                [':id' => $incident->id]
            )->one();
            if ($row === null || !$row->isRepairComplete()) {
                return null;
            }
            $row->status = ClubInfrastructureIncident::STATUS_REPAIRED;
            if (!$row->save(false)) {
                throw new \RuntimeException('Unable to persist club infrastructure incident repair completion.');
            }

            $building = \app\models\ClubInfrastructure::findBySql(
                'SELECT * FROM {{%club_infrastructure}} WHERE id = :id FOR UPDATE',
                [':id' => $row->club_infrastructure_id]
            )->one();
            if ($building !== null && (int) $building->failure_active === 1) {
                $building->failure_active = 0;
                $building->save(false);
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

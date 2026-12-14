<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\CupTie;
use app\models\CupTournament;
use app\models\Fixture;
use Yii;

final class CupAdminFastForwardService
{
    /** @return array{cup_id:int,rounds:int,matches:int,completed:bool} */
    public static function complete(int $cupId): array
    {
        $cup = CupTournament::findOne($cupId);
        if ($cup === null) {
            throw new \RuntimeException(Yii::t('app', 'Cup tournament not found.'));
        }
        if ($cup->status === CupTournament::STATUS_COMPLETED) {
            return ['cup_id' => $cupId, 'rounds' => 0, 'matches' => 0, 'completed' => true];
        }
        if (!self::sourceLeaguesComplete($cup)) {
            throw new \RuntimeException(Yii::t('app', 'Source leagues must be completed before fast-forwarding this cup.'));
        }

        $rounds = 0;
        $matches = 0;
        for ($guard = 0; $guard < 10; $guard++) {
            $cup->refresh();
            if ($cup->status === CupTournament::STATUS_COMPLETED) {
                break;
            }

            $ties = CupTie::find()
                ->with('fixture')
                ->where([
                    'cup_id' => $cupId,
                    'round_no' => (int) $cup->current_round,
                    'status' => CupTie::STATUS_SCHEDULED,
                ])
                ->orderBy(['tie_order' => SORT_ASC])
                ->all();
            foreach ($ties as $tie) {
                $fixture = $tie->fixture;
                if ($fixture === null || (int) $fixture->status === Fixture::STATUS_FINISHED) {
                    continue;
                }
                // Stable alternating winner: deterministic and never tied. This is an admin
                // calendar fast-forward, not a gameplay simulation.
                $homeWins = ((int) $fixture->id % 2) === 0;
                Fixture::updateAll([
                    'status' => Fixture::STATUS_FINISHED,
                    'home_score' => $homeWins ? 1 : 0,
                    'away_score' => $homeWins ? 0 : 1,
                    'updated_at' => time(),
                ], ['id' => (int) $fixture->id]);
                $matches++;
            }

            $beforeRound = (int) $cup->current_round;
            CupCompetitionService::processTournament($cup);
            $cup->refresh();
            $rounds++;
            if ($cup->status !== CupTournament::STATUS_COMPLETED && (int) $cup->current_round === $beforeRound) {
                throw new \RuntimeException(Yii::t('app', 'Cup did not advance after resolving its current round.'));
            }
        }

        $cup->refresh();
        if ($cup->status !== CupTournament::STATUS_COMPLETED) {
            throw new \RuntimeException(Yii::t('app', 'Cup fast-forward exceeded its safety limit.'));
        }

        return ['cup_id' => $cupId, 'rounds' => $rounds, 'matches' => $matches, 'completed' => true];
    }

    public static function sourceLeaguesComplete(CupTournament $cup): bool
    {
        if ($cup->scope === CupTournament::SCOPE_CHAMPIONS) {
            $leagues = Competition::find()->where([
                'type' => Competition::TYPE_LEAGUE,
                'tier' => Competition::TIER_A,
                'season' => (int) $cup->season,
            ])->all();
        } else {
            $leagues = Competition::find()->where([
                'type' => Competition::TYPE_LEAGUE,
                'country_code' => (string) $cup->country_code,
                'season' => (int) $cup->season,
            ])->all();
        }
        if ($leagues === []) {
            return false;
        }
        foreach ($leagues as $league) {
            $total = (int) Fixture::find()->where([
                'competition_id' => (int) $league->id,
                'season' => (int) $league->season,
            ])->count();
            $unfinished = (int) Fixture::find()->where([
                'competition_id' => (int) $league->id,
                'season' => (int) $league->season,
            ])->andWhere(['!=', 'status', Fixture::STATUS_FINISHED])->count();
            if ($total === 0 || $unfinished > 0) {
                return false;
            }
        }

        return true;
    }
}

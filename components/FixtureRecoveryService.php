<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use app\models\MatchState;
use Yii;

final class FixtureRecoveryService
{
    /**
     * Reconciles only a terminal state left behind with fixture.status=PLAYING.
     * Match side effects are not replayed: this operation only repairs terminal metadata.
     *
     * @return array{fixture_id:int,home_score:int,away_score:int,already_reconciled:bool}
     */
    public static function reconcileTerminal(int $fixtureId): array
    {
        $fixture = Fixture::findOne($fixtureId);
        if ($fixture === null) {
            throw new \RuntimeException(Yii::t('app', 'Fixture not found.'));
        }

        $state = MatchState::findOne(['fixture_id' => $fixtureId]);
        if ($state === null || strtolower((string) $state->phase) !== MatchState::PHASE_FINISHED) {
            throw new \RuntimeException(Yii::t('app', 'Match state is not terminal; automatic reconciliation is unsafe.'));
        }

        if ((int) $fixture->status === Fixture::STATUS_FINISHED) {
            return [
                'fixture_id' => $fixtureId,
                'home_score' => (int) $fixture->home_score,
                'away_score' => (int) $fixture->away_score,
                'already_reconciled' => true,
            ];
        }
        if ((int) $fixture->status !== Fixture::STATUS_PLAYING) {
            throw new \RuntimeException(Yii::t('app', 'Fixture is not marked as in progress.'));
        }

        $updated = Fixture::updateAll([
            'status' => Fixture::STATUS_FINISHED,
            'home_score' => (int) $state->home_score,
            'away_score' => (int) $state->away_score,
            'updated_at' => time(),
        ], [
            'id' => $fixtureId,
            'status' => Fixture::STATUS_PLAYING,
        ]);

        if ($updated !== 1) {
            throw new \RuntimeException(Yii::t('app', 'Fixture changed while it was being reconciled.'));
        }

        return [
            'fixture_id' => $fixtureId,
            'home_score' => (int) $state->home_score,
            'away_score' => (int) $state->away_score,
            'already_reconciled' => false,
        ];
    }
}

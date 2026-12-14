<?php

declare(strict_types=1);

namespace app\components;

use app\components\seeders\FixtureSeeder;
use app\models\Competition;
use app\models\Fixture;
use app\models\Standing;
use app\models\Team;
use Yii;

/**
 * Repairs an unstarted double round-robin after a team was added after calendar generation.
 * Existing fixture IDs stay untouched: one missing match is added to each incomplete matchday.
 */
final class LeagueCalendarRepairService
{
    /**
     * Rigenera da zero il calendario (non ancora iniziato) di una lega, quando è malformato:
     * numero di partite errato o partite di una squadra contro sé stessa (accade se il calendario
     * era stato generato da una lista squadre con doppioni). Elimina le fixture della stagione
     * corrente — solo se tutte ancora programmate — e ricrea un doppio girone pulito dalle squadre
     * in classifica, ripartendo dalla stessa data d'inizio.
     *
     * @return array{rebuilt:bool,total:int,expected:int}
     */
    public static function rebuildUnstarted(int $competitionId): array
    {
        $competition = Competition::findOne($competitionId);
        if ($competition === null || $competition->type !== 'league') {
            throw new \DomainException(Yii::t('app', 'League competition not found.'));
        }
        $season = (int) $competition->season;

        $teamIds = array_values(array_unique(array_map('intval', Standing::find()
            ->select('team_id')
            ->where(['competition_id' => $competitionId])
            ->orderBy(['team_id' => SORT_ASC])
            ->column())));
        $teamCount = count($teamIds);
        if ($teamCount < 2 || $teamCount % 2 !== 0) {
            throw new \DomainException(Yii::t('app', 'Calendar repair requires an even number of teams.'));
        }

        $started = (int) Fixture::find()
            ->where(['competition_id' => $competitionId, 'season' => $season])
            ->andWhere(['<>', 'status', Fixture::STATUS_SCHEDULED])
            ->count();
        if ($started > 0) {
            throw new \DomainException(Yii::t('app', 'Only an unstarted calendar can be rebuilt.'));
        }

        $teams = Team::find()->where(['id' => $teamIds])->indexBy('id')->all();
        if (count($teams) !== $teamCount) {
            throw new \DomainException(Yii::t('app', 'One or more standing teams no longer exist.'));
        }
        $ordered = [];
        foreach ($teamIds as $id) {
            $ordered[] = $teams[$id];
        }

        // Riparti dalla stessa data d'inizio del calendario attuale, se presente.
        $minDate = (int) Fixture::find()
            ->where(['competition_id' => $competitionId, 'season' => $season])
            ->min('match_date');
        $kickoffBase = $minDate > 0 ? (int) strtotime(date('Y-m-d 00:00:00', $minDate)) : null;

        $expected = $teamCount * ($teamCount - 1);
        $tx = Yii::$app->db->beginTransaction();
        try {
            Fixture::deleteAll(['competition_id' => $competitionId, 'season' => $season]);
            (new FixtureSeeder())->seed($ordered, $competition, $kickoffBase);

            $total = (int) Fixture::find()
                ->where(['competition_id' => $competitionId, 'season' => $season])
                ->count();
            if ($total !== $expected) {
                throw new \RuntimeException(Yii::t('app', 'Calendar rebuild produced {total}/{expected} fixtures.', [
                    'total' => $total,
                    'expected' => $expected,
                ]));
            }
            $tx->commit();
            return ['rebuilt' => true, 'total' => $total, 'expected' => $expected];
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }
    }

    /** @return array{added:int,total:int,expected:int} */
    public static function repairUnstarted(int $competitionId): array
    {
        $competition = Competition::findOne($competitionId);
        if ($competition === null || $competition->type !== 'league') {
            throw new \DomainException(Yii::t('app', 'League competition not found.'));
        }

        $season = (int) $competition->season;
        $teamIds = array_map('intval', Standing::find()
            ->select('team_id')
            ->where(['competition_id' => $competitionId])
            ->orderBy(['team_id' => SORT_ASC])
            ->column());
        $teamCount = count($teamIds);
        if ($teamCount < 2 || $teamCount % 2 !== 0) {
            throw new \DomainException(Yii::t('app', 'Calendar repair requires an even number of teams.'));
        }

        $fixtures = Fixture::find()
            ->where(['competition_id' => $competitionId, 'season' => $season])
            ->orderBy(['match_date' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        $expected = $teamCount * ($teamCount - 1);
        if (count($fixtures) === $expected) {
            return ['added' => 0, 'total' => $expected, 'expected' => $expected];
        }
        if (count($fixtures) > $expected) {
            throw new \DomainException(Yii::t('app', 'Calendar contains more fixtures than expected.'));
        }
        foreach ($fixtures as $fixture) {
            if ((int) $fixture->status !== Fixture::STATUS_SCHEDULED) {
                throw new \DomainException(Yii::t('app', 'Only an unstarted calendar can be repaired.'));
            }
        }

        $rounds = [];
        foreach ($fixtures as $fixture) {
            $rounds[(int) $fixture->match_date][] = $fixture;
        }
        $expectedRounds = ($teamCount - 1) * 2;
        if (count($rounds) !== $expectedRounds) {
            throw new \DomainException(Yii::t('app', 'Calendar dates are incomplete; automatic repair is unsafe.'));
        }

        $missingPairs = [];
        foreach ($rounds as $matchDate => $roundFixtures) {
            $present = [];
            foreach ($roundFixtures as $fixture) {
                foreach ([(int) $fixture->home_team_id, (int) $fixture->away_team_id] as $teamId) {
                    if (!in_array($teamId, $teamIds, true) || isset($present[$teamId])) {
                        throw new \DomainException(Yii::t('app', 'Calendar contains an invalid or duplicate team on a matchday.'));
                    }
                    $present[$teamId] = true;
                }
            }
            $missing = array_values(array_diff($teamIds, array_keys($present)));
            if (count($missing) !== 2) {
                throw new \DomainException(Yii::t('app', 'Automatic repair requires exactly two missing teams per matchday.'));
            }
            sort($missing, SORT_NUMERIC);
            $missingPairs[$missing[0] . ':' . $missing[1]][] = [
                'date' => $matchDate,
                'teams' => $missing,
            ];
        }

        foreach ($missingPairs as $occurrences) {
            if (count($occurrences) !== 2) {
                throw new \DomainException(Yii::t('app', 'Missing pair does not have both home and away matchdays.'));
            }
        }

        $teams = Team::find()->where(['id' => $teamIds])->indexBy('id')->all();
        if (count($teams) !== $teamCount) {
            throw new \DomainException(Yii::t('app', 'One or more standing teams no longer exist.'));
        }

        $tx = Yii::$app->db->beginTransaction();
        try {
            $added = 0;
            foreach ($missingPairs as $occurrences) {
                usort($occurrences, static fn(array $a, array $b): int => $a['date'] <=> $b['date']);
                foreach ($occurrences as $leg => $occurrence) {
                    [$first, $second] = $occurrence['teams'];
                    $homeId = $leg === 0 ? $first : $second;
                    $awayId = $leg === 0 ? $second : $first;

                    $fixture = new Fixture();
                    $fixture->competition_id = $competitionId;
                    $fixture->home_team_id = $homeId;
                    $fixture->away_team_id = $awayId;
                    $fixture->match_date = (int) $occurrence['date'];
                    $fixture->status = Fixture::STATUS_SCHEDULED;
                    $fixture->season = $season;
                    $fixture->language = Fixture::langFromHomeTeam($homeId);
                    if (!$fixture->save()) {
                        throw new \RuntimeException(Yii::t('app', 'Unable to create missing fixture: {errors}', [
                            'errors' => json_encode($fixture->errors),
                        ]));
                    }
                    $added++;
                }
            }

            $total = (int) Fixture::find()->where([
                'competition_id' => $competitionId,
                'season' => $season,
            ])->count();
            if ($total !== $expected) {
                throw new \RuntimeException(Yii::t('app', 'Calendar repair produced {total}/{expected} fixtures.', [
                    'total' => $total,
                    'expected' => $expected,
                ]));
            }

            $tx->commit();
            return ['added' => $added, 'total' => $total, 'expected' => $expected];
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }
    }
}

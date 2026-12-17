<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use app\models\MatchState;
use app\models\Standing;
use Yii;

/**
 * SIP-0251: avanzamento sincrono del campionato per dev/test (console + admin web).
 *
 * Individua la "prossima giornata" (fixture di lega SCHEDULED del giorno solare più vicino) e la
 * gioca, in modalità `simulate` (motore PHP reale) o `zero` (chiude 0-0 senza eventi). Sorgente
 * unica condivisa da `GameController::actionPlayMatchday` e `AdminController::actionPlayMatchday`.
 */
final class MatchdayRunner
{
    /**
     * Fixture della prossima giornata di lega (stesso giorno solare della più vicina programmata),
     * opzionalmente ristrette a una competizione. Esclude le fixture con eventi già presenti.
     *
     * @return Fixture[]
     */
    public static function nextMatchdayFixtures(int $competitionId = 0): array
    {
        $base = Fixture::find()
            ->alias('f')
            ->innerJoinWith('competition c', false)
            ->where(['c.type' => 'league', 'f.status' => Fixture::STATUS_SCHEDULED])
            ->andWhere('f.season = c.season')
            ->andWhere('NOT EXISTS (SELECT 1 FROM {{%match_event}} me WHERE me.fixture_id = f.id)');
        if ($competitionId > 0) {
            $base->andWhere(['f.competition_id' => $competitionId]);
        }

        $earliest = (clone $base)->min('f.match_date');
        if ($earliest === null) {
            return [];
        }
        $dayStart = (int) strtotime(date('Y-m-d 00:00:00', (int) $earliest));

        return (clone $base)
            ->andWhere(['>=', 'f.match_date', $dayStart])
            ->andWhere(['<', 'f.match_date', $dayStart + 86400])
            ->orderBy(['f.match_date' => SORT_ASC, 'f.id' => SORT_ASC])
            ->all();
    }

    /**
     * Gioca una fixture in modo sincrono col motore PHP. Se fornito, `$onEvents` riceve gli eventi
     * di ogni tick (usato dalla console per la telecronaca live).
     */
    public static function simulate(Fixture $fixture, ?callable $onEvents = null): void
    {
        /** @var MatchEngine $engine */
        $engine = Yii::$app->get('matchEngine');

        $fixture->status = Fixture::STATUS_PLAYING;
        $fixture->save();

        // Include breaks, stoppage time, extra time and shootouts.
        $maxTicks = 400;
        for ($tick = 0; $tick < $maxTicks; $tick++) {
            $events = $engine->advanceTick($fixture);
            if ($onEvents !== null) {
                $onEvents($events);
            }
            $state = MatchState::findOne(['fixture_id' => $fixture->id]);
            if ($state && $state->phase === MatchState::PHASE_FINISHED) {
                return;
            }
        }
        throw new \RuntimeException(Yii::t('app', 'Match simulation exceeded its tick limit.'));
    }

    /**
     * Chiude una fixture 0-0 (modalità `zero`) e applica il pareggio alle classifiche, senza
     * eventi né telecronaca. Solo avanzamento rapido dev/test.
     */
    public static function zero(Fixture $fixture): void
    {
        $fixture->status     = Fixture::STATUS_FINISHED;
        $fixture->home_score = 0;
        $fixture->away_score = 0;
        $fixture->save(false);

        foreach ([(int) $fixture->home_team_id, (int) $fixture->away_team_id] as $teamId) {
            $standing = Standing::findOne(['competition_id' => $fixture->competition_id, 'team_id' => $teamId]);
            if ($standing === null) {
                continue;
            }
            $standing->played       = (int) $standing->played + 1;
            $standing->drawn        = (int) $standing->drawn + 1;
            $standing->points       = (int) $standing->points + 1;
            $standing->clean_sheets = (int) $standing->clean_sheets + 1; // 0 subiti
            $standing->save(false);
        }
    }

    /**
     * Gioca fino a `$count` giornate consecutive in modalità `simulate`|`zero`, opzionalmente per
     * una competizione. `$onMatchday(Fixture[])` viene invocato dopo ogni giornata giocata (per il
     * feedback in console). Ritorna ['days' => int, 'matches' => int].
     *
     * Igiene memoria: simulare molte partite in un'unica richiesta web accumulerebbe migliaia di
     * messaggi di log DB (il logger di Yii li tiene in memoria fino al flush di fine richiesta),
     * esaurendo il memory_limit. Qui logging/profiling DB sono disattivati e il logger + il GC
     * vengono svuotati dopo ogni partita.
     *
     * @return array{days:int,matches:int}
     */
    public static function runMatchdays(int $competitionId, string $mode, int $count, ?callable $onMatchday = null): array
    {
        // HeavyRequestGuard disattiva logging/profiling DB e i target di log (in dev yii2-debug
        // accumula ogni query fino a fine richiesta) e alza il memory_limit: senza, migliaia di
        // tick esaurirebbero i 128M del container.
        return HeavyRequestGuard::run(static function () use ($competitionId, $mode, $count, $onMatchday): array {
            $days = 0;
            $matches = 0;
            for ($d = 0; $d < $count; $d++) {
                $fixtures = self::nextMatchdayFixtures($competitionId);
                if ($fixtures === []) {
                    break;
                }
                foreach ($fixtures as $fixture) {
                    $mode === 'zero' ? self::zero($fixture) : self::simulate($fixture);
                    $matches++;
                    Yii::getLogger()->flush(); // svuota il buffer (target spenti: nessun accumulo)
                    gc_collect_cycles();
                }
                $days++;
                if ($onMatchday !== null) {
                    $onMatchday($fixtures);
                }
            }
            return ['days' => $days, 'matches' => $matches];
        });
    }

    /**
     * True se lo strumento è utilizzabile in questo ambiente: sempre in dev/test, in produzione
     * solo con GM_ADMIN_MATCH_TOOLS=1 (evita avanzamenti accidentali sul mondo reale).
     */
    public static function enabled(): bool
    {
        return !YII_ENV_PROD || getenv('GM_ADMIN_MATCH_TOOLS') === '1';
    }
}

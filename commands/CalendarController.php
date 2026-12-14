<?php

declare(strict_types=1);

namespace app\commands;

use app\components\FixtureScheduleHelper;
use app\components\seeders\FixtureSeeder;
use app\models\Competition;
use app\models\Fixture;
use app\models\Standing;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * League calendar repair and realignment.
 *
 * The Italian world was seeded on 2026-05-18 with **29 rounds instead of 30**: every team
 * plays 29 matches with an unbalanced 14/15 home split, while GB and ES (seeded later) have a
 * correct 240-fixture, 30-round schedule. The 8 missing pairings are not scattered — they form
 * one complete, well-formed round that the seeder generated and then lost. Adding it back puts
 * every team at 15 home / 15 away.
 *
 * IT also runs on a different cadence: one round every ~7 days against the ~3.5 of GB/ES. As
 * long as that holds, "the same matchday" means two different things in two countries.
 *
 * This command does not invent anything: it re-dates the fixtures still to be played onto the
 * standard cadence and appends the round that was already computed and dropped. Played matches
 * are history and are never touched.
 */
class CalendarController extends Controller
{
    /** Preview only; nothing is written. */
    public bool $dryRun = true;

    /** Restrict to one country code (e.g. IT). Empty = every league. */
    public string $country = '';

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['dryRun', 'country']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['d' => 'dryRun', 'c' => 'country']);
    }

    /**
     * Re-dates the fixtures still to be played onto the configured cadence and restores any
     * round the seeder dropped.
     *
     * Usage:
     *   ./yii calendar/realign --country=IT            (preview, writes nothing)
     *   ./yii calendar/realign --country=IT --dryRun=0 (applies)
     */
    public function actionRealign(): int
    {
        $seeder = new FixtureSeeder();
        $query = Competition::find()->where(['type' => 'league']);
        if ($this->country !== '') {
            $query->andWhere(['country_code' => strtoupper($this->country)]);
        }
        $competitions = $query->orderBy(['country_code' => SORT_ASC, 'tier' => SORT_ASC])->all();

        if (empty($competitions)) {
            $this->stderr("Nessun campionato trovato.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout($this->dryRun
            ? "ANTEPRIMA — nessuna scrittura. Aggiungi --dryRun=0 per applicare.\n\n"
            : "APPLICO le modifiche.\n\n");

        $failed = 0;
        foreach ($competitions as $competition) {
            if (!$this->realignOne($competition, $seeder)) {
                $failed++;
            }
        }

        return $failed === 0 ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }

    private function realignOne(Competition $competition, FixtureSeeder $seeder): bool
    {
        $this->stdout("── {$competition->country_code} {$competition->name} (id {$competition->id})\n");

        // A match in progress must never have its date moved under its own feet.
        $live = (int) Fixture::find()
            ->where(['competition_id' => $competition->id, 'status' => Fixture::STATUS_PLAYING])
            ->count();
        if ($live > 0) {
            $this->stderr("   SALTATO: {$live} partite in corso. Riprova quando sono finite.\n");
            return false;
        }

        $missing = $this->missingPairings($competition);
        $extraRound = [];
        if (!empty($missing)) {
            if (!$this->isCompleteRound($competition, $missing)) {
                $this->stderr(sprintf(
                    "   SALTATO: mancano %d accoppiamenti ma NON formano una giornata valida.\n"
                    . "   Vanno esaminati a mano: aggiungerli in blocco falserebbe il torneo.\n",
                    count($missing)
                ));
                return false;
            }
            $extraRound = $missing;
            $this->stdout(sprintf("   giornata mancante ritrovata: %d partite, ogni squadra una volta\n", count($missing)));
        }

        // Rounds still to play, grouped by their current date.
        $future = Fixture::find()
            ->where(['competition_id' => $competition->id, 'status' => Fixture::STATUS_SCHEDULED])
            ->orderBy(['match_date' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        $rounds = [];
        foreach ($future as $fixture) {
            $rounds[FixtureScheduleHelper::italianDayBounds((int) $fixture->match_date)[0]][] = $fixture;
        }
        ksort($rounds);
        $rounds = array_values($rounds);

        $totalRounds = count($rounds) + (empty($extraRound) ? 0 : 1);
        if ($totalRounds === 0) {
            $this->stdout("   nulla da ridatare.\n");
            return true;
        }

        // The new calendar starts at the first slot after both today and the last match played:
        // re-dating must never drop a fixture into the past, where the worker would never
        // pick it up again.
        $lastPlayed = (int) (Fixture::find()
            ->where(['competition_id' => $competition->id, 'status' => Fixture::STATUS_FINISHED])
            ->max('match_date') ?? 0);
        $base = max(time(), $lastPlayed + 86400);

        $dates = $seeder->buildRoundDates($totalRounds, $base);
        if (count($dates) < $totalRounds) {
            $this->stderr("   SALTATO: date insufficienti.\n");
            return false;
        }

        $this->stdout(sprintf(
            "   %d giornate da ridatare%s | prima %s → ultima %s\n",
            count($rounds),
            empty($extraRound) ? '' : ' + 1 ritrovata',
            $this->fmt(FixtureScheduleHelper::normalizeKickoff($dates[0], false)),
            $this->fmt(FixtureScheduleHelper::normalizeKickoff($dates[$totalRounds - 1], false))
        ));

        if ($this->dryRun) {
            return true;
        }

        $tx = Yii::$app->db->beginTransaction();
        try {
            foreach ($rounds as $i => $fixtures) {
                $kickoff = FixtureScheduleHelper::normalizeKickoff($dates[$i], false);
                foreach ($fixtures as $fixture) {
                    $fixture->match_date = $kickoff;
                    $fixture->save(false, ['match_date']);
                }
            }
            if (!empty($extraRound)) {
                $kickoff = FixtureScheduleHelper::normalizeKickoff($dates[$totalRounds - 1], false);
                foreach ($extraRound as [$homeId, $awayId]) {
                    $fixture = new Fixture();
                    $fixture->competition_id = (int) $competition->id;
                    $fixture->home_team_id = $homeId;
                    $fixture->away_team_id = $awayId;
                    $fixture->match_date = $kickoff;
                    $fixture->status = Fixture::STATUS_SCHEDULED;
                    $fixture->language = Fixture::langFromHomeTeam($homeId);
                    if (!$fixture->save()) {
                        throw new \RuntimeException(
                            "inserimento fallito {$homeId}-{$awayId}: " . json_encode($fixture->errors)
                        );
                    }
                }
                $this->stdout(sprintf("   giornata ritrovata inserita il %s\n", $this->fmt($kickoff)));
            }
            $tx->commit();
            $this->stdout("   FATTO.\n");
            return true;
        } catch (\Throwable $e) {
            $tx->rollBack();
            $this->stderr('   ERRORE: ' . $e->getMessage() . "\n");
            return false;
        }
    }

    /**
     * Ordered pairings a double round-robin owes but the table does not have.
     *
     * @return list<array{0:int,1:int}>
     */
    private function missingPairings(Competition $competition): array
    {
        $teamIds = array_map('intval', Standing::find()
            ->select('team_id')
            ->where(['competition_id' => $competition->id])
            ->column());

        $existing = [];
        foreach (Fixture::find()
                     ->select(['home_team_id', 'away_team_id'])
                     ->where(['competition_id' => $competition->id])
                     ->asArray()->all() as $row) {
            $existing[(int) $row['home_team_id'] . '-' . (int) $row['away_team_id']] = true;
        }

        $missing = [];
        foreach ($teamIds as $home) {
            foreach ($teamIds as $away) {
                if ($home !== $away && !isset($existing[$home . '-' . $away])) {
                    $missing[] = [$home, $away];
                }
            }
        }

        return $missing;
    }

    /**
     * True when the missing pairings are exactly one round: every team of the league appears
     * once, and only once. Anything else is a hole of a different shape, and inserting it
     * would hand some teams more matches than others.
     *
     * @param list<array{0:int,1:int}> $missing
     */
    private function isCompleteRound(Competition $competition, array $missing): bool
    {
        $teamCount = (int) Standing::find()->where(['competition_id' => $competition->id])->count();
        if ($teamCount === 0 || count($missing) !== intdiv($teamCount, 2)) {
            return false;
        }

        $seen = [];
        foreach ($missing as [$home, $away]) {
            if (isset($seen[$home]) || isset($seen[$away])) {
                return false;
            }
            $seen[$home] = true;
            $seen[$away] = true;
        }

        return count($seen) === $teamCount;
    }

    private function fmt(int $ts): string
    {
        return Yii::$app->formatter->asDatetime($ts, 'php:D d/m/Y H:i');
    }
}

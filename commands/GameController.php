<?php

declare(strict_types=1);

namespace app\commands;

use app\components\CountryContext;
use app\components\CpuFormationService;
use app\components\MatchdayRunner;
use app\components\FriendlyChallengeService;
use app\components\LeagueTeamNameGenerator;
use app\components\WorldData;
use app\components\WorldSeeder;
use app\models\Competition;
use app\models\Fixture;
use app\models\FriendlyChallenge;
use app\models\MatchState;
use app\models\Team;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Game engine console commands.
 *
 * SIP-0105: official fixtures (league, cup) are simulated by the Go worker alone. The PHP
 * engine reachable from here is authorised for youth, friendlies and dev-only simulation.
 * There is deliberately no run-fixtures action: it ran the legacy formulas over live league
 * matches for six weeks after Go was declared source of truth.
 */
class GameController extends Controller
{
    private CpuFormationService $cpuFormationService;

    /** @see actionRepairTeamNames() */
    public string $country = '';
    /** @see actionRepairTeamNames() */
    public bool $dryRun = false;

    public function init(): void
    {
        parent::init();
        $this->cpuFormationService = new CpuFormationService();
    }

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['country', 'dryRun']);
    }

    /**
     * Pulls the whole remaining calendar back by N days, so the next matchday falls due now.
     *
     * Console twin of the dev-only test-time "advance day" screen, for gathering real match
     * samples on a test environment (SIP-0215 phase 7: the synthetic batch cannot validate
     * the goal threshold, only real fixtures can).
     *
     * Shifting the calendar does NOT dump every fixture at once: rounds keep their spacing,
     * so only the round that lands in the past becomes due. Run it once per matchday.
     *
     * Freshness is NOT restored here: it recovers on the daily/weekly jobs, which follow real
     * time, not the calendar. Playing rounds back to back drains squads and inflates goals —
     * run `economy/apply-daily-training` between rounds or the sample is worthless.
     *
     * Usage: ./yii game/advance-fixtures 2 [--dryRun=1]
     */
    public function actionAdvanceFixtures(int $days = 1): int
    {
        if ($days < 1 || $days > 30) {
            $this->stderr("Days must be between 1 and 30.\n");
            return ExitCode::USAGE;
        }

        // A live match reads its own fixture row; moving the ground under it is asking for
        // trouble. The test-time screen refuses too.
        $live = (int) Fixture::find()->where(['status' => Fixture::STATUS_PLAYING])->count();
        if ($live > 0) {
            $this->stderr(sprintf("Refusing: %d match(es) in progress.\n", $live));
            return ExitCode::TEMPFAIL;
        }

        $now = time();
        $delta = $days * 86400;
        $db = Yii::$app->db;

        $shiftable = Fixture::find()
            ->alias('f')
            ->where(['f.status' => Fixture::STATUS_SCHEDULED])
            ->andWhere('NOT EXISTS (SELECT 1 FROM {{%match_event}} me WHERE me.fixture_id = f.id)');

        $dueBefore = (int) (clone $shiftable)->andWhere(['<=', 'f.match_date', $now])->count();
        $dueAfter = (int) (clone $shiftable)->andWhere(['<=', 'f.match_date', $now + $delta])->count();
        $total = (int) (clone $shiftable)->count();

        $this->stdout(sprintf(
            "Shift: -%d day(s) | shiftable fixtures: %d | due now: %d -> %d (+%d)\n",
            $days,
            $total,
            $dueBefore,
            $dueAfter,
            $dueAfter - $dueBefore
        ));

        $preview = (clone $shiftable)
            ->andWhere(['<=', 'f.match_date', $now + $delta])
            ->andWhere(['>', 'f.match_date', $now])
            ->orderBy(['f.match_date' => SORT_ASC])
            ->limit(5)
            ->all();
        foreach ($preview as $f) {
            $this->stdout(sprintf(
                "  becomes due: #%d %s -> %s\n",
                $f->id,
                date('Y-m-d H:i', (int) $f->match_date),
                date('Y-m-d H:i', (int) $f->match_date - $delta)
            ));
        }

        if ($this->dryRun) {
            $this->stdout("Dry run: nothing written.\n");
            return ExitCode::OK;
        }

        $tx = $db->beginTransaction();
        try {
            // Zombies: the Go worker played them but the full_time transaction failed, so they
            // still read as scheduled. Left alone they would be replayed on every shift.
            $zombies = $db->createCommand(
                'SELECT DISTINCT f.id,
                        (SELECT ms.home_score FROM match_state ms WHERE ms.fixture_id=f.id LIMIT 1) AS hs,
                        (SELECT ms.away_score FROM match_state ms WHERE ms.fixture_id=f.id LIMIT 1) AS as_
                 FROM {{%fixture}} f
                 WHERE f.status = :scheduled
                   AND EXISTS (SELECT 1 FROM {{%match_event}} me WHERE me.fixture_id = f.id)'
            )->bindValue(':scheduled', Fixture::STATUS_SCHEDULED)->queryAll();

            foreach ($zombies as $z) {
                $db->createCommand()->update('{{%fixture}}', [
                    'status' => Fixture::STATUS_FINISHED,
                    'home_score' => (int) ($z['hs'] ?? 0),
                    'away_score' => (int) ($z['as_'] ?? 0),
                ], ['id' => $z['id']])->execute();
            }

            $shifted = (int) $db->createCommand(
                'UPDATE {{%fixture}} SET match_date = match_date - :delta
                 WHERE status = :scheduled
                   AND NOT EXISTS (SELECT 1 FROM {{%match_event}} me WHERE me.fixture_id = {{%fixture}}.id)'
            )->bindValue(':delta', $delta)->bindValue(':scheduled', Fixture::STATUS_SCHEDULED)->execute();

            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            $this->stderr('Failed: ' . $e->getMessage() . "\n");
            return ExitCode::SOFTWARE;
        }

        $this->stdout(sprintf(
            "Shifted: %d | zombies finalized: %d | now due: %d\n",
            $shifted,
            count($zombies),
            (int) Fixture::find()->where(['status' => Fixture::STATUS_SCHEDULED])->andWhere(['<=', 'match_date', time()])->count()
        ));
        $this->stdout("The Go worker picks them up at kickoff.\n");

        return ExitCode::OK;
    }

    /**
     * SIP-0222: apply post-match rewards (weekly result missions + achievements) for
     * official fixtures the Go worker finished. Idempotent: already-credited fixtures
     * are skipped via fixture.rewards_applied.
     *
     * Usage:
     *   ./yii game/apply-match-rewards            reconcile every pending fixture
     *   ./yii game/apply-match-rewards <fixtureId> just that fixture
     *
     * @param int|null $fixtureId
     */
    public function actionApplyMatchRewards(?int $fixtureId = null): int
    {
        if ($fixtureId !== null) {
            $fixture = Fixture::findOne($fixtureId);
            if ($fixture === null) {
                $this->stderr("Fixture $fixtureId not found.\n");
                return ExitCode::DATAERR;
            }
            $applied = \app\components\MatchRewardService::applyForFixture($fixture);
            $this->stdout($applied
                ? "Fixture $fixtureId: rewards applied.\n"
                : "Fixture $fixtureId: nothing to apply (already credited or not eligible).\n");
            return ExitCode::OK;
        }

        $count = \app\components\MatchRewardService::applyPending();
        $this->stdout("Post-match rewards reconciled: {$count} fixture(s).\n");
        return ExitCode::OK;
    }

    /**
     * Read-only health check for unapplied rewards on official human fixtures.
     * Returns a temporary-failure exit code while any manager-visible fixture is pending.
     *
     * Usage: ./yii game/match-rewards-health
     */
    public function actionMatchRewardsHealth(): int
    {
        $health = \app\components\MatchRewardService::pendingOfficialHumanHealth();
        $this->stdout(json_encode($health, JSON_UNESCAPED_SLASHES) . "\n");

        return $health['count'] === 0 ? ExitCode::OK : ExitCode::TEMPFAIL;
    }

    /**
     * Simulates an entire fixture instantly (for testing / CPU matches).
     * Usage: ./yii game/simulate-fixture <fixture_id>
     *
     * @param int $fixtureId
     */
    public function actionSimulateFixture(int $fixtureId): int
    {
        $fixture = Fixture::findOne($fixtureId);
        if (!$fixture) {
            $this->stderr("Fixture #$fixtureId not found.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        if ($fixture->status === Fixture::STATUS_FINISHED) {
            $this->stdout("Fixture #$fixtureId already finished.\n");
            return ExitCode::OK;
        }

        $this->stdout("Simulating Fixture #{$fixtureId}: {$fixture->homeTeam->name} vs {$fixture->awayTeam->name}\n");
        $this->stdout(str_repeat('─', 60) . "\n");

        $this->simulateFixtureTicks($fixture, true);

        $fixture->refresh();
        $this->stdout(str_repeat('─', 60) . "\n");
        $this->stdout("RESULT: {$fixture->homeTeam->name} {$fixture->home_score} - {$fixture->away_score} {$fixture->awayTeam->name}\n");

        return ExitCode::OK;
    }

    /**
     * Runs the synchronous PHP MatchEngine tick-loop for a single fixture until full time.
     * Shared by game/simulate-fixture and game/play-matchday.
     */
    private function simulateFixtureTicks(Fixture $fixture, bool $verbose): void
    {
        $printer = $verbose
            ? function (array $events): void {
                foreach ($events as $event) {
                    $icon = $this->iconFor($event->type);
                    $detail = $event->getDetailArray();
                    $suffix = '';
                    if ($event->type === 'goal' && isset($detail['home_score'])) {
                        $suffix = " → {$detail['home_score']}:{$detail['away_score']}";
                    }
                    $this->stdout(sprintf(
                        "  %2d' %s %-18s [%s]%s\n",
                        $event->minute,
                        $icon,
                        $event->type,
                        $event->team_side,
                        $suffix
                    ));
                }
            }
            : null;

        MatchdayRunner::simulate($fixture, $printer);
    }

    /**
     * SIP-0251: gioca la prossima giornata di campionato in modo sincrono (dev/test).
     *
     * Usage:
     *   ./yii game/play-matchday                 1 giornata, simulazione reale, tutte le leghe
     *   ./yii game/play-matchday 3               3 giornate
     *   ./yii game/play-matchday 0 simulate      fino a fine stagione (cap di sicurezza)
     *   ./yii game/play-matchday 1 zero          chiude le partite 0-0 senza simulare
     *   ./yii game/play-matchday 1 simulate 2    solo la competizione #2
     *
     * @param int    $count         numero di giornate; 0 = fino a fine stagione (cap 100)
     * @param string $mode          'simulate' (motore PHP reale) | 'zero' (0-0)
     * @param int    $competitionId 0 = tutte le leghe, altrimenti la competizione indicata
     */
    public function actionPlayMatchday(int $count = 1, string $mode = 'simulate', int $competitionId = 0): int
    {
        if (!in_array($mode, ['simulate', 'zero'], true)) {
            $this->stderr("Mode non valido: usa 'simulate' o 'zero'.\n");
            return ExitCode::USAGE;
        }
        // Sicurezza: in produzione va abilitato esplicitamente.
        if (!MatchdayRunner::enabled()) {
            $this->stderr("Disabilitato in produzione (imposta GM_ADMIN_MATCH_TOOLS=1 per forzare).\n");
            return ExitCode::TEMPFAIL;
        }
        $live = (int) Fixture::find()->where(['status' => Fixture::STATUS_PLAYING])->count();
        if ($live > 0) {
            $this->stderr(sprintf("Rifiuto: %d partita/e in corso.\n", $live));
            return ExitCode::TEMPFAIL;
        }

        // La simulazione di una giornata è leggera (~24MB), ma il container gira a 128M e il
        // modulo debug in dev accumula: alziamo il limite per questo tool dev/test.
        if ($mode === 'simulate') {
            \app\components\MemoryLimit::raiseTo('512M');
        }

        $maxMatchdays = $count > 0 ? $count : 100; // 0 = fino a fine stagione

        $printMatchday = function (array $fixtures) use ($mode): void {
            $dayLabel = date('Y-m-d', (int) $fixtures[0]->match_date);
            $this->stdout('▶️  ' . $dayLabel . ' — ' . count($fixtures) . " partite ({$mode})\n");
            foreach ($fixtures as $fixture) {
                $fixture->refresh();
                $score = $mode === 'zero' ? '0-0' : "{$fixture->home_score}-{$fixture->away_score}";
                $this->stdout("   {$score}  {$fixture->homeTeam->name} vs {$fixture->awayTeam->name}\n");
            }
        };

        $result = MatchdayRunner::runMatchdays($competitionId, $mode, $maxMatchdays, $printMatchday);
        if ($result['days'] === 0) {
            $this->stdout("Nessuna giornata di lega programmata: fine.\n");
        }
        $this->stdout("✅ Giornate giocate: {$result['days']}\n");
        return ExitCode::OK;
    }

    /**
     * Shows the current live state of a fixture.
     * Usage: ./yii game/status <fixture_id>
     *
     * @param int $fixtureId
     */
    public function actionStatus(int $fixtureId): int
    {
        $state = MatchState::findOne(['fixture_id' => $fixtureId]);
        if (!$state) {
            $this->stdout("No match state found for fixture #$fixtureId.\n");
            return ExitCode::OK;
        }

        $fixture = $state->fixture;
        $this->stdout("\nFixture #{$fixtureId}: {$fixture->homeTeam->name} vs {$fixture->awayTeam->name}\n");
        $this->stdout("Phase  : {$state->phase}\n");
        $this->stdout("Minute : {$state->current_minute}'\n");
        $this->stdout("Score  : {$state->home_score} - {$state->away_score}\n");
        $this->stdout("Subs   : home={$state->home_subs_used}/5  away={$state->away_subs_used}/5\n");

        return ExitCode::OK;
    }

    /**
     * Seeds the world: Serie A, B, C — each with 16 CPU teams, full fixture calendar.
     * Aborts if the database already contains teams.
     * Users are assigned to Serie C on registration via TeamAssigner.
     *
     * Usage: ./yii game/seed
     */
    public function actionSeed(): int
    {
        $this->stdout("Starting world generation...\n");
        $this->stdout(str_repeat('─', 50) . "\n");

        try {
            (new WorldSeeder())->run(function (string $msg): void {
                $this->stdout($msg . "\n");
            });
        } catch (\RuntimeException $e) {
            $this->stderr($e->getMessage() . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout(str_repeat('─', 50) . "\n");
        $this->stdout("Done. Register a user to get assigned to Serie C.\n");

        return ExitCode::OK;
    }

    /**
     * SIP-0173 #5: renames teams in $country whose name still comes from the
     * Italian pool (leftover from leagues generated before the per-country
     * name pools existed) to a fresh name from the correct country pool.
     *
     * Does nothing for IT (Italian pool is correct there) and never runs
     * automatically — existing leagues are left untouched unless this command
     * is run explicitly.
     *
     * Usage:
     *   ./yii game/repair-team-names --country=GB --dryRun=1
     *   ./yii game/repair-team-names --country=GB
     */
    public function actionRepairTeamNames(): int
    {
        $country = CountryContext::normalize($this->country);
        if ($this->country === '' || $country === CountryContext::DEFAULT_COUNTRY) {
            $this->stderr("Specify a non-default country, e.g. --country=GB\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $teams = Team::find()->where(['country_code' => $country])->all();
        $used  = Team::find()->select('name')->column();

        $renamed = 0;
        foreach ($teams as $team) {
            if (!in_array($team->name, WorldData::TEAM_NAMES, true)) {
                continue;
            }

            [$newName] = LeagueTeamNameGenerator::generate($country, 1, $used);
            $this->stdout(sprintf("  %s -> %s\n", $team->name, $newName));

            if ($this->dryRun) {
                continue;
            }

            $used[] = $newName;
            $team->name = $newName;
            if (!$team->save(false, ['name'])) {
                throw new \RuntimeException("repair-team-names: failed to save team #{$team->id}: " . json_encode($team->errors));
            }
            $renamed++;
        }

        $this->stdout($this->dryRun
            ? "Dry-run complete for {$country}.\n"
            : "Done. Renamed {$renamed} team(s) for {$country}.\n");

        return ExitCode::OK;
    }

    /**
     * Creates and simulates a friendly match instantly between two teams.
     * Does not affect standings.
     *
     * Usage: ./yii game/friendly <homeTeamId> <awayTeamId>
     *
     * @param int $homeTeamId
     * @param int $awayTeamId
     */
    public function actionFriendly(int $homeTeamId, int $awayTeamId): int
    {
        $home = Team::findOne($homeTeamId);
        $away = Team::findOne($awayTeamId);

        if (!$home || !$away) {
            $this->stderr("One or both teams not found.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        if ($homeTeamId === $awayTeamId) {
            $this->stderr("Home and away team must be different.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->ensureCpuTeamReady($home);
        $this->ensureCpuTeamReady($away);

        // Get or create a "Amichevoli" competition (type=friendly, not in standings)
        $comp = Competition::findOne(['type' => 'friendly']);
        if (!$comp) {
            $comp = new Competition();
            $comp->name         = 'Amichevoli';
            $comp->type         = 'friendly';
            $comp->season       = 1;
            $comp->tier         = Competition::TIER_C;
            $comp->group_number = 0;
            $comp->save(false);
        }

        $fixture = new Fixture();
        $fixture->competition_id = $comp->id;
        $fixture->home_team_id   = $homeTeamId;
        $fixture->away_team_id   = $awayTeamId;
        $fixture->match_date     = time() - 60;
        $fixture->status         = Fixture::STATUS_PLAYING;
        $fixture->home_score     = 0;
        $fixture->away_score     = 0;
        $fixture->save(false);

        $this->stdout(str_repeat('─', 60) . "\n");
        $this->stdout("AMICHEVOLE: {$home->name} vs {$away->name}\n");
        $this->stdout(str_repeat('─', 60) . "\n");

        /** @var \app\components\MatchEngine $engine */
        $engine = Yii::$app->matchEngine;

        for ($tick = 0; $tick < 600; $tick++) {
            $events = $engine->advanceTick($fixture);
            foreach ($events as $event) {
                $icon   = $this->iconFor($event->type);
                $detail = $event->getDetailArray();
                $suffix = '';
                if ($event->type === 'goal' && isset($detail['home_score'])) {
                    $suffix = " → {$detail['home_score']}:{$detail['away_score']}";
                }
                $this->stdout(sprintf(
                    "  %2d' %s %-20s [%s]%s\n",
                    $event->minute, $icon, $event->type, $event->team_side, $suffix
                ));
            }
            $state = MatchState::findOne(['fixture_id' => $fixture->id]);
            if ($state && $state->phase === MatchState::PHASE_FINISHED) {
                break;
            }
        }

        $fixture->refresh();
        $this->stdout(str_repeat('─', 60) . "\n");
        $this->stdout("RISULTATO: {$home->name} {$fixture->home_score} - {$fixture->away_score} {$away->name}\n");
        $this->stdout("Fixture ID: #{$fixture->id} (vedi: /fixture/view?id={$fixture->id})\n");

        return ExitCode::OK;
    }

    /**
     * Schedule a friendly in the next available slot without simulating it.
     * Usage: ./yii game/schedule-friendly <homeTeamId> <awayTeamId>
     */
    public function actionScheduleFriendly(int $homeTeamId, int $awayTeamId): int
    {
        $home = Team::findOne($homeTeamId);
        $away = Team::findOne($awayTeamId);

        if (!$home || !$away) {
            $this->stderr("One or both teams not found.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        if ($homeTeamId === $awayTeamId) {
            $this->stderr("Home and away team must be different.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $slot = FriendlyChallengeService::nextFriendlySlot(null, $homeTeamId, $awayTeamId);
        $comp = FriendlyChallengeService::ensureFriendlyCompetition();

        $fixture = new Fixture();
        $fixture->competition_id = (int) $comp->id;
        $fixture->home_team_id = $homeTeamId;
        $fixture->away_team_id = $awayTeamId;
        $fixture->match_date = $slot;
        $fixture->status = Fixture::STATUS_SCHEDULED;
        $fixture->home_score = 0;
        $fixture->away_score = 0;
        $fixture->language = Fixture::langFromHomeTeam($homeTeamId);
        $fixture->save(false);

        $now = time();
        $challenge = new FriendlyChallenge();
        $challenge->challenger_id = $homeTeamId;
        $challenge->challenged_id = $awayTeamId;
        $challenge->proposed_at = $slot;
        $challenge->status = FriendlyChallenge::STATUS_ACCEPTED;
        $challenge->fixture_id = (int) $fixture->id;
        $challenge->created_at = $now;
        $challenge->responded_at = $now;
        $challenge->save(false);

        $this->stdout(sprintf(
            "Amichevole schedulata: %s vs %s — %s (Fixture #%d, Challenge #%d)\n",
            $home->name,
            $away->name,
            date('Y-m-d H:i', $slot),
            $fixture->id,
            $challenge->id
        ));

        return ExitCode::OK;
    }

    /**
     * Rebuild active formation for every CPU team (daily maintenance job).
     * Usage: ./yii game/refresh-cpu-formations
     */
    public function actionRefreshCpuFormations(): int
    {
        $cpuTeams = Team::find()->where(['is_cpu' => 1, 'is_active' => 1])->orderBy(['id' => SORT_ASC])->all();
        if (empty($cpuTeams)) {
            $this->stdout("No CPU teams found.\n");
            return ExitCode::OK;
        }

        $updated = 0;
        foreach ($cpuTeams as $team) {
            $result = $this->cpuFormationService->ensureTeamReady($team);
            if ($result['updated']) {
                $updated++;
                $this->stdout(sprintf(
                    "[CPU #%d] %-24s -> %s / %s (%d titolari, %s)\n",
                    $team->id,
                    substr((string) $team->name, 0, 24),
                    $result['module'],
                    $result['tactic'],
                    $result['assigned'],
                    $result['difficulty'] ?? 'normal'
                ));
            }
        }

        $this->stdout(sprintf("CPU formations refreshed: %d/%d updated.\n", $updated, count($cpuTeams)));
        return ExitCode::OK;
    }

    /**
     * SIP-0209 #16: schedule ONE cpu.formation_refresh event per CPU team, so each
     * team is refreshed by an independent, memory-isolated, fault-isolated request
     * (like cpu.ai_strategy). Replaces the monolithic all-92-in-one-request pass
     * that OOM'd and left every formation un-refreshed on a single failure.
     *
     * Usage: ./yii game/schedule-cpu-formations
     */
    public function actionScheduleCpuFormations(): int
    {
        $now = time();
        $teamIds = Team::find()->select('id')->where(['is_cpu' => 1, 'is_active' => 1])->column();
        $scheduled = 0;
        foreach ($teamIds as $teamId) {
            $exists = (int) \Yii::$app->db->createCommand(
                "SELECT COUNT(*) FROM {{%orchestrator_event}}
                 WHERE event_type='cpu.formation_refresh' AND aggregate_id=:t AND status='pending'",
                [':t' => (int) $teamId]
            )->queryScalar();
            if ($exists > 0) {
                continue;
            }
            \Yii::$app->db->createCommand()->insert('{{%orchestrator_event}}', [
                'event_type'   => 'cpu.formation_refresh',
                'aggregate_id' => (int) $teamId,
                'payload_json' => null,
                'status'       => 'pending',
                'available_at' => $now + random_int(0, 1800),
                'attempts'     => 0,
                'created_at'   => $now,
            ])->execute();
            $scheduled++;
        }
        $this->stdout("Scheduled {$scheduled} cpu.formation_refresh events.\n");
        return ExitCode::OK;
    }

    /**
     * SIP-0209 #16: refresh a SINGLE CPU team's formation (per-team event handler).
     *
     * Usage: ./yii game/refresh-cpu-formation <teamId>
     */
    public function actionRefreshCpuFormation(int $teamId): int
    {
        $team = Team::findOne(['id' => $teamId, 'is_cpu' => 1, 'is_active' => 1]);
        if (!$team) {
            $this->stdout("Team {$teamId} is not a CPU team; skipped.\n");
            return ExitCode::OK;
        }
        $result = $this->cpuFormationService->ensureTeamReady($team);
        $this->stdout(sprintf(
            "[CPU #%d] %s -> %s / %s (%d titolari)\n",
            $team->id,
            substr((string) $team->name, 0, 24),
            (string) ($result['module'] ?? '?'),
            (string) ($result['tactic'] ?? '?'),
            (int) ($result['assigned'] ?? 0)
        ));
        return ExitCode::OK;
    }

    /**
     * Runs many friendlies instantly (no real-time wait between minutes).
     * Useful for fast regression checks.
     *
     * Usage:
     *   ./yii game/batch-friendly 100
     *   ./yii game/batch-friendly 300 1
     *
     * @param int $count   Number of matches.
     * @param int $cpuOnly 1=only CPU teams, 0=all teams.
     */
    public function actionBatchFriendly(int $count = 100, int $cpuOnly = 1): int
    {
        $count = max(1, min(5000, $count));

        $teamQuery = Team::find()->select('id')->orderBy(['id' => SORT_ASC]);
        if ($cpuOnly === 1) {
            $teamQuery->andWhere(['is_cpu' => 1, 'is_active' => 1, 'user_id' => null]);
        }
        $teamIds = array_map('intval', $teamQuery->column());
        if (count($teamIds) < 2) {
            $this->stderr("Not enough teams to run batch.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $comp = Competition::findOne(['type' => 'friendly']);
        if (!$comp) {
            $comp = new Competition();
            $comp->name = 'Amichevoli';
            $comp->type = 'friendly';
            $comp->season = 1;
            $comp->tier = Competition::TIER_C;
            $comp->group_number = 0;
            $comp->save(false);
        }

        /** @var \app\components\MatchEngine $engine */
        $engine = Yii::$app->matchEngine;

        $nilNil = 0;
        $sumGoals = 0;
        $fail = 0;
        $dist = [];
        $start = microtime(true);

        for ($i = 0; $i < $count; $i++) {
            $homeId = $teamIds[array_rand($teamIds)];
            $awayId = $teamIds[array_rand($teamIds)];
            while ($awayId === $homeId) {
                $awayId = $teamIds[array_rand($teamIds)];
            }

            $home = Team::findOne($homeId);
            $away = Team::findOne($awayId);
            if (!$home || !$away) {
                $fail++;
                continue;
            }

            if ($cpuOnly === 1) {
                $this->ensureCpuTeamReady($home, (int) $comp->id, false);
                $this->ensureCpuTeamReady($away, (int) $comp->id, false);
            }

            $fixture = new Fixture();
            $fixture->competition_id = (int) $comp->id;
            $fixture->home_team_id = (int) $homeId;
            $fixture->away_team_id = (int) $awayId;
            $fixture->match_date = time() - 60;
            $fixture->status = Fixture::STATUS_PLAYING;
            $fixture->home_score = 0;
            $fixture->away_score = 0;
            if (!$fixture->save(false)) {
                $fail++;
                continue;
            }

            if (!$this->simulateFixtureInstant($fixture, $engine)) {
                $fail++;
                continue;
            }

            $fixture->refresh();
            $g = (int) $fixture->home_score + (int) $fixture->away_score;
            $sumGoals += $g;
            $dist[$g] = ($dist[$g] ?? 0) + 1;
            if ((int) $fixture->home_score === 0 && (int) $fixture->away_score === 0) {
                $nilNil++;
            }

            $done = $i + 1;
            if ($done % 10 === 0 || $done === $count) {
                $this->stdout(sprintf("[batch] %d/%d done\n", $done, $count));
            }
        }

        $played = $count - $fail;
        $elapsed = microtime(true) - $start;
        ksort($dist);

        $this->stdout(str_repeat('─', 72) . "\n");
        $this->stdout("BATCH FRIENDLY (instant 1→90)\n");
        $this->stdout("count={$count} played={$played} fail={$fail} cpuOnly={$cpuOnly}\n");
        if ($played > 0) {
            $this->stdout(sprintf(
                "0-0=%d (%.2f%%) avg-goals=%.3f elapsed=%.2fs speed=%.1f match/s\n",
                $nilNil,
                ($nilNil * 100.0) / $played,
                $sumGoals / $played,
                $elapsed,
                $played / max(0.001, $elapsed)
            ));
        }
        $this->stdout("distribution:");
        foreach ($dist as $goals => $n) {
            $this->stdout(" {$goals}:{$n}");
        }
        $this->stdout("\n" . str_repeat('─', 72) . "\n");

        return ExitCode::OK;
    }

    // ───────────────────────────────────────────────────────────────────
    //  Helpers
    // ───────────────────────────────────────────────────────────────────

    private function iconFor(string $type): string
    {
        return match ($type) {
            'goal'             => '⚽',
            'gk_save'          => '🧤',
            'near_miss'        => '💨',
            'substitution'     => '🔄',
            'tactic_change'    => '📋',
            'half_time'        => '🔔',
            'full_time'        => '🏁',
            'second_half_start'=> '▶️ ',
            'kickoff'          => '🎯',
            default            => '·',
        };
    }

    private function ensureCpuTeamReady(Team $team, int $competitionId = 0, bool $verbose = true): void
    {
        if ((int) $team->is_cpu !== 1) {
            return;
        }

        try {
            $result = $this->cpuFormationService->ensureTeamReady($team, $competitionId);
            if ($verbose && $result['updated']) {
                $this->stdout(sprintf(
                    "[CPU auto-form] Team #%d %s -> %s / %s (%d, %s)\n",
                    $team->id,
                    $team->name,
                    $result['module'],
                    $result['tactic'],
                    $result['assigned'],
                    $result['difficulty'] ?? 'normal'
                ));
            }
        } catch (\Throwable $e) {
            Yii::error(
                sprintf('CPU auto-formation failed for team %d: %s', $team->id, $e->getMessage()),
                __METHOD__
            );
        }
    }

    /**
     * Instantly simulates all pending youth (Primavera) fixtures via PHP engine.
     * Triggered by Go orchestrator through queue. No live ticks, no Go worker involvement.
     */
    public function actionRunYouthFixtures(): int
    {
        $now = time();

        // A season rollover may leave an old fixture terminal in match_state but still marked
        // PLAYING. Reconcile metadata only; old-season results must not touch current standings.
        $terminalOldFixtureIds = Fixture::find()
            ->alias('fixture')
            ->innerJoin('{{%competition}} competition', 'competition.id = fixture.competition_id')
            ->innerJoin('{{%match_state}} match_state', 'match_state.fixture_id = fixture.id')
            ->select('fixture.id')
            ->where(['fixture.status' => Fixture::STATUS_PLAYING])
            ->andWhere(['competition.type' => 'youth'])
            ->andWhere('fixture.season < competition.season')
            ->andWhere(['match_state.phase' => MatchState::PHASE_FINISHED])
            ->column();
        foreach ($terminalOldFixtureIds as $fixtureId) {
            try {
                \app\components\FixtureRecoveryService::reconcileTerminal((int) $fixtureId);
                $this->stdout(sprintf("Reconciled terminal old-season youth fixture #%d\n", $fixtureId));
            } catch (\Throwable $e) {
                Yii::warning('Old youth fixture reconciliation failed: ' . $e->getMessage(), __METHOD__);
            }
        }

        // Only recover fixtures stuck in PLAYING for > 5 minutes (real crash, not a concurrent run).
        $staleThreshold = $now - 300;
        $stuckFixtures = Fixture::find()
            ->joinWith('competition', false)
            ->where(['fixture.status' => Fixture::STATUS_PLAYING])
            ->andWhere(['competition.type' => 'youth'])
            ->andWhere('fixture.season = competition.season')
            ->andWhere(['<=', 'fixture.match_date', $staleThreshold])
            ->all();
        foreach ($stuckFixtures as $stuck) {
            $stuck->status = Fixture::STATUS_SCHEDULED;
            $stuck->save(false);
            $this->stdout(sprintf("⚠ Recovered stuck youth fixture #%d\n", $stuck->id));
        }

        $fixtures = Fixture::find()
            ->joinWith('competition', false)
            ->where(['fixture.status' => Fixture::STATUS_SCHEDULED])
            ->andWhere(['<=', 'fixture.match_date', $now])
            ->andWhere(['competition.type' => 'youth'])
            ->andWhere('fixture.season = competition.season')
            ->all();

        if (empty($fixtures)) {
            $this->stdout("No pending youth fixtures.\n");
            return ExitCode::OK;
        }

        /** @var \app\components\MatchEngine $engine */
        $engine = Yii::$app->matchEngine;

        foreach ($fixtures as $fixture) {
            $fixture->status = Fixture::STATUS_PLAYING;
            $fixture->save(false);

            $ok = $this->simulateFixtureInstant($fixture, $engine);

            $fixture->refresh();
            if (!$ok && (int) $fixture->status !== Fixture::STATUS_FINISHED) {
                $hs = (int) ($fixture->home_score ?? 0);
                $as = (int) ($fixture->away_score ?? 0);
                $fixture->status = Fixture::STATUS_FINISHED;
                $fixture->home_score = $hs;
                $fixture->away_score = $as;
                $fixture->save(false);
                if ($fixture->competition_id) {
                    $engine->forceUpdateStandings($fixture, $hs, $as);
                }
            }

            $this->stdout(sprintf(
                "Youth #%d: %s %d–%d %s [%s]\n",
                $fixture->id,
                $fixture->homeTeam->name ?? '?',
                (int) $fixture->home_score,
                (int) $fixture->away_score,
                $fixture->awayTeam->name ?? '?',
                $ok ? 'OK' : 'FORCED'
            ));
        }

        return ExitCode::OK;
    }

    /**
     * SIP-0234: remove double-booked SCHEDULED youth fixtures — where a team already has another
     * scheduled youth match in the same day-slot — keeping the earliest by id. Finished fixtures
     * are left untouched (already counted in the standings). Idempotent; safe to re-run.
     */
    public function actionDedupYouthFixtures(): int
    {
        $fixtures = Fixture::find()
            ->joinWith('competition', false)
            ->where(['competition.type' => 'youth', 'fixture.status' => Fixture::STATUS_SCHEDULED])
            ->orderBy(['fixture.match_date' => SORT_ASC, 'fixture.id' => SORT_ASC])
            ->all();

        $booked = [];
        $deleted = 0;
        foreach ($fixtures as $f) {
            [$dayStart] = \app\components\FixtureScheduleHelper::italianDayBounds((int) $f->match_date);
            $comp = (int) $f->competition_id;
            $keyHome = $comp . ':' . $dayStart . ':' . (int) $f->home_team_id;
            $keyAway = $comp . ':' . $dayStart . ':' . (int) $f->away_team_id;

            if (isset($booked[$keyHome]) || isset($booked[$keyAway])) {
                $f->delete();
                $deleted++;
                continue;
            }
            $booked[$keyHome] = true;
            $booked[$keyAway] = true;
        }

        $this->stdout("Youth fixtures deduped (deleted scheduled double-bookings): {$deleted}\n");

        return ExitCode::OK;
    }

    private function simulateFixtureInstant(Fixture $fixture, \app\components\MatchEngine $engine): bool
    {
        try {
            // Stoppage extends periods; retain a watchdog without truncating normal recovery.
            for ($tick = 0; $tick < 600; $tick++) {
                $engine->advanceTick($fixture);
                $state = MatchState::findOne(['fixture_id' => (int) $fixture->id]);
                if ($state && $state->phase === MatchState::PHASE_FINISHED) {
                    return true;
                }
            }
            return false;
        } catch (\Throwable $e) {
            Yii::error('simulateFixtureInstant failed: ' . $e->getMessage(), __METHOD__);
            return false;
        }
    }
}

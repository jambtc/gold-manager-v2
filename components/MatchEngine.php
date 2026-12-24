<?php

declare(strict_types=1);

namespace app\components;

/**
 * PHP Match Engine — AUTHORIZED USE: Primavera (Youth League) instant simulation only.
 *
 * Do NOT use for official league/cup fixtures or live matches.
 * The Go engine (worker-go/engine/match.go) is the source of truth for all
 * competitive and live fixtures. See docs/match-engine-governance.md.
 */

use app\components\NotificationService;
use app\components\MatchRevenueService;
use app\components\PhysicalHelper;
use app\components\YouthLeagueService;
use app\models\Fixture;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\MatchEvent;
use app\models\MatchState;
use app\models\Player;
use app\models\Standing;
use app\models\Staff;
use app\models\Team;
use Yii;
use yii\base\Component;

/**
 * Tick-based Match Engine.
 *
 * A "tick" == one minute of match time.
 * Orchestrator invokes this engine only for instant Primavera simulation.
 *
 * Character trait modifiers (SIP-0020):
 *   grintoso   → +10% attack when losing
 *   ambizioso  → +5% all stats
 *   egoista    → −5% team midfield but +10% individual shot
 *   fantasioso → +10% midfield creativity (rg/pa)
 *
 * Weather (SIP-0315 phase 3): fixture.weather scales the trained tactic level and the
 * offside-trap level with the same table as the Go engine (MatchWeather constants ↔
 * worker-go/engine/weather.go). The home side's heated pitch halves cold/rain penalties.
 * The Go long-shot factor has no counterpart here: this engine has no long-shot phase.
 */
class MatchEngine extends Component
{
    private ?MatchState $clockState = null;
    // ──────────────────────────────────────────────────────────────────────
    //  PUBLIC API
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Return StrengthProfile v2 for diagnostics and PHP/Go parity checks.
     *
     * @param array<int,array{quadrant_bonus:float,cell_bonus:float}>|null $experienceByPlayer
     * @return array<string,mixed>
     */
    public function diagnosticStrengthProfileV2(
        ?Formation $formation,
        bool $live = true,
        ?array $experienceByPlayer = null
    ): array {
        if ($formation === null) {
            return StrengthProfileV2::evaluate([], $live);
        }

        return FormationStrengthHelper::engineProfileV2(
            $formation->slots,
            $live,
            $experienceByPlayer,
            StaffMatchProfile::forTeamId((int) $formation->team_id),
            (string) ($formation->tactic ?? 'balanced')
        );
    }

    /**
     * Compare two StrengthProfile v2 payloads using mirrored L/C/R lanes.
     * Diagnostic only: match outcomes are unchanged.
     *
     * @param array<string,mixed> $attackerProfile
     * @param array<string,mixed> $defenderProfile
     * @return array<string,mixed>
     */
    public function diagnosticStrengthLaneMatchupV2(
        array $attackerProfile,
        array $defenderProfile,
        string $focusTactic = '',
        float $focusLevel = 0.0
    ): array
    {
        return StrengthLaneMatchupV2::evaluate($attackerProfile, $defenderProfile, $focusTactic, $focusLevel);
    }

    /**
     * Advance the match by one minute (tick).
     * Called by the scheduler once per real minute.
     *
     * @param Fixture $fixture
     * @return MatchEvent[]  Events generated in this tick (may be empty)
     */
    public function advanceTick(Fixture $fixture): array
    {
        $lock = 'gm.match.tick.' . (int) $fixture->id;
        $db = Yii::$app->db;
        if ((int) $db->createCommand('SELECT GET_LOCK(:lock, 0)', [':lock' => $lock])->queryScalar() !== 1) {
            return [];
        }
        $transaction = null;
        try {
            $state = $this->ensureState($fixture);
            if ($state->hasAttribute('pending_tick_effects') && $state->pending_tick_effects !== null) {
                throw new \RuntimeException('Pending Go tick effects must be consumed by the Go engine');
            }
            if ((int) $state->clock_version === 0) {
                return $this->advanceTickUnlocked($fixture, $state);
            }
            $transaction = $db->beginTransaction();
            $db->createCommand('SELECT id FROM {{%match_state}} WHERE fixture_id = :id FOR UPDATE', [':id' => $fixture->id])->queryScalar();
            $state = $this->ensureState($fixture);
            $this->clockState = $state;
            $events = $this->advanceTickUnlocked($fixture, $state);
            $transaction->commit();
            return $events;
        } catch (\Throwable $error) {
            if ($transaction !== null && $transaction->isActive) {
                $transaction->rollBack();
            }
            throw $error;
        } finally {
            $this->clockState = null;
            $db->createCommand('SELECT RELEASE_LOCK(:lock)', [':lock' => $lock])->queryScalar();
        }
    }

    /** @return MatchEvent[] */
    private function advanceTickUnlocked(Fixture $fixture, MatchState $state): array
    {
        $events = [];

        if ($state->phase === 'finished') {
            return [];
        }
        $this->depthConfigForMatch($state, 'home');
        $this->depthConfigForMatch($state, 'away');

        // Kick-off
        if ($state->phase === 'not_started') {
            $this->snapshotKickoffFormations($state);
            $this->persistKickoffStrengthProfiles($state);

            // SIP-0083: snapshot effort_level from formation to match_state
            if ($state->home_formation_id) {
                $hf = Formation::findOne($state->home_formation_id);
                $state->home_effort_level = (int)($hf->effort_level ?? 50);
            }
            if ($state->away_formation_id) {
                $af = Formation::findOne($state->away_formation_id);
                $state->away_effort_level = (int)($af->effort_level ?? 50);
            }
            MatchKitService::freeze($fixture, $state);
            // SIP-0315: a youth fixture that reaches kickoff without weather gets it now.
            MatchWeather::ensureFor($fixture);
            $kickoffSide = $this->kickoffSideForFixture((int) $fixture->id);
            $kickoffTeam = $kickoffSide === 'away'
                ? ((string) ($fixture->awayTeam->name ?? Yii::t('app', 'Away')))
                : ((string) ($fixture->homeTeam->name ?? Yii::t('app', 'Home')));
            $state->phase = 'first_half';
            $state->current_minute = (int) $state->clock_version > 0 ? 0 : 1;
            $events[] = $this->saveEvent($fixture, (int) $state->current_minute, 'kickoff', $kickoffSide, null, [
                'kickoff_team' => $kickoffTeam,
            ]);
            $state->save(false);
            return $events;
        }

        $min = $state->current_minute;

        if ((int) $state->clock_version > 0) {
            MatchClock::sync($state);
            if (MatchClock::periodEnd($state->phase) !== 0) { $this->queueCpuLiveActions($fixture, $state, (int) $min); }
            $cancelledSubstitutions = [];
            $substitutionEvents = SubstitutionSequence::tick($fixture, $state, $cancelledSubstitutions);
            if ($substitutionEvents !== null) { return $substitutionEvents; }
            $events = array_merge($events, $cancelledSubstitutions);
        }

        if ($state->phase === MatchState::PHASE_EXTRA_TIME_WAIT) {
            $state->half_time_ticks++;
            if ($state->half_time_ticks >= $this->phasePauseTicks('GM_EXTRA_TIME_PAUSE_TICKS', 3)) {
                $state->phase = MatchState::PHASE_EXTRA_TIME;
                $state->current_minute = (int) $state->clock_version > 0 ? 90 : 91;
                $events[] = $this->saveEvent($fixture, 90, 'extra_time_start', 'home', null, [
                    'description' => Yii::t('app', 'Extra time begins. Thirty minutes remain to find a winner.'),
                ]);
            }
            $state->save(false);
            return $events;
        }

        // Half-time window: 15 pause ticks
        if ($state->phase === 'half_time') {
            // Interval commands are match events at 45', before second-half kickoff.
            $events = array_merge($events, $this->applyPendingActions($fixture, $state, 45, false));
            $state->half_time_ticks++;
            if ($state->half_time_ticks >= 15) {
                $firstKickoffSide = $this->kickoffSideForFixture((int) $fixture->id);
                $secondHalfSide = $this->oppositeSide($firstKickoffSide);
                $secondKickoffTeam = $secondHalfSide === 'away'
                    ? ((string) ($fixture->awayTeam->name ?? Yii::t('app', 'Away')))
                    : ((string) ($fixture->homeTeam->name ?? Yii::t('app', 'Home')));
                $state->phase = 'second_half';
                $state->current_minute = 45; // next tick increments to 46 (first second-half minute)
                MatchClock::sync($state);
                $events[] = $this->saveEvent($fixture, 45, 'second_half_start', $secondHalfSide, null, [
                    'kickoff_team' => $secondKickoffTeam,
                ]);
            }
            $state->save(false);
            return $events;
        }

        if ($state->phase === MatchState::PHASE_EXTRA_TIME_HALF_TIME) {
            $events = array_merge($events, $this->applyPendingActions($fixture, $state, 105, false));
            $state->half_time_ticks++;
            if ($state->half_time_ticks >= $this->phasePauseTicks('GM_EXTRA_TIME_PAUSE_TICKS', 3)) {
                $state->phase = MatchState::PHASE_EXTRA_TIME_SECOND;
                $state->current_minute = (int) $state->clock_version > 0 ? 105 : 106;
                $events[] = $this->saveEvent($fixture, 105, 'extra_time_second_half_start', 'home', null, [
                    'description' => Yii::t('app', 'The second period of extra time begins. Fifteen minutes remain.'),
                ]);
            }
            $state->save(false);
            return $events;
        }

        if ($state->phase === MatchState::PHASE_SHOOTOUT_WAIT) {
            $state->half_time_ticks++;
            if ($state->half_time_ticks >= $this->phasePauseTicks('GM_SHOOTOUT_PAUSE_TICKS', 3)) {
                $state->phase = MatchState::PHASE_SHOOTOUT;
                $state->half_time_ticks = $this->phpShootoutEventProgress((int) $fixture->id);
                if (!MatchEvent::find()->where([
                    'fixture_id' => (int) $fixture->id,
                    'type' => 'penalty_shootout_start',
                ])->exists()) {
                    $fixture->home_penalties = 0;
                    $fixture->away_penalties = 0;
                    $fixture->save(false, ['home_penalties', 'away_penalties']);
                    $events[] = $this->startPhpShootout($fixture);
                }
            }
            $state->save(false);
            return $events;
        }

        if ($state->phase === MatchState::PHASE_SHOOTOUT) {
            [$complete, $shootoutEvents] = $this->advancePhpShootoutTick($fixture, $state);
            $events = array_merge($events, $shootoutEvents);
            if ($complete) {
                $this->finishPhpFixture($fixture, $state, 120, $events);
            }
            $state->save(false);
            return $events;
        }

        $clockClose = false;
        if ((int) $state->clock_version > 0) {
            MatchClock::sync($state);
            if ($state->restart_goal_id !== null) {
                MatchClock::advance($state);
                $side = (string) $state->restart_side;
                $team = $side === 'home' ? $fixture->homeTeam : $fixture->awayTeam;
                $events = $this->applyPendingActions($fixture, $state, (int) $state->current_minute, false, false);
                $events[] = $this->saveEvent($fixture, (int) $state->current_minute, 'goal_restart', $side, null, [
                    'description' => Yii::t('app', '{team} restart from the centre after conceding.', ['team' => $team->name]),
                    'source_event_id' => (int) $state->restart_goal_id,
                    'attack_side' => $side, 'attack_lane' => 'c', 'ball_position' => 50,
                ]);
                $state->restart_goal_id = null;
                $state->restart_side = null;
                $state->save(false);
                return $events;
            }
            if ((int) $state->current_minute >= MatchClock::periodEnd($state->phase)) {
                $pendingSetPiece = false;
                foreach (['pending_home_actions', 'pending_away_actions'] as $field) {
                    foreach (json_decode((string) $state->$field, true) ?: [] as $action) {
                        $pendingSetPiece = $pendingSetPiece || ($action['type'] ?? '') === 'set_piece';
                    }
                }
                if ($pendingSetPiece) {
                    $events = $this->applyPendingActions($fixture, $state, (int) $state->current_minute, false);
                    MatchClock::sync($state);
                    $state->save(false);
                    return $events;
                }
            }
            $clockClose = MatchClock::ready($state);
            if (!$clockClose) {
                MatchClock::advance($state);
            }
            $min = (int) $state->current_minute;
        }
        if (!$clockClose) {
            $events = array_merge($events, $this->applyPendingActions($fixture, $state, $min));
            $setPieceResolved = $this->hasSetPieceResolution($events);

            if (!$setPieceResolved) {
                $homeTotals = $this->computeTeamTotals($fixture->homeTeam, $state->homeFormation, $state, 'home');
                $awayTotals = $this->computeTeamTotals($fixture->awayTeam, $state->awayFormation, $state, 'away');
                $homeStaffProfile = StaffMatchProfile::forTeamId((int) $fixture->home_team_id);
                $awayStaffProfile = StaffMatchProfile::forTeamId((int) $fixture->away_team_id);

                // SIP-0215 phase 4: canonical technical staff profile, applied once.
                $homeTotals = $this->applyStaffProfileToTotals($homeTotals, $homeStaffProfile);
                $awayTotals = $this->applyStaffProfileToTotals($awayTotals, $awayStaffProfile);

                // SIP-0024: half-time morale — trailing team gets +5% in second half
                if ($state->phase === 'second_half') {
                    if ($state->home_score < $state->away_score) {
                        $homeTotals = array_map(fn($v) => is_array($v) ? $v : (int) round($v * 1.05), $homeTotals);
                    }
                    if ($state->away_score < $state->home_score) {
                        $awayTotals = array_map(fn($v) => is_array($v) ? $v : (int) round($v * 1.05), $awayTotals);
                    }
                }

                // SIP-0038: apply tactical training modifiers
                $homeTactics = $this->loadTactics($fixture->home_team_id);
                $awayTactics = $this->loadTactics($fixture->away_team_id);

                $events = array_merge($events, $this->resolveTick(
                    $fixture,
                    $state,
                    $homeTotals,
                    $awayTotals,
                    $min,
                    $homeTactics,
                    $awayTactics,
                    $state->homeFormation,
                    $state->awayFormation,
                    $homeStaffProfile,
                    $awayStaffProfile
                ));
            }
        }
        if ((int) $state->clock_version === 0) {
            $state->current_minute++;
        } else {
            MatchClock::sync($state);
            if (!MatchClock::ready($state)) {
                $state->save(false);
                return $events;
            }
        }

        // Use >= 45 (not ===) so the window is not missed even if one save fails
        if ($min >= 45 && $min < 47 && $state->phase === 'first_half') {
            $state->phase = 'half_time';
            $state->current_minute = 45;
            // Avoid duplicate half_time events if the engine retries
            $alreadyHT = \app\models\MatchEvent::find()
                ->where(['fixture_id' => $fixture->id, 'type' => 'half_time'])
                ->exists();
            if (!$alreadyHT) {
                $events[] = $this->saveEvent($fixture, 45, 'half_time', 'home', null, [
                    'home' => $state->home_score,
                    'away' => $state->away_score,
                ]);
            }
        } elseif ($min >= 90 && in_array($state->phase, ['first_half', 'second_half'], true)) {
            if ($this->fixtureRequiresWinner($fixture)
                && (int) $state->home_score === (int) $state->away_score) {
                $state->phase = MatchState::PHASE_EXTRA_TIME_WAIT;
                $state->current_minute = 90;
                $state->half_time_ticks = 0;
                $events[] = $this->saveEvent($fixture, 90, 'extra_time_interval', 'home', null, [
                    'home' => $state->home_score,
                    'away' => $state->away_score,
                    'description' => Yii::t('app', 'Level after 90 minutes. The teams catch their breath while extra time approaches.'),
                ]);
            } else {
                $this->finishPhpFixture($fixture, $state, $min, $events);
            }
        } elseif ($min >= 105 && $state->phase === MatchState::PHASE_EXTRA_TIME) {
            $state->phase = MatchState::PHASE_EXTRA_TIME_HALF_TIME;
            $state->current_minute = 105;
            $state->half_time_ticks = 0;
            $events[] = $this->saveEvent($fixture, 105, 'extra_time_half_time', 'home', null, [
                'description' => Yii::t('app', "End of the first period of extra time. The teams change ends at 105 minutes."),
            ]);
        } elseif ($min >= 120 && in_array($state->phase, [MatchState::PHASE_EXTRA_TIME, MatchState::PHASE_EXTRA_TIME_SECOND], true)) {
            if ((int) $state->home_score === (int) $state->away_score) {
                $state->phase = MatchState::PHASE_SHOOTOUT_WAIT;
                $state->current_minute = 120;
                $state->half_time_ticks = 0;
                $events[] = $this->saveEvent($fixture, 120, 'penalty_shootout_wait', 'home', null, [
                    'description' => Yii::t('app', 'Still level after extra time. The penalty takers gather: the shootout is moments away.'),
                ]);
            } else {
                $this->finishPhpFixture($fixture, $state, $min, $events);
            }
        }

        $state->save(false);
        return $events;
    }

    /** @param MatchEvent[] $events */
    private function finishPhpFixture(Fixture $fixture, MatchState $state, int $minute, array &$events): void
    {
        $state->phase = MatchState::PHASE_FINISHED;
        $already = MatchEvent::find()->where(['fixture_id' => $fixture->id, 'type' => 'full_time'])->exists();
        if ($already) {
            return;
        }
        $events[] = $this->saveEvent($fixture, $minute, 'full_time', 'home', null, [
            'home' => $state->home_score,
            'away' => $state->away_score,
            'home_penalties' => $fixture->home_penalties,
            'away_penalties' => $fixture->away_penalties,
        ]);
        $this->finalizeMatch($fixture, $state);
    }

    private function fixtureRequiresWinner(Fixture $fixture): bool
    {
        return self::competitionRequiresWinner(
            (string) $fixture->competition->type,
            (int) $fixture->play_to_penalties
        );
    }

    private function phasePauseTicks(string $envName, int $fallback): int
    {
        $raw = getenv($envName);
        if ($raw === false || trim($raw) === '' || !ctype_digit(trim($raw))) {
            return $fallback;
        }
        return max(1, min(120, (int) trim($raw)));
    }

    public static function competitionRequiresWinner(string $competitionType, int $playToPenalties): bool
    {
        return $competitionType === \app\models\Competition::TYPE_CUP
            || ($competitionType === \app\models\Competition::TYPE_FRIENDLY && $playToPenalties === 1);
    }

    private function startPhpShootout(Fixture $fixture): MatchEvent
    {
        $firstSide = ((int) $fixture->id % 2 === 0) ? 'away' : 'home';
        $firstTeam = $firstSide === 'home' ? $fixture->homeTeam->name : $fixture->awayTeam->name;
        return $this->saveEvent($fixture, 120, 'penalty_shootout_start', $firstSide, null, [
            'first_side' => $firstSide,
            'first_team' => $firstTeam,
            'description' => Yii::t('app', 'The shootout begins. {team} will take the first penalty.', [
                'team' => $firstTeam,
            ]),
        ]);
    }

    /** @return array{0:bool,1:MatchEvent[]} */
    private function advancePhpShootoutTick(Fixture $fixture, MatchState $state): array
    {
        [$finalHome, $finalAway, $kicks] = $this->phpShootoutPlan($fixture, $state);
        $progress = max(
            0,
            (int) $state->half_time_ticks,
            $this->phpShootoutEventProgress((int) $fixture->id)
        );
        $state->half_time_ticks = $progress;
        $step = $this->phpShootoutTickStep($progress, count($kicks));
        $kickIndex = $step['kick_index'];

        if ($step['complete']) {
            if (!MatchEvent::find()->where(['fixture_id' => $fixture->id, 'type' => 'penalty_shootout'])->exists()) {
                $fixture->home_penalties = $finalHome;
                $fixture->away_penalties = $finalAway;
                $fixture->save(false, ['home_penalties', 'away_penalties']);
                $event = $this->saveEvent($fixture, 120, 'penalty_shootout', 'home', null, [
                    'home_penalties' => $finalHome,
                    'away_penalties' => $finalAway,
                ]);
                return [true, [$event]];
            }
            return [true, []];
        }

        $kick = $kicks[$kickIndex];
        $state->half_time_ticks = $progress + 1;
        if ($step['announce']) {
            $teamName = $kick['side'] === 'home' ? $fixture->homeTeam->name : $fixture->awayTeam->name;
            $event = $this->saveEvent($fixture, 120, 'penalty_shootout_taker', $kick['side'], (int) $kick['taker']->id, [
                'sequence' => $kick['sequence'], 'round' => $kick['round'],
                'player_id' => $kick['taker']->id, 'player_name' => $kick['taker']->name,
                'gk_id' => $kick['keeper']->id, 'gk_name' => $kick['keeper']->name,
                'sudden_death' => $kick['sudden_death'],
                'description' => Yii::t('app', '{player} walks to the spot for {team} and places the ball.', [
                    'player' => $kick['taker']->name, 'team' => $teamName,
                ]),
            ]);
            return [false, [$event]];
        }

        $eventType = 'penalty_shootout_goal';
        $eventPlayer = $kick['taker'];
        $description = Yii::t('app', '{player} scores. The shootout is now {home}-{away}.', [
            'player' => $kick['taker']->name, 'home' => $kick['home'], 'away' => $kick['away'],
        ]);
        if ($kick['outcome'] === 'saved') {
            $eventType = 'penalty_shootout_saved';
            $eventPlayer = $kick['keeper'];
            $description = Yii::t('app', '{keeper} saves from {player}! The shootout remains {home}-{away}.', [
                'keeper' => $kick['keeper']->name, 'player' => $kick['taker']->name,
                'home' => $kick['home'], 'away' => $kick['away'],
            ]);
        } elseif ($kick['outcome'] === 'missed') {
            $eventType = 'penalty_shootout_miss';
            $description = Yii::t('app', '{player} misses the target! The shootout remains {home}-{away}.', [
                'player' => $kick['taker']->name, 'home' => $kick['home'], 'away' => $kick['away'],
            ]);
        }

        $fixture->home_penalties = $kick['home'];
        $fixture->away_penalties = $kick['away'];
        $fixture->save(false, ['home_penalties', 'away_penalties']);
        $event = $this->saveEvent($fixture, 120, $eventType, $kick['side'], (int) $eventPlayer->id, [
            'sequence' => $kick['sequence'], 'round' => $kick['round'], 'outcome' => $kick['outcome'],
            'player_id' => $kick['taker']->id, 'player_name' => $kick['taker']->name,
            'gk_id' => $kick['keeper']->id, 'gk_name' => $kick['keeper']->name,
            'home_penalties' => $kick['home'], 'away_penalties' => $kick['away'],
            'sudden_death' => $kick['sudden_death'],
            'description' => $description,
        ]);
        return [false, [$event]];
    }

    /** @return array{kick_index:int,announce:bool,complete:bool} */
    private function phpShootoutTickStep(int $progress, int $kickCount): array
    {
        $progress = max(0, $progress);
        $kickIndex = intdiv($progress, 2);
        return [
            'kick_index' => $kickIndex,
            'announce' => $progress % 2 === 0 && $kickIndex < $kickCount,
            'complete' => $kickIndex >= $kickCount,
        ];
    }

    private function phpShootoutEventProgress(int $fixtureId): int
    {
        $takers = (int) MatchEvent::find()->where([
            'fixture_id' => $fixtureId,
            'type' => 'penalty_shootout_taker',
        ])->count();
        $results = (int) MatchEvent::find()->where([
            'fixture_id' => $fixtureId,
            'type' => ['penalty_shootout_goal', 'penalty_shootout_saved', 'penalty_shootout_miss'],
        ])->count();

        return ($results * 2) + ($takers > $results ? 1 : 0);
    }

    /** @return array{0:int,1:int,2:array<int,array<string,mixed>>} */
    private function phpShootoutPlan(Fixture $fixture, MatchState $state): array
    {
        [$homeTakers, $homeKeeper] = $this->phpShootoutLineup($fixture, $state, 'home');
        [$awayTakers, $awayKeeper] = $this->phpShootoutLineup($fixture, $state, 'away');
        $eligible = min(count($homeTakers), count($awayTakers));
        $homeTakers = array_slice($homeTakers, 0, $eligible);
        $awayTakers = array_slice($awayTakers, 0, $eligible);
        if ($eligible === 0) {
            $homeTakers = [$homeKeeper];
            $awayTakers = [$awayKeeper];
        }

        $firstSide = ((int) $fixture->id % 2 === 0) ? 'away' : 'home';
        $kicks = [];
        $home = $away = $homeTaken = $awayTaken = 0;
        for ($sequence = 1; $sequence <= 100; $sequence++) {
            $side = $sequence % 2 === 1 ? $firstSide : ($firstSide === 'home' ? 'away' : 'home');
            $isHome = $side === 'home';
            $taken = $isHome ? $homeTaken : $awayTaken;
            $takers = $isHome ? $homeTakers : $awayTakers;
            $keeper = $isHome ? $awayKeeper : $homeKeeper;
            $taker = $takers[$taken % count($takers)];
            $round = $taken + 1;
            $chance = $this->phpShootoutGoalChance($taker, $keeper);
            $goalRoll = $this->deterministicShootoutRoll((int) $fixture->id, $sequence, 'goal');
            $saveRoll = $this->deterministicShootoutRoll((int) $fixture->id, $sequence, 'save');
            $outcome = 'goal';
            if ($goalRoll >= $chance) {
                $saveShare = max(0.35, min(0.88, 0.55 + (((int) $keeper->skill_po - 50) * 0.004)
                    + ($this->playerTalentLevel($keeper, 'riflessi') * 0.05)));
                $outcome = $saveRoll < $saveShare ? 'saved' : 'missed';
            }
            if ($isHome) {
                $homeTaken++;
                $home += $outcome === 'goal' ? 1 : 0;
            } else {
                $awayTaken++;
                $away += $outcome === 'goal' ? 1 : 0;
            }

            $kicks[] = [
                'sequence' => $sequence, 'round' => $round, 'side' => $side,
                'taker' => $taker, 'keeper' => $keeper, 'outcome' => $outcome,
                'home' => $home, 'away' => $away,
                'sudden_death' => $homeTaken > 5 || $awayTaken > 5,
            ];

            if ($this->phpShootoutIsDecided($home, $away, $homeTaken, $awayTaken)) {
                break;
            }
        }
        return [$home, $away, $kicks];
    }

    private function phpShootoutIsDecided(int $home, int $away, int $homeTaken, int $awayTaken): bool
    {
        if ($homeTaken < 5 || $awayTaken < 5) {
            $remainingHome = max(0, 5 - $homeTaken);
            $remainingAway = max(0, 5 - $awayTaken);
            return $home > $away + $remainingAway || $away > $home + $remainingHome;
        }

        return $homeTaken === $awayTaken && $home !== $away;
    }

    /** @return array{0:Player[],1:Player} */
    private function phpShootoutLineup(Fixture $fixture, MatchState $state, string $side): array
    {
        $formation = $side === 'home' ? $state->homeFormation : $state->awayFormation;
        if ($formation === null) {
            throw new \RuntimeException("Missing {$side} formation for fixture {$fixture->id} shootout.");
        }
        $unavailable = MatchEvent::find()->select('player_id')->where([
            'fixture_id' => (int) $fixture->id,
            'team_side' => $side,
            'type' => ['red_card', 'injury'],
        ])->andWhere(['not', ['player_id' => null]])->column();
        $players = [];
        $keeper = null;
        foreach ($formation->slots as $slot) {
            $player = $slot->player;
            if (!$player || !PitchZoneHelper::isOnPitch((int) $slot->zone)
                || in_array((int) $player->id, array_map('intval', $unavailable), true)) {
                continue;
            }
            if ($player->position === 'GK') {
                $keeper = $player;
            } else {
                $players[] = $player;
            }
        }
        if ($keeper === null && $players !== []) {
            $keeper = $players[0];
        }
        if ($keeper === null) {
            throw new \RuntimeException("No eligible {$side} player for fixture {$fixture->id} shootout.");
        }
        $designated = (int) $formation->penalty_player_id;
        usort($players, function (Player $a, Player $b) use ($designated): int {
            if ((int) $a->id === $designated) return -1;
            if ((int) $b->id === $designated) return 1;
            $score = fn(Player $p): float => ((int) $p->skill_tr * 0.35) + ((int) $p->skill_tc * 0.25)
                + ((int) $p->skill_cp * 0.30) + ((int) $p->experience * 0.10)
                + (($this->playerTalentLevel($p, 'freddezza') + $this->playerTalentLevel($p, 'calci_piazzati')) * 3.0);
            return $score($b) <=> $score($a) ?: ((int) $a->id <=> (int) $b->id);
        });
        return [$players, $keeper];
    }

    private function phpShootoutGoalChance(Player $taker, Player $keeper): float
    {
        // Shootouts are individual duels: style, tactical focus and effort must
        // never enter this calculation.
        $quality = (((int) $taker->skill_tr * 0.35) + ((int) $taker->skill_tc * 0.25)
            + ((int) $taker->skill_cp * 0.30) + ((int) $taker->experience * 0.10)
            + (($this->playerTalentLevel($taker, 'freddezza') + $this->playerTalentLevel($taker, 'calci_piazzati')) * 3.0)) / 100.0;
        return max(0.55, min(0.88, 0.60 + ($quality * 0.22)
            - (((int) $keeper->skill_po - 50) * 0.0012)
            - ($this->playerTalentLevel($keeper, 'riflessi') * 0.015)));
    }

    private function deterministicShootoutRoll(int $fixtureId, int $sequence, string $purpose): float
    {
        return ((int) sprintf('%u', crc32("{$fixtureId}:{$sequence}:{$purpose}")) % 10000) / 10000;
    }

    /**
     * Return all events for a fixture since a given minute (for live polling).
     *
     * @param int $fixtureId
     * @param int $sinceMimute
     * @return MatchEvent[]
     */
    public function getEventsSince(int $fixtureId, int $sinceMinute): array
    {
        return MatchEvent::find()
            ->where(['fixture_id' => $fixtureId])
            ->andWhere(['>=', 'minute', $sinceMinute])
            ->orderBy(['minute' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
    }

    /**
     * Queue a substitution from the manager for processing on the next tick.
     *
     * @param Fixture $fixture
     * @param string  $side  'home' or 'away'
     * @param int     $outPlayerId
     * @param int     $inPlayerId
     */
    public function queueSubstitution(Fixture $fixture, string $side, int $outPlayerId, int $inPlayerId): bool
    {
        $state = $this->ensureState($fixture);
        $field = "pending_{$side}_actions";
        $actions = json_decode($state->$field ?? '[]', true);

        $subsField = "{$side}_subs_used";
        if ($state->$subsField >= 3) {
            return false; // max 3 subs
        }

        $actions[] = ['type' => 'substitution', 'out' => $outPlayerId, 'in' => $inPlayerId];
        $state->$field = json_encode($actions);
        return $state->save();
    }

    /**
     * Queue a tactic change from the manager.
     *
     * @param Fixture $fixture
     * @param string  $side     'home' or 'away'
     * @param string  $tactic   New tactic name
     * @param string  $marking  New marking type
     */
    public function queueTacticChange(Fixture $fixture, string $side, string $tactic, string $marking): bool
    {
        $state = $this->ensureState($fixture);
        $field = "pending_{$side}_actions";
        $actions = json_decode($state->$field ?? '[]', true);
        // SIP-0240: attach the changing side's head-coach name for the commentary line.
        $teamId = $side === 'home' ? (int) $fixture->home_team_id : (int) $fixture->away_team_id;
        $coach = Staff::find()->where(['team_id' => $teamId, 'role' => Staff::ROLE_HEAD_COACH])->one();
        $actions[] = [
            'type' => 'tactic_change',
            'tactic' => $tactic,
            'marking' => $marking,
            'coach' => $coach ? (string) $coach->name : '',
        ];
        $state->$field = json_encode($actions);
        return $state->save();
    }

    // ──────────────────────────────────────────────────────────────────────
    //  INTERNAL — TICK RESOLUTION
    // ──────────────────────────────────────────────────────────────────────

    /**
     * The core 5-step action pipeline for one minute.
     *
     *  1. Midfield duel           (cn/rg/pa based)
     *  2. Determine attack side   (L / C / R)
     *  3. Attack vs Defence       (tr/cr vs df/cn)
     *  4. Shot quality vs GK      (tc/tr vs po)
     *  5. Near-miss / goal        (small random final roll)
     */
    protected function getActivePlayer(Fixture $fixture, MatchState $state, string $side, string $roleGroup): ?\app\models\Player
    {
        $formation = $side === 'home' ? $state->homeFormation : $state->awayFormation;
        $unavailable = $this->unavailablePlayerIds((int) $fixture->id, $side);
        $candidates = [];

        if ($formation) {
            foreach ($formation->slots as $slot) {
                if (!$slot->player || !PitchZoneHelper::isOnPitch((int) $slot->zone)
                    || isset($unavailable[(int) $slot->player_id]))
                    continue;
                $player = $slot->player;

                if ($roleGroup === 'GK' && $player->position === 'GK') {
                    return $player;
                }
                if ($roleGroup === 'FW' && in_array($player->position, ['FW', 'WG', 'AM'], true)) {
                    $candidates[] = $player;
                }
                if ($roleGroup === 'MF' && in_array($player->position, ['MF', 'DM', 'AM'])) {
                    $candidates[] = $player;
                }
                if ($roleGroup === 'DF' && in_array($player->position, ['DF', 'DM'])) {
                    $candidates[] = $player;
                }
            }
        }

        if (!empty($candidates)) {
            return $candidates[array_rand($candidates)];
        }

        return null;
    }

    /**
     * Open-play scorer distribution: FW/WG 60%, MF 30%, DF 10%.
     * Selection is restricted to current on-pitch outfield players.
     */
    protected function getWeightedActiveScorer(Fixture $fixture, MatchState $state, string $side, ?int $excludeId = null): ?Player
    {
        $formation = $side === 'home' ? $state->homeFormation : $state->awayFormation;
        if (!$formation) {
            return $this->getActivePlayer($fixture, $state, $side, 'FW');
        }

        $roll = mt_rand(1, 100);
        $role = $roll <= 60 ? 'FW' : ($roll <= 90 ? 'MF' : 'DF');
        $all = [];
        $preferred = [];
        $unavailable = $this->unavailablePlayerIds((int) $fixture->id, $side);

        foreach ($formation->slots as $slot) {
            if (!$slot->player || !PitchZoneHelper::isOnPitch((int) $slot->zone)
                || isset($unavailable[(int) $slot->player_id])) {
                continue;
            }
            $player = $slot->player;
            if ($player->position === 'GK' || ($excludeId && (int) $player->id === $excludeId)) {
                continue;
            }
            $all[] = $player;
            if (($role === 'FW' && in_array($player->position, ['FW', 'WG', 'AM'], true))
                || ($role === 'MF' && in_array($player->position, ['MF', 'DM', 'AM'], true))
                || ($role === 'DF' && in_array($player->position, ['DF', 'DM'], true))) {
                $preferred[] = $player;
            }
        }

        $pool = $preferred ?: $all;
        return $pool ? $pool[array_rand($pool)] : null;
    }

    protected function resolveTick(
        Fixture $fixture,
        MatchState $state,
        array $home,
        array $away,
        int $min,
        array $homeTactics = [],
        array $awayTactics = [],
        ?Formation $homeFormation = null,
        ?Formation $awayFormation = null,
        ?array $homeStaffProfile = null,
        ?array $awayStaffProfile = null
    ): array
    {
        $events = [];

        // ── SIP-0041: Cards (yellow/red) ──
        $events = array_merge($events, $this->resolveCards($fixture, $state, $min));

        // ── SIP-0040: Injuries ──
        $events = array_merge($events, $this->resolveInjuries($fixture, $state, $min));

        // SIP-0315 phase 3: same pitch effect as the Go engine; only the home side can
        // play on its own heated pitch.
        $weatherCode = MatchWeather::simulationCode($fixture->weather);
        $homeHeatedPitch = $this->homeHeatedPitch($fixture);
        $homeProfile = $this->buildFormationTacticProfile($homeFormation, $homeTactics, $homeStaffProfile, $weatherCode, $homeHeatedPitch);
        $awayProfile = $this->buildFormationTacticProfile($awayFormation, $awayTactics, $awayStaffProfile, $weatherCode, false);
        $homeTalents = $this->teamActionTalentLevels($homeFormation, $fixture, 'home');
        $awayTalents = $this->teamActionTalentLevels($awayFormation, $fixture, 'away');

        // ── Step 1: Midfield duel + lancio lungo bypass (SIP-0038) ──
        // Only the team's trained_tactic gives the bypass — other trained levels give no effect.
        $homeBypassChance = $homeProfile['focus_tactic'] === 'lancio_lungo'
            ? min(100, (int) round(($homeProfile['focus_level'] * 0.20 * $homeProfile['longball_mult']) + (($homeTalents['velocita'] ?? 0) * 1.5)))
            : 0;
        $awayBypassChance = $awayProfile['focus_tactic'] === 'lancio_lungo'
            ? min(100, (int) round(($awayProfile['focus_level'] * 0.20 * $awayProfile['longball_mult']) + (($awayTalents['velocita'] ?? 0) * 1.5)))
            : 0;
        $homeBypass = $homeBypassChance > 0 && mt_rand(1, 100) <= $homeBypassChance;
        $awayBypass = $awayBypassChance > 0 && mt_rand(1, 100) <= $awayBypassChance;

        $forcedBypass = false;
        if ($homeBypass xor $awayBypass) {
            $attSide = $homeBypass ? 'home' : 'away';
            $forcedBypass = true;
        } elseif ($homeBypass && $awayBypass) {
            $attSide = ($homeProfile['focus_level'] >= $awayProfile['focus_level'])
                ? (mt_rand(0, 100) < 55 ? 'home' : 'away')
                : (mt_rand(0, 100) < 55 ? 'away' : 'home');
            $forcedBypass = true;
        } else {
            $homeMid = (int)((($home['cn'] * ($home['depth']['cn_mid'] ?? 1.0)) + $home['rg'] + $home['pa'])
                * $homeProfile['mid_mult']
                * (1 + (($homeTalents['velocita'] ?? 0) * 0.02) + (($homeTalents['creativita'] ?? 0) * 0.02)));
            $awayMid = (int)((($away['cn'] * ($away['depth']['cn_mid'] ?? 1.0)) + $away['rg'] + $away['pa'])
                * $awayProfile['mid_mult']
                * (1 + (($awayTalents['velocita'] ?? 0) * 0.02) + (($awayTalents['creativita'] ?? 0) * 0.02)));
            $attSide = $this->duel($homeMid, $awayMid) ? 'home' : 'away';
        }

        $defSide = $attSide === 'home' ? 'away' : 'home';
        // Record the real phase once, independently of sparse narrated outcomes.
        $phaseEvent = new MatchEvent([
            'fixture_id' => (int) $fixture->id, 'minute' => $min,
            'added_minute' => (int) ($this->clockState?->added_minute ?? 0),
            'clock_period_end' => $this->clockState !== null ? MatchClock::periodEnd($state->phase) : 0,
            'type' => 'phase_result', 'team_side' => $attSide,
            'detail' => json_encode(['match_stats' => [
                'version' => 1, 'midfield_winner' => $forcedBypass ? '' : $attSide,
                'attack_side' => $attSide,
            ]]),
        ]);
        $phaseEvent->save(false);
        $atk = $attSide === 'home' ? $home : $away;
        $def = $attSide === 'home' ? $away : $home;
        $atkTactics = $attSide === 'home' ? $homeTactics : $awayTactics;
        $defTactics = $attSide === 'home' ? $awayTactics : $homeTactics;
        $atkFormation = $attSide === 'home' ? $homeFormation : $awayFormation;
        $atkProfile = $attSide === 'home' ? $homeProfile : $awayProfile;
        $defProfile = $attSide === 'home' ? $awayProfile : $homeProfile;
        $atkTalents = $attSide === 'home' ? $homeTalents : $awayTalents;
        $defTalents = $attSide === 'home' ? $awayTalents : $homeTalents;
        $oppSide = $defSide;

        // SIP-0038: fuorigioco trap — negate attack
        // Fine-tune: reduce hard cancellation from offside trap to avoid excess 0-0.
        $offsideChance = (int) (($defTactics['fuorigioco'] ?? 0) * $defProfile['weather_trap_mult'] * 0.10 * $defProfile['offside_mult']);
        if ($defProfile['offside_enabled'] && $offsideChance > 0 && mt_rand(1, 100) <= $offsideChance) {
            return $events;
        }

        // ── Step 2: Attack side (L / C / R) ──
        $side = $this->pickAttackSide($atk);

        // ── Step 3: Attack vs Defence (SIP-0038) ──
        // Tactic effects come exclusively from the profile (no direct overrides).
        $atkForce = (int)(($atk['at_' . $side] + (int)($atk['cr'] * 0.3))
            * $atkProfile['attack_mult']);
        $defForce = (int)((($def['df'] * ($def['depth']['df_def'] ?? 1.0))
            + (int)($def['cn'] * 0.3 * ($def['depth']['cn_def'] ?? 1.0)))
            * $defProfile['def_mult']);
        $headingBonus = $atk['cr'] >= self::averageLaneAttack($atk)
            ? max(0, min(0.09, (($atkTalents['colpo_di_testa'] ?? 0) - ($defTalents['colpo_di_testa'] ?? 0)) * 0.03))
            : 0.0;
        $atkForce = (int) round($atkForce
            * (1 + (($atkTalents['dribbling'] ?? 0) * 0.03))
            * (1 + (($atkTalents['creativita'] ?? 0) * 0.02) + (($atkTalents['visione'] ?? 0) * 0.02))
            * (1 + $headingBonus));
        $defForce = (int) round($defForce * (1 + (($defTalents['marcatura'] ?? 0) * 0.03)));
        $defForce = (int) ($defForce * $this->markingModifier(
            (string) $defProfile['marking'],
            (string) $side,
            (int) $defProfile['marking_level']
        ));

        if (!$this->duel($atkForce, $defForce)) {
            // Save noise events only ~15% of the time — avoids flooding the timeline
            if (mt_rand(1, 100) <= 15) {
                $type = mt_rand(0, 1) === 0 ? 'midfield_duel' : 'attack_attempt';
                $attacker = $this->getActivePlayer($fixture, $state, $attSide, $type === 'midfield_duel' ? 'MF' : 'FW');
                $events[] = $this->saveEvent($fixture, $min, $type, $attSide, $attacker?->id, [
                    'side' => $side,
                    'attacker_name' => $attacker?->name,
                ]);
            }
            return $events;
        }

        // ── Step 4: Tiro vs Portiere ──
        $shotPower = (int) ($atk['tc'] * 0.4 + $atk['tr'] * 0.6);
        // SIP-0090: increased GK weight to reduce conversion rate (avg 4.8→2.8 goals)
        $gkPower = (int) ($def['po'] * 2.00 + $def['df'] * 0.30);

        // SIP-0073: GK height penalty — short GK loses effective po (not persisted)
        $defGk = $this->getActivePlayer($fixture, $state, $defSide, 'GK');
        if ($defGk) {
            $gkHPenalty = PhysicalHelper::gkHeightPenalty((int)($defGk->height_cm ?? 183));
            if ($gkHPenalty > 0) {
                $gkPower = max(0, $gkPower - $gkHPenalty * 2);
            }
        }
        // SIP-0090: floor prevents teams without GK in formation from scoring on every shot
        $gkPower = max(80, $gkPower);
        $shotPower = (int) round($shotPower
            * (1 + (($atkTalents['finalizzazione'] ?? 0) * 0.04) + (($atkTalents['freddezza'] ?? 0) * 0.02)));
        $gkPower = (int) round($gkPower * (1 + (($defTalents['riflessi'] ?? 0) * 0.04)));

        if (!$this->duel($shotPower, $gkPower)) {
            $type = mt_rand(0, 1) === 0 ? 'near_miss' : 'gk_save';
            $shooter = $this->getWeightedActiveScorer($fixture, $state, $attSide);
            $gk = $this->getActivePlayer($fixture, $state, $oppSide, 'GK');

            $events[] = $this->saveEvent($fixture, $min, $type, $attSide, $type === 'gk_save' ? ($gk ? $gk->id : null) : ($shooter ? $shooter->id : null), [
                'side' => $side,
                'shooter_name' => $shooter ? $shooter->name : null,
                'gk_name' => $gk ? $gk->name : null
            ]);
            if (mt_rand(1, 100) <= 30) {
                $events[] = $this->awardSetPiece($fixture, $state, $min, $attSide, 'corner');
            }
            return $events;
        }

        // ── Step 5: possible set-piece award before final precision gate ──
        $setPieceRoll = mt_rand(1, 100);
        if ($setPieceRoll <= 8) {
            $taker = $this->resolveSetPieceTaker($atkFormation, 'penalty')
                ?: $this->getActivePlayer($fixture, $state, $attSide, 'FW');
            $events[] = $this->awardSetPiece($fixture, $state, $min, $attSide, 'penalty', $taker);
            return $events;
        } elseif ($setPieceRoll <= 20) {
            $taker = $this->resolveSetPieceTaker($atkFormation, 'freekick')
                ?: $this->getActivePlayer($fixture, $state, $attSide, 'FW');
            $events[] = $this->awardSetPiece($fixture, $state, $min, $attSide, 'freekick', $taker);
            return $events;
        }

        // SIP-0090: reduced cap to lower avg goals (44→32 start, 70→60 max)
        $precisionCap = min(60, 32 + $this->pressurePrecisionBonus($fixture, $state, $attSide, $min));
        $shooter = $this->getWeightedActiveScorer($fixture, $state, $attSide);

        if (mt_rand(1, 100) > $precisionCap) {
            $events[] = $this->saveEvent($fixture, $min, 'near_miss', $attSide, $shooter ? $shooter->id : null, [
                'side' => $side,
                'shooter_name' => $shooter ? $shooter->name : null,
                'origin' => 'open_play',
            ]);
            return $events;
        }

        // ── GOL ───────────────────────────────────────────────────────
        $scoreField = "{$attSide}_score";
        $state->$scoreField++;
        $scorer = $shooter ?: $this->getActivePlayer($fixture, $state, $attSide, 'FW');

        $assister = null;
        $scorerId = $scorer ? $scorer->id : 0;
        foreach (['MF', 'FW', 'WG', 'DF'] as $tryRole) {
            $candidate = $this->getActivePlayer($fixture, $state, $attSide, $tryRole);
            if ($candidate && (int) $candidate->id !== (int) $scorerId) {
                $assister = $candidate;
                break;
            }
        }

        $events[] = $this->saveEvent($fixture, $min, 'goal', $attSide, $scorer ? $scorer->id : null, [
            'home_score' => $state->home_score,
            'away_score' => $state->away_score,
            'side' => $side,
            'scorer_name' => $scorer ? $scorer->name : null,
            'assister_id' => $assister ? (int)$assister->id : null,
            'assister_name' => $assister ? $assister->name : null,
            'origin' => 'open_play',
            'is_penalty' => false,
        ]);

        return $events;
    }

    /** @param array<string,int|float> $totals */
    private static function averageLaneAttack(array $totals): float
    {
        return (
            (float) ($totals['at_L'] ?? 0)
            + (float) ($totals['at_C'] ?? 0)
            + (float) ($totals['at_R'] ?? 0)
        ) / 3.0;
    }

    /**
     * SIP-0041: Generate yellow/red card events.
     * Probabilities: 1.5% yellow per team per tick (~2-3 yellows/match),
     *               0.05% direct red per team per tick (~0.09 reds/match).
     * Skipped for friendly matches. Second yellow in same match → red.
     */
    protected function resolveCards(Fixture $fixture, MatchState $state, int $min): array
    {
        $events = [];

        if (in_array($fixture->competition?->type, ['friendly', 'admin_test'], true)) {
            return $events;
        }

        foreach (['home', 'away'] as $side) {
            $ejectedField = "{$side}_ejected";
            $yellowsField = "{$side}_yellows";
            $player = $this->getActivePlayer($fixture, $state, $side, 'MF');
            if (!$player) {
                continue;
            }
            $disciplineMod = CharacterTraitHelper::disciplineRiskModifier((string) $player->character);

            // ── Yellow card (1.5%) ──
            $yellowChance = max(1, min(5000, (int) round(150 * $disciplineMod)));
            if (mt_rand(1, 10000) <= $yellowChance) {
                $yellows = json_decode($state->$yellowsField ?? '{}', true) ?: [];
                $inMatch = ($yellows[$player->id] ?? 0) + 1;

                if ($inMatch >= 2) {
                    // Second yellow → red; team goes to 10 men
                    $player->red_cards++;
                    $player->suspended_matches = max((int)$player->suspended_matches + 1, 1);
                    $player->save(false);
                    $state->$ejectedField = 1;
                    $yellows[$player->id] = 2;
                    $state->$yellowsField = json_encode($yellows);
                    $state->save(false);

                    $events[] = $this->saveEvent($fixture, $min, 'red_card', $side, $player->id, [
                        'player_name' => $player->name,
                        'reason'      => 'second_yellow',
                    ]);
                    \app\models\ManMarking::clearForPlayer((int) $player->id);
                    $this->createDisciplineNews($fixture, $side, $player, 'rosso (doppio giallo)', $player->suspended_matches);
                } else {
                    $player->yellow_cards++;
                    $ban = \app\models\Player::yellowCardBanLength($player->yellow_cards);
                    if ($ban > 0) {
                        $player->suspended_matches = (int) $player->suspended_matches + $ban;
                        $this->createDisciplineNews($fixture, $side, $player, "{$player->yellow_cards}° giallo — squalifica", $ban);
                    }
                    $player->save(false);
                    $yellows[$player->id] = $inMatch;
                    $state->$yellowsField = json_encode($yellows);
                    $state->save(false);

                    $events[] = $this->saveEvent($fixture, $min, 'yellow_card', $side, $player->id, [
                        'player_name'  => $player->name,
                        'yellow_count' => $player->yellow_cards,
                    ]);
                }
                continue; // one card event per side per tick is enough
            }

            // ── Direct red card (0.05%) — only if team not already short-handed ──
            $directRedChance = max(1, min(2500, (int) round(50 * $disciplineMod)));
            if (!$state->$ejectedField && mt_rand(1, 100000) <= $directRedChance) {
                $player->red_cards++;
                $player->suspended_matches = max((int)$player->suspended_matches + 1, 1);
                $player->save(false);
                $state->$ejectedField = 1;
                $state->save(false);

                $events[] = $this->saveEvent($fixture, $min, 'red_card', $side, $player->id, [
                    'player_name' => $player->name,
                    'reason'      => 'direct_red',
                ]);
                \app\models\ManMarking::clearForPlayer((int) $player->id);
                $this->createDisciplineNews($fixture, $side, $player, 'rosso diretto', $player->suspended_matches);
            }
        }

        return $events;
    }

    /**
     * SIP-0040: Injury check per tick.
     * Each tick: 0.05% base chance per team that a random outfield player gets injured.
     * Modifiers: age >32 (+50%), character corretto (−30%), grintoso/irrequieto (+20%).
     * Skipped for friendly matches and already-injured players.
     */
    protected function resolveInjuries(Fixture $fixture, MatchState $state, int $min): array
    {
        $events = [];

        if (in_array($fixture->competition?->type, ['friendly', 'admin_test'], true)) {
            return $events;
        }

        foreach (['home', 'away'] as $side) {
            // 0.05% base chance per team per tick
            if (mt_rand(1, 2000) !== 1) {
                continue;
            }

            $player = $this->getActivePlayer($fixture, $state, $side, 'MF');
            if (!$player || $player->injury_weeks > 0) {
                continue;
            }

            // Character modifier
            $charMod = match (strtolower((string)$player->character)) {
                'corretto'               => 0.70,
                'grintoso', 'irrequieto' => 1.20,
                default                  => 1.00,
            };

            // Age modifier
            $ageMod = $player->age > 32 ? 1.5 : ($player->age < 22 ? 0.7 : 1.0);

            // Condition modifier: low condition → higher risk
            $condMod = 1 + max(0, (60 - (int)$player->condition) / 100);

            // SIP-0083: effort level modifies injury risk
            $effortField = "{$side}_effort_level";
            $effortInjMod = self::effortInjuryMod((int)($state->$effortField ?? 50));
            if (mt_rand(1, 1000) > (int)(1000 * $charMod * $ageMod * $condMod * $effortInjMod)) {
                continue;
            }

            // Severity
            $roll = mt_rand(1, 100);
            $type = match (true) {
                $roll <= 60 => 'lieve',
                $roll <= 90 => 'medio',
                default     => 'grave',
            };

            $player->injury_weeks = match ($type) {
                'lieve' => mt_rand(1, 2),
                'medio' => mt_rand(3, 4),
                'grave' => mt_rand(5, 8),
            };
            $player->injury_type  = $type;
            $player->condition    = 0;
            $player->save(false);

            $events[] = $this->saveEvent($fixture, $min, 'injury', $side, $player->id, [
                'player_name'  => $player->name,
                'injury_type'  => $type,
                'injury_weeks' => $player->injury_weeks,
            ]);

            $team = $side === 'home' ? $fixture->homeTeam : $fixture->awayTeam;
            \app\models\ManMarking::clearForPlayer((int) $player->id);
            if ($team) {
                $activeFormation = Formation::activeForTeam((int) $team->id);
                if ($activeFormation) {
                    FormationAvailabilityService::pruneUnavailablePlayers($activeFormation);
                }
            }
            if ($team?->user_id && $fixture->competition?->type !== 'youth') {
                NotificationService::injury(
                    (int)$team->user_id,
                    (string)$player->name,
                    $type,
                    (int)$player->injury_weeks,
                    \app\models\User::telegramMatchScopeForCompetition($fixture->competition?->type ?? null)
                );
            }
        }

        return $events;
    }

    /**
     * Weighted random duel: draws random values in [0, value] for each side.
     */
    protected function duel(int $a, int $b): bool
    {
        if ($a <= 0 && $b <= 0)
            return false;
        return mt_rand(0, max(1, $a)) > mt_rand(0, max(1, $b));
    }

    /** Count occupied on-pitch cells by expected role, excluding match-unavailable players. */
    protected function departmentCounts(?Formation $formation, array $unavailable = []): array
    {
        $counts = ['GK' => 0, 'DF' => 0, 'MF' => 0, 'FW' => 0];
        if (!$formation) {
            return $counts;
        }
        foreach ($formation->slots as $slot) {
            if (!$slot->player_id || !PitchZoneHelper::isOnPitch((int) $slot->zone)
                || isset($unavailable[(int) $slot->player_id])) {
                continue;
            }
            $role = FormationStrengthHelper::expectedRoleForZone((int) $slot->zone);
            if (isset($counts[$role])) {
                $counts[$role]++;
            }
        }
        return $counts;
    }

    /** @return array<int,bool> */
    protected function unavailablePlayerIds(int $fixtureId, string $side): array
    {
        $ids = MatchEvent::find()->select('player_id')->where([
            'fixture_id' => $fixtureId,
            'team_side' => $side,
            'type' => ['red_card', 'injury'],
        ])->andWhere(['not', ['player_id' => null]])->column();
        return array_fill_keys(array_map('intval', $ids), true);
    }

    protected static function contributionDepthFactor(float $factor, int $contribution, int $total): float
    {
        return $total > 0 ? 1.0 + ($factor - 1.0) * min(1.0, $contribution / $total) : 1.0;
    }

    /** @return array<string,mixed> */
    protected function depthConfigForMatch(MatchState $state, string $side): array
    {
        $config = StrengthProfileV2::config();
        $field = $side === 'away' ? 'away_strength_profile' : 'home_strength_profile';
        $raw = (string) ($state->$field ?? '');
        if ($raw === '') {
            return (array) ($config['depth_factor'] ?? []);
        }
        $profile = json_decode($raw, true);
        $version = is_array($profile) ? (string) ($profile['version'] ?? '') : '';
        if ($version === '2.2.0') {
            return ['department' => [], 'lane' => []];
        }
        if ($version === (string) $config['version']) {
            return (array) ($config['depth_factor'] ?? []);
        }
        throw new \RuntimeException("Unsupported kickoff strength profile version: {$version}");
    }

    /**
     * Pick attack side (left / center / right) weighted by player distribution.
     */
    protected function pickAttackSide(array $totals): string
    {
        $total = $totals['at_L'] + $totals['at_C'] + $totals['at_R'];
        if ($total <= 0)
            return 'C';

        $roll = mt_rand(1, $total);
        if ($roll <= $totals['at_L'])
            return 'L';
        if ($roll <= $totals['at_L'] + $totals['at_C'])
            return 'C';
        return 'R';
    }

    /**
     * SIP-0270 step 2: add the canonical attack_lane/attack_lane_source/attack_side keys,
     * mirroring the Go contract (step 1), to an event whose detail already carries the legacy
     * lane pick (`side`, L/C/R from pickAttackSide() — the only spatial field PHP writes). Events
     * without `side` are returned unchanged: not every saveEvent() caller is a lane-driven attack
     * event (substitutions, cards, tactic changes, set pieces, ...), and this must not invent a
     * lane for them. attack_lane_source is always "selected": unlike Go's ambient filler ticks,
     * pickAttackSide() only ever runs on a real attack with real lane totals, never cosmetically.
     * ball_position is deliberately omitted — PHP has no longitudinal ball-depth data to persist,
     * and the SIP explicitly forbids inventing one.
     */
    private static function withCanonicalSpatialFields(array $detail, string $attackSide): array
    {
        if (!isset($detail['side']) || !in_array($detail['side'], ['L', 'C', 'R'], true)) {
            return $detail;
        }
        $detail['attack_lane'] = strtolower((string) $detail['side']);
        $detail['attack_lane_source'] = 'selected';
        $detail['attack_side'] = $attackSide;
        return $detail;
    }

    // ── SIP-0083: Effort level multipliers ───────────────────────────────

    protected static function effortPerformanceMod(int $level): float
    {
        return match ($level) {
            0   => 0.88,
            25  => 0.95,
            75  => 1.04,
            100 => 1.08,
            default => 1.00,
        };
    }

    protected static function effortFreshnessMod(int $level): float
    {
        return match ($level) {
            0   => 0.55,
            25  => 0.80,
            75  => 1.27,
            100 => 1.55,
            default => 1.00,
        };
    }

    protected static function effortInjuryMod(int $level): float
    {
        return match ($level) {
            0   => 0.70,
            25  => 0.90,
            75  => 1.20,
            100 => 1.45,
            default => 1.00,
        };
    }

    // ──────────────────────────────────────────────────────────────────────
    //  INTERNAL — TEAM TOTALS
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Build department totals from the active formation.
     * Applies: form, freshness, condition, effort, character trait bonuses.
     *
     * Returns:
     *   po, df, cn, rg, pa, cr, tc, tr    — summed across the XI
     *   at_L, at_C, at_R                  — attack by pitch side
     */
    protected function computeTeamTotals(?object $team, ?Formation $formation, MatchState $state, string $side): array
    {
        $totals = [
            'po' => 0,
            'df' => 0,
            'cn' => 0,
            'rg' => 0,
            'pa' => 0,
            'cr' => 0,
            'tc' => 0,
            'tr' => 0,
            'at_L' => 0,
            'at_C' => 0,
            'at_R' => 0,
        ];
        $physicalPlayers = [];
        $deptCounts = ['GK' => 0, 'DF' => 0, 'MF' => 0, 'FW' => 0];
        $laneCounts = ['L' => 0, 'C' => 0, 'R' => 0];
        $deptContribution = [
            'DF' => ['df' => 0, 'cn' => 0],
            'MF' => ['cn' => 0, 'rg' => 0, 'pa' => 0],
        ];
        $forwardLaneContribution = ['L' => 0, 'C' => 0, 'R' => 0];

        if (!$team)
            return $totals;

        $unavailable = $this->unavailablePlayerIds((int) $state->fixture_id, $side);
        $scoreField = "{$side}_score";
        $oppField = $side === 'home' ? 'away_score' : 'home_score';
        $isLosing = $state->$scoreField < $state->$oppField;

        // Load starters from formation using pitch helper (supports legacy + 10-row grid)
        if ($formation) {
            $deptCounts = $this->departmentCounts($formation, $unavailable);
            $slots = $formation->slots;
            $roleHelper = new FormationRoleHelper();
            $captain = $roleHelper->resolveCaptain($formation);
            $captainId = $captain ? (int) $captain->id : 0;
            $captainBoost = 0.0;
            $captainZone = null;
            if ($captainId > 0) {
                foreach ($slots as $capSlot) {
                    if ((int) ($capSlot->player_id ?? 0) === $captainId) {
                        $captainZone = (int) $capSlot->zone;
                        break;
                    }
                }
                if (CharacterTraitHelper::normalize((string) $captain->character) === 'carismatico') {
                    $captainBoost = 0.01;
                }
            }
            foreach ($slots as $slot) {
                if (!$slot->player || !PitchZoneHelper::isOnPitch((int) $slot->zone)
                    || isset($unavailable[(int) $slot->player_id]))
                    continue;
                $player = $slot->player;
                $slotZone = (int) $slot->zone;
                $physicalPlayers[] = [
                    'height_cm' => (int) ($player->height_cm ?? 180),
                    'weight_kg' => (int) ($player->weight_kg ?? 75),
                    'position'  => (string) $player->position,
                ];
                $multiplier = $this->computePlayerMultiplier($player, $formation->effort, $isLosing, $side === 'home', $slotZone);
                if ($captainBoost > 0.0 && (int) $player->id !== $captainId) {
                    $multiplier *= (1.0 + $captainBoost);
                    if ($captainZone !== null && $this->areZonesAdjacent($slotZone, $captainZone, 1)) {
                        $multiplier *= 1.02;
                    }
                }

                $totals['po'] += (int) ($player->skill_po * $multiplier);
                $totals['df'] += (int) ($player->skill_df * $multiplier);
                $totals['cn'] += (int) ($player->skill_cn * $multiplier);
                $totals['rg'] += (int) ($player->skill_rg * $multiplier);
                $totals['pa'] += (int) ($player->skill_pa * $multiplier);
                $totals['cr'] += (int) ($player->skill_cr * $multiplier);
                $totals['tc'] += (int) ($player->skill_tc * $multiplier);
                $totals['tr'] += (int) ($player->skill_tr * $multiplier);

                $deptRole = FormationStrengthHelper::expectedRoleForZone($slotZone);
                foreach ($deptContribution[$deptRole] ?? [] as $skill => $_) {
                    $deptContribution[$deptRole][$skill] += (int) ($player->{'skill_' . $skill} * $multiplier);
                }

                // Attack side based on normalized lane (L/C/R).
                $lane = PitchZoneHelper::laneCode($slotZone);
                $laneShot = (int) ($player->skill_tr * $multiplier);
                if ($lane === 'L') {
                    $totals['at_L'] += $laneShot;
                } elseif ($lane === 'R') {
                    $totals['at_R'] += $laneShot;
                } else {
                    $totals['at_C'] += $laneShot;
                }
                if ($deptRole === 'FW') {
                    $laneCounts[$lane]++;
                    $forwardLaneContribution[$lane] += $laneShot;
                }
            }
        } else {
            // Fallback: no formation — pick best 11 by general_skill, role-aware
            $all = $team->players;
            usort($all, fn($a, $b) => $b->general_skill <=> $a->general_skill);

            // Ensure at least 1 GK, up to 4 DF, up to 4 MF, rest FW
            $starters = [];
            $counts = ['GK' => 0, 'DF' => 0, 'MF' => 0, 'WG' => 0, 'FW' => 0];
            $limits = ['GK' => 1, 'DF' => 4, 'MF' => 4, 'WG' => 2, 'FW' => 3];

            // First pass: fill minimums (1 GK)
            foreach ($all as $p) {
                if ($p->position === 'GK' && $counts['GK'] < 1) {
                    $starters[] = $p;
                    $counts['GK']++;
                }
            }
            // Second pass: fill up to 11
            foreach ($all as $p) {
                if (count($starters) >= 11)
                    break;
                if (in_array($p, $starters, true))
                    continue;
                $pos = $p->position;
                if (($counts[$pos] ?? 0) < ($limits[$pos] ?? 3)) {
                    $starters[] = $p;
                    $counts[$pos]++;
                }
            }
            // Third pass: fill remaining slots with best available
            foreach ($all as $p) {
                if (count($starters) >= 11)
                    break;
                if (!in_array($p, $starters, true)) {
                    $starters[] = $p;
                }
            }

            foreach ($starters as $player) {
                if (isset($unavailable[(int) $player->id])) {
                    continue;
                }
                $physicalPlayers[] = [
                    'height_cm' => (int) ($player->height_cm ?? 180),
                    'weight_kg' => (int) ($player->weight_kg ?? 75),
                    'position'  => (string) $player->position,
                ];
                $multiplier = $this->computePlayerMultiplier($player, 3, $isLosing);
                $totals['po'] += (int) ($player->skill_po * $multiplier);
                $totals['df'] += (int) ($player->skill_df * $multiplier);
                $totals['cn'] += (int) ($player->skill_cn * $multiplier);
                $totals['rg'] += (int) ($player->skill_rg * $multiplier);
                $totals['pa'] += (int) ($player->skill_pa * $multiplier);
                $totals['cr'] += (int) ($player->skill_cr * $multiplier);
                $totals['tc'] += (int) ($player->skill_tc * $multiplier);
                $totals['tr'] += (int) ($player->skill_tr * $multiplier);
                // Distribute attack evenly across L/C/R
                $totals['at_L'] += (int) ($player->skill_tr * $multiplier * 0.3);
                $totals['at_C'] += (int) ($player->skill_tr * $multiplier * 0.4);
                $totals['at_R'] += (int) ($player->skill_tr * $multiplier * 0.3);

                // No saved zones: synthetic 30/40/30 lanes have no real occupancy.
                $deptRole = match ($player->position) {
                    'GK' => 'GK',
                    'DF' => 'DF',
                    'FW' => 'FW',
                    default => 'MF',
                };
                $deptCounts[$deptRole]++;
                foreach ($deptContribution[$deptRole] ?? [] as $skill => $_) {
                    $deptContribution[$deptRole][$skill] += (int) ($player->{'skill_' . $skill} * $multiplier);
                }
            }
        }

        $rawTotals = $totals;
        // Red-card/injury events remove the player above; a second blanket 10-men multiplier
        // would penalize the same absence twice.
        // SIP-0059: man-marking effects (use fixture_id from state)
        $fixtureId    = (int)$state->fixture_id;
        $oppFormation = $side === 'home' ? $state->awayFormation : $state->homeFormation;

        // Resolve team IDs from fixture row (single lightweight query)
        $row = \Yii::$app->db->createCommand(
            'SELECT home_team_id, away_team_id FROM {{%fixture}} WHERE id=:id',
            [':id' => $fixtureId]
        )->queryOne();
        $myTeamId  = $row ? (int)($side === 'home' ? $row['home_team_id'] : $row['away_team_id']) : 0;
        $oppTeamId = $row ? (int)($side === 'home' ? $row['away_team_id'] : $row['home_team_id']) : 0;
        $oppUnavailable = $this->unavailablePlayerIds($fixtureId, $side === 'home' ? 'away' : 'home');

        // A) My team marks opponent players → +8% df for each active pair
        $myMarkings = \app\models\ManMarking::find()
            ->where(['fixture_id' => $fixtureId, 'team_id' => $myTeamId])
            ->all();
        foreach ($myMarkings as $m) {
            if (!isset($oppUnavailable[(int) $m->marked_id])
                && !isset($unavailable[(int) $m->marker_id])
                && $this->isPlayerOnPitch($oppFormation, (int)$m->marked_id)
                && $this->isPlayerOnPitch($formation, (int)$m->marker_id)) {
                $totals['df'] = (int)($totals['df'] * 1.08);
            }
        }

        // B) Opponent marks MY players → −12% attack for each active pair
        if ($oppTeamId > 0) {
            $oppMarkings = \app\models\ManMarking::find()
                ->where(['fixture_id' => $fixtureId, 'team_id' => $oppTeamId])
                ->all();
            foreach ($oppMarkings as $m) {
                if (!isset($unavailable[(int) $m->marked_id])
                    && !isset($oppUnavailable[(int) $m->marker_id])
                    && $this->isPlayerOnPitch($formation, (int)$m->marked_id)
                    && $this->isPlayerOnPitch($oppFormation, (int)$m->marker_id)) {
                    foreach (['tr','cr','at_L','at_C','at_R'] as $k) {
                        $totals[$k] = (int)($totals[$k] * 0.88);
                    }
                }
            }
        }

        // SIP-0073: Physical Fitness Index — scale all totals by team average PFI
        if (!empty($physicalPlayers)) {
            $teamPFI = PhysicalHelper::teamPfi($physicalPlayers);
            if (abs($teamPFI - 1.0) > 0.001) {
                foreach (array_keys($totals) as $k) {
                    $totals[$k] = (int) round($totals[$k] * $teamPFI);
                }
            }
        }

        // SIP-0083: apply effort_level multiplier from match_state snapshot
        $effortField = "{$side}_effort_level";
        $effortLevel = (int)($state->$effortField ?? 50);
        $effortMod = self::effortPerformanceMod($effortLevel);
        if (abs($effortMod - 1.0) > 0.001) {
            // GK ability (po) not affected by team effort
            foreach (array_keys($totals) as $k) {
                if ($k !== 'po') {
                    $totals[$k] = (int) round($totals[$k] * $effortMod);
                }
            }
        }
        // effort=0 also suppresses pressing/contrasts
        if ($effortLevel === 0) {
            $totals['cn'] = (int) round($totals['cn'] * 0.80);
        }

        // Apply depth only to the share supplied by occupants of that department/lane.
        // The legacy totals include every XI player's skills, so multiplying the entire sum
        // would grant a midfielder's/forward's depth bonus to unrelated players as well.
        $depthConfig = $this->depthConfigForMatch($state, $side);
        $depthDF = StrengthProfileV2::depthFactor($depthConfig['department']['DF'] ?? null, $deptCounts['DF']);
        $depthMF = StrengthProfileV2::depthFactor($depthConfig['department']['MF'] ?? null, $deptCounts['MF']);
        $depthLaneL = StrengthProfileV2::depthFactor($depthConfig['lane']['lateral'] ?? null, $laneCounts['L']);
        $depthLaneC = StrengthProfileV2::depthFactor($depthConfig['lane']['center'] ?? null, $laneCounts['C']);
        $depthLaneR = StrengthProfileV2::depthFactor($depthConfig['lane']['lateral'] ?? null, $laneCounts['R']);
        foreach (['rg', 'pa'] as $skill) {
            $factor = self::contributionDepthFactor($depthMF, $deptContribution['MF'][$skill], $rawTotals[$skill]);
            $totals[$skill] = (int) round($totals[$skill] * $factor);
        }
        foreach (['L' => $depthLaneL, 'C' => $depthLaneC, 'R' => $depthLaneR] as $lane => $factor) {
            $key = 'at_' . $lane;
            $weighted = self::contributionDepthFactor($factor, $forwardLaneContribution[$lane], $rawTotals[$key]);
            $totals[$key] = (int) round($totals[$key] * $weighted);
        }
        // cn serves both duels; df also feeds GK power. Keep their raw totals and choose the
        // appropriate department-only correction at the consuming gate in resolveTick().
        $totals['depth'] = [
            'cn_mid' => self::contributionDepthFactor($depthMF, $deptContribution['MF']['cn'], $rawTotals['cn']),
            'cn_def' => self::contributionDepthFactor($depthDF, $deptContribution['DF']['cn'], $rawTotals['cn']),
            'df_def' => self::contributionDepthFactor($depthDF, $deptContribution['DF']['df'], $rawTotals['df']),
        ];

        return $totals;
    }

    protected function isPlayerOnPitch(?Formation $formation, int $playerId): bool
    {
        if (!$formation) return false;
        foreach ($formation->slots as $slot) {
            if ((int) $slot->player_id === $playerId && PitchZoneHelper::isOnPitch((int) $slot->zone)) return true;
        }
        return false;
    }

    /**
     * Compute a scalar multiplier for a player based on:
     *  - form (0-100)
     *  - freshness (0-100)
     *  - condition (0-100)
     *  - effort level (1-5 → 50-150%)
     *  - character trait bonuses
     */
    protected function computePlayerMultiplier(Player $player, int $effort, bool $isLosing, bool $isHome = true, ?int $zone = null): float
    {
        $effortMap = [1 => 0.50, 2 => 0.75, 3 => 1.00, 4 => 1.25, 5 => 1.50];
        $effortMult = $effortMap[$effort] ?? 1.0;

        $moraleFactor = 0.8 + min(100, max(0, (int) $player->morale)) * 0.004; // SIP-0131
        $effectiveForm = max(0, min(100, (int) round($player->form * $moraleFactor)));
        $formMult  = ($effectiveForm      / 100) * 0.25 + 0.75; // 75%…100%
        $freshMult = ($player->freshness / 100) * 0.10 + 0.90; // 90%…100%
        $condMult  = ($player->condition / 100) * 0.10 + 0.90; // 90%…100%

        $charBonus = 1.0;
        $inPrimaryPosition = $zone === null ? true : $this->isPrimaryZoneForPosition((string) $player->position, $zone);
        switch (CharacterTraitHelper::normalize((string) $player->character)) {
            case 'grintoso':
                $charBonus = $isLosing ? 1.10 : 1.00;
                break;
            case 'ambizioso':
                $charBonus = 1.05;
                break;
            case 'razionale':
                $charBonus = $isHome ? 1.00 : 1.05; // +5% in trasferta
                break;
            case 'diligente':
                $condMult  *= 1.05;  // allenamento intenso → condizione migliore
                $freshMult *= 0.90;  // but tires faster
                break;
            case 'costante':
                // Riduce la varianza della forma: range più stretto (85%…100%)
                $formMult = ($player->form / 100) * 0.15 + 0.85;
                break;
            case 'irrequieto':
                $charBonus = $isHome ? 1.10 : 0.95; // +10% casa, -5% trasferta
                break;
            case 'inflessibile':
                $charBonus = $inPrimaryPosition ? 1.10 : 0.85;
                break;
            case 'introverso':
                // SIP-0024: −5% away (SIP spec alignment, replaces effort-based rule)
                $charBonus = $isHome ? 1.00 : 0.95;
                break;
            case 'duttile':
                $charBonus = $inPrimaryPosition ? 1.00 : 1.05;
                break;
            case 'popolare':
                $charBonus = 1.02; // piccolo morale boost di squadra
                break;
            case 'egoista':
                // SIP-0024: spinge forte per gloria personale (+8% casa, −3% trasferta)
                $charBonus = $isHome ? 1.08 : 0.97;
                break;
            case 'fantasioso':
                // SIP-0024: imprevedibile — +10% o −5% casualmente
                $charBonus = (mt_rand(1, 100) <= 65) ? 1.10 : 0.95;
                break;
            case 'corretto':
                // SIP-0024: fair-play → piccolo bonus stabilità individuale
                $charBonus = 1.03;
                break;
            case 'carismatico':
                // SIP-0024: leader → trascina i compagni, bonus individuale
                $charBonus = 1.03;
                break;
        }

        return $effortMult * $formMult * $freshMult * $condMult * $charBonus;
    }

    // ──────────────────────────────────────────────────────────────────────
    //  INTERNAL — HELPERS
    // ──────────────────────────────────────────────────────────────────────

    protected function ensureState(Fixture $fixture): MatchState
    {
        $state = MatchState::findOne(['fixture_id' => $fixture->id]);
        if ($state) {
            // Normalize phase to lowercase — Go worker writes uppercase ('FINISHED', 'HALF_TIME', etc.)
            $state->phase = strtolower($state->phase);
            if ($state->phase === 'not_started') {
                $homeFormationId = $this->formationIdForFixtureTeam($fixture, (int) $fixture->home_team_id);
                $awayFormationId = $this->formationIdForFixtureTeam($fixture, (int) $fixture->away_team_id);
                if ((int) ($state->home_formation_id ?? 0) !== (int) ($homeFormationId ?? 0)
                    || (int) ($state->away_formation_id ?? 0) !== (int) ($awayFormationId ?? 0)) {
                    $state->home_formation_id = $homeFormationId;
                    $state->away_formation_id = $awayFormationId;
                    $state->save(false, ['home_formation_id', 'away_formation_id', 'updated_at']);
                }
            }
            return $state;
        }

        $state = new MatchState();
        $state->fixture_id = $fixture->id;
        $state->phase = 'not_started';
        $state->current_minute = 0;
        $state->clock_version = 1;
        $state->clock_period_end = 45;
        $state->added_minute = 0;
        $state->stoppage_seconds = 0;
        $state->home_score = 0;
        $state->away_score = 0;
        $state->home_subs_used = 0;
        $state->away_subs_used = 0;
        $state->pending_home_actions = '[]';
        $state->pending_away_actions = '[]';

        $state->home_formation_id = $this->formationIdForFixtureTeam($fixture, (int) $fixture->home_team_id);
        $state->away_formation_id = $this->formationIdForFixtureTeam($fixture, (int) $fixture->away_team_id);

        // save(false) skips validation — avoid silent failure loops
        if (!$state->save(false)) {
            Yii::error('MatchEngine::ensureState save failed for fixture #' . $fixture->id, 'match');
        }

        return $state;
    }

    private function persistKickoffStrengthProfiles(MatchState $state): void
    {
        foreach (['home', 'away'] as $side) {
            $attribute = $side . '_strength_profile';
            if (is_string($state->$attribute) && $state->$attribute !== '') {
                continue;
            }

            $formationId = (int) ($state->{$side . '_formation_id'} ?? 0);
            $formation = $formationId > 0 ? Formation::findOne($formationId) : null;
            if (!$formation) {
                continue;
            }

            try {
                $slots = $formation->getSlots()->with('player')->all();
                $profile = FormationStrengthHelper::engineProfileV2(
                    $slots,
                    true,
                    null,
                    StaffMatchProfile::forTeamId((int) $formation->team_id),
                    (string) ($formation->tactic ?? 'balanced'),
                    true
                );
                $state->$attribute = json_encode($profile, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    "Unable to freeze {$side} kickoff strength for fixture #{$state->fixture_id}: {$e->getMessage()}",
                    0,
                    $e
                );
            }
        }
    }

    private function snapshotKickoffFormations(MatchState $state): void
    {
        $changed = [];
        foreach (['home', 'away'] as $side) {
            $attribute = $side . '_formation_id';
            $source = Formation::findOne((int) ($state->$attribute ?? 0));
            if (!$source) {
                continue;
            }
            if ((int) ($source->is_snapshot ?? 0) === 1
                && (int) ($source->snapshot_fixture_id ?? 0) === (int) $state->fixture_id) {
                continue;
            }

            $existing = Formation::find()
                ->where([
                    'team_id' => (int) $source->team_id,
                    'snapshot_fixture_id' => (int) $state->fixture_id,
                    'is_snapshot' => 1,
                ])
                ->orderBy(['id' => SORT_DESC])
                ->one();
            if ($existing) {
                $state->$attribute = (int) $existing->id;
                $changed[] = $attribute;
                continue;
            }

            $eligibleSlots = array_values(array_filter(
                $source->getSlots()->with('player')->all(),
                static fn(FormationSlot $slot): bool =>
                    $slot->player instanceof Player
                    && FormationStrengthHelper::isAvailable($slot->player)
            ));
            $eligiblePlayerIds = array_map(
                static fn(FormationSlot $slot): int => (int) $slot->player_id,
                $eligibleSlots
            );

            $tx = Yii::$app->db->beginTransaction();
            try {
                $snapshot = new Formation();
                foreach ([
                    'team_id', 'name', 'is_youth', 'tactic', 'marking', 'offside_trap',
                    'effort_level', 'trained_tactic', 'effort', 'captain_player_id',
                    'penalty_player_id', 'freekick_player_id', 'corner_player_id',
                ] as $field) {
                    $snapshot->$field = $source->$field;
                }
                foreach ([
                    'captain_player_id',
                    'penalty_player_id',
                    'freekick_player_id',
                    'corner_player_id',
                ] as $roleField) {
                    if (!in_array((int) ($snapshot->$roleField ?? 0), $eligiblePlayerIds, true)) {
                        $snapshot->$roleField = null;
                    }
                }
                $snapshot->is_active = 0;
                $snapshot->is_snapshot = 1;
                $snapshot->snapshot_fixture_id = (int) $state->fixture_id;
                if (!$snapshot->save(false)) {
                    throw new \RuntimeException('formation snapshot insert failed');
                }

                $rows = [];
                foreach ($eligibleSlots as $slot) {
                    $rows[] = [(int) $snapshot->id, (int) $slot->zone, $slot->player_id];
                }
                if ($rows !== []) {
                    Yii::$app->db->createCommand()->batchInsert(
                        FormationSlot::tableName(),
                        ['formation_id', 'zone', 'player_id'],
                        $rows
                    )->execute();
                }

                $tx->commit();
                $state->$attribute = (int) $snapshot->id;
                $changed[] = $attribute;
            } catch (\Throwable $e) {
                if ($tx->isActive) {
                    $tx->rollBack();
                }
                throw new \RuntimeException(
                    "Unable to snapshot {$side} formation for fixture #{$state->fixture_id}: {$e->getMessage()}",
                    0,
                    $e
                );
            }
        }

        if ($changed !== []) {
            $changed[] = 'updated_at';
            $state->save(false, array_values(array_unique($changed)));
        }
    }

    private function formationIdForFixtureTeam(Fixture $fixture, int $teamId): ?int
    {
        $isYouth = ($fixture->competition?->type === 'youth');
        // SIP-0215: per-fixture snapshots are never a valid SOURCE formation. The
        // youth branch has no is_active filter, so it must exclude them explicitly.
        $query = Formation::find()->select('id')
            ->where(['team_id' => $teamId])
            ->andWhere(['or', ['is_snapshot' => 0], ['is_snapshot' => null]]);
        if ($isYouth) {
            $query->andWhere(['is_youth' => 1]);
        } else {
            $query->andWhere(['is_active' => true, 'is_youth' => 0]);
        }
        $formationId = $query->orderBy(['updated_at' => SORT_DESC, 'id' => SORT_DESC])->scalar();
        if ($formationId) {
            return (int) $formationId;
        }

        if ($isYouth) {
            $team = Team::findOne($teamId);
            if ($team) {
                (new YouthLeagueService())->ensureForTeam($team);
                $formationId = Formation::find()->select('id')
                    ->where(['team_id' => $teamId, 'is_youth' => 1])
                    ->andWhere(['or', ['is_snapshot' => 0], ['is_snapshot' => null]])
                    ->orderBy(['updated_at' => SORT_DESC, 'id' => SORT_DESC])
                    ->scalar();
                return $formationId ? (int) $formationId : null;
            }
        }

        return null;
    }

    protected function saveEvent(
        Fixture $fixture,
        int $minute,
        string $type,
        string $side,
        ?int $playerId,
        array $detail
    ): MatchEvent {
        // Resolve player name if any
        $playerName = null;
        if ($playerId) {
            $player = \app\models\Player::findOne($playerId);
            if ($player) {
                $playerName = $player->name;
            }
        }

        // Handle player names from details if explicitly provided
        if (isset($detail['scorer_name'])) {
            $playerName = $detail['scorer_name'];
        } elseif (isset($detail['shooter_name'])) {
            $playerName = $detail['shooter_name'];
        } elseif (isset($detail['attacker_name'])) {
            $playerName = $detail['attacker_name'];
        }

        // Suspense text shown first (before result is revealed client-side)
        if (in_array($type, ['goal', 'gk_save', 'near_miss'], true)) {
            $detail['suspense_text'] = $this->buildSuspenseText($type, $detail, $fixture);
        }

        // Instant fallback description — LLM enrichment happens async via queue
        $desc = $type === 'goal_restart' ? (string) $detail['description']
            : $this->fallbackDescription($type, $fixture, $detail, $minute, $side, $playerName);
        $desc = CommentaryTemplateService::harmonizeSuspenseDescription(
            (string) ($detail['suspense_text'] ?? ''),
            $desc
        );
        $detail['description'] = $desc;
        $detail = self::withCanonicalSpatialFields($detail, $side);

        // SIP-0230: only persistent half-time/full-time analysis rows use LLM.
        // Essential events and all action commentary remain deterministic templates.
        $homeTeam = $fixture->homeTeam;
        $awayTeam = $fixture->awayTeam;
        $hasHuman = ($homeTeam && !$homeTeam->is_cpu) || ($awayTeam && !$awayTeam->is_cpu);
        $isYouth = $fixture->competition?->type === 'youth';
        $createAnalysis = in_array($type, ['half_time', 'full_time'], true);
        $allowLlmAnalysis = $hasHuman && !$isYouth && CommentaryTemplateService::llmMatchAnalysisEnabled();

        $event = new MatchEvent();
        $event->fixture_id = $fixture->id;
        $event->minute = $minute;
        if ($this->clockState !== null) {
            $event->added_minute = (int) $this->clockState->added_minute;
            $event->clock_period_end = MatchClock::periodEnd($this->clockState->phase);
            $event->source_event_id = $detail['source_event_id'] ?? null;
        }
        $event->type = $type;
        $event->team_side = $side;
        $event->player_id = $playerId;
        $event->detail = $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null;
        $event->save(false);
        if ($type === 'goal' && $this->clockState !== null) {
            $this->clockState->restart_goal_id = (int) $event->id;
            $this->clockState->restart_side = $side === 'home' ? 'away' : 'home';
            $this->clockState->stoppage_seconds += 60;
        }

        if ($createAnalysis) {
            $analysisType = $type === 'half_time'
                ? MatchEvent::TYPE_HALF_TIME_ANALYSIS
                : MatchEvent::TYPE_FULL_TIME_ANALYSIS;
            $analysis = MatchEvent::findOne([
                'fixture_id' => (int) $fixture->id,
                'type' => $analysisType,
            ]);

            if (!$analysis) {
                $analysis = new MatchEvent();
                $analysis->fixture_id = (int) $fixture->id;
                $analysis->minute = $minute;
                $analysis->added_minute = (int) ($event->added_minute ?? 0);
                $analysis->clock_period_end = (int) ($event->clock_period_end ?? 0);
                $analysis->type = $analysisType;
                $analysis->team_side = 'home';
                $analysis->detail = json_encode([
                    'home' => (int) ($detail['home_score'] ?? ($detail['home'] ?? 0)),
                    'away' => (int) ($detail['away_score'] ?? ($detail['away'] ?? 0)),
                    'home_penalties' => $detail['home_penalties'] ?? $fixture->home_penalties,
                    'away_penalties' => $detail['away_penalties'] ?? $fixture->away_penalties,
                    'description' => $this->analysisFallbackDescription($fixture, $type, $detail),
                ], JSON_UNESCAPED_UNICODE);
                $analysis->save(false);
            }

            // Async LLM enrichment updates analysis row, never essential event.
            if ($allowLlmAnalysis && $analysis->id && Yii::$app->has('queue')) {
                $analysisDetail = $analysis->getDetailArray();
                Yii::$app->queue->push(new \app\jobs\LlmEnrichJob([
                    'eventId' => (int) $analysis->id,
                    'fixtureId' => (int) $fixture->id,
                    'type' => $analysisType,
                    'side' => 'home',
                    'minute' => $minute,
                    'homeScore' => (int) ($detail['home_score'] ?? ($detail['home'] ?? 0)),
                    'awayScore' => (int) ($detail['away_score'] ?? ($detail['away'] ?? 0)),
                    'fallback' => (string) ($analysisDetail['description'] ?? ''),
                ]));
            }
        }

        return $event;
    }

    private function analysisFallbackDescription(Fixture $fixture, string $type, array $detail): string
    {
        $home = (string) ($fixture->homeTeam->name ?? Yii::t('app', 'Home'));
        $away = (string) ($fixture->awayTeam->name ?? Yii::t('app', 'Away'));
        $homeScore = (int) ($detail['home_score'] ?? ($detail['home'] ?? 0));
        $awayScore = (int) ($detail['away_score'] ?? ($detail['away'] ?? 0));
        $homePenalties = $detail['home_penalties'] ?? $fixture->home_penalties;
        $awayPenalties = $detail['away_penalties'] ?? $fixture->away_penalties;

        if ($type === 'half_time') {
            return LlmCommentary::halfTimeTechnicalFallback(
                $home,
                $away,
                $homeScore,
                $awayScore,
                (string) ($fixture->language ?: Yii::$app->language)
            );
        }

        if ($homePenalties !== null && $awayPenalties !== null && (int) $homePenalties !== (int) $awayPenalties) {
            $winner = (int) $homePenalties > (int) $awayPenalties ? $home : $away;
            return Yii::t('app', '{home} {homeScore}-{awayScore} {away}; {winner} wins the penalty shootout {homePenalties}-{awayPenalties}.', [
                'home' => $home,
                'away' => $away,
                'winner' => $winner,
                'homeScore' => $homeScore,
                'awayScore' => $awayScore,
                'homePenalties' => (int) $homePenalties,
                'awayPenalties' => (int) $awayPenalties,
            ]);
        }

        return Yii::t('app', 'Final analysis: {home} {homeScore}-{awayScore} {away}. The final score closes the match.', [
            'home' => $home,
            'away' => $away,
            'homeScore' => $homeScore,
            'awayScore' => $awayScore,
        ]);
    }

    private function fallbackDescription(
        string $type,
        Fixture $fixture,
        array $detail,
        int $minute = 0,
        string $side = 'home',
        ?string $playerName = null
    ): string
    {
        if (in_array($type, [
            'penalty_shootout_start',
            'penalty_shootout_taker',
            'penalty_shootout_goal',
            'penalty_shootout_saved',
            'penalty_shootout_miss',
        ], true) && trim((string) ($detail['description'] ?? '')) !== '') {
            return trim((string) $detail['description']);
        }

        $home = $fixture->homeTeam->name ?? 'Casa';
        $away = $fixture->awayTeam->name ?? 'Trasferta';
        $shooter = $detail['shooter_name'] ?? ($detail['attacker_name'] ?? ($detail['taker_name'] ?? null));
        $gk = $detail['gk_name'] ?? null;
        $hs = $detail['home_score'] ?? ($detail['home'] ?? 0);
        $as = $detail['away_score'] ?? ($detail['away'] ?? 0);
        $gameState = $this->deriveGameState((int)$hs, (int)$as, $side, (int)$minute);
        $kickoffTeam = trim((string) ($detail['kickoff_team'] ?? ''));
        $origin = strtolower((string) ($detail['origin'] ?? $detail['set_piece'] ?? ''));
        $assisterName = trim((string) ($detail['assister_name'] ?? ''));
        $lang = in_array((string) $fixture->language, ['it-IT', 'en-US'], true)
            ? (string) $fixture->language
            : 'it-IT';
        $competitionSubtype = CommentaryTemplateService::competitionSubtype($fixture->competition);
        $templateSubtype = match ($type) {
            'goal' => $side === 'away' ? 'away' : 'home',
            'extra_time_start', 'penalty_shootout' => $competitionSubtype,
            default => (string) ($detail['team_side'] ?? ''),
        };

        // SIP-0062: try template first
        $templateDesc = \app\components\CommentaryTemplateService::pick(
            $type,
            $minute,
            [
                '_lang'            => $lang,
                'home_team'       => $home,
                'away_team'       => $away,
                'player_attacker' => $shooter ?? ($detail['player_name'] ?? ''),
                'player_gk'       => $gk ?? '',
                'player_in'       => $detail['in_name'] ?? '',
                'player_out'      => $detail['out_name'] ?? '',
                'coach'           => $detail['coach'] ?? '',
                'kickoff_team'    => $kickoffTeam,
                'score_home'      => (string)$hs,
                'score_away'      => (string)$as,
                'home_penalties'  => (string) ($detail['home_penalties'] ?? 0),
                'away_penalties'  => (string) ($detail['away_penalties'] ?? 0),
                'competition'     => (string) ($fixture->competition->name ?? ''),
                'minute'          => (string)($detail['minute'] ?? ''),
                'spectators'      => number_format((int)($detail['spectators'] ?? 0), 0, ',', '.'),
            ],
            $templateSubtype,
            (int)($fixture->id ?? 0),
            $gameState,
            $lang
        );
        if ($templateDesc) {
            if (in_array($type, ['kickoff', 'second_half_start'], true) && $kickoffTeam !== '' && !str_contains($templateDesc, $kickoffTeam)) {
                return "{$kickoffTeam} batte il calcio d'inizio. {$templateDesc}";
            }
            return $templateDesc;
        }

        $templateTokens = [
            '_lang' => $lang,
            'home_team' => $home,
            'away_team' => $away,
            'score_home' => (string) $hs,
            'score_away' => (string) $as,
            'home_penalties' => (string) ($detail['home_penalties'] ?? 0),
            'away_penalties' => (string) ($detail['away_penalties'] ?? 0),
            'competition' => (string) ($fixture->competition->name ?? ''),
            'minute' => (string) $minute,
            'player_attacker' => (string) ($shooter ?: $playerName ?: 'un giocatore'),
            'player_defender' => (string) ($detail['defender_name'] ?? 'il difensore'),
            'player_gk' => (string) ($gk ?: 'il portiere'),
            'player_assist' => (string) ($detail['assister_name'] ?? $detail['assist_name'] ?? 'un compagno'),
            'player_in' => (string) ($detail['in_name'] ?? 'il nuovo entrato'),
            'player_out' => (string) ($detail['out_name'] ?? 'il giocatore uscente'),
            'spectators' => (string) ($detail['spectators'] ?? 'numerosi'),
            'kickoff_team' => $kickoffTeam,
        ];
        // SIP-0240: name the coach on tactical-change lines (defaults to "the coach" if absent).
        if (!empty($detail['coach'])) {
            $templateTokens['coach'] = (string) $detail['coach'];
        }
        $templateText = CommentaryTemplateService::pick(
            $type,
            $minute,
            $templateTokens,
            $templateSubtype,
            (int) $fixture->id,
            $gameState,
            $lang
        );
        if (is_string($templateText) && trim($templateText) !== '') {
            $templateText = trim($templateText);
            if (in_array($type, ['kickoff', 'second_half_start'], true) && $kickoffTeam !== '' && !str_contains($templateText, $kickoffTeam)) {
                return "{$kickoffTeam} batte il calcio d'inizio. {$templateText}";
            }
            return $templateText;
        }

        return match ($type) {
            'kickoff' => self::pick([
                ($kickoffTeam !== '' ? "{$kickoffTeam} " : '') . "batte il calcio d'inizio! {$home} contro {$away}, si parte.",
                "Tutto pronto! Fischio d'inizio tra {$home} e {$away} — palla a " . ($kickoffTeam !== '' ? "{$kickoffTeam}." : 'una delle due squadre.'),
                "Si comincia! {$home} e {$away} scendono in campo" . ($kickoffTeam !== '' ? ", primo possesso a {$kickoffTeam}." : '.'),
            ]),

            'half_time' => self::pick([
                "Duplice fischio! Si va negli spogliatoi sul {$hs}-{$as}.",
                "Fine primo tempo: {$home} {$hs} - {$as} {$away}.",
                Yii::t('app', 'The referee sends the teams to the dressing rooms. Half-time score: {home}-{away}.', ['home' => $hs, 'away' => $as]),
            ]),

            'second_half_start' => self::pick([
                "Fischio d'inizio del secondo tempo! " . ($kickoffTeam !== '' ? "{$kickoffTeam} muove il primo pallone." : 'Si riparte.'),
                "Le squadre tornano in campo. Si ricomincia sul {$hs}-{$as}" . ($kickoffTeam !== '' ? ", palla a {$kickoffTeam}." : '.'),
                "Riparte il match! Secondo tempo tra {$home} e {$away}" . ($kickoffTeam !== '' ? ", calcio d'inizio per {$kickoffTeam}." : '.'),
            ]),

            'extra_time_start' => Yii::t('app', "The match is level after 90 minutes. Extra time begins."),

            'penalty_shootout' => Yii::t('app', 'Penalty shootout: {home}-{away}.', [
                'home' => (int) ($detail['home_penalties'] ?? 0),
                'away' => (int) ($detail['away_penalties'] ?? 0),
            ]),

            'full_time' => self::pick([
                "Triplice fischio! Finisce {$home} {$hs} - {$as} {$away}.",
                Yii::t('app', "It's over! The final score is {home}-{away}.", ['home' => $hs, 'away' => $as]),
                "L'arbitro decreta la fine. {$home} {$hs} - {$as} {$away}.",
            ]),

            'goal' => $origin === 'penalty' && $shooter
            ? "Dal dischetto {$shooter} resta freddo e segna! {$home} {$hs}-{$as} {$away}."
            : ($origin === 'freekick' && $shooter
                ? "Punizione perfetta di {$shooter}: palla oltre la barriera e gol! {$home} {$hs}-{$as} {$away}."
                : ($origin === 'corner' && $shooter
                    ? "Corner tagliato, {$shooter} anticipa tutti e segna! {$home} {$hs}-{$as} {$away}."
                    : ($shooter && $assisterName
                        ? "GOL! {$shooter} su assist di {$assisterName}! Punteggio: {$hs}-{$as}!"
                        : ($shooter
                            ? self::pick([
                                "GOL! {$shooter} la piazza in rete! Siamo sul {$hs}-{$as}!",
                                "GOOOOOL! {$shooter} non sbaglia! {$hs}-{$as}!",
                                "Rete di {$shooter}! Il tabellone segna {$hs}-{$as}!",
                              ])
                            : self::pick([
                                "RETE! Punteggio aggiornato: {$hs}-{$as}!",
                                "GOL! La sfera gonfia la rete! Siamo sul {$hs}-{$as}!",
                                "GOOOOOL! Vantaggio! Il tabellone segna {$hs}-{$as}!",
                              ]))))),

            'penalty_awarded' => $shooter
            ? "Rigore! {$shooter} prende il pallone e si presenta sul dischetto."
            : "Rigore! L'arbitro indica il dischetto.",

            'penalty_miss' => $shooter
            ? "{$shooter} calcia il rigore ma non trova lo specchio."
            : "Rigore sbagliato! Palla fuori.",

            'freekick' => $shooter
            ? "Calcio di punizione per " . ($side === 'away' ? $away : $home) . ": {$shooter} sistema il pallone."
            : "Calcio di punizione da posizione interessante.",

            'corner' => $shooter
            ? "{$shooter} conquista un calcio d'angolo: palla dalla bandierina."
            : "Calcio d'angolo: la difesa devia sul fondo.",

            'gk_save' => $origin === 'penalty' && $gk && $shooter
            ? "{$gk} intuisce il rigore e para il tiro di {$shooter}!"
            : ($origin === 'freekick' && $gk && $shooter
                ? "{$gk} respinge la punizione di {$shooter}."
                : ($origin === 'corner' && $gk
                    ? "{$gk} esce sul corner e salva la porta."
                    : ($gk
            ? self::pick([
                "{$gk} vola e respinge il tiro" . ($shooter ? " di {$shooter}" : '') . "! Che parata!",
                Yii::t('app', 'What a save by {gk}!', ['gk' => $gk]) . ($shooter ? " {$shooter} calcia," : '') . ' ' . Yii::t('app', 'but the goalkeeper is alert!'),
                "{$gk} si distende e blocca" . ($shooter ? " il tentativo di {$shooter}" : '') . ". Niente gol!",
            ])
            : self::pick([
                "Parata! Il portiere respinge la conclusione.",
                "Che intervento del portiere! Palla in corner.",
                Yii::t('app', 'Lightning reflexes from the goalkeeper, the shot is neutralised.'),
                    ])))),

            'near_miss' => $origin === 'freekick' && $shooter
            ? "Punizione di {$shooter} fuori di poco."
            : ($origin === 'corner' && $shooter
                ? "Corner battuto da {$shooter}, colpo di testa fuori di poco."
                : ($shooter
            ? self::pick([
                "{$shooter} calcia e sfiora il palo! Palla fuori di un soffio.",
                "Tiro di {$shooter} — palo! Occasione clamorosa sprecata.",
                "{$shooter} trova il tempo ma manda la palla fuori.",
                "Che brivido! {$shooter} sfiora la rete ma la palla finisce fuori.",
            ])
            : self::pick([
                "Che occasione! Il tiro sfiora il palo.",
                "Palla fuori di pochissimo! Occasione sprecata.",
                "Conclusione alta, niente gol.",
                    ]))),

            'midfield_duel' => $shooter
            ? self::pick([
                "Gioco bloccato a centrocampo, con {$shooter} che smista la palla.",
                "{$shooter} imposta la manovra, ma la difesa chiude bene i varchi.",
                "Il gioco staziona sulla mediana. Ottimo recupero palla di {$shooter}.",
            ])
            : self::pick([
                "Il gioco staziona a centrocampo in questa fase del match.",
                "Fase di studio sulla mediana, i ritmi si abbassano.",
                "Duelli intensi a centrocampo per il possesso del pallone.",
            ]),

            'attack_attempt' => $origin === 'freekick' && $shooter
            ? "Punizione battuta da {$shooter}, la difesa libera l'area."
            : ($origin === 'corner' && $shooter
                ? "Corner di {$shooter}, respinta della difesa sul primo palo."
                : ($shooter
            ? self::pick([
                "{$shooter} accelera in avanti! Azione offensiva palla al piede.",
                "Incursione pericolosa di {$shooter} che prova a sfondare centralmente.",
                "{$shooter} cerca lo spazio per servire i compagni in area avversaria.",
            ])
            : self::pick([
                "Azione offensiva! La palla viene smistata in area.",
                "Pressing in avanti, la difesa deve stringersi.",
                "Manovra d'attacco bloccata prima del tiro.",
                    ]))),

            'substitution' => self::pick([
                "Cambio in campo! L'allenatore mescola le carte.",
                "Sostituzione! Nuova energia fresca entra in campo.",
                "Cambio tattico! L'allenatore interviene.",
            ]),

            'tactic_change' => self::pick([
                "Cambio di modulo! L'allenatore ridisegna la squadra.",
                "Nuova tattica in campo! Si cambia assetto.",
                "L'allenatore lancia i segnali dalla panchina.",
            ]),

            'yellow_card' => $shooter
            ? self::pick([
                "Cartellino giallo per {$shooter}! L'arbitro lo ammonisce.",
                Yii::t('app', '{player} protests, but the referee is unmoved. Yellow!', ['player' => $shooter]),
                "Fallo tattico di {$shooter} — ammonito! Deve stare attento.",
            ])
            : self::pick([
                "Cartellino giallo! L'arbitro estrae il cartellino.",
                Yii::t('app', 'Booking! The player will need to avoid further fouls.'),
            ]),

            'red_card' => $shooter
            ? self::pick([
                "ROSSO! {$shooter} lascia il campo — la squadra rimane in dieci!",
                "Cartellino rosso per {$shooter}! Espulsione diretta.",
                "L'arbitro non ha dubbi: rosso per {$shooter}. Partita in salita!",
            ])
            : self::pick([
                Yii::t('app', 'STRAIGHT RED! Sent off! The team is down to ten.'),
                "Cartellino rosso! L'arbitro non perdona. In dieci!",
            ]),

            'injury' => $shooter
            ? self::pick([
                "{$shooter} si accascia al suolo e chiede il cambio. Infortunio!",
                "Brutto stop per {$shooter}: costretto ad abbandonare il campo.",
                "{$shooter} non riesce a continuare. Entrano i sanitari.",
            ])
            : self::pick([
                Yii::t('app', 'Injury on the pitch! The player is forced off.'),
                "Intervento dei sanitari — il giocatore non riesce a proseguire.",
            ]),

            default => '',
        };
    }

    private function buildSuspenseText(string $type, array $detail, Fixture $fixture): string
    {
        $shooter = $detail['shooter_name'] ?? ($detail['attacker_name'] ?? null);
        $gk      = $detail['gk_name'] ?? null;
        $sides   = ['L' => 'sinistra', 'C' => 'centro', 'R' => 'destra'];
        $side    = $sides[$detail['side'] ?? 'C'] ?? 'centro';

        if ($type === 'goal') {
            return $shooter ? self::pick([
                Yii::t('app', '{player} is one-on-one with the goalkeeper, the moment is decisive...', ['player' => $shooter]),
                "{$shooter} stoppa e calcia dalla {$side}...",
                "Azione travolgente, {$shooter} entra in area...",
                "{$shooter} prende palla, si coordina e conclude...",
            ]) : self::pick([
                "L'attaccante entra in area dalla {$side}...",
                "Conclusione dalla distanza, palla in traiettoria...",
                "Azione pericolosa verso la porta avversaria...",
            ]);
        }

        if ($type === 'gk_save') {
            return $shooter && $gk ? self::pick([
                "{$shooter} calcia deciso, {$gk} si allunga...",
                "Tiro di {$shooter} dalla {$side}, {$gk} in posizione...",
                "{$shooter} conclude, {$gk} si distende...",
            ]) : self::pick([
                "Tiro dalla {$side}, il portiere si tuffa...",
                "Conclusione potente, intervento del portiere...",
            ]);
        }

        // near_miss
        return $shooter ? self::pick([
            "{$shooter} riceve e calcia di prima intenzione dalla {$side}...",
            "{$shooter} si libera del marcatore e tenta la conclusione...",
            "Gran lancio, {$shooter} si avventa sulla palla...",
        ]) : self::pick([
            "Tiro improvviso dalla {$side}...",
            "Conclusione da dentro l'area...",
        ]);
    }

    private static function pick(array $options): string
    {
        return $options[array_rand($options)];
    }

    private function kickoffSideForFixture(int $fixtureId): string
    {
        return ($fixtureId % 2 === 0) ? 'away' : 'home';
    }

    private function oppositeSide(string $side): string
    {
        return $side === 'away' ? 'home' : 'away';
    }

    private function deriveGameState(int $homeScore, int $awayScore, string $side, int $minute): string
    {
        $diff = $homeScore - $awayScore;
        if ($side === 'away') {
            $diff = $awayScore - $homeScore;
        }

        if ($minute >= 80) {
            if ($diff < 0) {
                return 'late_push';
            }
            if ($diff > 0) {
                return 'time_wasting';
            }
            return 'late_push';
        }

        if ($diff > 0) {
            return 'winning';
        }
        if ($diff < 0) {
            if ($minute >= 60) {
                return 'high_press';
            }
            return 'losing';
        }
        if ($minute >= 60) {
            return 'balanced';
        }
        return 'drawing';
    }

    // ── SIP-0035: Staff bonus on department totals ────────────────────────

    protected function applyStaffProfileToTotals(array $totals, array $staffProfile): array
    {
        $technical = (array) ($staffProfile['technical_percent'] ?? []);
        $technicalCap = (float) (StrengthProfileV2::config()['staff']['technical_percent_cap'] ?? 0.0);
        $mapping = [
            'GK' => ['po'],
            'DF' => ['df'],
            'MF' => ['cn', 'rg', 'pa'],
            'FW' => ['cr', 'tc', 'tr', 'at_L', 'at_C', 'at_R'],
        ];
        foreach ($mapping as $department => $keys) {
            $multiplier = 1.0 + (max(0.0, min($technicalCap, (float) ($technical[$department] ?? 0.0))) / 100.0);
            foreach ($keys as $key) {
                if (array_key_exists($key, $totals)) {
                    $totals[$key] = (int) round((float) $totals[$key] * $multiplier);
                }
            }
        }
        return $totals;
    }

    // ── SIP-0038: load team tactic levels ────────────────────────────────

    protected function loadTactics(int $teamId): array
    {
        $row = Yii::$app->db->createCommand(
            'SELECT * FROM {{%training_tactic}} WHERE team_id=:t ORDER BY season DESC LIMIT 1',
            [':t' => $teamId]
        )->queryOne();

        return $row ?: TacticalTrainingHelper::DEFAULT_LEVELS;
    }

    /**
     * @param array<string,mixed> $training
     * @return array{
     *   style:string,
     *   marking:string,
     *   marking_level:int,
     *   offside_enabled:bool,
     *   focus_tactic:string,
     *   focus_level:int,
     *   attack_mult:float,
     *   def_mult:float,
     *   mid_mult:float,
     *   offside_mult:float,
     *   longball_mult:float,
     *   weather_tactic_mult:float,
     *   weather_trap_mult:float,
     *   staff:array<string,mixed>
     * }
     */
    protected function buildFormationTacticProfile(
        ?Formation $formation,
        array $training,
        ?array $staffProfile = null,
        string $weatherCode = MatchWeather::NEUTRAL,
        bool $heatedPitch = false
    ): array
    {
        $style = 'balanced';
        if ($formation) {
            $style = FormationAutoHelper::normalizeTactic((string) $formation->tactic);
        }

        $marking = 'zone';
        if ($formation && in_array((string) $formation->marking, ['zone', 'man'], true)) {
            $marking = (string) $formation->marking;
        }

        $offsideEnabled = $formation ? ((int) ($formation->offside_trap ?? 1) > 0) : true;
        $focus = $formation ? (string) ($formation->trained_tactic ?? '') : '';
        // SIP-0315: the weather scales the trained level (up to 150 when favoured).
        $weatherTacticMult = MatchWeather::tacticMultiplier($weatherCode, $focus, $heatedPitch);
        $trainedLevel = min(100, (int) ($focus !== '' ? ($training[$focus] ?? 0) : 0)) * $weatherTacticMult;
        $focusLevel = (int) round($trainedLevel);

        $staffProfile ??= $formation
            ? StaffMatchProfile::forTeamId((int) $formation->team_id)
            : StaffMatchProfile::fromRows([]);

        $profile = [
            'style' => $style,
            'marking' => $marking,
            'marking_level' => (int) ($training[$marking === 'man' ? 'marcatura_uomo' : 'marcatura_zona'] ?? 100),
            'offside_enabled' => $offsideEnabled,
            'focus_tactic' => $focus,
            'focus_level' => $focusLevel,
            'attack_mult' => 1.0,
            'def_mult' => 1.0,
            'mid_mult' => 1.0,
            'offside_mult' => 1.0,
            'longball_mult' => 1.0,
            'weather_tactic_mult' => $weatherTacticMult,
            'weather_trap_mult' => MatchWeather::offsideTrapMultiplier($weatherCode),
            'staff' => $staffProfile,
        ];

        $styleMods = match ($style) {
            'ultra_defensive'  => ['attack_mult' => 0.85, 'def_mult' => 1.15, 'mid_mult' => 0.94, 'offside_mult' => 1.08],
            'very_defensive'   => ['attack_mult' => 0.90, 'def_mult' => 1.10, 'mid_mult' => 0.96, 'offside_mult' => 1.05],
            'defensive'        => ['attack_mult' => 0.95, 'def_mult' => 1.05, 'mid_mult' => 0.98],
            'offensive'        => ['attack_mult' => 1.05, 'def_mult' => 0.95, 'mid_mult' => 1.02],
            'very_offensive'   => ['attack_mult' => 1.10, 'def_mult' => 0.90, 'mid_mult' => 1.04, 'longball_mult' => 1.03],
            'ultra_offensive', 'all_out_attack' => ['attack_mult' => 1.15, 'def_mult' => 0.85, 'mid_mult' => 1.06, 'longball_mult' => 1.05],
            default => [],
        };
        foreach ($styleMods as $k => $v) {
            $profile[$k] *= $v;
        }

        if ($trainedLevel > 0) {
            $focusPct = $trainedLevel / 100;
            // Values mirror Go SIP-0206 phase multipliers — keep in sync with worker-go/engine/match.go
            switch ($focus) {
                case 'pressing':
                    $profile['mid_mult'] *= (1.0 + 0.08 * $focusPct);
                    break;
                case 'possesso':
                    $profile['mid_mult'] *= (1.0 + 0.10 * $focusPct);
                    break;
                case 'contropiede':
                    $profile['attack_mult'] *= (1.0 + 0.075 * $focusPct);
                    break;
                case 'palla_bassa':
                    $profile['attack_mult'] *= (1.0 + 0.05 * $focusPct);
                    break;
                case 'lancio_lungo':
                    $profile['attack_mult'] *= (1.0 + 0.10 * $focusPct);
                    $profile['longball_mult'] *= (1.0 + 0.25 * $focusPct);
                    break;
                case 'catenaccio':
                    $profile['def_mult'] *= (1.0 + 0.12 * $focusPct);
                    break;
                case 'fuorigioco':
                    $profile['offside_mult'] *= (1.0 + 0.16 * $focusPct);
                    break;
                case 'ampiezza_fasce':
                    $profile['attack_mult'] *= (1.0 + 0.07 * $focusPct);
                    break;
                case 'attacco_centrale':
                    $profile['attack_mult'] *= (1.0 + 0.08 * $focusPct);
                    break;
            }
        }

        $profile = $this->applyStaffGateToTacticProfile($profile, $staffProfile);

        return $profile;
    }

    /** @var array<int, bool> SIP-0315: heated pitch per fixture, read once per match */
    private array $heatedPitchByFixture = [];

    private function homeHeatedPitch(Fixture $fixture): bool
    {
        $id = (int) $fixture->id;
        if (!array_key_exists($id, $this->heatedPitchByFixture)) {
            $this->heatedPitchByFixture[$id] = MatchWeather::teamHasHeatedPitch((int) $fixture->home_team_id);
        }

        return $this->heatedPitchByFixture[$id];
    }

    protected function applyStaffGateToTacticProfile(array $profile, array $staffProfile): array
    {
        $profile['def_mult'] *= (float) ($staffProfile['gate']['DF'] ?? 1.0);
        $profile['mid_mult'] *= (float) ($staffProfile['gate']['MF'] ?? 1.0);
        $profile['attack_mult'] *= (float) ($staffProfile['gate']['FW'] ?? 1.0);
        return $profile;
    }


    protected function markingModifier(string $marking, string $side, int|float $level = 100): float
    {
        return TacticalTrainingHelper::markingMultiplier($marking, $side, $level);
    }

    // ── SIP-0037: character training modifier ────────────────────────────

    /**
     * SIP-0037: Training XP modifier per character trait and stat.
     * Called once per stat per player in applyWeeklyTraining().
     *
     * @param string $position  player's position (GK/DF/MF/FW) for inflessibile
     */
    public static function characterTrainingMod(string $character, string $stat, string $position = ''): float
    {
        return CharacterTraitHelper::trainingModifier($character, $stat, $position, false, 50, 0);
    }

    protected function isPrimaryZoneForPosition(string $position, int $zone): bool
    {
        if ($zone <= 0) {
            return true;
        }
        $row = PitchZoneHelper::row($zone); // normalized 1..10
        $position = strtoupper($position);
        return match ($position) {
            'GK' => PitchZoneHelper::isGoalkeeperZone($zone),
            'DF', 'DM' => $row >= 2 && $row <= 4,
            'MF', 'AM' => $row >= 5 && $row <= 7,
            'FW' => $row >= 8,
            default => true,
        };
    }

    protected function areZonesAdjacent(int $a, int $b, int $distance = 1): bool
    {
        if ($a <= 0 || $b <= 0) {
            return false;
        }
        $coordA = PitchZoneHelper::coords($a);
        $coordB = PitchZoneHelper::coords($b);
        return abs($coordA['row'] - $coordB['row']) <= $distance
            && abs($coordA['lane'] - $coordB['lane']) <= $distance;
    }

    private function hasSetPieceResolution(array $events): bool
    {
        foreach ($events as $event) {
            if (!$event instanceof MatchEvent || !$event->detail) {
                continue;
            }
            $detail = json_decode((string) $event->detail, true);
            if (is_array($detail) && !empty($detail['set_piece_resolved'])) {
                return true;
            }
        }
        return false;
    }

    private function resolveSetPieceTaker(?Formation $formation, string $setPieceType): ?Player
    {
        if (!$formation) {
            return null;
        }
        $roleHelper = new FormationRoleHelper();
        return match ($setPieceType) {
            'penalty' => $roleHelper->resolvePenaltyTaker($formation),
            'freekick' => $roleHelper->resolveFreeKickTaker($formation),
            'corner' => $roleHelper->resolveCornerTaker($formation),
            default => null,
        };
    }

    private function pressurePrecisionBonus(Fixture $fixture, MatchState $state, string $side, int $min): int
    {
        $dangerous = MatchEvent::find()
            ->where(['fixture_id' => $fixture->id, 'team_side' => $side])
            ->andWhere(['type' => ['near_miss', 'gk_save']])
            ->count();
        $attacks = MatchEvent::find()
            ->where(['fixture_id' => $fixture->id, 'team_side' => $side, 'type' => 'attack_attempt'])
            ->count();
        $setPieces = MatchEvent::find()
            ->where(['fixture_id' => $fixture->id, 'team_side' => $side])
            ->andWhere(['type' => ['corner', 'freekick', 'penalty_awarded']])
            ->count();

        $bonus = ((int) $dangerous * 3) + ((int) $attacks) + ((int) $setPieces * 4);
        if ($min >= 60) {
            $bonus += (int) floor(($min - 59) / 3);
        }
        if ((int) $state->home_score + (int) $state->away_score === 0) {
            if ($min >= 55) {
                $bonus += 5;
            }
            if ($min >= 75) {
                $bonus += 7;
            }
        }

        return max(0, min(26, $bonus));
    }

    private function awardSetPiece(Fixture $fixture, MatchState $state, int $min, string $side, string $setPieceType, ?Player $taker = null): MatchEvent
    {
        $formation = $side === 'home' ? $state->homeFormation : $state->awayFormation;
        $taker = $taker ?: $this->resolveSetPieceTaker($formation, $setPieceType) ?: $this->getActivePlayer($fixture, $state, $side, 'FW');
        $eventType = match ($setPieceType) {
            'penalty' => 'penalty_awarded',
            'freekick' => 'freekick',
            default => 'corner',
        };

        $field = "pending_{$side}_actions";
        $actions = json_decode((string) ($state->$field ?? '[]'), true);
        if (!is_array($actions)) {
            $actions = [];
        }
        $actions[] = [
            'type' => 'set_piece',
            'set_piece' => $setPieceType,
            'taker_id' => $taker?->id,
            'awarded_minute' => $min,
        ];
        $state->$field = json_encode($actions);

        return $this->saveEvent($fixture, $min, $eventType, $side, $taker?->id, [
            'set_piece' => $setPieceType,
            'taker_name' => $taker?->name,
            'attacker_name' => $taker?->name,
        ]);
    }

    private function resolvePendingSetPieceAction(Fixture $fixture, MatchState $state, string $side, array $action, int $min): ?MatchEvent
    {
        $setPieceType = (string) ($action['set_piece'] ?? '');
        if (!in_array($setPieceType, ['corner', 'freekick', 'penalty'], true)) {
            return null;
        }

        $formation = $side === 'home' ? $state->homeFormation : $state->awayFormation;
        $taker = !empty($action['taker_id']) ? Player::findOne((int) $action['taker_id']) : null;
        $taker = $taker ?: $this->resolveSetPieceTaker($formation, $setPieceType) ?: $this->getActivePlayer($fixture, $state, $side, 'FW');
        $actor = $setPieceType === 'corner'
            ? ($this->getWeightedActiveScorer($fixture, $state, $side, $taker?->id) ?: $taker)
            : $taker;
        $oppSide = $side === 'home' ? 'away' : 'home';
        $gk = $this->getActivePlayer($fixture, $state, $oppSide, 'GK');
        $roll = mt_rand(1, 100);

        $eventType = 'attack_attempt';
        $player = $actor;
        $detail = [
            'set_piece' => $setPieceType,
            'origin' => $setPieceType,
            'set_piece_resolved' => true,
            'taker_name' => $taker?->name,
            'attacker_name' => $actor?->name,
            'shooter_name' => $actor?->name,
            'gk_name' => $gk?->name,
            'home_score' => $state->home_score,
            'away_score' => $state->away_score,
        ];

        if ($setPieceType === 'penalty') {
            $detail['is_penalty'] = true;
            $pressureBonus = $this->pressurePrecisionBonus($fixture, $state, $side, $min);
            $gkReflex = $this->playerTalentLevel($gk, 'riflessi');
            $takerComposure = $this->playerTalentLevel($taker, 'freddezza');
            $takerSetPiece = $this->playerTalentLevel($taker, 'calci_piazzati');
            $goalThreshold = max(58, min(86, 74 + (($takerComposure + $takerSetPiece) * 1.5) - ($gkReflex * 2.5)));
            $goalThreshold = min(88, $goalThreshold + (int) floor($pressureBonus / 2));
            $saveThreshold = min(97, max($goalThreshold + 10, $goalThreshold + 16 + ($gkReflex * 3)));
            if ($roll <= $goalThreshold) {
                $eventType = 'goal';
                $scoreField = "{$side}_score";
                $state->$scoreField++;
                $detail['home_score'] = $state->home_score;
                $detail['away_score'] = $state->away_score;
                $detail['scorer_name'] = $actor?->name;
            } elseif ($roll <= $saveThreshold) {
                $eventType = 'gk_save';
                $player = $gk;
            } else {
                $eventType = 'penalty_miss';
            }
            return $this->saveEvent($fixture, $min, $eventType, $side, $player?->id, $detail);
        }

        if ($setPieceType === 'freekick') {
            $pressureBonus = $this->pressurePrecisionBonus($fixture, $state, $side, $min);
            $gkReflex = $this->playerTalentLevel($gk, 'riflessi');
            $takerComposure = $this->playerTalentLevel($taker, 'freddezza');
            $takerSetPiece = $this->playerTalentLevel($taker, 'calci_piazzati');
            $goalThreshold = max(12, min(34, 20 + ($takerSetPiece * 2.5) + $takerComposure - ($gkReflex * 1.5)));
            $goalThreshold = min(35, $goalThreshold + (int) floor($pressureBonus / 2));
            $saveThreshold = min(66, max($goalThreshold + 18, $goalThreshold + 26 + ($gkReflex * 2)));
            if ($roll <= $goalThreshold) {
                $eventType = 'goal';
                $scoreField = "{$side}_score";
                $state->$scoreField++;
                $detail['home_score'] = $state->home_score;
                $detail['away_score'] = $state->away_score;
                $detail['scorer_name'] = $actor?->name;
            } elseif ($roll <= $saveThreshold) {
                $eventType = 'gk_save';
                $player = $gk;
            } elseif ($roll <= 76) {
                $eventType = 'near_miss';
            }
            return $this->saveEvent($fixture, $min, $eventType, $side, $player?->id, $detail);
        }

        $pressureBonus = $this->pressurePrecisionBonus($fixture, $state, $side, $min);
        $attHeading = $this->teamHeadingTalentLevel($fixture, $state, $side);
        $defHeading = $this->teamHeadingTalentLevel($fixture, $state, $oppSide);
        $takerSetPiece = $this->playerTalentLevel($taker, 'calci_piazzati');
        $cornerGoalThreshold = min(0.28, $this->headingCornerGoalThreshold($attHeading, $defHeading) + ($takerSetPiece * 0.012));
        $cornerGoalRoll = min(100, max(0, (int) round(($cornerGoalThreshold * 100) + floor($pressureBonus / 2))));
        if ($roll <= $cornerGoalRoll) {
            $eventType = 'goal';
            $scoreField = "{$side}_score";
            $state->$scoreField++;
            $detail['home_score'] = $state->home_score;
            $detail['away_score'] = $state->away_score;
            $detail['scorer_name'] = $actor?->name;
        } elseif ($roll <= 40) {
            $eventType = 'gk_save';
            $player = $gk;
        } elseif ($roll <= 72) {
            $eventType = 'near_miss';
        }
        return $this->saveEvent($fixture, $min, $eventType, $side, $player?->id, $detail);
    }

    protected function applyPendingActions(
        Fixture $fixture,
        MatchState $state,
        int $min,
        bool $queueCpuActions = true,
        bool $resolveSetPieces = true
    ): array
    {
        $events = [];
        if ($queueCpuActions) {
            $this->queueCpuLiveActions($fixture, $state, $min);
        }
        foreach (['home', 'away'] as $side) {
            $field = "pending_{$side}_actions";
            $actions = json_decode($state->$field ?? '[]', true);
            if (empty($actions))
                continue;

            $remaining = [];
            foreach ($actions as $action) {
                if (($action['type'] ?? '') === 'set_piece') {
                    if (!$resolveSetPieces) {
                        $remaining[] = $action;
                        continue;
                    }
                    $event = $this->resolvePendingSetPieceAction($fixture, $state, $side, $action, $min);
                    if ($event) {
                        $events[] = $event;
                    }
                } elseif (($action['type'] ?? '') === 'substitution') {
                    if ((int) $state->clock_version > 0) { $remaining[] = $action; continue; }
                    $subsField = "{$side}_subs_used";
                    $state->$subsField++;
                    $outPlayer = \app\models\Player::findOne($action['out']);
                    $inPlayer  = \app\models\Player::findOne($action['in']);
                    $events[] = $this->saveEvent($fixture, $min, 'substitution', $side, $action['in'], [
                        'out'      => $action['out'],
                        'in'       => $action['in'],
                        'out_name' => $outPlayer?->name,
                        'in_name'  => $inPlayer?->name,
                    ]);
                    // Actually swap player in formation slot
                    $this->performSubstitution($state, $side, $action['out'], $action['in']);
                } elseif (($action['type'] ?? '') === 'tactic_change') {
                    $formField = "{$side}_formation_id";
                    if ($state->$formField) {
                        $formation = Formation::findOne($state->$formField);
                        if ($formation) {
                            $formation->tactic = $action['tactic'];
                            $formation->marking = $action['marking'] ?? 'zone';
                            if (array_key_exists('offside_trap', $action)) {
                                $formation->offside_trap = (int) ((int) $action['offside_trap'] > 0 ? 1 : 0);
                            }
                            if (array_key_exists('trained_tactic', $action)) {
                                $formation->trained_tactic = $action['trained_tactic'] !== '' ? (string) $action['trained_tactic'] : null;
                            }
                            $formation->save(false, ['tactic', 'marking', 'offside_trap', 'trained_tactic', 'updated_at']);
                        }
                    }
                    $events[] = $this->saveEvent($fixture, $min, 'tactic_change', $side, null, $action);
                }
            }
            $state->$field = json_encode($remaining);
        }
        return $events;
    }

    private function queueCpuLiveActions(Fixture $fixture, MatchState $state, int $min): void
    {
        foreach (['home', 'away'] as $side) {
            $team = $side === 'home' ? $fixture->homeTeam : $fixture->awayTeam;
            if (!$team || (int) ($team->is_cpu ?? 0) !== 1) {
                continue;
            }
            $difficulty = CpuDifficultyHelper::resolveDifficulty($team, (int) ($fixture->competition_id ?? 0));
            $profile = CpuDifficultyHelper::profile($difficulty);

            $field = "pending_{$side}_actions";
            $actions = json_decode((string) ($state->$field ?? '[]'), true);
            if (!is_array($actions)) {
                $actions = [];
            }

            if ($this->cpuShouldQueueTacticChange($actions, $min, $profile)) {
                $actions[] = $this->buildCpuTacticChangeAction($state, $side, $min, $profile, (int) $team->id);
            }

            if ($this->cpuShouldQueueSubstitution($actions, $state, $side, $min, $profile)) {
                $subAction = $this->buildCpuSubstitutionAction($state, $side, $min, $profile);
                if ($subAction !== null) {
                    $actions[] = $subAction;
                }
            }

            $state->$field = json_encode($actions);
        }
    }

    /**
     * @param array<int,array<string,mixed>> $actions
     */
    private function cpuShouldQueueTacticChange(array $actions, int $min, array $profile): bool
    {
        $start = max(1, (int) ($profile['tactic_start_min'] ?? 30));
        $interval = max(1, (int) ($profile['tactic_interval'] ?? 10));
        if ($min < $start || ($min % $interval) !== 0) {
            return false;
        }
        foreach ($actions as $action) {
            if (($action['type'] ?? '') === 'tactic_change') {
                return false;
            }
        }
        return true;
    }

    private function buildCpuTacticChangeAction(MatchState $state, string $side, int $min, array $profile, int $teamId): array
    {
        $diff = $side === 'home'
            ? ((int) $state->home_score - (int) $state->away_score)
            : ((int) $state->away_score - (int) $state->home_score);
        $difficulty = (string) ($profile['level'] ?? 'normal');

        $coach = Staff::find()->where(['team_id' => $teamId, 'role' => Staff::ROLE_HEAD_COACH])->one();
        $coachStyle = $coach ? (string) ($coach->playing_style ?? 'balanced') : 'balanced';

        $baseTactic = match ($coachStyle) {
            'defensive'      => 'defensive',
            'offensive'      => 'offensive',
            'wing_play'      => 'offensive',
            'counter_attack' => 'defensive',
            'pressing_master' => 'balanced',
            'tactical'       => 'balanced',
            default          => 'balanced',
        };
        $baseFocus = match ($coachStyle) {
            'defensive'       => 'catenaccio',
            'offensive'       => 'palla_bassa',
            'wing_play'       => 'ampiezza_fasce',
            'counter_attack'  => 'contropiede',
            'pressing_master' => 'pressing',
            'tactical'        => 'possesso',
            default           => 'possesso',
        };

        $tactic = $baseTactic;
        $marking = in_array($difficulty, ['competitive', 'hardcore'], true) ? 'man' : 'zone';
        $offsideTrap = in_array($difficulty, ['competitive', 'hardcore'], true) ? 1 : 0;
        $trainedTactic = $baseFocus;
        $losingAttackMin = (int) ($profile['losing_attack_min'] ?? 68);
        $winningDefMin = (int) ($profile['winning_def_min'] ?? 60);

        if ($diff <= -2 && $min >= max(45, $losingAttackMin - 8)) {
            $tactic = $coachStyle === 'defensive' ? 'very_offensive' : 'ultra_offensive';
            $marking = 'man';
            $offsideTrap = 1;
            $trainedTactic = $coachStyle === 'counter_attack' ? 'contropiede' : 'pressing';
        } elseif ($diff <= -1 && $min >= $losingAttackMin) {
            $tactic = $coachStyle === 'defensive' ? 'offensive' : 'very_offensive';
            $marking = 'man';
            $offsideTrap = 1;
            $trainedTactic = $coachStyle === 'counter_attack' ? 'contropiede' : $baseFocus;
        } elseif ($diff >= 2 && $min >= max(45, $winningDefMin - 6)) {
            $tactic = $coachStyle === 'offensive' ? 'defensive' : 'ultra_defensive';
            $marking = 'zone';
            $offsideTrap = $coachStyle === 'pressing_master' ? 1 : 0;
            $trainedTactic = $coachStyle === 'pressing_master' ? 'pressing' : 'catenaccio';
        } elseif ($diff >= 1 && $min >= $winningDefMin) {
            $tactic = $coachStyle === 'offensive' ? 'balanced' : 'very_defensive';
            $marking = 'zone';
            $offsideTrap = 0;
            $trainedTactic = $baseFocus;
        } elseif ($diff === 0 && $min >= max(70, $winningDefMin + 14)) {
            $tactic = $baseTactic;
            $marking = 'zone';
            $offsideTrap = 1;
            $trainedTactic = $baseFocus;
        }

        return [
            'type' => 'tactic_change',
            'tactic' => $tactic,
            'marking' => $marking,
            'offside_trap' => $offsideTrap,
            'trained_tactic' => $trainedTactic,
            'cpu_auto' => 1,
            // SIP-0240: carry the coach name so the commentary can name who changed the setup.
            'coach' => $coach ? (string) $coach->name : '',
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $actions
     */
    private function cpuShouldQueueSubstitution(array $actions, MatchState $state, string $side, int $min, array $profile): bool
    {
        $subMinutes = array_values(array_filter(array_map('intval', (array) ($profile['sub_minutes'] ?? [46, 60, 75]))));
        if (!in_array($min, $subMinutes, true)) {
            return false;
        }
        $subsField = "{$side}_subs_used";
        $maxSubs = max(1, min(5, count($subMinutes)));
        if ((int) ($state->$subsField ?? 0) >= $maxSubs) {
            return false;
        }
        foreach ($actions as $action) {
            if (($action['type'] ?? '') === 'substitution') {
                return false;
            }
        }
        return true;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function buildCpuSubstitutionAction(MatchState $state, string $side, int $min, array $profile): ?array
    {
        $formField = "{$side}_formation_id";
        $formationId = (int) ($state->$formField ?? 0);
        if ($formationId <= 0) {
            return null;
        }

        $formation = Formation::find()->where(['id' => $formationId])->with('slots.player')->one();
        if (!$formation) {
            return null;
        }

        $starters = [];
        $bench = [];
        foreach ($formation->slots as $slot) {
            $player = $slot->player;
            if (!$player) {
                continue;
            }
            if (!PitchZoneHelper::isOnPitch((int) ($slot->zone ?? 0))) {
                $bench[] = $player;
            } else {
                $starters[] = $player;
            }
        }
        if (empty($starters) || empty($bench)) {
            return null;
        }

        $freshnessThreshold = $min >= 75 ? 66 : ($min >= 60 ? 58 : 52);
        $freshnessThreshold += (int) ($profile['freshness_threshold_adj'] ?? 0);
        $freshnessThreshold = max(40, min(85, $freshnessThreshold));
        usort($starters, static function (Player $a, Player $b): int {
            $fa = (int) ($a->freshness ?? 0);
            $fb = (int) ($b->freshness ?? 0);
            if ($fa !== $fb) {
                return $fa <=> $fb;
            }
            return ((int) ($a->form ?? 0)) <=> ((int) ($b->form ?? 0));
        });

        $outPlayer = null;
        foreach ($starters as $candidate) {
            if ((int) ($candidate->injury_weeks ?? 0) > 0) {
                continue;
            }
            if ((int) ($candidate->freshness ?? 0) <= $freshnessThreshold) {
                $outPlayer = $candidate;
                break;
            }
        }
        if ($outPlayer === null) {
            return null;
        }

        $samePosBench = array_values(array_filter($bench, static function (Player $p) use ($outPlayer): bool {
            return (string) ($p->position ?? '') === (string) ($outPlayer->position ?? '');
        }));
        $pool = !empty($samePosBench) ? $samePosBench : $bench;
        usort($pool, static function (Player $a, Player $b): int {
            $ga = (int) ($a->general_skill ?? 0);
            $gb = (int) ($b->general_skill ?? 0);
            if ($ga !== $gb) {
                return $gb <=> $ga;
            }
            return ((int) ($b->freshness ?? 0)) <=> ((int) ($a->freshness ?? 0));
        });

        $inPlayer = null;
        foreach ($pool as $candidate) {
            if ((int) ($candidate->injury_weeks ?? 0) > 0) {
                continue;
            }
            if ((int) ($candidate->condition ?? 0) < 30) {
                continue;
            }
            $inPlayer = $candidate;
            break;
        }
        if ($inPlayer === null) {
            return null;
        }

        return [
            'type' => 'substitution',
            'out' => (int) $outPlayer->id,
            'in' => (int) $inPlayer->id,
            'cpu_auto' => 1,
        ];
    }

    protected function performSubstitution(MatchState $state, string $side, int $outId, int $inId): void
    {
        $formField = "{$side}_formation_id";
        if (!$state->$formField)
            return;

        // Find the slot with the outgoing player and swap
        $slot = \app\models\FormationSlot::findOne([
            'formation_id' => $state->$formField,
            'player_id' => $outId,
        ]);
        if ($slot) {
            $slot->player_id = $inId;
            $slot->save();
        }
    }

    protected function finalizeMatch(Fixture $fixture, MatchState $state): void
    {
        $fixture->home_score = $state->home_score;
        $fixture->away_score = $state->away_score;
        $fixture->status = Fixture::STATUS_FINISHED;
        $fixture->save();

        // Youth: update standings FIRST (before anything that could crash),
        // then best-effort growth + stats
        if ($fixture->competition?->type === 'youth') {
            $this->updateStanding(
                $fixture->competition_id,
                $fixture->home_team_id,
                $state->home_score,
                $state->away_score,
                true,
                $this->countPenaltyGoalsForSide($fixture->id, 'home'),
                $this->countPenaltyGoalsForSide($fixture->id, 'away')
            );
            $this->updateStanding(
                $fixture->competition_id,
                $fixture->away_team_id,
                $state->away_score,
                $state->home_score,
                false,
                $this->countPenaltyGoalsForSide($fixture->id, 'away'),
                $this->countPenaltyGoalsForSide($fixture->id, 'home')
            );
            try {
                $this->savePlayerStats($fixture, $state);
                $this->applyYouthMatchGrowth($fixture);
            } catch (\Throwable $e) {
                Yii::warning('Youth post-match processing failed: ' . $e->getMessage(), __METHOD__);
            }
            $this->createMatchResultNews($fixture, $state);
            return;
        }

        // Persist player stats for all matches (SIP-0068 needs minutes even for friendly)
        $this->savePlayerStats($fixture, $state);

        // SIP-0169: admin quick matches are a simulation sandbox. Keep fixture,
        // events and per-fixture stats for replay/debugging, but stop before any
        // persistent team/player side effect or manager notification.
        if ($fixture->competition?->type === 'admin_test') {
            return;
        }

        // Competitive-only suspension serving
        if ($fixture->competition && $fixture->competition->type !== 'friendly') {
            $this->serveSuspensions($fixture);
        }

        // SIP-0068: accumulate quadrant + cell experience post-match (all match types)
        try {
            (new \app\components\PlayerExperienceService())->applyFixtureExperience($fixture->id);
        } catch (\Throwable $e) {
            Yii::warning('SIP-0068 exp accumulation failed: ' . $e->getMessage(), __METHOD__);
        }

        // SIP-0059: clear man-markings when match ends
        \app\models\ManMarking::clearForFixture($fixture->id);

        // Friendly attendance effects (ticket price → spectators → revenue/fatigue)
        if ($fixture->competition?->type === 'friendly') {
            $this->applyFriendlyStarterProgression($fixture, $state);
            $this->applyFriendlyAttendanceEffects($fixture);
        }

        MatchRevenueService::creditFixture($fixture);

        // SIP-0050: news for human managers involved
        $this->createMatchResultNews($fixture, $state);

        // Freshness cost for all match types based on minutes played
        $this->applyMatchFreshnessCost($fixture, $state);

        // Friendlies grant activity/young-player missions, but no result rewards.
        if ($fixture->competition?->type === 'friendly') {
            \app\components\MatchRewardService::applyForFixture($fixture);
            return;
        }

        // SIP-0100 / SIP-0222: achievements + weekly result missions for human managers.
        // Centralised and made idempotent in MatchRewardService so the Go worker (which
        // settles official fixtures and never runs this method) applies the same rewards
        // via the match.rewards orchestrator event or the reconcile command.
        \app\components\MatchRewardService::applyForFixture($fixture);

        if ($fixture->competition->type !== \app\models\Competition::TYPE_LEAGUE) {
            return;
        }

        // Update league standings only. Cups advance through CupCompetitionService.
        $this->updateStanding(
            $fixture->competition_id,
            $fixture->home_team_id,
            $state->home_score,
            $state->away_score,
            true,
            $this->countPenaltyGoalsForSide($fixture->id, 'home'),
            $this->countPenaltyGoalsForSide($fixture->id, 'away')
        );
        $this->updateStanding(
            $fixture->competition_id,
            $fixture->away_team_id,
            $state->away_score,
            $state->home_score,
            false,
            $this->countPenaltyGoalsForSide($fixture->id, 'away'),
            $this->countPenaltyGoalsForSide($fixture->id, 'home')
        );
    }

    private function applyYouthMatchGrowth(Fixture $fixture): void
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT player_id FROM {{%player_stat}} WHERE fixture_id = :f AND minutes_played >= 30',
            [':f' => (int) $fixture->id]
        )->queryColumn();

        if (empty($rows)) {
            return;
        }

        // +1 general_skill capped at potential, only for youth players
        \app\models\Player::updateAll(
            ['general_skill' => new \yii\db\Expression('LEAST(potential, general_skill + 1)')],
            ['id' => $rows, 'is_youth' => 1]
        );
    }

    private function applyFriendlyAttendanceEffects(Fixture $fixture): void
    {
        $stadium = \app\models\Stadium::findOne(['team_id' => $fixture->home_team_id]);
        if (!$stadium || $stadium->capacity <= 0) return;

        $ticketPrice  = (int)($fixture->friendly_ticket_price ?? $stadium->ticket_price);
        $normalPrice  = max(1, (int)$stadium->ticket_price);
        // SIP-0289 DEP-10: operative capacity (built minus active seat damage).
        $capacity     = $stadium->operativeCapacity();

        // Spectators: inverse of price (free = 85% capacity, normal = ~42%, high = few)
        $ratio      = $normalPrice / ($normalPrice + max(0, $ticketPrice));
        $spectators = (int)($capacity * $ratio * 0.85);
        $spectators = max(0, min($capacity, $spectators));

        $fixture->friendly_spectators = $spectators;
        $fixture->save(false);

        $attendancePct = $capacity > 0 ? $spectators / $capacity : 0;
        $homeTeam      = $fixture->homeTeam;
        $scope         = \app\models\User::telegramMatchScopeForCompetition($fixture->competition?->type ?? null);

        if ($attendancePct >= 0.60) {
            // High attendance: +1 form for all home players, revenue flows normally
            \app\models\Player::updateAll(
                ['form' => new \yii\db\Expression('LEAST(99, form + 1)')],
                ['team_id' => $fixture->home_team_id]
            );
            if ($homeTeam?->user_id) {
                NotificationService::notify(
                    (int)$homeTeam->user_id,
                    \app\models\NewsItem::CAT_MATCH, '📣',
                    sprintf('Amichevole: %d spettatori allo stadio!', $spectators),
                    'Grande atmosfera — +1 forma per tutta la rosa',
                    '', 0,
                    "📣 <b>Grande atmosfera!</b>\nAmichevole con {$spectators} spettatori — +1 forma.",
                    \app\models\User::telegramMatchCategory($scope, 'start')
                );
            }
        } elseif ($attendancePct < 0.20) {
            // Low attendance: freshness -3, no revenue
            \app\models\Player::updateAll(
                ['freshness' => new \yii\db\Expression('GREATEST(0, freshness - 3)')],
                ['team_id' => $fixture->home_team_id]
            );
            // Mark as no revenue
            $fixture->revenue_credited = 1; // skip in weekly pay
            $fixture->save(false);
            if ($homeTeam?->user_id) {
                \app\components\NewsService::create(
                    (int)$homeTeam->user_id,
                    \app\models\NewsItem::CAT_MATCH,
                    '😶',
                    sprintf('Amichevole quasi deserta: %d spettatori', $spectators),
                    'Nessun incasso — i giocatori hanno perso 3 punti freschezza',
                    '',
                    1
                );
            }
        }
    }

    private function applyFriendlyStarterFatigue(MatchState $state): void
    {
        foreach (['home_formation_id', 'away_formation_id'] as $field) {
            $formationId = (int) ($state->{$field} ?? 0);
            if ($formationId <= 0) {
                continue;
            }

            $playerIds = \app\models\FormationSlot::find()
                ->select('player_id')
                ->where(['formation_id' => $formationId])
                ->andWhere(['not', ['player_id' => null]])
                ->column();
            if (empty($playerIds)) {
                continue;
            }

            \app\models\Player::updateAll(
                ['freshness' => new \yii\db\Expression('GREATEST(0, freshness - 3)')],
                ['id' => $playerIds]
            );
        }
    }

    /**
     * Reduce freshness for all players who played, proportional to minutes.
     * Applied to every match type (league + friendly).
     * Effort level modifier: effort=100 → ×1.55, effort=0 → ×0.55.
     */
    private function applyMatchFreshnessCost(Fixture $fixture, MatchState $state): void
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT ps.player_id, ps.minutes_played, p.team_id, p.age
             FROM {{%player_stat}} ps
             JOIN {{%player}} p ON p.id = ps.player_id
             WHERE ps.fixture_id = :f AND ps.minutes_played > 0',
            [':f' => (int) $fixture->id]
        )->queryAll();

        if (empty($rows)) {
            return;
        }

        $homeEffort = (int)($state->home_effort_level ?? 50);
        $awayEffort = (int)($state->away_effort_level ?? 50);

        foreach ($rows as $row) {
            $playerId = (int) $row['player_id'];
            $minutes  = (int) $row['minutes_played'];

            // Base cost: 8 full match, 5 half, 3 short
            $base = match (true) {
                $minutes >= 80 => 8,
                $minutes >= 45 => 5,
                default        => 3,
            };

            // Determine side effort
            $isHome = (int) $row['team_id'] === (int) $fixture->home_team_id;
            $effortLevel = $isHome ? $homeEffort : $awayEffort;
            $effortMod   = self::effortFreshnessMod($effortLevel);
            $ageMod      = PlayerAttributeHelper::matchFreshnessAgeMultiplier((int) $row['age']);
            $cost        = (int) max(1, round($base * $effortMod * $ageMod));

            Yii::$app->db->createCommand(
                'UPDATE {{%player}} SET freshness = GREATEST(1, freshness - :cost) WHERE id = :pid',
                [':cost' => $cost, ':pid' => $playerId]
            )->execute();
        }
    }

    private function applyFriendlyStarterProgression(Fixture $fixture, MatchState $state): void
    {
        $homeInitial = $this->extractInitialLineupForSide($fixture, $state, 'home');
        $awayInitial = $this->extractInitialLineupForSide($fixture, $state, 'away');

        $homeDelta = $this->friendlyStatDelta(
            $state->home_score <=> $state->away_score
        );
        $awayDelta = $this->friendlyStatDelta(
            $state->away_score <=> $state->home_score
        );

        $this->applyFriendlyDeltaToPlayers($homeInitial, $homeDelta);
        $this->applyFriendlyDeltaToPlayers($awayInitial, $awayDelta);
    }

    /**
     * @return array{form:int,freshness:int,experience:int}
     */
    private function friendlyStatDelta(int $comparison): array
    {
        // comparison: 1 win, 0 draw, -1 loss
        return match ($comparison) {
            1 => ['form' => 3, 'freshness' => -5, 'experience' => 2],
            0 => ['form' => 1, 'freshness' => -3, 'experience' => 1],
            default => ['form' => -2, 'freshness' => -4, 'experience' => 1],
        };
    }

    /**
     * @param int[] $playerIds
     * @param array{form:int,freshness:int,experience:int} $delta
     */
    private function applyFriendlyDeltaToPlayers(array $playerIds, array $delta): void
    {
        if (empty($playerIds)) {
            return;
        }

        $players = Player::find()->where(['id' => $playerIds])->all();
        foreach ($players as $player) {
            $player->form = (int) max(1, min(100, ((int) $player->form) + (int) $delta['form']));
            $player->freshness = (int) max(1, min(100, ((int) $player->freshness) + (int) $delta['freshness']));
            $player->experience = (int) max(1, min(100, ((int) $player->experience) + (int) $delta['experience']));
            $player->save(false, ['form', 'freshness', 'experience', 'updated_at']);
        }
    }

    /**
     * @return int[]
     */
    private function extractInitialLineupForSide(Fixture $fixture, MatchState $state, string $side): array
    {
        $formationId = $side === 'home' ? (int) $state->home_formation_id : (int) $state->away_formation_id;
        $teamId = $side === 'home' ? (int) $fixture->home_team_id : (int) $fixture->away_team_id;
        $initialLineup = $this->extractLineupPlayerIds($formationId, $teamId);

        $subEvents = MatchEvent::find()
            ->where(['fixture_id' => $fixture->id, 'type' => 'substitution', 'team_side' => $side])
            ->orderBy(['minute' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        for ($i = count($subEvents) - 1; $i >= 0; $i--) {
            $detail = $subEvents[$i]->detail ? (json_decode($subEvents[$i]->detail, true) ?? []) : [];
            $outId = (int) ($detail['out'] ?? 0);
            $inId = (int) ($detail['in'] ?? 0);
            if ($inId > 0) {
                $initialLineup = array_values(array_filter(
                    $initialLineup,
                    static fn($id) => (int) $id !== $inId
                ));
            }
            if ($outId > 0 && !in_array($outId, $initialLineup, true)) {
                $initialLineup[] = $outId;
            }
        }

        $initialLineup = array_values(array_unique(array_map('intval', $initialLineup)));
        if (count($initialLineup) > 11) {
            $initialLineup = array_slice($initialLineup, 0, 11);
        }
        return $initialLineup;
    }

    private function createDisciplineNews(Fixture $fixture, string $side, \app\models\Player $player, string $reason, int $matches): void
    {
        $team = $side === 'home' ? $fixture->homeTeam : $fixture->awayTeam;
        if (!$team?->user_id || $matches <= 0 || $fixture->competition?->type === 'youth') return;
        NotificationService::discipline(
            (int)$team->user_id,
            (string)$player->name,
            $reason,
            $matches,
            \app\models\User::telegramMatchScopeForCompetition($fixture->competition?->type ?? null)
        );
    }

    protected function createMatchResultNews(Fixture $fixture, MatchState $state): void
    {
        foreach ([
            ['team_id' => $fixture->home_team_id, 'myScore' => $state->home_score, 'oppScore' => $state->away_score, 'opp' => $fixture->awayTeam?->name],
            ['team_id' => $fixture->away_team_id, 'myScore' => $state->away_score, 'oppScore' => $state->home_score, 'opp' => $fixture->homeTeam?->name],
        ] as $side) {
            $team = \app\models\Team::findOne($side['team_id']);
            if (!$team || !$team->user_id) continue;

            [$icon, $result] = match(true) {
                $side['myScore'] > $side['oppScore'] => ['⚽', 'Vinto'],
                $side['myScore'] === $side['oppScore'] => ['🤝', 'Pareggiato'],
                default => ['❌', 'Sconfitto'],
            };
            $scope = \app\models\User::telegramMatchScopeForCompetition($fixture->competition?->type ?? null);
            $type  = match ($scope) {
                'youth'    => \Yii::t('app', 'Match type: Youth'),
                'friendly' => \Yii::t('app', 'Match type: Friendly'),
                default    => \Yii::t('app', 'Match type: League'),
            };
            $linkUrl = \Yii::$app instanceof \yii\web\Application
                ? \Yii::$app->urlManager->createUrl(['/fixture/view', 'id' => $fixture->id])
                : '/fixture/view?id=' . $fixture->id;
            NotificationService::matchResult(
                (int)$team->user_id,
                $icon,
                "{$result} {$side['myScore']}–{$side['oppScore']} contro {$side['opp']}",
                $type,
                $linkUrl,
                $scope
            );
        }
    }

    protected function serveSuspensions(Fixture $fixture): void
    {
        // Decrement suspended_matches for all players in both squads who served today.
        // Players with suspended_matches > 0 were blocked from the formation;
        // after this match completes they have served one game.
        // Do not decrement bans created by cards in this same fixture.
        \Yii::$app->db->createCommand(
            <<<SQL
UPDATE {{%player}} p
SET p.suspended_matches = p.suspended_matches - 1
WHERE p.team_id IN (:homeTeamId, :awayTeamId)
  AND p.suspended_matches > 0
  AND NOT EXISTS (
    SELECT 1
    FROM {{%match_event}} me
    WHERE me.fixture_id = :fixtureId
      AND me.player_id = p.id
      AND me.type IN ('yellow_card', 'red_card')
  )
SQL,
            [
                ':homeTeamId' => $fixture->home_team_id,
                ':awayTeamId' => $fixture->away_team_id,
                ':fixtureId' => $fixture->id,
            ]
        )->execute();
    }

    protected function savePlayerStats(Fixture $fixture, MatchState $state): void
    {
        $goals = MatchEvent::find()
            ->where(['fixture_id' => $fixture->id, 'type' => 'goal'])
            ->all();

        $stats = []; // [player_id => stat row]

        foreach ($goals as $event) {
            $d = $event->detail ? json_decode($event->detail, true) : [];
            $teamId = $event->team_side === 'home' ? $fixture->home_team_id : $fixture->away_team_id;

            // Scorer
            $scorerId = $event->player_id;
            if ($scorerId) {
                if (!isset($stats[$scorerId])) {
                    $stats[$scorerId] = $this->blankPlayerStatRow($teamId);
                }
                $stats[$scorerId]['goals']++;
                if ($this->isPenaltyGoal($d)) {
                    $stats[$scorerId]['penalties_scored']++;
                }
            }

            // Assist (stored as assister_id in detail if available)
            $assistId = $d['assister_id'] ?? null;
            if ($assistId && $assistId !== $scorerId) {
                if (!isset($stats[$assistId])) {
                    $stats[$assistId] = $this->blankPlayerStatRow($teamId);
                }
                $stats[$assistId]['assists']++;
            }
        }

        // Cards per fixture. Friendly cards are not counted.
        if ($fixture->competition?->type !== 'friendly') {
            $cardEvents = MatchEvent::find()
                ->where(['fixture_id' => $fixture->id])
                ->andWhere(['type' => ['yellow_card', 'red_card']])
                ->all();

            foreach ($cardEvents as $event) {
                if (!$event->player_id) {
                    continue;
                }
                $teamId = $event->team_side === 'home' ? $fixture->home_team_id : $fixture->away_team_id;
                if (!isset($stats[$event->player_id])) {
                    $stats[$event->player_id] = $this->blankPlayerStatRow($teamId);
                }
                if ($event->type === 'yellow_card') {
                    $stats[$event->player_id]['yellow_cards']++;
                } elseif ($event->type === 'red_card') {
                    $stats[$event->player_id]['red_cards']++;
                }
            }
        }

        // Goalkeeper saves
        $saveEvents = MatchEvent::find()
            ->where(['fixture_id' => $fixture->id, 'type' => 'gk_save'])
            ->all();
        foreach ($saveEvents as $event) {
            if (!$event->player_id) {
                continue;
            }
            $gk = Player::findOne((int) $event->player_id);
            if (!$gk) {
                continue;
            }
            if (!isset($stats[$gk->id])) {
                $stats[$gk->id] = $this->blankPlayerStatRow((int) $gk->team_id);
            }
            $stats[$gk->id]['saves']++;
        }

        // Minutes played from lineup + substitutions + red cards
        $homeMinutes = $this->computeMinutesPlayedForSide($fixture, $state, 'home');
        $awayMinutes = $this->computeMinutesPlayedForSide($fixture, $state, 'away');
        $minutes = $homeMinutes + $awayMinutes;
        foreach ($minutes as $playerId => $m) {
            if ($m <= 0) {
                continue;
            }
            $player = Player::findOne((int) $playerId);
            if (!$player) {
                continue;
            }
            if (!isset($stats[$player->id])) {
                $stats[$player->id] = $this->blankPlayerStatRow((int) $player->team_id);
            }
            $stats[$player->id]['minutes_played'] = (int) $m;
        }

        // Penalty misses (future-proof: if event type appears)
        $penaltyMisses = MatchEvent::find()
            ->where(['fixture_id' => $fixture->id, 'type' => 'penalty_miss'])
            ->all();
        foreach ($penaltyMisses as $event) {
            if (!$event->player_id) {
                continue;
            }
            $teamId = $event->team_side === 'home' ? $fixture->home_team_id : $fixture->away_team_id;
            if (!isset($stats[$event->player_id])) {
                $stats[$event->player_id] = $this->blankPlayerStatRow($teamId);
            }
            $stats[$event->player_id]['penalties_missed']++;
        }

        // Clean sheet for GKs + match rating for everyone who played minutes
        foreach ($stats as $playerId => &$row) {
            $player = Player::findOne((int) $playerId);
            if (!$player || (int) $row['minutes_played'] <= 0) {
                continue;
            }
            $isGK   = $player->position === 'GK';
            $isHome = (int) $player->team_id === (int) $fixture->home_team_id;
            $teamGoals = $isHome ? (int) $state->home_score : (int) $state->away_score;
            $oppGoals  = $isHome ? (int) $state->away_score : (int) $state->home_score;

            if ($isGK) {
                $row['clean_sheet'] = $oppGoals === 0 ? 1 : 0;
            }

            $row['rating'] = $this->computeMatchRating(
                $row['goals'],
                $row['assists'],
                $row['saves'],
                $row['clean_sheet'],
                $row['yellow_cards'],
                $row['red_cards'],
                (int) $row['minutes_played'],
                $isGK,
                $teamGoals > $oppGoals,
                $teamGoals < $oppGoals
            );
        }
        unset($row);

        foreach ($stats as $playerId => $s) {
            $insertCols = [
                'fixture_id'  => $fixture->id,
                'player_id'   => $playerId,
                'team_id'     => $s['team_id'],
                'goals'       => $s['goals'],
                'assists'     => $s['assists'],
                'yellow_cards'=> $s['yellow_cards'],
                'red_cards'   => $s['red_cards'],
                'minutes_played' => $s['minutes_played'],
                'penalties_scored' => $s['penalties_scored'],
                'penalties_missed' => $s['penalties_missed'],
                'saves' => $s['saves'],
                'clean_sheet' => $s['clean_sheet'],
                'created_at'  => time(),
            ];
            $updateCols = [
                'goals'   => $s['goals'],
                'assists' => $s['assists'],
                'yellow_cards' => $s['yellow_cards'],
                'red_cards' => $s['red_cards'],
                'minutes_played' => $s['minutes_played'],
                'penalties_scored' => $s['penalties_scored'],
                'penalties_missed' => $s['penalties_missed'],
                'saves' => $s['saves'],
                'clean_sheet' => $s['clean_sheet'],
            ];
            if (isset($s['rating'])) {
                $insertCols['rating'] = $s['rating'];
                $updateCols['rating'] = $s['rating'];
            }
            Yii::$app->db->createCommand()->upsert('{{%player_stat}}', $insertCols, $updateCols)->execute();
        }
    }

    /**
     * Calculates a player's 1-10 match rating from their stats.
     * Mirrors worker-go/engine/match.go computeMatchRating() for parity (Primavera vs senior).
     */
    private function computeMatchRating(
        int $goals,
        int $assists,
        int $saves,
        int $cleanSheet,
        int $yellowCards,
        int $redCards,
        int $minutesPlayed,
        bool $isGK,
        bool $teamWon,
        bool $teamLost
    ): float {
        $r = 6.0;
        $r += $goals * 1.2;
        $r += $assists * 0.7;
        if ($isGK) {
            $r += $saves * 0.4;
            $r += $cleanSheet * 0.5;
        }
        $r -= $yellowCards * 0.5;
        $r -= $redCards * 2.0;

        if ($minutesPlayed >= 90) {
            $r += 0.2;
        } elseif ($minutesPlayed < 20) {
            $r -= 1.0;
        } elseif ($minutesPlayed < 45) {
            $r -= 0.5;
        }

        if ($teamWon) {
            $r += 0.3;
        } elseif ($teamLost) {
            $r -= 0.3;
        }

        $r = max(1.0, min(10.0, $r));
        return round($r, 1);
    }

    private function blankPlayerStatRow(int $teamId): array
    {
        return [
            'team_id' => $teamId,
            'goals' => 0,
            'assists' => 0,
            'yellow_cards' => 0,
            'red_cards' => 0,
            'minutes_played' => 0,
            'penalties_scored' => 0,
            'penalties_missed' => 0,
            'saves' => 0,
            'clean_sheet' => 0,
        ];
    }

    private function isPenaltyGoal(array $detail): bool
    {
        $origin = strtolower((string) ($detail['origin'] ?? ''));
        $reason = strtolower((string) ($detail['reason'] ?? ''));
        return $origin === 'penalty' || $reason === 'penalty' || ($detail['is_penalty'] ?? false) === true;
    }

    private function countPenaltyGoalsForSide(int $fixtureId, string $side): int
    {
        $goals = MatchEvent::find()
            ->where(['fixture_id' => $fixtureId, 'type' => 'goal', 'team_side' => $side])
            ->all();
        $count = 0;
        foreach ($goals as $goal) {
            $d = $goal->detail ? (json_decode($goal->detail, true) ?? []) : [];
            if ($this->isPenaltyGoal($d)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * @return array<int,int> [player_id => minutes]
     */
    private function computeMinutesPlayedForSide(Fixture $fixture, MatchState $state, string $side): array
    {
        $formationId = $side === 'home' ? (int) $state->home_formation_id : (int) $state->away_formation_id;
        $teamId = $side === 'home' ? (int) $fixture->home_team_id : (int) $fixture->away_team_id;
        $finalLineup = $this->extractLineupPlayerIds($formationId, $teamId);

        $subEvents = MatchEvent::find()
            ->where(['fixture_id' => $fixture->id, 'type' => 'substitution', 'team_side' => $side])
            ->orderBy(['minute' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        // Reconstruct initial lineup by reversing substitutions
        $initialLineup = $finalLineup;
        for ($i = count($subEvents) - 1; $i >= 0; $i--) {
            $detail = $subEvents[$i]->detail ? (json_decode($subEvents[$i]->detail, true) ?? []) : [];
            $outId = (int) ($detail['out'] ?? 0);
            $inId = (int) ($detail['in'] ?? 0);
            if ($inId > 0) {
                $initialLineup = array_values(array_filter($initialLineup, static fn($id) => (int) $id !== $inId));
            }
            if ($outId > 0 && !in_array($outId, $initialLineup, true)) {
                $initialLineup[] = $outId;
            }
        }

        $activeSince = [];
        $minutes = [];
        foreach ($initialLineup as $pid) {
            $activeSince[(int) $pid] = 0;
            $minutes[(int) $pid] = 0;
        }

        $actions = [];
        foreach ($subEvents as $sub) {
            $detail = $sub->detail ? (json_decode($sub->detail, true) ?? []) : [];
            $actions[] = [
                'kind' => 'sub',
                'minute' => max(0, min(90, (int) $sub->minute)),
                'out' => (int) ($detail['out'] ?? 0),
                'in' => (int) ($detail['in'] ?? 0),
            ];
        }

        $redEvents = MatchEvent::find()
            ->where(['fixture_id' => $fixture->id, 'type' => 'red_card', 'team_side' => $side])
            ->orderBy(['minute' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        foreach ($redEvents as $red) {
            if (!$red->player_id) {
                continue;
            }
            $actions[] = [
                'kind' => 'red',
                'minute' => max(0, min(90, (int) $red->minute)),
                'player_id' => (int) $red->player_id,
            ];
        }

        usort($actions, static function (array $a, array $b): int {
            if ($a['minute'] === $b['minute']) {
                return $a['kind'] <=> $b['kind'];
            }
            return $a['minute'] <=> $b['minute'];
        });

        foreach ($actions as $action) {
            $m = (int) $action['minute'];
            if ($action['kind'] === 'sub') {
                $outId = (int) $action['out'];
                $inId = (int) $action['in'];
                if ($outId > 0 && isset($activeSince[$outId])) {
                    $minutes[$outId] = ($minutes[$outId] ?? 0) + max(0, $m - (int) $activeSince[$outId]);
                    unset($activeSince[$outId]);
                }
                if ($inId > 0 && !isset($activeSince[$inId])) {
                    $activeSince[$inId] = $m;
                    $minutes[$inId] = $minutes[$inId] ?? 0;
                }
                continue;
            }

            $pid = (int) ($action['player_id'] ?? 0);
            if ($pid > 0 && isset($activeSince[$pid])) {
                $minutes[$pid] = ($minutes[$pid] ?? 0) + max(0, $m - (int) $activeSince[$pid]);
                unset($activeSince[$pid]);
            }
        }

        foreach ($activeSince as $pid => $startMinute) {
            $minutes[(int) $pid] = ($minutes[(int) $pid] ?? 0) + max(0, 90 - (int) $startMinute);
        }

        return $minutes;
    }

    /**
     * @return int[]
     */
    private function extractLineupPlayerIds(int $formationId, int $teamId): array
    {
        if ($formationId > 0) {
            $ids = (new \yii\db\Query())
                ->select('player_id')
                ->from('{{%formation_slot}}')
                ->where(['formation_id' => $formationId])
                ->andWhere(new \yii\db\Expression(PitchZoneHelper::onPitchSql('zone')))
                ->andWhere(['not', ['player_id' => null]])
                ->column();
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if (!empty($ids)) {
                return $ids;
            }
        }

        return Player::find()
            ->select('id')
            ->where(['team_id' => $teamId])
            ->orderBy(['general_skill' => SORT_DESC, 'id' => SORT_ASC])
            ->limit(11)
            ->column();
    }

    private function teamHeadingTalentLevel(Fixture $fixture, MatchState $state, string $side): int
    {
        $formationId = $side === 'home' ? (int) $state->home_formation_id : (int) $state->away_formation_id;
        if ($formationId <= 0) {
            return 0;
        }
        $levels = $this->teamActionTalentLevels(Formation::findOne($formationId), $fixture, $side);
        return $levels['colpo_di_testa'] ?? 0;
    }

    /** @return array<string,int> strongest zone-relevant action talent in frozen XI */
    private function teamActionTalentLevels(?Formation $formation, Fixture $fixture, string $side): array
    {
        if (!$formation || !(int) $formation->id) {
            return [];
        }
        $excluded = MatchEvent::find()
            ->select('player_id')
            ->where(['fixture_id' => (int) $fixture->id, 'team_side' => $side])
            ->andWhere(['type' => ['red_card', 'injury']])
            ->andWhere(['not', ['player_id' => null]])
            ->column();
        $query = (new \yii\db\Query())
            ->select(['pt.code', 'pt.level', 'fs.zone', 'p.general_skill', 'p.id'])
            ->from(['fs' => '{{%formation_slot}}'])
            ->innerJoin(['p' => '{{%player}}'], 'p.id = fs.player_id')
            ->innerJoin(['pt' => '{{%player_talent}}'], 'pt.player_id = p.id')
            ->where(['fs.formation_id' => (int) $formation->id])
            ->andWhere(new \yii\db\Expression(PitchZoneHelper::onPitchSql('fs.zone')))
            ->orderBy(['pt.level' => SORT_DESC, 'p.general_skill' => SORT_DESC, 'p.id' => SORT_ASC]);
        if ($excluded !== []) {
            $query->andWhere(['not in', 'p.id', array_map('intval', $excluded)]);
        }

        $levels = [];
        foreach ($query->all() as $row) {
            $code = strtolower(trim((string) ($row['code'] ?? '')));
            if (isset($levels[$code]) || !$this->talentZoneRelevant($code, (int) ($row['zone'] ?? 0))) {
                continue;
            }
            $levels[$code] = max(0, min(3, (int) ($row['level'] ?? 0)));
        }
        return $levels;
    }

    private function talentZoneRelevant(string $code, int $zone): bool
    {
        $zone = PitchZoneHelper::normalizeToCurrent($zone);
        $coords = PitchZoneHelper::coords($zone);
        if ($coords['is_gk']) {
            return $code === 'riflessi';
        }
        $row = $coords['row'];
        return match ($code) {
            'riflessi' => false,
            'marcatura' => $row >= 2 && $row <= 7,
            'creativita', 'dribbling', 'visione', 'finalizzazione', 'freddezza' => $row >= 5 && $row <= 10,
            'velocita', 'calci_piazzati', 'colpo_di_testa' => $row >= 2 && $row <= 10,
            default => false,
        };
    }

    private function playerTalentLevel(?Player $player, string $code): int
    {
        if (!$player || !(int) $player->id) {
            return 0;
        }
        $level = (new \yii\db\Query())
            ->from('{{%player_talent}}')
            ->where(['player_id' => (int) $player->id, 'code' => $code])
            ->max('level');
        return max(0, min(3, (int) $level));
    }

    private function headingCornerGoalThreshold(int $attLevel, int $defLevel): float
    {
        $threshold = 0.16 + (($attLevel - $defLevel) * 0.02);
        return max(0.08, min(0.24, $threshold));
    }

    protected function updateStanding(
        int $competitionId,
        int $teamId,
        int $goalsFor,
        int $goalsAgainst,
        bool $isHome,
        int $penaltiesFor = 0,
        int $penaltiesAgainst = 0
    ): void
    {
        $standing = Standing::findOne(['competition_id' => $competitionId, 'team_id' => $teamId]);
        if (!$standing) {
            $standing = new Standing();
            $standing->competition_id = $competitionId;
            $standing->team_id = $teamId;
        }

        $standing->played++;
        $standing->goals_for += $goalsFor;
        $standing->goals_against += $goalsAgainst;
        $standing->penalties_for += $penaltiesFor;
        $standing->penalties_against += $penaltiesAgainst;
        if ($goalsAgainst === 0) {
            $standing->clean_sheets++;
        }

        if ($goalsFor > $goalsAgainst) {
            $standing->won++;
            $standing->points += 3;
            $margin = $goalsFor - $goalsAgainst;
            if ($isHome) {
                $standing->biggest_win_home = max((int) $standing->biggest_win_home, $margin);
            } else {
                $standing->biggest_win_away = max((int) $standing->biggest_win_away, $margin);
            }
        } elseif ($goalsFor === $goalsAgainst) {
            $standing->drawn++;
            $standing->points += 1;
        } else {
            $standing->lost++;
        }

        $standing->save();
    }

    public function forceUpdateStandings(Fixture $fixture, int $homeScore, int $awayScore): void
    {
        $compId = (int) $fixture->competition_id;
        $this->updateStanding($compId, (int) $fixture->home_team_id, $homeScore, $awayScore, true);
        $this->updateStanding($compId, (int) $fixture->away_team_id, $awayScore, $homeScore, false);
    }
}

<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\TeamAccessTrait;
use app\components\FormationStrengthHelper;
use app\components\MultiplayerSyncService;
use app\components\PlayerAttributeHelper;
use app\models\Fixture;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\MatchCommand;
use app\models\MatchEvent;
use app\models\MatchState;
use app\models\Player;
use app\models\Team;
use app\models\User;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\helpers\Json;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\Response;

class LiveActionController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'verbs' => ['class' => VerbFilter::class, 'actions' => ['substitution' => ['POST'], 'tactic' => ['POST'], 'effort' => ['POST'], 'roster' => ['GET']]],
            'access' => [
                'class' => AccessControl::class,
                'rules' => [[
                    'allow' => true,
                    'roles' => ['@'],
                    'matchCallback' => static function (): bool {
                        $user = Yii::$app->user->identity;
                        return $user instanceof User && $user->status === User::STATUS_ACTIVE
                            && in_array($user->role, [User::ROLE_MANAGER, User::ROLE_ADMIN], true);
                    },
                ]],
            ],
        ];
    }

    /**
     * GET /live-action/roster?fixtureId={id}
     * Returns starters and bench for the manager's team in this fixture.
     */
    public function actionRoster(int $fixtureId): Response
    {
        $fixture = Fixture::findOne($fixtureId);
        $team    = $this->currentTeam();

        if (!$fixture || !$team) {
            throw new BadRequestHttpException();
        }
        if ((int) $fixture->home_team_id !== (int) $team->id && (int) $fixture->away_team_id !== (int) $team->id) {
            throw new \yii\web\ForbiddenHttpException(Yii::t('app', 'You do not control this match.'));
        }

        $side    = $fixture->home_team_id === $team->id ? 'home' : 'away';
        $state   = MatchState::findOne(['fixture_id' => $fixtureId]);

        // Formation in use
        $formField  = "{$side}_formation_id";
        $formId     = $state?->$formField;
        $formation  = $formId ? Formation::findOne($formId) : Formation::activeForTeam((int) $team->id);

        $starterIds = [];
        $starterZones = [];
        if ($formation) {
            $slots = FormationSlot::find()->where(['formation_id' => $formation->id])->all();
            foreach ($slots as $slot) {
                if (!\app\components\PitchZoneHelper::isOnPitch((int) $slot->zone)) {
                    continue;
                }
                $starterIds[] = (int) $slot->player_id;
                $starterZones[(int) $slot->player_id] = (int) $slot->zone;
            }
        }

        // Already substituted players (cannot be used again)
        $subsUsedField  = "{$side}_subs_used";
        $subsUsed       = $state ? (int)($state->$subsUsedField ?? 0) : 0;

        // Players who were subbed off/in and red-carded (in pending or past actions)
        $substitutedOut = [];
        $substitutedIn = [];
        $yellowCarded = [];
        $redCarded = [];
        $summary = $state ? \app\components\SubstitutionSequence::summary($fixture, $state, (int) $team->id) :
            ['subs_used' => 0, 'max_subs' => \app\components\SubstitutionSequence::MAX_SUBS, 'subs_pending' => 0,
                'subs_remaining' => 0, 'pending_substitutions' => []];
        $reserved = [];
        foreach ($summary['pending_substitutions'] as $pending) {
            $reserved[$pending['out_id']] = $reserved[$pending['in_id']] = true;
        }
        $subEvents = MatchEvent::find()
            ->where(['fixture_id' => $fixtureId, 'type' => 'substitution', 'team_side' => $side])
            ->all();
        foreach ($subEvents as $ev) {
            $detail = $ev->detail ? (json_decode((string)$ev->detail, true) ?: []) : [];
            if (!empty($detail['out'])) {
                $substitutedOut[] = (int)$detail['out'];
            }
            if (!empty($detail['in'])) {
                $substitutedIn[] = (int)$detail['in'];
            }
        }
        $redCarded = MatchEvent::find()
            ->select('player_id')
            ->where(['fixture_id' => $fixtureId, 'type' => 'red_card', 'team_side' => $side])
            ->andWhere(['not', ['player_id' => null]])
            ->column();
        $yellowCarded = MatchEvent::find()
            ->select('player_id')
            ->where(['fixture_id' => $fixtureId, 'type' => 'yellow_card', 'team_side' => $side])
            ->andWhere(['not', ['player_id' => null]])
            ->column();
        $substitutedOut = array_values(array_unique(array_map('intval', $substitutedOut)));
        $substitutedIn = array_values(array_unique(array_map('intval', $substitutedIn)));
        $yellowCarded = array_values(array_unique(array_map('intval', $yellowCarded)));
        $redCarded = array_values(array_unique(array_map('intval', $redCarded)));
        // Keep sent-off players visible for context; UI/backend block substitution.
        $activeStarterIds = array_values(array_diff($starterIds, $substitutedOut));
        foreach ($substitutedIn as $playerId) {
            if (!in_array($playerId, $activeStarterIds, true)) {
                $activeStarterIds[] = $playerId;
            }
        }

        // Estimate in-game freshness loss for starters based on minutes elapsed
        $currentMinute = $state ? (int)($state->current_minute ?? 0) : 0;
        $effortField   = "{$side}_effort_level";
        $effortLevel   = $state ? (int)($state->$effortField ?? 50) : 50;
        $effortMod = match ($effortLevel) {
            0   => 0.55,
            25  => 0.80,
            75  => 1.27,
            100 => 1.55,
            default => 1.00,
        };
        $freshnessForPlayer = function (Player $p, bool $isStarter) use ($currentMinute, $effortMod): int {
            if (!$isStarter || $currentMinute <= 0) {
                return (int) $p->freshness;
            }
            $cost = (int) round(min($currentMinute, 90) / 90.0 * 8 * $effortMod);
            return max(1, (int) $p->freshness - $cost);
        };

        $mapPlayer = fn(Player $p, bool $isStarter) => [
            'id'              => $p->id,
            'name'            => $p->name,
            'number'          => (int) $p->number,
            'zone'            => $starterZones[(int) $p->id] ?? null,
            'pending'         => isset($reserved[(int) $p->id]),
            'position'        => $p->position,
            'natural_overall' => $p->getNaturalOverall(),
            'freshness'       => $freshnessForPlayer($p, $isStarter),
            'condition'       => (int) $p->condition,
            'form'            => $p->form,
            'subbed_off'      => in_array($p->id, $substitutedOut, true),
            'injured'         => (int) $p->injury_weeks > 0,
            'injury_type'     => $p->injury_type,
            'injury_weeks'    => (int) $p->injury_weeks,
            'yellow_carded'   => in_array((int) $p->id, $yellowCarded, true),
            'red_carded'      => in_array((int) $p->id, $redCarded, true),
        ];

        $allPlayers = PlayerAttributeHelper::sortByPositionAndOvr(
            Player::find()->where(['team_id' => $team->id, 'is_youth' => 0])->all()
        );
        $starters   = [];
        $bench      = [];

        foreach ($allPlayers as $p) {
            if (in_array((int) $p->id, $activeStarterIds, true)) {
                // Skip already subbed-off starters (they're off the field)
                if (!in_array((int)$p->id, $substitutedOut, true)) {
                    $starters[] = $mapPlayer($p, true);
                }
            } else {
                // Bench: only players not already used/ejected in this match.
                if (
                    !in_array((int)$p->id, $substitutedOut, true)
                    && !in_array((int)$p->id, $substitutedIn, true)
                    && !in_array((int)$p->id, $redCarded, true)
                    && FormationStrengthHelper::isAvailable($p)
                ) {
                    $bench[] = $mapPlayer($p, false);
                }
            }
        }

        return $this->asJson($summary + [
            'starters'  => $starters,
            'bench'     => $bench,
            'subs_used' => $subsUsed,
            'phase'     => $state === null ? 'not_started' : strtolower((string) $state->phase),
        ]);
    }

    /**
     * POST /live-action/substitution
     */
    public function actionSubstitution(int $fixtureId): Response
    {
        $fixture = Fixture::findOne($fixtureId);
        $team = $this->currentTeam();
        if (!$fixture || !$team) {
            throw new BadRequestHttpException();
        }
        if ((int) $fixture->home_team_id !== (int) $team->id && (int) $fixture->away_team_id !== (int) $team->id) {
            throw new \yii\web\ForbiddenHttpException(Yii::t('app', 'You do not control this match.'));
        }
        $raw = Yii::$app->request->post('substitutions');
        $requestId = Yii::$app->request->post('request_id', '');
        if ($raw === null) {
            $pairs = [['out_id' => Yii::$app->request->post('player_out_id'), 'in_id' => Yii::$app->request->post('player_in_id')]];
            if ($requestId === '') {
                $requestId = 'legacy-' . hash('sha256', Json::encode($pairs));
            }
        } else {
            try {
                $pairs = is_string($raw) && strlen($raw) <= 4096 ? json_decode($raw, true, 8, JSON_THROW_ON_ERROR) : $raw;
            } catch (\JsonException) {
                $pairs = null;
            }
        }
        if (!is_array($pairs) || !is_string($requestId)) {
            Yii::$app->response->statusCode = 400;
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid substitution batch.')]);
        }
        try {
            $result = \app\components\SubstitutionSequence::accept($fixture, (int) $team->id, $pairs, $requestId);
        } catch (\Throwable $error) {
            Yii::error($error, __METHOD__);
            Yii::$app->response->statusCode = 500;
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Substitution could not be queued. Please retry.')]);
        }
        Yii::$app->response->statusCode = (int) ($result['http_status'] ?? 200);
        unset($result['http_status']);
        return $this->asJson($result);
    }

    /**
     * POST /live-action/tactic
     */
    public function actionTactic(int $fixtureId): Response
    {
        $fixture = Fixture::findOne($fixtureId);
        $team    = $this->currentTeam();

        if (!$fixture || !$team) {
            throw new BadRequestHttpException();
        }
        if ((int) $fixture->home_team_id !== (int) $team->id && (int) $fixture->away_team_id !== (int) $team->id) {
            throw new \yii\web\ForbiddenHttpException(Yii::t('app', 'You do not control this match.'));
        }

        if (!MultiplayerSyncService::ensureOnce('live.tactic.' . $fixtureId, 3)) {
            return $this->asJson(['success' => true, 'message' => Yii::t('app', 'Duplicate request ignored.')]);
        }

        $tactic = (string) Yii::$app->request->post('tactic', 'balanced');
        $state  = MatchState::findOne(['fixture_id' => $fixtureId]);
        if (!self::phaseAllowsLiveCommands($state?->phase)) {
            return $this->asJson([
                'success' => false,
                'message' => Yii::t('app', 'Match controls are unavailable during the penalty shootout.'),
            ]);
        }
        $side   = (int) $fixture->home_team_id === (int) $team->id ? 'home' : 'away';
        $allowedTactics = \app\components\FormationAutoHelper::tacticOptions();
        $allowedMarkings = ['zone', 'man'];
        $allowedTrained = ['pressing', 'contropiede', 'possesso', 'palla_bassa', 'lancio_lungo', 'catenaccio', 'fuorigioco'];

        $requestedMarking = (string) Yii::$app->request->post('marking', 'zone');
        $requestedOffside = (int) ((int) Yii::$app->request->post('offside_trap', 1) > 0 ? 1 : 0);
        $requestedFocus = (string) Yii::$app->request->post('trained_tactic', '');

        if (!in_array($tactic, $allowedTactics, true)) {
            $tactic = 'balanced';
        }
        if (!in_array($requestedMarking, $allowedMarkings, true)) {
            $requestedMarking = 'zone';
        }
        if (!in_array($requestedFocus, $allowedTrained, true)) {
            $requestedFocus = '';
        }

        $currentTactic = 'balanced';
        $currentMarking = 'zone';
        $currentOffside = 1;
        $currentFocus = '';
        $formField = "{$side}_formation_id";
        $formation = null;
        if ($state && $state->$formField) {
            $formation = Formation::findOne((int) $state->$formField);
            if ($formation) {
                $currentTactic = in_array((string) $formation->tactic, $allowedTactics, true) ? (string) $formation->tactic : 'balanced';
                $currentMarking = in_array((string) $formation->marking, $allowedMarkings, true) ? (string) $formation->marking : 'zone';
                $currentOffside = (int) $formation->offside_trap > 0 ? 1 : 0;
                $currentFocus = in_array((string) $formation->trained_tactic, $allowedTrained, true) ? (string) $formation->trained_tactic : '';
            }
        }

        $marking = $requestedMarking;
        $offsideTrap = $requestedOffside;
        $trainedTactic = $requestedFocus;

        $cmd = new MatchCommand();
        $cmd->fixture_id      = $fixtureId;
        $cmd->team_id         = $team->id;
        $cmd->command_type    = MatchCommand::TYPE_TACTIC;
        $cmd->payload         = Json::encode([
            'tactic' => $tactic,
            'marking' => $marking,
            'offside_trap' => $offsideTrap,
            'trained_tactic' => $trainedTactic,
        ]);
        $cmd->minute_submitted = $state ? $state->current_minute : 0;
        $cmd->request_id = MultiplayerSyncService::currentRequestId('live.tactic.' . $fixtureId);
        $cmd->request_source = MultiplayerSyncService::currentRequestSource();
        // Audit 2026-07-17: save() was called without checking it. A refused command
        // was dropped in silence and the manager still read "done" — the same
        // "claims to work, does not" pattern this cleanup is chasing.
        if (!$cmd->save()) {
            return $this->asJson([
                'success' => false,
                'message' => Yii::t('app', 'Tactical change could not be queued. Please retry.'),
            ]);
        }

        $messages = [];
        if ($tactic !== $currentTactic) {
            $label = match ($tactic) {
                'ultra_defensive' => Yii::t('app', 'Ultra Defensive'),
                'very_defensive'  => Yii::t('app', 'Very Defensive'),
                'defensive'       => Yii::t('app', 'Defensive'),
                'offensive'       => Yii::t('app', 'Offensive'),
                'very_offensive'  => Yii::t('app', 'Very Offensive'),
                'ultra_offensive' => Yii::t('app', 'Ultra Offensive'),
                default           => Yii::t('app', 'Balanced'),
            };
            $messages[] = Yii::t('app', 'Match style: {label}. Active from next tick.', ['label' => $label]);
        }
        if ($marking !== $currentMarking) {
            $messages[] = Yii::t('app', 'Marking: {label}. Active from next tick.', [
                'label' => $marking === 'man' ? Yii::t('app', 'Man marking') : Yii::t('app', 'Zonal marking'),
            ]);
        }
        if ($offsideTrap !== $currentOffside) {
            $messages[] = Yii::t('app', 'Offside trap: {label}. Active from next tick.', [
                'label' => $offsideTrap > 0 ? Yii::t('app', 'Yes') : Yii::t('app', 'No'),
            ]);
        }
        if ($trainedTactic !== $currentFocus) {
            $focusLabel = match ($trainedTactic) {
                'pressing' => Yii::t('app', 'Pressing'),
                'contropiede' => Yii::t('app', 'Counter-attack'),
                'possesso' => Yii::t('app', 'Ball Possession'),
                'palla_bassa' => Yii::t('app', 'Low Ball'),
                'lancio_lungo' => Yii::t('app', 'Long Ball'),
                'catenaccio' => Yii::t('app', 'Catenaccio'),
                'fuorigioco' => Yii::t('app', 'Offside Trap'),
                default => Yii::t('app', 'N/A'),
            };
            $messages[] = Yii::t('app', 'Tactic: {label}. Active from next tick.', ['label' => $focusLabel]);
        }
        if (!$messages) {
            $messages[] = Yii::t('app', 'Live setup updated. Active from next tick.');
        }

        \app\components\WeeklyMissionService::increment((int) Yii::$app->user->id, 'tactic');

        return $this->asJson(['success' => true, 'message' => implode(' ', $messages)]);
    }

    /**
     * SIP-0083: Change team effort level during a live match.
     * POST /live-action/effort
     */
    public function actionEffort(int $fixtureId): Response
    {
        $fixture = Fixture::findOne($fixtureId);
        $team    = $this->currentTeam();
        if (!$fixture || !$team) {
            throw new BadRequestHttpException();
        }
        if ((int) $fixture->home_team_id !== (int) $team->id && (int) $fixture->away_team_id !== (int) $team->id) {
            throw new \yii\web\ForbiddenHttpException(Yii::t('app', 'You do not control this match.'));
        }

        $effortLevel = (int) Yii::$app->request->post('effort_level', 50);
        if (!in_array($effortLevel, [0, 25, 50, 75, 100], true)) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid effort level.')]);
        }

        $labels = [0 => '0%', 25 => '25%', 50 => '50%', 75 => '75%', 100 => '100%'];

        $state = MatchState::findOne(['fixture_id' => $fixtureId]);
        if (!self::phaseAllowsLiveCommands($state?->phase)) {
            return $this->asJson([
                'success' => false,
                'message' => Yii::t('app', 'Match controls are unavailable during the penalty shootout.'),
            ]);
        }
        if (!$state) {
            // Before kickoff there is no live match_state yet: persist the effort to the
            // team's active formation. The Go worker snapshots effort_level into
            // match_state at kickoff, and the live view reads it as the initial value.
            $formation = Formation::activeForTeam((int) $team->id);
            if ($formation) {
                $formation->effort_level = $effortLevel;
                $formation->save(false, ['effort_level']);
            }
            return $this->asJson([
                'success' => true,
                'message' => Yii::t('app', 'Effort: {level}. Active from kickoff.', ['level' => $labels[$effortLevel]]),
            ]);
        }

        $side = (int) $fixture->home_team_id === (int) $team->id ? 'home' : 'away';
        $effortField = "{$side}_effort_level";
        $state->$effortField = $effortLevel;
        $state->save(false, [$effortField]);

        // Queue match_command so Go worker picks it up on next tick
        $cmd = new MatchCommand();
        $cmd->fixture_id       = $fixtureId;
        $cmd->team_id          = $team->id;
        $cmd->command_type     = MatchCommand::TYPE_EFFORT_CHANGE;
        $cmd->payload          = Json::encode(['effort_level' => $effortLevel]);
        $cmd->minute_submitted = $state->current_minute;
        // Audit 2026-07-17: save() was called without checking it. A refused command
        // was dropped in silence and the manager still read "done" — the same
        // "claims to work, does not" pattern this cleanup is chasing.
        if (!$cmd->save()) {
            return $this->asJson([
                'success' => false,
                'message' => Yii::t('app', 'Effort change could not be queued. Please retry.'),
            ]);
        }

        return $this->asJson([
            'success' => true,
            'message' => Yii::t('app', 'Effort: {level}. Active from next tick.', ['level' => $labels[$effortLevel]]),
        ]);
    }

    public static function phaseAllowsLiveCommands(?string $phase): bool
    {
        return !in_array(strtolower((string) $phase), [
            MatchState::PHASE_SHOOTOUT_WAIT,
            MatchState::PHASE_SHOOTOUT,
            MatchState::PHASE_FINISHED,
        ], true);
    }
}

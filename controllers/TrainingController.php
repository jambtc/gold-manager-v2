<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\TeamAccessTrait;
use app\components\AdminActivityService;
use app\components\PlayerAttributeHelper;
use app\components\TrainingRoleHelper;
use app\components\TrainingPlayerHelper;
use app\components\TacticalTrainingHelper;
use app\models\Player;
use app\models\Staff;
use app\models\Team;
use app\models\Fixture;
use app\models\TrainingSnapshot;
use Yii;
use yii\db\Expression;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\Response;

/**
 * SIP-0036 / SIP-0039 — Training System.
 * Two panels: Fisico (skill allocation) and Tattico (tactic levels).
 */
class TrainingController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [['allow' => true, 'roles' => ['@']]],
            ],
            'verbs' => [
                'class'   => VerbFilter::class,
                'actions' => [
                    'save-skill' => ['post'],
                    'save-tactic' => ['post'],
                    'toggle-offside-trap' => ['post'],
                    // SIP-0036 legacy aliases
                    'skill' => ['post'],
                    'tactic' => ['post'],
                ],
            ],
        ];
    }

    public function actionIndex(): string|Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $season = (int) Yii::$app->db->createCommand('SELECT MIN(season) FROM {{%competition}}')->queryScalar() ?: 1;
        $hasSetPieceAlloc = $this->hasSetPiecePhysicalAllocColumn();

        // Load or initialise skill training record
        $skill = Yii::$app->db->createCommand(
            'SELECT * FROM {{%training_skill}} WHERE team_id=:t AND season=:s',
            [':t' => $team->id, ':s' => $season]
        )->queryOne();
        if (!$skill) {
            $skillSeed = [
                'team_id' => $team->id, 'season' => $season,
                'alloc_forma' => 10, 'alloc_cond' => 10,
                'alloc_po' => 5,  'alloc_df' => 10, 'alloc_cn' => 10,
                'alloc_pa' => 10, 'alloc_rg' => 10, 'alloc_cr' => 10,
                'alloc_tc' => 10, 'alloc_tr' => 5,
                'updated_at' => time(),
            ];
            if ($hasSetPieceAlloc) {
                $skillSeed['alloc_calci_piazzati'] = 10;
            }
            Yii::$app->db->createCommand()->insert('{{%training_skill}}', $skillSeed)->execute();
            $skill = Yii::$app->db->createCommand(
                'SELECT * FROM {{%training_skill}} WHERE team_id=:t AND season=:s',
                [':t' => $team->id, ':s' => $season]
            )->queryOne();
        }

        $players = Player::find()
            ->where(['team_id' => $team->id])
            ->orderBy(new Expression("FIELD(position,'GK','DF','MF','WG','FW'), general_skill DESC, name ASC"))
            ->all();
        $trainingPlayers = array_values(array_filter($players, static fn(Player $p): bool => (int) $p->is_youth === 0));
        // SIP-0210 #3: role order, then OVR desc, then form/freshness/condition (SIP-0217 §6).
        $trainingPlayers = PlayerAttributeHelper::sortByPositionAndOvr($trainingPlayers);
        if (TrainingPlayerHelper::hasTable()) {
            TrainingPlayerHelper::ensureTeamRows((int) $team->id, $season, $trainingPlayers);
        }
        $trainingRows = TrainingPlayerHelper::loadTeamRows((int) $team->id, $season);
        $selectedPlayerId = (int) Yii::$app->request->get('player_id', !empty($trainingPlayers) ? (int) $trainingPlayers[0]->id : 0);
        if ($selectedPlayerId <= 0 && !empty($trainingPlayers)) {
            $selectedPlayerId = (int) $trainingPlayers[0]->id;
        }
        $selectedPlayer = null;
        foreach ($trainingPlayers as $player) {
            if ((int) $player->id === $selectedPlayerId) {
                $selectedPlayer = $player;
                break;
            }
        }
        if ($selectedPlayer === null && !empty($trainingPlayers)) {
            $selectedPlayer = $trainingPlayers[0];
            $selectedPlayerId = (int) $selectedPlayer->id;
        }
        $selectedPlayerTraining = $selectedPlayerId > 0
            ? ($trainingRows[$selectedPlayerId] ?? TrainingPlayerHelper::seedFromLegacy($skill))
            : TrainingPlayerHelper::seedFromLegacy($skill);

        // Load or initialise tactic LEVEL record (used by match engine)
        $tactic = Yii::$app->db->createCommand(
            'SELECT * FROM {{%training_tactic}} WHERE team_id=:t AND season=:s',
            [':t' => $team->id, ':s' => $season]
        )->queryOne();
        if (!$tactic) {
            Yii::$app->db->createCommand()->insert('{{%training_tactic}}', array_merge([
                'team_id' => $team->id, 'season' => $season,
                'updated_at' => time(),
            ], TacticalTrainingHelper::DEFAULT_LEVELS))->execute();
            $tactic = Yii::$app->db->createCommand(
                'SELECT * FROM {{%training_tactic}} WHERE team_id=:t AND season=:s',
                [':t' => $team->id, ':s' => $season]
            )->queryOne();
        }
        // Load or initialise tactic DAILY PLAN record (points allocation, total 100)
        $tacticPlan = null;
        try {
            $tacticPlan = Yii::$app->db->createCommand(
                'SELECT * FROM {{%training_tactic_plan}} WHERE team_id=:t AND season=:s',
                [':t' => $team->id, ':s' => $season]
            )->queryOne();
            if (!$tacticPlan) {
                Yii::$app->db->createCommand()->insert('{{%training_tactic_plan}}', array_merge([
                    'team_id' => $team->id,
                    'season' => $season,
                    'updated_at' => time(),
                ], TacticalTrainingHelper::DEFAULT_PLAN))->execute();
                $tacticPlan = Yii::$app->db->createCommand(
                    'SELECT * FROM {{%training_tactic_plan}} WHERE team_id=:t AND season=:s',
                    [':t' => $team->id, ':s' => $season]
                )->queryOne();
            }
        } catch (\Throwable) {
            // Migration not applied yet: fallback to normalized tactic levels.
            $tacticPlan = TacticalTrainingHelper::DEFAULT_PLAN;
        }

        // Staff bonuses for display
        $staffBonus = $this->computeStaffBonus($team->id);
        $now = time();
        $matchSoon = Fixture::find()
            ->where(['status' => Fixture::STATUS_SCHEDULED])
            ->andWhere(['between', 'match_date', $now, $now + (3 * 86400)])
            ->andWhere(['or', ['home_team_id' => $team->id], ['away_team_id' => $team->id]])
            ->exists();
        $tacticDelta = [];
        try {
            $logRows = Yii::$app->db->createCommand(
                'SELECT stat, SUM(xp_gained) AS delta
                 FROM {{%training_tactic_log}}
                 WHERE team_id = :t AND season = :s AND created_at >= :ts
                 GROUP BY stat',
                [':t' => $team->id, ':s' => $season, ':ts' => strtotime('-7 days')]
            )->queryAll();
            if (!empty($logRows)) {
                foreach ($logRows as $row) {
                    $tacticDelta[(string) $row['stat']] = round((float) ($row['delta'] ?? 0), 2);
                }
            } else {
                $snaps = Yii::$app->db->createCommand(
                    'SELECT * FROM {{%training_tactic_snapshot}}
                     WHERE team_id=:t AND season=:s
                     ORDER BY snapshot_date DESC
                     LIMIT 2',
                    [':t' => $team->id, ':s' => $season]
                )->queryAll();
                $latest = $snaps[0] ?? null;
                $prev = $snaps[1] ?? null;
                foreach (TacticalTrainingHelper::FIELDS as $f) {
                    $curr = (int)($latest[$f] ?? ($tactic[$f] ?? 0));
                    $old = (int)($prev[$f] ?? $curr);
                    $tacticDelta[$f] = $curr - $old;
                }
            }
        } catch (\Throwable) {
            $tacticDelta = [];
        }

        $formation = \app\models\Formation::find()
            ->where(['team_id' => $team->id, 'is_active' => 1])
            ->andWhere(['or', ['is_youth' => 0], ['is_youth' => null]])
            ->one();
        $offsideTrap = $formation ? (int) $formation->offside_trap : 1;

        return $this->render('index', [
            'team'       => $team,
            'skill'      => $skill,
            'players'    => $players,
            'trainingPlayers' => $trainingPlayers,
            'trainingRows' => $trainingRows,
            'selectedPlayer' => $selectedPlayer,
            'selectedPlayerId' => $selectedPlayerId,
            'selectedPlayerTraining' => $selectedPlayerTraining,
            'tactic'     => $tactic,
            'tacticPlan' => $tacticPlan,
            'tacticDelta' => $tacticDelta,
            'staffBonus' => $staffBonus,
            'season'     => $season,
            'matchSoon' => $matchSoon,
            'offsideTrap' => $offsideTrap,
        ]);
    }

    public function actionSaveSkill(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }
        $season = (int) Yii::$app->db->createCommand('SELECT MIN(season) FROM {{%competition}}')->queryScalar() ?: 1;
        $playerId = (int) Yii::$app->request->post('player_id', 0);
        $copyRole = (int) Yii::$app->request->post('copy_role', 0) === 1;

        if ($playerId <= 0) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Select a player first.'));
            return $this->redirect(['index', 'tab' => 'fisico']);
        }

        $player = Player::findOne(['id' => $playerId, 'team_id' => $team->id]);
        if (!$player) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Player not found.'));
            return $this->redirect(['index', 'tab' => 'fisico']);
        }
        if ((int) $player->is_youth === 1) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Youth players use automatic training and cannot be edited here.'));
            return $this->redirect(['index', 'tab' => 'fisico']);
        }
        if ((int) ($player->injury_weeks ?? 0) > 0) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Injured players cannot train until recovery.'));
            return $this->redirect(['index', 'tab' => 'fisico', 'player_id' => $playerId]);
        }

        $fields = TrainingPlayerHelper::fields();
        $allocs = [];
        foreach ($fields as $field) {
            $v = (int) Yii::$app->request->post($field, 0);
            $v = (int) round($v / 5) * 5;
            $v = max(0, min(100, $v));
            $allocs[$field] = $v;
        }
        $gymTotal = 0;
        foreach (TrainingPlayerHelper::GYM_FIELDS as $f) {
            $gymTotal += $allocs[$f] ?? 0;
        }
        $techTotal = 0;
        foreach (TrainingPlayerHelper::TECH_FIELDS as $f) {
            $techTotal += $allocs[$f] ?? 0;
        }
        if ($gymTotal > TrainingPlayerHelper::GYM_CAP) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Gym points ({total}) exceeds {cap}.', ['total' => $gymTotal, 'cap' => TrainingPlayerHelper::GYM_CAP]));
            return $this->redirect(['index', 'tab' => 'fisico', 'player_id' => $playerId]);
        }
        if ($techTotal > TrainingPlayerHelper::CAP) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Technical points ({total}) exceeds {cap}.', ['total' => $techTotal, 'cap' => TrainingPlayerHelper::CAP]));
            return $this->redirect(['index', 'tab' => 'fisico', 'player_id' => $playerId]);
        }

        if (TrainingPlayerHelper::hasTable()) {
            TrainingPlayerHelper::saveRow((int) $team->id, $season, $playerId, $allocs);
            if ($copyRole) {
                $copied = TrainingPlayerHelper::copyToSameRole((int) $team->id, $season, (string) $player->position, $allocs);
                Yii::$app->session->setFlash('success', Yii::t('app', 'Player training saved. Copied to {count} players of same role.', [
                    'count' => $copied,
                ]));
            } else {
                Yii::$app->session->setFlash('success', Yii::t('app', 'Player training saved.'));
            }
        } else {
            $legacy = ['updated_at' => time()];
            foreach ($fields as $field) {
                $legacy[$field] = $allocs[$field];
            }
            Yii::$app->db->createCommand()->update('{{%training_skill}}', $legacy, [
                'team_id' => $team->id,
                'season' => $season,
            ])->execute();
            Yii::$app->session->setFlash('success', Yii::t('app', 'Physical training saved.'));
        }

        AdminActivityService::record(
            'training',
            'training.player_plan_saved',
            'Player training plan saved for {team}',
            ['team' => (string) $team->name],
            [
                'source' => 'training_controller',
                'source_id' => $playerId,
                'actor_user_id' => (int) Yii::$app->user->id,
                'team_id' => (int) $team->id,
                'details' => Yii::t('app', '{player}; copied to role: {copied}.', [
                    'player' => (string) $player->name,
                    'copied' => $copyRole ? Yii::t('app', 'yes', [], 'en-US') : Yii::t('app', 'no', [], 'en-US'),
                ], 'en-US'),
                'metadata' => ['player_id' => $playerId, 'copy_role' => $copyRole ? 1 : 0],
            ]
        );

        return $this->redirect(['index', 'tab' => 'fisico', 'player_id' => $playerId]);
    }

    /**
     * SIP-0036 legacy alias: POST /training/skill.
     */
    public function actionSkill(): Response
    {
        return $this->actionSaveSkill();
    }

    public function actionSaveTactic(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }
        $season = (int) Yii::$app->db->createCommand('SELECT MIN(season) FROM {{%competition}}')->queryScalar() ?: 1;

        $fields = TacticalTrainingHelper::FIELDS;
        $data = ['updated_at' => time()];
        foreach ($fields as $f) {
            $v = (int) Yii::$app->request->post($f, 0);
            $v = (int) round($v / 5) * 5;
            $v = max(0, min(100, $v));
            $data[$f] = $v;
        }
        $totals = TacticalTrainingHelper::planTotals($data);
        if ($totals['focus'] > TacticalTrainingHelper::GROUP_CAP) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Tactical focus points ({total}) exceed 100.', ['total' => $totals['focus']]));
            return $this->redirect(['index', 'tab' => 'tattico']);
        }
        if ($totals['organization'] > TacticalTrainingHelper::GROUP_CAP) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Defensive organization points ({total}) exceed 100.', ['total' => $totals['organization']]));
            return $this->redirect(['index', 'tab' => 'tattico']);
        }
        try {
            Yii::$app->db->createCommand()->update(
                '{{%training_tactic_plan}}',
                $data,
                ['team_id' => $team->id, 'season' => $season]
            )->execute();
        } catch (\Throwable) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Tactical training table not present. Run migrations.'));
            return $this->redirect(['index', 'tab' => 'tattico']);
        }
        Yii::$app->session->setFlash('success', Yii::t('app', 'Tactical training plan updated.'));
        AdminActivityService::record(
            'training',
            'training.tactical_plan_saved',
            'Tactical training plan saved for {team}',
            ['team' => (string) $team->name],
            [
                'source' => 'training_controller',
                'actor_user_id' => (int) Yii::$app->user->id,
                'team_id' => (int) $team->id,
                'details' => Yii::t('app', '{focus}/100 focus points and {organization}/100 organization points assigned.', [
                    'focus' => $totals['focus'],
                    'organization' => $totals['organization'],
                ], 'en-US'),
                'metadata' => [
                    'focus_points' => $totals['focus'],
                    'organization_points' => $totals['organization'],
                ],
            ]
        );
        return $this->redirect(['index', 'tab' => 'tattico']);
    }

    public function actionToggleOffsideTrap(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $value = (int) Yii::$app->request->post('offside_trap', 0) > 0 ? 1 : 0;
        $formation = \app\models\Formation::find()
            ->where(['team_id' => $team->id, 'is_active' => 1])
            ->andWhere(['or', ['is_youth' => 0], ['is_youth' => null]])
            ->one();

        if ($formation) {
            $formation->offside_trap = $value;
            $formation->save(false, ['offside_trap']);
            AdminActivityService::record(
                'formation',
                'formation.offside_changed',
                'Offside trap changed for {team}',
                ['team' => (string) $team->name],
                [
                    'source' => 'training_controller',
                    'source_id' => (int) $formation->id,
                    'actor_user_id' => (int) Yii::$app->user->id,
                    'team_id' => (int) $team->id,
                    'details' => Yii::t('app', 'Offside trap: {value}.', [
                        'value' => $value ? Yii::t('app', 'on', [], 'en-US') : Yii::t('app', 'off', [], 'en-US'),
                    ], 'en-US'),
                    'metadata' => ['offside_trap' => $value],
                ]
            );
        }

        return $this->redirect(['index', 'tab' => 'tattico']);
    }

    /**
     * SIP-0036 legacy alias: POST /training/tactic.
     */
    public function actionTactic(): Response
    {
        return $this->actionSaveTactic();
    }

    private function computeStaffBonus(int $teamId): array
    {
        $staff = Yii::$app->db->createCommand(
            'SELECT role, efficiency FROM {{%staff}} WHERE team_id=:t',
            [':t' => $teamId]
        )->queryAll();

        $bonus = ['physical' => 0.0, 'tactical' => 0.0, 'gk' => 0.0, 'recovery' => 0.0];
        foreach ($staff as $s) {
            $eff = (float) $s['efficiency'];
            match ($s['role'] ?? '') {
                Staff::ROLE_HEAD_COACH        => $bonus['tactical'] += round(0.10 * $eff, 1),
                Staff::ROLE_ASSISTANT_COACH   => $bonus['physical'] += round(0.05 * $eff, 1),
                Staff::ROLE_GOALKEEPING_COACH => $bonus['gk']       += round(0.15 * $eff, 1),
                Staff::ROLE_FITNESS_COACH     => $bonus['physical'] += round(0.03 * $eff, 1),
                Staff::ROLE_SCOUT             => $bonus['recovery'] += round(0.20 * $eff, 1),
                default         => null,
            };
        }
        return $bonus;
    }

    private function hasSetPiecePhysicalAllocColumn(): bool
    {
        static $has = null;
        if ($has !== null) {
            return $has;
        }
        try {
            $schema = Yii::$app->db->schema->getTableSchema('{{%training_skill}}', true);
            $has = $schema !== null && isset($schema->columns['alloc_calci_piazzati']);
        } catch (\Throwable) {
            $has = false;
        }
        return $has;
    }

    /** GET /training/progress?playerId=X&weeks=8 */
    public function actionProgress(int $playerId, int $weeks = 8): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->asJson(['error' => 'no team']);
        }

        $player = Player::findOne(['id' => $playerId, 'team_id' => $team->id]);
        if (!$player) {
            // DEP-05: a missing or foreign player must not report HTTP 200.
            // The body stays the same {"error":...} shape the client already
            // handles (views/training/index.php, progression.js) — only the
            // status code changes, so no disclosure beyond the existing body.
            Yii::$app->response->statusCode = 404;
            return $this->asJson(['error' => 'not found']);
        }

        $snapshots = TrainingSnapshot::getProgressForPlayer($playerId, $weeks);

        return $this->asJson([
            'player'    => ['id' => $player->id, 'name' => $player->name, 'position' => $player->position],
            'snapshots' => $snapshots,
        ]);
    }

    /**
     * GET /training/forecast?playerId=X&days=30
     * Returns deterministic skill projections for the given player
     * using the current team training allocation.
     */
    /**
     * GET /training/forecast?playerId=N&period=full|half
     *
     * Returns seasonal skill projections for the given player.
     * period=full  → full season (GM_SEASON_DAYS, default 90 days)
     * period=half  → half season
     *
     * 1 game season == 1 sporting year (SIP-0157).
     * All growth projections use the same dailyScale as the actual training engine.
     */
    public function actionForecast(int $playerId, string $period = 'full'): Response
    {
        $period     = in_array($period, ['half', 'full'], true) ? $period : 'full';
        $seasonDays = \app\components\SeasonHelper::seasonDays();
        $days       = $period === 'half' ? (int) ceil($seasonDays / 2) : $seasonDays;

        $team = $this->currentTeam();
        if (!$team) {
            return $this->asJson(['error' => 'no team']);
        }

        $player = Player::findOne(['id' => $playerId, 'team_id' => $team->id]);
        if (!$player) {
            // DEP-05: same fix as actionProgress() — status only, body unchanged.
            Yii::$app->response->statusCode = 404;
            return $this->asJson(['error' => 'not found']);
        }

        $season = (int) Yii::$app->db->createCommand('SELECT MIN(season) FROM {{%competition}}')->queryScalar() ?: 1;

        $skillRow = TrainingPlayerHelper::loadEffectiveRow((int) $team->id, $season, (int) $player->id);

        // Staff modifiers
        $staffRows = Yii::$app->db->createCommand(
            'SELECT role, efficiency FROM {{%staff}} WHERE team_id=:t',
            [':t' => $team->id]
        )->queryAll();
        $staffMod = 1.0;
        $assistantCoachEff = 0.0;
        $gkCoachEff = 0.0;
        foreach ($staffRows as $s) {
            $eff = max(0.0, (float)($s['efficiency'] ?? 0));
            $role = (string)($s['role'] ?? '');
            if (in_array($role, [Staff::ROLE_HEAD_COACH, Staff::ROLE_ASSISTANT_COACH, Staff::ROLE_FITNESS_COACH], true)) {
                $staffMod += $eff / 1000;
            }
            if ($role === Staff::ROLE_ASSISTANT_COACH) {
                $assistantCoachEff = max($assistantCoachEff, $eff);
            }
            if ($role === Staff::ROLE_GOALKEEPING_COACH) {
                $gkCoachEff = max($gkCoachEff, $eff);
            }
        }

        $infraBonuses = \app\models\ClubInfrastructure::getTeamBonuses((int) $team->id);
        $staffMod += (float) $infraBonuses['staffMod'];

        $assistantSkillMod = 1 + (($assistantCoachEff * 0.05) / 100);
        $gkSkillMod        = 1 + (($gkCoachEff * 0.15) / 100);
        $ageMod        = max(0.3, 1.0 - max(0, ((int)$player->age - 25) * 0.02));
        $dailyScale    = \app\components\SeasonHelper::dailyTrainingScale();
        $formCondScale = 10.0;
        $declineRisk   = (int)$player->age >= 32;

        $statMap = [
            'alloc_po' => 'skill_po', 'alloc_df' => 'skill_df',
            'alloc_cn' => 'skill_cn', 'alloc_pa' => 'skill_pa',
            'alloc_rg' => 'skill_rg', 'alloc_cr' => 'skill_cr',
            'alloc_tc' => 'skill_tc', 'alloc_tr' => 'skill_tr',
            'alloc_calci_piazzati' => 'skill_cp',
        ];

        $projections = [];

        // Skill stats
        foreach ($statMap as $alloc => $stat) {
            $pts     = max(0, min(100, (int)($skillRow[$alloc] ?? 0)));
            $current = (int)$player->$stat;
            $skillMod = $assistantSkillMod;
            if ($stat === 'skill_po') {
                $skillMod *= $gkSkillMod;
            }
            $roleMod = TrainingRoleHelper::relevance($stat, $player->position ?? '');

            $net = $pts - 5;
            if ($net > 0) {
                $skillPhaseMod = $current < 40 ? 1.35 : ($current < 80 ? 1.0 : 0.45);
                $rawDelta = ($net / 95.0) * $ageMod * $staffMod * $skillMod * $roleMod * $skillPhaseMod * $dailyScale;
            } elseif ($net < 0) {
                $rawDelta = ($net / 5.0) * 0.5 * $roleMod * $dailyScale;
            } else {
                $rawDelta = 0.0;
            }

            $projected = (int) round(max(1, min(99, $current + $rawDelta * $days)));
            $projections[$stat] = [
                'current'   => $current,
                'projected' => $projected,
                'delta'     => $projected - $current,
            ];
        }

        // Form
        $formAlloc  = max(0, min(100, (int)($skillRow['alloc_forma'] ?? 0)));
        $formNet    = $formAlloc - 5;
        $formDelta  = ($formNet > 0)
            ? ($formNet / 95.0) * $assistantSkillMod * $dailyScale * $formCondScale
            : ($formNet / 5.0) * 0.5 * $dailyScale;
        $formCurrent   = (int)$player->form;
        $formAsymptotic = $formCurrent < 60 ? 1.25 : ($formCurrent < 80 ? 1.0 : max(0.25, (99 - $formCurrent) / 19.0));
        $formDelta *= $formAsymptotic;
        $formProjected = (int) round(max(1, min(100, $formCurrent + $formDelta * $days)));
        $projections['form'] = ['current' => $formCurrent, 'projected' => $formProjected, 'delta' => $formProjected - $formCurrent];

        // Condition
        $condAlloc  = max(0, min(100, (int)($skillRow['alloc_cond'] ?? 0)));
        $condNet    = $condAlloc - 5;
        $condDelta  = ($condNet > 0)
            ? ($condNet / 95.0) * $assistantSkillMod * $dailyScale * $formCondScale
            : ($condNet / 5.0) * 0.5 * $dailyScale;
        $condCurrent   = (int)$player->condition;
        $condAsymptotic = $condCurrent < 60 ? 1.25 : ($condCurrent < 80 ? 1.0 : max(0.25, (99 - $condCurrent) / 19.0));
        $condDelta *= $condAsymptotic;
        $condProjected = (int) round(max(1, min(100, $condCurrent + $condDelta * $days)));
        $projections['condition'] = ['current' => $condCurrent, 'projected' => $condProjected, 'delta' => $condProjected - $condCurrent];

        return $this->asJson([
            'period'       => $period,
            'season_days'  => $seasonDays,
            'projections'  => $projections,
            'decline_risk' => $declineRisk,
        ]);
    }

    /** GET /training/stats — team KPI + momentum + tactical trend */
    public function actionStats(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->asJson(['error' => 'no team']);
        }
        $teamId = (int) $team->id;

        // ── Trend forma/condizione (ultimi 14 giorni) ───────────────────
        $trendRows = Yii::$app->db->createCommand(
            'SELECT s.snapshot_date,
                    AVG(s.form) AS avg_form,
                    AVG(s.condition_val) AS avg_condition,
                    AVG(s.freshness) AS avg_freshness
             FROM {{%training_snapshot}} s
             WHERE s.team_id = :t
             GROUP BY s.snapshot_date
             ORDER BY s.snapshot_date DESC
             LIMIT 14',
            [':t' => $teamId]
        )->queryAll();
        $trendRows = array_reverse($trendRows);
        $trend = [
            'dates' => array_map(static fn(array $r): string => (string) $r['snapshot_date'], $trendRows),
            'form' => array_map(static fn(array $r): float => round((float) $r['avg_form'], 1), $trendRows),
            'condition' => array_map(static fn(array $r): float => round((float) $r['avg_condition'], 1), $trendRows),
            'freshness' => array_map(static fn(array $r): float => round((float) $r['avg_freshness'], 1), $trendRows),
        ];

        // ── KPI attuali squadra ──────────────────────────────────────────
        $kpi = Yii::$app->db->createCommand(
            'SELECT AVG(form) AS avg_form, AVG(`condition`) AS avg_condition, AVG(freshness) AS avg_freshness
             FROM {{%player}} WHERE team_id = :t',
            [':t' => $teamId]
        )->queryOne() ?: [];
        $kpi = [
            'avg_form' => round((float) ($kpi['avg_form'] ?? 0), 1),
            'avg_condition' => round((float) ($kpi['avg_condition'] ?? 0), 1),
            'avg_freshness' => round((float) ($kpi['avg_freshness'] ?? 0), 1),
        ];

        // ── Momentum giocatori (crescita/calo ultimi 14 giorni) ───────
        // SIP-0296: oltre al delta aggregato, individuare la skill tecnica
        // dominante (delta assoluto massimo) per mostrarla in UI, es. "Passing +4".
        $skillCols = ['skill_po', 'skill_df', 'skill_cn', 'skill_pa', 'skill_rg', 'skill_cr', 'skill_tc', 'skill_tr', 'skill_cp'];
        $skillLabels = [];
        $playerLabels = (new Player())->attributeLabels();
        foreach ($skillCols as $col) {
            $skillLabels[$col] = Yii::t('app', $playerLabels[$col] ?? $col);
        }
        $fromDate = date('Y-m-d', strtotime('-14 days'));
        $momentumRows = Yii::$app->db->createCommand(
            'SELECT player_id, stat, SUM(xp_gained) AS stat_delta
             FROM {{%training_log}}
             WHERE team_id = :t
               AND created_at >= :ts
               AND stat IN ("skill_po","skill_df","skill_cn","skill_pa","skill_rg","skill_cr","skill_tc","skill_tr","skill_cp")
             GROUP BY player_id, stat',
            [':t' => $teamId, ':ts' => strtotime('-14 days')]
        )->queryAll();
        $playerIds = [];
        $momentumByPlayer = [];
        $dominantStatByPlayer = [];
        foreach ($momentumRows as $r) {
            $pid = (int) $r['player_id'];
            $stat = (string) $r['stat'];
            $statDelta = (float) $r['stat_delta'];
            $playerIds[$pid] = true;
            $momentumByPlayer[$pid] = ($momentumByPlayer[$pid] ?? 0.0) + $statDelta;
            if (!isset($dominantStatByPlayer[$pid]) || abs($statDelta) > abs($dominantStatByPlayer[$pid]['delta'])) {
                $dominantStatByPlayer[$pid] = ['stat' => $stat, 'delta' => $statDelta];
            }
        }
        foreach (array_keys($momentumByPlayer) as $pid) {
            if (abs($momentumByPlayer[$pid]) <= 0) {
                unset($momentumByPlayer[$pid], $dominantStatByPlayer[$pid]);
            }
        }
        $playerIds = [];
        foreach (array_keys($momentumByPlayer) as $pid) {
            $playerIds[$pid] = true;
        }
        $snapRows = [];
        if (empty($momentumByPlayer)) {
            $playerIds = [];
            $snapRows = Yii::$app->db->createCommand(
                'SELECT player_id, snapshot_date, general_skill, skill_po, skill_df, skill_cn, skill_pa, skill_rg, skill_cr, skill_tc, skill_tr
                 FROM {{%training_snapshot}}
                 WHERE team_id = :t AND snapshot_date >= :d
                 ORDER BY player_id ASC, snapshot_date ASC',
                [':t' => $teamId, ':d' => $fromDate]
            )->queryAll();
            foreach ($snapRows as $r) {
                $pid = (int) $r['player_id'];
                $playerIds[$pid] = true;
            }
        }
        $players = [];
        if (!empty($playerIds)) {
            $players = Player::find()
                ->select(['id', 'name', 'position', 'general_skill'])
                ->where(['id' => array_keys($playerIds), 'is_youth' => 0])
                ->orderBy(new Expression("FIELD(position,'GK','DF','MF','WG','FW'), general_skill DESC, name ASC"))
                ->indexBy('id')
                ->all();
        }
        $momentum = [];
        if (!empty($momentumByPlayer)) {
            foreach (array_keys($playerIds) as $pid) {
                if (!isset($players[$pid])) {
                    continue;
                }
                $dominant = $dominantStatByPlayer[$pid] ?? null;
                $momentum[] = [
                    'player_id' => $pid,
                    'name' => (string) $players[$pid]->name,
                    'position' => (string) $players[$pid]->position,
                    'delta' => round((float) ($momentumByPlayer[$pid] ?? 0.0), 2),
                    'current' => (int) $players[$pid]->general_skill,
                    'skill_label' => $dominant !== null ? ($skillLabels[$dominant['stat']] ?? $dominant['stat']) : null,
                    'skill_delta' => $dominant !== null ? round((float) $dominant['delta'], 2) : null,
                ];
            }
        } else {
            $first = [];
            $last = [];
            $firstSkills = [];
            $lastSkills = [];
            foreach ($snapRows as $r) {
                $pid = (int) $r['player_id'];
                if (!isset($first[$pid])) {
                    $first[$pid] = (int) $r['general_skill'];
                    foreach ($skillCols as $col) {
                        if ($col === 'skill_cp') {
                            continue; // SIP-0296: non presente in training_snapshot, fuori ambito.
                        }
                        $firstSkills[$pid][$col] = (int) ($r[$col] ?? 0);
                    }
                }
                $last[$pid] = (int) $r['general_skill'];
                foreach ($skillCols as $col) {
                    if ($col === 'skill_cp') {
                        continue;
                    }
                    $lastSkills[$pid][$col] = (int) ($r[$col] ?? 0);
                }
            }
            foreach (array_keys($playerIds) as $pid) {
                if (!isset($players[$pid])) {
                    continue;
                }
                $delta = ((int) ($last[$pid] ?? 0)) - ((int) ($first[$pid] ?? 0));
                $dominantCol = null;
                $dominantDelta = 0;
                foreach ($skillCols as $col) {
                    if ($col === 'skill_cp') {
                        continue; // SIP-0296: non presente in training_snapshot, fuori ambito.
                    }
                    $colDelta = ((int) ($lastSkills[$pid][$col] ?? 0)) - ((int) ($firstSkills[$pid][$col] ?? 0));
                    if ($dominantCol === null || abs($colDelta) > abs($dominantDelta)) {
                        $dominantCol = $col;
                        $dominantDelta = $colDelta;
                    }
                }
                $momentum[] = [
                    'player_id' => $pid,
                    'name' => (string) $players[$pid]->name,
                    'position' => (string) $players[$pid]->position,
                    'delta' => $delta,
                    'current' => (int) ($last[$pid] ?? 0),
                    'skill_label' => ($dominantCol !== null && $dominantDelta !== 0) ? ($skillLabels[$dominantCol] ?? $dominantCol) : null,
                    'skill_delta' => ($dominantCol !== null && $dominantDelta !== 0) ? $dominantDelta : null,
                ];
            }
        }
        usort($momentum, static fn(array $a, array $b): int => $b['delta'] <=> $a['delta']);
        $topGrowth = array_slice($momentum, 0, 5);
        $topDrop = $momentum;
        usort($topDrop, static fn(array $a, array $b): int => $a['delta'] <=> $b['delta']);
        $topDrop = array_slice($topDrop, 0, 5);

        // ── Trend tattiche squadra (livello + delta 7g + alloc attuale) ─
        $tacticTrend = [];
        $plan = [];
        try {
            $season = (int) Yii::$app->db->createCommand('SELECT MIN(season) FROM {{%competition}}')->queryScalar() ?: 1;
            $tacticFields = TacticalTrainingHelper::FIELDS;
            $snap = Yii::$app->db->createCommand(
                'SELECT * FROM {{%training_tactic_snapshot}}
                 WHERE team_id = :t AND season = :s
                 ORDER BY snapshot_date ASC',
                [':t' => $teamId, ':s' => $season]
            )->queryAll();
            $latest = !empty($snap) ? $snap[count($snap) - 1] : null;
            $base = null;
            foreach ($snap as $row) {
                if ((string) $row['snapshot_date'] >= $fromDate) {
                    $base = $row;
                    break;
                }
            }
            if ($base === null && !empty($snap)) {
                $base = $snap[0];
            }

            $plan = Yii::$app->db->createCommand(
                'SELECT * FROM {{%training_tactic_plan}} WHERE team_id = :t AND season = :s',
                [':t' => $teamId, ':s' => $season]
            )->queryOne() ?: [];

            $logRows = [];
            try {
                $logRows = Yii::$app->db->createCommand(
                    'SELECT stat, SUM(xp_gained) AS delta
                     FROM {{%training_tactic_log}}
                     WHERE team_id = :t AND season = :s AND created_at >= :ts
                     GROUP BY stat',
                    [':t' => $teamId, ':s' => $season, ':ts' => strtotime('-7 days')]
                )->queryAll();
            } catch (\Throwable) {
                $logRows = [];
            }
            $logDelta = [];
            foreach ($logRows as $row) {
                $logDelta[(string) $row['stat']] = round((float) ($row['delta'] ?? 0), 2);
            }

            foreach ($tacticFields as $f) {
                $curr = (int) ($latest[$f] ?? 0);
                $old = (int) ($base[$f] ?? $curr);
                $delta7d = array_key_exists($f, $logDelta) ? (float) $logDelta[$f] : (float) ($curr - $old);
                $history = [];
                foreach ($snap as $s) {
                    if ((string) $s['snapshot_date'] >= $fromDate) {
                        $history[] = (int) ($s[$f] ?? 0);
                    }
                }
                $tacticTrend[$f] = [
                    'current' => $curr,
                    'delta_7d' => $delta7d,
                    'alloc' => (int) ($plan[$f] ?? 0),
                    'history' => $history,
                ];
            }
        } catch (\Throwable) {
            $tacticTrend = [];
        }

        return $this->asJson([
            'trend' => $trend,
            'kpi' => $kpi,
            'topGrowth' => $topGrowth,
            'topDrop' => $topDrop,
            'tacticTrend' => $tacticTrend,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace app\controllers;
use app\components\TeamAccessTrait;

use Yii;
use app\components\AdminActivityService;
use app\components\FormationAutoHelper;
use app\components\FormationAvailabilityService;
use app\components\FormationRoleHelper;
use app\components\PitchZoneHelper;
use app\models\Team;
use app\models\Formation;
use app\components\FormationStrengthHelper;
use app\models\FormationSlot;
use app\models\ManMarking;
use app\models\Player;
use yii\web\Controller;
use yii\web\Response;
use yii\filters\AccessControl;
use yii\db\Expression;

class FormationController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Displays the tactical grid.
     */
    public function actionView(): string|Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        \app\components\AchievementService::markDaily((int) Yii::$app->user->id, 'formation_check');
        \app\components\AchievementService::checkFormation((int) Yii::$app->user->id, (int) $team->id);
        \app\components\WeeklyMissionService::increment((int) Yii::$app->user->id, 'formation');

        // Get active formation or create a default one
        $formation = Formation::activeForTeam((int) $team->id);
        if (!$formation) {
            $formation = new Formation();
            $formation->team_id = $team->id;
            $formation->name = 'Default 4-4-2';
            $formation->is_active = true;
            $formation->is_youth = 0;
            $formation->tactic = 'balanced';
            $formation->marking = 'zone';
            $formation->offside_trap = 1;
            $formation->save();
        }

        FormationAvailabilityService::pruneUnavailablePlayers($formation);
        $slots   = FormationSlot::find()->with('player')->where(['formation_id' => $formation->id])->all();
        $players = Player::find()->where(['team_id' => $team->id, 'is_youth' => 0])->orderBy(['position' => SORT_ASC, 'general_skill' => SORT_DESC])->all();

        $assignedIds = array_filter(array_map(static fn(FormationSlot $s) => (int) $s->player_id, $slots));
        $roleSummary = (new FormationRoleHelper())->resolveRolePlayers($formation);
        $trainedTactics = $this->loadTrainedTactics($team->id);

        $nextFixture = \app\models\Fixture::find()
            ->alias('f')
            ->innerJoin(\app\models\Competition::tableName() . ' c', 'c.id = f.competition_id')
            ->where(['or', ['f.home_team_id' => $team->id], ['f.away_team_id' => $team->id]])
            ->andWhere(['f.status' => \app\models\Fixture::STATUS_SCHEDULED])
            ->andWhere(['!=', 'c.type', 'youth'])
            ->orderBy(['f.match_date' => SORT_ASC])
            ->one();

        $nextMarkings = [];
        if ($nextFixture) {
            $nextMarkings = \app\models\ManMarking::find()
                ->where(['fixture_id' => $nextFixture->id, 'team_id' => $team->id])
                ->all();
        }

        $trainingLevels = Yii::$app->db->createCommand(
            'SELECT COALESCE(fuorigioco, 0) AS fuorigioco,
                    COALESCE(marcatura_uomo, 0) AS marcatura_uomo,
                    COALESCE(marcatura_zona, 0) AS marcatura_zona
             FROM {{%training_tactic}}
             WHERE team_id = :t
             ORDER BY season DESC
             LIMIT 1',
            [':t' => $team->id]
        )->queryOne() ?: [];
        $fuorigiocoLevel = (int) ($trainingLevels['fuorigioco'] ?? 0);
        $markingLevels = [
            'man' => (int) ($trainingLevels['marcatura_uomo'] ?? 0),
            'zone' => (int) ($trainingLevels['marcatura_zona'] ?? 0),
        ];

        return $this->render('view', [
            'team' => $team,
            'formation' => $formation,
            'slots' => $slots,
            'players' => $players,
            'roleSummary' => $roleSummary,
            'trainedTactics' => $trainedTactics,
            'nextFixture' => $nextFixture,
            'nextMarkings' => $nextMarkings,
            'fuorigiocoLevel' => $fuorigiocoLevel,
            'markingLevels' => $markingLevels,
        ]);
    }

    /**
     * API endpoint to save a player to a zone.
     */
    public function actionSaveSlot(): Response
    {
        $data        = Yii::$app->request->post();
        $formationId = $data['formation_id'] ?? null;
        $zoneId      = $data['zone'] ?? null;
        $playerId    = $data['player_id'] ?? null;

        if (!$formationId || !$zoneId) {
            return $this->asJson(['success' => false, 'message' => 'Missing data']);
        }
        $formationId = (int) $formationId;

        $team = $this->currentTeam();
        if (!$team) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Team not found.')]);
        }
        $formation = Formation::findOne(['id' => $formationId, 'team_id' => (int) $team->id]);
        if (!$formation) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid lineup.')]);
        }

        $zoneId = (int) $zoneId;
        if (!PitchZoneHelper::isOnPitch($zoneId)) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid zone.')]);
        }

        // Persist outfield display zones with unambiguous storage (1001..1063),
        // so drag&drop keeps exact 7-column cell and does not collapse to 2/4/6.
        if ($zoneId >= 1 && $zoneId <= 63) {
            $zoneId = PitchZoneHelper::encodeStoredDisplayZone($zoneId);
        } elseif ($zoneId === PitchZoneHelper::DISPLAY_GK_ZONE) {
            $zoneId = PitchZoneHelper::DISPLAY_GK_ZONE; // keep UI GK code (64)
        }
        // Zones > 64 arriving here can be historical/current callers.

        $displayZone = PitchZoneHelper::toLegacyDisplayZone($zoneId);
        $playerName = null;

        if ($playerId) {
            $playerId = (int) $playerId;
            // Block injured and suspended players
            $player = Player::findOne(['id' => $playerId, 'team_id' => (int) $team->id, 'is_youth' => 0]);
            if (!$player) {
                return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid player for this team.')]);
            }
            $playerName = (string) $player->name;
            if ($player && (int) $player->injury_weeks > 0) {
                return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Player injured ({type}, {weeks} week(s) remaining).', ['type' => $player->injury_type, 'weeks' => $player->injury_weeks])]);
            }
            if ($player && (int) $player->suspended_matches > 0) {
                return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Player suspended ({matches} match(es)).', ['matches' => $player->suspended_matches])]);
            }
            $isGkZone = $zoneId === PitchZoneHelper::DISPLAY_GK_ZONE;
            if ($player && $isGkZone && strtoupper((string) $player->position) !== 'GK') {
                return $this->asJson(['success' => false, 'message' => Yii::t('app', 'The goalkeeper slot only accepts a goalkeeper (GK).')]);
            }
            if ($player && !$isGkZone && strtoupper((string) $player->position) === 'GK') {
                return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Goalkeepers can only be placed in the goalkeeper slot.')]);
            }
            $tx = Yii::$app->db->beginTransaction();
            try {
                // Remove whoever is currently displayed in the target cell and ensure one-slot-per-player.
                $this->deleteSlotsAtDisplayZone($formationId, $displayZone);
                FormationSlot::deleteAll(['formation_id' => $formationId, 'player_id' => $playerId]);

                // Max 11 starters on pitch (ignore bench/off-pitch zones).
                $current = (int) FormationSlot::find()
                    ->where(['formation_id' => $formationId])
                    ->andWhere(new Expression(PitchZoneHelper::onPitchSql('zone')))
                    ->count();
                if ($current >= 11) {
                    $tx->rollBack();
                    return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Maximum 11 players on the pitch.')]);
                }

                $slot = new FormationSlot();
                $slot->formation_id = $formationId;
                $slot->zone = (int) $zoneId;
                $slot->player_id = $playerId;
                $slot->save(false);
                $tx->commit();
            } catch (\Throwable $e) {
                $tx->rollBack();
                Yii::error('save-slot failed: ' . $e->getMessage(), __METHOD__);
                return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Error saving lineup.')]);
            }
        } else {
            // Clear zone only.
            $this->deleteSlotsAtDisplayZone($formationId, $displayZone);
        }

        ManMarking::pruneForFormation((int) $team->id, $formationId);
        Formation::updateAll(['updated_at' => time()], ['id' => $formationId]);
        AdminActivityService::record(
            'formation',
            'formation.slot_changed',
            'Lineup slot changed for {team}',
            ['team' => (string) $team->name],
            [
                'source' => 'formation_controller',
                'source_id' => $formationId,
                'actor_user_id' => (int) Yii::$app->user->id,
                'team_id' => (int) $team->id,
                'details' => $playerId
                    ? Yii::t('app', '{player} assigned to zone {zone}.', ['player' => $playerName, 'zone' => $displayZone], 'en-US')
                    : Yii::t('app', 'Zone {zone} cleared.', ['zone' => $displayZone], 'en-US'),
                'metadata' => ['player_id' => $playerId ? (int) $playerId : null, 'zone' => $displayZone],
            ]
        );

        $count = (int) FormationSlot::find()
            ->where(['formation_id' => $formationId])
            ->andWhere(new Expression(PitchZoneHelper::onPitchSql('zone')))
            ->count();
        return $this->asJson(['success' => true, 'count' => $count]);
    }

    /**
     * Deletes every slot in this formation that is currently displayed in the
     * given display cell (1-63, or 64 for GK), regardless of which zone-code
     * encoding (legacy 1-63, stored-display 1001-1063, or current row*10+lane)
     * the row's `zone` column uses. A raw `zone` value can numerically collide
     * with an unrelated display-cell number under a different encoding, so
     * comparing via toLegacyDisplayZone() is the only safe way to find the
     * slot actually occupying that cell.
     */
    private function deleteSlotsAtDisplayZone(int $formationId, int $displayZone): void
    {
        foreach (FormationSlot::find()->where(['formation_id' => $formationId])->all() as $slot) {
            if (PitchZoneHelper::toLegacyDisplayZone((int) $slot->zone) === $displayZone) {
                $slot->delete();
            }
        }
    }

    /**
     * Auto-assigns formation slots based on selected module and tactic.
     */
    public function actionAutoAssign(): Response
    {
        if (!Yii::$app->request->isPost) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Method not allowed.')]);
        }

        $team = $this->currentTeam();
        if (!$team) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Team not found.')]);
        }

        $formationId = (int) Yii::$app->request->post('formation_id', 0);
        $module = (string) Yii::$app->request->post('module', '4-4-2');
        $tactic = (string) Yii::$app->request->post('tactic', 'balanced');
        $marking = (string) Yii::$app->request->post('marking', 'zone');
        $offsideTrap = (int) Yii::$app->request->post('offside_trap', 1);
        $trainedTactic = (string) Yii::$app->request->post('trained_tactic', '');

        $formation = Formation::findOne(['id' => $formationId, 'team_id' => $team->id]);
        if (!$formation) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid lineup.')]);
        }

        try {
            $helper = new FormationAutoHelper();
            $result = $helper->autoAssign($formation, $team, $module, $tactic, $marking, $offsideTrap, $trainedTactic);

            if (($result['total_players'] ?? 0) === 0) {
                return $this->asJson([
                    'success' => false,
                    'message' => Yii::t('app', 'Auto-lineup unavailable: empty squad.'),
                ]);
            }

            $warning = null;
            $missing = (int) ($result['missing'] ?? 0);
            if ($missing > 0) {
                $missingByRole = is_array($result['missing_by_role'] ?? null) ? $result['missing_by_role'] : [];
                $parts = [];
                foreach (['GK' => 'GK', 'DF' => 'DF', 'MF' => 'MF', 'WG' => 'WG', 'FW' => 'FW'] as $key => $label) {
                    $value = (int) ($missingByRole[$key] ?? 0);
                    if ($value > 0) {
                        $parts[] = $label . ' x' . $value;
                    }
                }
                $roleHint = empty($parts) ? '' : (' ' . Yii::t('app', 'Missing roles: {roles}.', ['roles' => implode(', ', $parts)]));
                $warning = Yii::t('app', 'Auto-lineup completed but only {assigned}/11 slots were filled (current squad: {total}). Missing {missing} players: complete manually or sign new ones.{hint}', [
                    'assigned' => (int) $result['assigned'],
                    'total'    => (int) ($result['total_players'] ?? 0),
                    'missing'  => $missing,
                    'hint'     => $roleHint,
                ]);
            }

            Formation::updateAll(['updated_at' => time()], ['id' => $formationId]);
            AdminActivityService::record(
                'formation',
                'formation.auto_assigned',
                'Auto-lineup applied for {team}',
                ['team' => (string) $team->name],
                [
                    'source' => 'formation_controller',
                    'source_id' => $formationId,
                    'actor_user_id' => (int) Yii::$app->user->id,
                    'team_id' => (int) $team->id,
                    'details' => Yii::t('app', 'Module {module}, tactic {tactic}, {assigned}/11 players.', [
                        'module' => $result['module'],
                        'tactic' => $result['tactic'],
                        'assigned' => (int) $result['assigned'],
                    ], 'en-US'),
                    'metadata' => [
                        'module' => (string) $result['module'],
                        'tactic' => (string) $result['tactic'],
                        'assigned' => (int) $result['assigned'],
                    ],
                ]
            );

            // The explicit "save settings" button was removed: an auto-applied lineup is
            // now a real tactic change, so it must tick the daily objective just like the
            // manual save used to (SIP-0100 / SIP-0213).
            \app\components\AchievementService::markDaily((int) Yii::$app->user->id, 'tactic_set');
            \app\components\WeeklyMissionService::increment((int) Yii::$app->user->id, 'tactic');

            return $this->asJson([
                'success' => true,
                'assigned' => $result['assigned'],
                'module' => $result['module'],
                'tactic' => $result['tactic'],
                'warning' => $warning,
                'total_players' => $result['total_players'] ?? 0,
            ]);
        } catch (\Throwable $e) {
            Yii::error('Formation auto-assign failed: ' . $e->getMessage(), __METHOD__);
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Error during auto-lineup.')]);
        }
    }

    public function actionApplyFromOpponent(): Response
    {
        if (!Yii::$app->request->isPost) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Method not allowed.')]);
        }

        $team = $this->currentTeam();
        if (!$team) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Team not found.')]);
        }

        $fixtureId = (int) Yii::$app->request->post('fixture_id', 0);
        $module    = (string) Yii::$app->request->post('module', '4-4-2');
        $tactic    = (string) Yii::$app->request->post('tactic', 'balanced');

        $fixture = \app\models\Fixture::findOne($fixtureId);
        if (!$fixture) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Match not found.')]);
        }

        if ((int) $fixture->status !== \app\models\Fixture::STATUS_SCHEDULED) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Match already started or finished.')]);
        }

        $formation = Formation::activeForTeam((int) $team->id);
        if (!$formation) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'No active lineup found.')]);
        }

        try {
            $helper = new FormationAutoHelper();
            $result = $helper->autoAssign(
                $formation,
                $team,
                $module,
                $tactic,
                (string) ($formation->marking ?? 'zone'),
                (int) ($formation->offside_trap ?? 0),
                (string) ($formation->trained_tactic ?? '')
            );

            Yii::$app->session->setFlash('opponent_applied', json_encode([
                'module'  => $result['module'],
                'tactic'  => $tactic,
                'fixture' => $fixtureId,
            ]));

            Formation::updateAll(['updated_at' => time()], ['id' => (int) $formation->id]);
            AdminActivityService::record(
                'formation',
                'formation.opponent_plan_applied',
                'Opponent analysis lineup applied for {team}',
                ['team' => (string) $team->name],
                [
                    'source' => 'formation_controller',
                    'source_id' => (int) $formation->id,
                    'actor_user_id' => (int) Yii::$app->user->id,
                    'team_id' => (int) $team->id,
                    'fixture_id' => $fixtureId,
                    'details' => Yii::t('app', 'Module {module}, tactic {tactic}.', [
                        'module' => $result['module'],
                        'tactic' => $tactic,
                    ], 'en-US'),
                ]
            );

            // Applying the opponent-plan lineup changes formation and tactic: tick the
            // daily objective (the manual "save settings" button no longer exists).
            \app\components\AchievementService::markDaily((int) Yii::$app->user->id, 'tactic_set');
            \app\components\WeeklyMissionService::increment((int) Yii::$app->user->id, 'tactic');

            return $this->asJson([
                'success'      => true,
                'redirect'     => \yii\helpers\Url::to(['/formation/view']),
                'module'       => $result['module'],
                'tactic'       => $tactic,
            ]);
        } catch (\Throwable $e) {
            Yii::error('Apply-from-opponent failed: ' . $e->getMessage(), __METHOD__);
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Error during auto-lineup.')]);
        }
    }

    public function actionAutoBest(): Response
    {
        if (!Yii::$app->request->isPost) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Method not allowed.')]);
        }

        $team = $this->currentTeam();
        if (!$team) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Team not found.')]);
        }

        $formationId = (int) Yii::$app->request->post('formation_id', 0);
        $formation = Formation::findOne(['id' => $formationId, 'team_id' => $team->id]);
        if (!$formation) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid lineup.')]);
        }

        try {
            $helper = new FormationAutoHelper();
            $best = $helper->findBestFormation($team);

            $rows = [];
            $topScore = (int) round((float) $best['score']);
            foreach (FormationAutoHelper::topDisplayScoreResults($best['ranking']) as $item) {
                $departments = is_array($item['strength']['dept'] ?? null)
                    ? $item['strength']['dept']
                    : [];
                $rows[] = [
                    'module' => (string) $item['module'],
                    'module_name' => (string) ($item['module_name'] ?? $item['module']),
                    'tactic' => (string) $item['tactic'],
                    'goalkeeper' => (int) round((float) ($departments['GK'] ?? 0)),
                    'defence' => (int) round((float) ($departments['DF'] ?? 0)),
                    'midfield' => (int) round((float) ($departments['MF'] ?? 0)),
                    'attack' => (int) round((float) ($departments['FW'] ?? 0)),
                ];
            }

            return $this->asJson([
                'success' => true,
                'score' => $topScore,
                'ranking' => $rows,
            ]);
        } catch (\Throwable $e) {
            Yii::error('Formation auto-best failed: ' . $e->getMessage(), __METHOD__);
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Error during auto-lineup.')]);
        }
    }

    public function actionSaveSettings(): Response
    {
        if (!Yii::$app->request->isPost) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Method not allowed.')]);
        }

        $team = $this->currentTeam();
        if (!$team) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Team not found.')]);
        }

        $formationId = (int) Yii::$app->request->post('formation_id', 0);
        $formation = Formation::findOne(['id' => $formationId, 'team_id' => $team->id, 'is_snapshot' => 0]);
        if (!$formation) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid lineup.')]);
        }

        $helper = new FormationAutoHelper();
        $selectedModule = (string) Yii::$app->request->post('module', '4-4-2');
        if ($selectedModule === 'current') { $module = 'current'; }
        else {
            try { $module = FormationAutoHelper::resolveModule($selectedModule, (int) $team->id)['key']; }
            catch (\InvalidArgumentException) { throw new \yii\web\BadRequestHttpException(Yii::t('app', 'Invalid module.')); }
        }
        $formation->tactic = FormationAutoHelper::normalizeTactic((string) Yii::$app->request->post('tactic', 'balanced'));
        $formation->marking = $helper->normalizeMarking((string) Yii::$app->request->post('marking', 'zone'));
        $formation->offside_trap = (int) ((int) Yii::$app->request->post('offside_trap', 1) > 0 ? 1 : 0);
        $formation->trained_tactic = $helper->normalizeTrainedTactic((string) Yii::$app->request->post('trained_tactic', ''));
        // SIP-0083: save effort_level
        $effortRaw = (int) Yii::$app->request->post('effort_level', 50);
        $formation->effort_level = in_array($effortRaw, [0, 25, 50, 75, 100], true) ? $effortRaw : 50;
        if ($formation->custom_module_id === null && $module !== 'current' && !str_starts_with($module, 'custom:')) {
            $formation->name = 'Auto ' . $module;
        }
        $formation->updated_at = time();
        $formation->save(false, ['name', 'tactic', 'marking', 'offside_trap', 'trained_tactic', 'effort_level', 'updated_at']);
        AdminActivityService::record(
            'formation',
            'formation.settings_changed',
            'Tactical settings changed for {team}',
            ['team' => (string) $team->name],
            [
                'source' => 'formation_controller',
                'source_id' => (int) $formation->id,
                'actor_user_id' => (int) Yii::$app->user->id,
                'team_id' => (int) $team->id,
                'details' => Yii::t('app', 'Module {module}, style {style}, marking {marking}, focus {focus}, effort {effort}%.', [
                    'module' => $module,
                    'style' => (string) $formation->tactic,
                    'marking' => (string) $formation->marking,
                    'focus' => (string) $formation->trained_tactic,
                    'effort' => (int) $formation->effort_level,
                ], 'en-US'),
                'metadata' => [
                    'module' => $module,
                    'style' => (string) $formation->tactic,
                    'marking' => (string) $formation->marking,
                    'focus' => (string) $formation->trained_tactic,
                    'effort' => (int) $formation->effort_level,
                ],
            ]
        );

        \app\components\AchievementService::markDaily((int) Yii::$app->user->id, 'tactic_set');
        \app\components\WeeklyMissionService::increment((int) Yii::$app->user->id, 'tactic');

        // SIP-0215: the style trades one department for another inside the profile, so the
        // card must be able to refresh without a page reload. Recomputed AFTER the save, so
        // what the manager reads is what the engine will score with — not a client guess.
        $slots = FormationSlot::find()->with('player')->where(['formation_id' => $formation->id])->all();
        $strength = FormationStrengthHelper::calculate($formation, $slots, true, true);

        return $this->asJson([
            'success' => true,
            'message' => Yii::t('app', 'Tactical settings saved.'),
            'strength' => [
                'overall' => (int) $strength['overall'],
                'dept' => $strength['dept'],
                'players' => array_map(
                    static fn(array $p): int => (int) $p['score'],
                    $strength['players']
                ),
            ],
        ]);
    }

    /**
     * Assign/clear special role on active formation.
     */
    public function actionSetRole(): Response
    {
        if (!Yii::$app->request->isPost) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Method not allowed.')]);
        }

        $team = $this->currentTeam();
        if (!$team) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Team not found.')]);
        }

        $formationId = (int) Yii::$app->request->post('formation_id', 0);
        $role = (string) Yii::$app->request->post('role', '');
        $playerIdRaw = Yii::$app->request->post('player_id', null);
        $playerId = ($playerIdRaw === '' || $playerIdRaw === null) ? null : (int) $playerIdRaw;

        $formation = Formation::findOne(['id' => $formationId, 'team_id' => $team->id]);
        if (!$formation) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid lineup.')]);
        }

        $fieldMap = [
            'captain'  => 'captain_player_id',
            'penalty'  => 'penalty_player_id',
            'freekick' => 'freekick_player_id',
            'corner'   => 'corner_player_id',
        ];
        $field = $fieldMap[$role] ?? null;
        if ($field === null) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid role.')]);
        }

        $slots = FormationSlot::find()
            ->where(['formation_id' => $formation->id])
            ->andWhere(new Expression(PitchZoneHelper::onPitchSql('zone')))
            ->andWhere(['not', ['player_id' => null]])
            ->all();
        $starterIds = [];
        foreach ($slots as $slot) {
            $starterIds[] = (int) $slot->player_id;
        }
        $starterIds = array_values(array_unique($starterIds));

        if ($playerId !== null) {
            if (!in_array($playerId, $starterIds, true)) {
                return $this->asJson(['success' => false, 'message' => Yii::t('app', 'You can only assign the role to a starting player.')]);
            }
            $player = Player::findOne(['id' => $playerId, 'team_id' => $team->id, 'is_youth' => 0]);
            if (!$player) {
                return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid player.')]);
            }
            $formation->$field = $playerId;
        } else {
            $formation->$field = null;
            $player = null;
        }

        if (!$formation->save(false, [$field, 'updated_at'])) {
            return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Error saving role.')]);
        }

        AdminActivityService::record(
            'formation',
            'formation.role_changed',
            'Set-piece role changed for {team}',
            ['team' => (string) $team->name],
            [
                'source' => 'formation_controller',
                'source_id' => (int) $formation->id,
                'actor_user_id' => (int) Yii::$app->user->id,
                'team_id' => (int) $team->id,
                'details' => Yii::t('app', 'Role {role}: {player}.', [
                    'role' => $role,
                    'player' => $player ? (string) $player->name : Yii::t('app', 'automatic', [], 'en-US'),
                ], 'en-US'),
                'metadata' => ['role' => $role, 'player_id' => $playerId],
            ]
        );

        $summary = (new FormationRoleHelper())->resolveRolePlayers($formation);
        $resolved = $summary[$role] ?? null;

        return $this->asJson([
            'success' => true,
            'role' => $role,
            'player_id' => $resolved['effective_id'] ?? null,
            'player_name' => $resolved['effective_player']->name ?? null,
            'is_auto' => (bool) ($resolved['is_auto'] ?? false),
        ]);
    }

    /**
     * @return array<string, array{label:string,level:int}>
     */
    private function loadTrainedTactics(int $teamId): array
    {
        $row = Yii::$app->db->createCommand(
            'SELECT pressing, contropiede, possesso, palla_bassa, lancio_lungo, catenaccio,
                    ampiezza_fasce, attacco_centrale
             FROM {{%training_tactic}}
             WHERE team_id = :teamId
             ORDER BY season DESC
             LIMIT 1',
            [':teamId' => $teamId]
        )->queryOne();

        $labels = [
            'pressing'           => Yii::t('app', 'Pressing'),
            'contropiede'        => Yii::t('app', 'Counter-attack'),
            'possesso'           => Yii::t('app', 'Ball Possession'),
            'palla_bassa'        => Yii::t('app', 'Low Ball'),
            'lancio_lungo'       => Yii::t('app', 'Long Ball'),
            'catenaccio'         => Yii::t('app', 'Catenaccio'),
            'ampiezza_fasce'     => Yii::t('app', 'Wing Play'),
            'attacco_centrale'   => Yii::t('app', 'Central Attack'),
        ];

        $result = [];
        foreach ($labels as $key => $label) {
            $result[$key] = [
                'label' => $label,
                'level' => (int) ($row[$key] ?? 0),
            ];
        }

        uasort($result, static fn(array $a, array $b): int => $b['level'] <=> $a['level']);
        return $result;
    }
}

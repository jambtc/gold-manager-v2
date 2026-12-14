<?php

declare(strict_types=1);

namespace app\controllers;
use app\components\TeamAccessTrait;

use app\components\FormationAvailabilityService;
use app\components\FormationStrengthHelper;
use app\components\PitchZoneHelper;
use app\models\Fixture;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\ManMarking;
use app\models\Player;
use app\models\ScoutingReport;
use app\models\Team;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\db\Expression;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class MarkingController extends Controller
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
                'actions' => ['assign' => ['post'], 'remove' => ['post']],
            ],
        ];
    }

    public function actionIndex(int $fixtureId): string|Response
    {
        $fixture = Fixture::findOne($fixtureId);
        if (!$fixture || $fixture->status === Fixture::STATUS_FINISHED) {
            throw new NotFoundHttpException(Yii::t('app', 'Match not found or already concluded.'));
        }

        $myTeam = $this->currentTeam();
        if (!$myTeam) return $this->redirect(['/site/index']);

        $isMine = $fixture->home_team_id === $myTeam->id || $fixture->away_team_id === $myTeam->id;
        if (!$isMine) throw new NotFoundHttpException(Yii::t('app', 'You are not involved in this match.'));

        $oppTeamId = $fixture->home_team_id === $myTeam->id
            ? $fixture->away_team_id
            : $fixture->home_team_id;
        $oppTeam = Team::findOne($oppTeamId);

        // My formation starters (defenders/DMs only as valid markers)
        $myFormation = Formation::activeForTeam((int) $myTeam->id);
        if ($myFormation) {
            FormationAvailabilityService::pruneUnavailablePlayers($myFormation);
        }
        $myStarters  = $myFormation
            ? FormationSlot::find()
                ->with('player')
                ->where(['formation_id' => $myFormation->id])
                ->andWhere(new Expression(PitchZoneHelper::onPitchSql('zone')))
                ->all()
            : [];
        $myDefenders = array_values(array_filter($myStarters, fn($s) =>
            $s->player
            && FormationStrengthHelper::isAvailable($s->player)
            && in_array($s->player->position, ['DF','MF'], true)
        ));

        // Opponent roster: scout report → formation → top players
        $oppRoster = $this->resolveOpponentRoster($oppTeamId, $myTeam->id);

        // Current markings
        $markings = ManMarking::forFixtureTeam($fixtureId, (int)$myTeam->id);

        return $this->render('index', [
            'fixture'     => $fixture,
            'myTeam'      => $myTeam,
            'oppTeam'     => $oppTeam,
            'myStarters'  => $myStarters,
            'myDefenders' => $myDefenders,
            'oppRoster'   => $oppRoster,
            'markings'    => $markings,
            'canAdd'      => count($markings) < 3 && $fixture->status === Fixture::STATUS_SCHEDULED,
        ]);
    }

    public function actionAssign(): Response
    {
        $myTeam    = $this->currentTeam();
        $fixtureId = (int) Yii::$app->request->post('fixture_id');
        $markerId  = (int) Yii::$app->request->post('marker_id');
        $markedId  = (int) Yii::$app->request->post('marked_id');

        $fixture = Fixture::findOne($fixtureId);
        $isMine = $fixture && $myTeam
            && ((int) $fixture->home_team_id === (int) $myTeam->id
                || (int) $fixture->away_team_id === (int) $myTeam->id);
        if (!$fixture || !$myTeam || !$isMine || $fixture->status !== Fixture::STATUS_SCHEDULED
            || $fixture->competition?->type === 'youth') {
            if (Yii::$app->request->isAjax) {
                return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid match or already started.')]);
            }
            Yii::$app->session->setFlash('error', Yii::t('app', 'Invalid match or already started.'));
            return $this->redirect(['index', 'fixtureId' => $fixtureId]);
        }

        $formation = Formation::activeForTeam((int) $myTeam->id);
        $marker = Player::findOne([
            'id' => $markerId,
            'team_id' => (int) $myTeam->id,
            'is_youth' => 0,
        ]);
        $markerIsStarter = $formation && FormationSlot::find()
            ->where(['formation_id' => (int) $formation->id, 'player_id' => $markerId])
            ->andWhere(new Expression(PitchZoneHelper::onPitchSql('zone')))
            ->exists();
        $opponentTeamId = (int) $fixture->home_team_id === (int) $myTeam->id
            ? (int) $fixture->away_team_id
            : (int) $fixture->home_team_id;
        $marked = Player::findOne([
            'id' => $markedId,
            'team_id' => $opponentTeamId,
            'is_youth' => 0,
        ]);

        if (
            !$marker
            || !FormationStrengthHelper::isAvailable($marker)
            || !$markerIsStarter
            || !in_array((string) $marker->position, ['DF', 'MF'], true)
            || !$marked
            || !FormationStrengthHelper::isAvailable($marked)
        ) {
            if (Yii::$app->request->isAjax) {
                return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid players for this marking.')]);
            }
            Yii::$app->session->setFlash('error', Yii::t('app', 'Invalid players for this marking.'));
            return $this->redirect(['index', 'fixtureId' => $fixtureId]);
        }

        ManMarking::pruneForFormation((int) $myTeam->id, (int) $formation->id);

        // Handle switching/overwriting markings
        $transaction = Yii::$app->db->beginTransaction();
        try {
            // Delete conflict 1: this marker
            ManMarking::deleteAll(['fixture_id' => $fixtureId, 'team_id' => $myTeam->id, 'marker_id' => $markerId]);
            // Delete conflict 2: this marked player
            ManMarking::deleteAll(['fixture_id' => $fixtureId, 'team_id' => $myTeam->id, 'marked_id' => $markedId]);

            $count = ManMarking::find()
                ->where(['fixture_id' => $fixtureId, 'team_id' => $myTeam->id])
                ->count();
            if ($count >= 3) {
                $transaction->rollBack();
                if (Yii::$app->request->isAjax) {
                    return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Maximum 3 markings per match.')]);
                }
                Yii::$app->session->setFlash('error', Yii::t('app', 'Maximum 3 markings per match.'));
                return $this->redirect(['index', 'fixtureId' => $fixtureId]);
            }

            $m = new ManMarking();
            $m->fixture_id = $fixtureId;
            $m->team_id    = (int)$myTeam->id;
            $m->marker_id  = $markerId;
            $m->marked_id  = $markedId;
            $m->created_at = time();

            if ($m->save()) {
                $transaction->commit();
                if (Yii::$app->request->isAjax) {
                    return $this->asJson(['success' => true]);
                }
            } else {
                $transaction->rollBack();
                if (Yii::$app->request->isAjax) {
                    return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Error saving marking.')]);
                }
                Yii::$app->session->setFlash('error', Yii::t('app', 'Error saving marking.'));
            }
        } catch (\Throwable $e) {
            $transaction->rollBack();
            if (Yii::$app->request->isAjax) {
                return $this->asJson(['success' => false, 'message' => $e->getMessage()]);
            }
            Yii::$app->session->setFlash('error', $e->getMessage());
        }

        return $this->redirect(['index', 'fixtureId' => $fixtureId]);
    }

    public function actionRemove(int $id): Response
    {
        $myTeam = $this->currentTeam();
        $m = ManMarking::findOne(['id' => $id, 'team_id' => $myTeam?->id ?? 0]);
        $fid = $m->fixture_id ?? 0;
        $fixture = $m ? Fixture::findOne($fid) : null;
        $competition = $fixture ? $fixture->competition : null;
        if ($m && (!$fixture || !$competition || $fixture->status !== Fixture::STATUS_SCHEDULED
            || $competition->type === 'youth')) {
            if (Yii::$app->request->isAjax) {
                return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Invalid match or already started.')]);
            }
            Yii::$app->session->setFlash('error', Yii::t('app', 'Invalid match or already started.'));
            return $this->redirect(['index', 'fixtureId' => $fid]);
        }
        if ($m) $m->delete();
        if (Yii::$app->request->isAjax) {
            return $this->asJson(['success' => true]);
        }
        return $this->redirect(['index', 'fixtureId' => $fid]);
    }

    private function resolveOpponentRoster(int $oppTeamId, int $myTeamId): array
    {
        // 1. Scout report
        $report = ScoutingReport::find()
            ->where(['team_id' => $myTeamId, 'status' => 'ready'])
            ->andWhere(['player_id' => Player::find()->select('id')->where(['team_id' => $oppTeamId, 'is_youth' => 0])])
            ->orderBy(['id' => SORT_DESC])
            ->one();

        if ($report && $report->report_text) {
            $data = json_decode($report->report_text, true) ?? [];
            if (!empty($data['name'])) {
                $reportedPlayer = $report->player;
                return [[
                    'name' => $data['name'], 'position' => $data['position'] ?? '?',
                    'skill' => $data['general_skill'] ?? '?', 'approx' => true,
                    'player_id' => $report->player_id,
                    'number' => (int) ($reportedPlayer?->number ?? 0),
                    'zone' => 11,
                ]];
            }
        }

        // 2. Opponent active formation
        $oppFormation = Formation::activeForTeam((int) $oppTeamId);
        if ($oppFormation) {
            $slots = FormationSlot::find()->with('player')
                ->where(['formation_id' => $oppFormation->id])->all();
            $result = [];
            foreach ($slots as $slot) {
                if (!$slot->player) continue;
                $noise = mt_rand(-10, 10);
                $result[] = [
                    'player_id' => $slot->player_id,
                    'name'      => $slot->player->name,
                    'number'    => (int) ($slot->player->number ?? 0),
                    'position'  => $slot->player->position,
                    'skill'     => '~' . max(1, min(99, $slot->player->general_skill + $noise)),
                    'approx'    => true,
                    'zone'      => $slot->zone,
                ];
            }
            usort($result, fn($a, $b) => strcmp($a['position'], $b['position']));
            return $result;
        }

        // 3. Top 11 by skill (fallback)
        $players = Player::find()->where(['team_id' => $oppTeamId, 'is_youth' => 0])
            ->orderBy(['general_skill' => SORT_DESC])->limit(11)->all();
        $dfIdx = 0; $mfIdx = 0; $fwIdx = 0;
        $virtualPositions = [
            'GK' => [64],
            'DF' => [50, 51, 52, 53, 54],
            'MF' => [29, 30, 31, 32, 33],
            'WG' => [15, 19],
            'FW' => [8, 9, 10, 11, 12],
        ];
        $wgIdx = 0;
        return array_map(function($p) use (&$dfIdx, &$mfIdx, &$wgIdx, &$fwIdx, $virtualPositions) {
            $pos = $p->position;
            $zone = 64;
            if ($pos === 'DF') {
                $zone = $virtualPositions['DF'][$dfIdx % 5];
                $dfIdx++;
            } elseif ($pos === 'MF') {
                $zone = $virtualPositions['MF'][$mfIdx % 5];
                $mfIdx++;
            } elseif ($pos === 'WG') {
                $zone = $virtualPositions['WG'][$wgIdx % 2];
                $wgIdx++;
            } elseif ($pos === 'FW') {
                $zone = $virtualPositions['FW'][$fwIdx % 5];
                $fwIdx++;
            }
            return [
                'player_id' => $p->id,
                'name'      => $p->name,
                'number'    => (int) ($p->number ?? 0),
                'position'  => $p->position,
                'skill'     => '~' . max(1, min(99, $p->general_skill + mt_rand(-10, 10))),
                'approx'    => true,
                'zone'      => $zone,
            ];
        }, $players);
    }
}

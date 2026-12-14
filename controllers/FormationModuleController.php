<?php
declare(strict_types=1);

namespace app\controllers;

use app\components\TeamAccessTrait;
use app\models\{Formation, FormationModule};
use Yii;
use yii\filters\{AccessControl, VerbFilter};
use yii\web\{BadRequestHttpException, ConflictHttpException, Controller, NotFoundHttpException, Response};

final class FormationModuleController extends Controller
{
    use TeamAccessTrait;
    public function beforeAction($action): bool
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        return parent::beforeAction($action);
    }
    public function behaviors(): array
    {
        return ['access' => ['class' => AccessControl::class, 'rules' => [['allow' => true, 'roles' => ['@']]]],
            'verbs' => ['class' => VerbFilter::class, 'actions' => ['index' => ['GET'], 'save' => ['POST'], 'delete' => ['POST']]]];
    }
    public function actionIndex(): Response
    {
        $team = $this->currentTeam();
        if (!$team) { throw new NotFoundHttpException(); }
        return $this->asJson(['success' => true, 'modules' => FormationModule::find()->select(['id', 'name', 'version'])
            ->where(['team_id' => $team->id])->orderBy(['name' => SORT_ASC, 'id' => SORT_ASC])->asArray()->all()]);
    }
    public function actionSave(): Response
    {
        $team = $this->currentTeam(); if (!$team) { throw new NotFoundHttpException(); }
        $mode = Yii::$app->request->post('mode', 'create');
        $name = Yii::$app->request->post('name');
        if (!in_array($mode, ['create', 'rename', 'replace'], true) || !is_string($name)) { throw new BadRequestHttpException(); }
        $tx = Yii::$app->db->beginTransaction();
        try {
            if ($mode === 'create') { $module = new FormationModule(['team_id' => $team->id, 'version' => 1]); }
            else { $module = $this->lockedModule((int) $team->id); $module->version++; }
            $module->name = trim($name);
            if ($mode !== 'rename') {
                $formationId = $this->positivePost('formation_id');
                Yii::$app->db->createCommand('SELECT id FROM formation WHERE id = :id AND team_id = :team FOR UPDATE', [':id' => $formationId, ':team' => $team->id])->queryScalar();
                $formation = Formation::findOne(['id' => $formationId, 'team_id' => $team->id, 'is_youth' => 0, 'is_snapshot' => 0]);
                if (!$formation) { throw new NotFoundHttpException(); }
                try { $module->layout = FormationModule::layoutFromFormation($formation); }
                catch (\InvalidArgumentException) { throw new BadRequestHttpException(Yii::t('app', 'Place eleven players including one goalkeeper before saving a module.')); }
            }
            if (!$module->save()) {
                $tx->rollBack(); Yii::$app->response->statusCode = 422;
                return $this->asJson(['success' => false, 'message' => Yii::t('app', 'Module name is invalid or already used.')]);
            }
            $tx->commit();
            return $this->asJson(['success' => true, 'module' => ['id' => (int) $module->id, 'name' => $module->name, 'version' => (int) $module->version]]);
        } catch (\yii\db\IntegrityException $e) {
            if ($tx->isActive) { $tx->rollBack(); }
            throw new ConflictHttpException(Yii::t('app', 'Module name is invalid or already used.'));
        } catch (\Throwable $e) { if ($tx->isActive) { $tx->rollBack(); } throw $e; }
    }
    public function actionDelete(): Response
    {
        $team = $this->currentTeam(); if (!$team) { throw new NotFoundHttpException(); }
        $tx = Yii::$app->db->beginTransaction();
        try { $module = $this->lockedModule((int) $team->id); $module->delete(); $tx->commit(); }
        catch (\Throwable $e) { $tx->rollBack(); throw $e; }
        return $this->asJson(['success' => true]);
    }
    private function lockedModule(int $teamId): FormationModule
    {
        $id = $this->positivePost('id'); $version = $this->positivePost('version');
        Yii::$app->db->createCommand('SELECT id FROM formation_module WHERE id = :id AND team_id = :team FOR UPDATE', [':id' => $id, ':team' => $teamId])->queryScalar();
        $module = FormationModule::findOne(['id' => $id, 'team_id' => $teamId]);
        if (!$module) { throw new NotFoundHttpException(); }
        if ((int) $module->version !== $version) { throw new ConflictHttpException(Yii::t('app', 'Module changed in another tab. Reload and retry.')); }
        return $module;
    }
    private function positivePost(string $key): int
    {
        $value = Yii::$app->request->post($key);
        if (!(is_int($value) || (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value))) || (int) $value < 1 || (int) $value > 2147483647) {
            throw new BadRequestHttpException();
        }
        return (int) $value;
    }
}

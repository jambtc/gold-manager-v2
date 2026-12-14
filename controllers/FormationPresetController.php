<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\{FormationPresetService, TeamAccessTrait};
use Yii;
use yii\filters\{AccessControl, VerbFilter};
use yii\web\{BadRequestHttpException, ConflictHttpException, Controller, NotFoundHttpException, Response};

final class FormationPresetController extends Controller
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
            'verbs' => ['class' => VerbFilter::class, 'actions' => ['index' => ['GET'], 'preview' => ['GET'], 'save' => ['POST'], 'load' => ['POST'], 'rename' => ['POST'], 'clear' => ['POST']]]];
    }
    public function actionIndex(): Response
    {
        return $this->asJson(['success' => true, 'slots' => (new FormationPresetService())->listing($this->teamId())]);
    }
    public function actionPreview(): Response
    {
        return $this->asJson(['success' => true, 'preview' => (new FormationPresetService())->preview($this->teamId(), $this->integer(Yii::$app->request->get('slot'), 1, 3))]);
    }
    public function actionSave(): Response
    {
        return $this->mutate('save');
    }
    public function actionLoad(): Response
    {
        return $this->mutate('load');
    }
    public function actionRename(): Response
    {
        return $this->mutate('rename');
    }
    public function actionClear(): Response
    {
        return $this->mutate('clear');
    }
    private function mutate(string $action): Response
    {
        $teamId = $this->teamId();
        $request = Yii::$app->request;
        $slot = $this->integer($request->post('slot'), 1, 3);
        $version = $this->integer($request->post('version'), 0, 2147483647);
        $name = $request->post('name');
        if (in_array($action, ['save', 'rename'], true) && !is_string($name)) {
            throw new BadRequestHttpException();
        }
        $settings = null;
        if ($action === 'save') {
            $raw = $request->post('settings');
            if (!is_string($raw) || strlen($raw) > 2048) {
                throw new BadRequestHttpException();
            }
            try {
                $settings = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new BadRequestHttpException();
            }
            if (!is_array($settings)) {
                throw new BadRequestHttpException();
            }
        }
        try {
            $data = (new FormationPresetService())->mutate($teamId, $slot, $version, $action, is_string($name) ? $name : null, $settings);
        } catch (\yii\db\IntegrityException) {
            throw new ConflictHttpException(Yii::t('app', 'Saved lineup changed. Reload and retry.'));
        }
        if (!$data['success']) {
            Yii::$app->response->statusCode = 422;
        }
        return $this->asJson($data);
    }
    private function teamId(): int
    {
        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException();
        }
        return (int) $team->id;
    }
    private function integer(mixed $value, int $min, int $max): int
    {
        if (!(is_int($value) || (is_string($value) && preg_match('/^(0|[1-9][0-9]{0,9})$/D', $value))) || (int) $value < $min || (int) $value > $max) {
            throw new BadRequestHttpException();
        }
        return (int) $value;
    }
}

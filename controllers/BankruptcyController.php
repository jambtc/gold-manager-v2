<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\TeamAssigner;
use app\models\User;
use Yii;
use yii\filters\AccessControl;
use yii\web\Controller;
use yii\web\Response;

class BankruptcyController extends Controller
{
    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [['allow' => true, 'roles' => ['@']]],
            ],
        ];
    }

    public function actionIndex(): string|Response
    {
        /** @var User $user */
        $user = Yii::$app->user->identity;

        $team = \app\models\Team::findOne(['user_id' => $user->id]);
        if ($team) {
            return $this->redirect(['/site/index']);
        }

        return $this->render('index', [
            'teamName'   => (string) ($user->bankrupt_team_name ?? Yii::t('app', 'Your club')),
            'bankruptAt' => (int) ($user->bankrupt_at ?? 0),
        ]);
    }

    public function actionRestart(): Response
    {
        if (!Yii::$app->request->isPost) {
            return $this->redirect(['/bankruptcy/index']);
        }

        /** @var User $user */
        $user = Yii::$app->user->identity;

        $team = \app\models\Team::findOne(['user_id' => $user->id]);
        if ($team) {
            return $this->redirect(['/site/index']);
        }

        $newTeam = (new TeamAssigner())->assign((int) $user->id);

        $restartBudget = (int) (getenv('GM_RESTART_BUDGET') ?: 500_000);
        if ((int) $newTeam->budget < $restartBudget) {
            Yii::$app->db->createCommand()->update(
                '{{%team}}',
                ['budget' => $restartBudget],
                ['id' => $newTeam->id]
            )->execute();
        }

        Yii::$app->db->createCommand()->update(
            '{{%user}}',
            ['bankrupt_at' => null, 'bankrupt_team_name' => null],
            ['id' => $user->id]
        )->execute();

        Yii::$app->session->setFlash(
            'success',
            Yii::t('app', 'New team assigned: {name}. Good luck!', ['name' => $newTeam->name])
        );

        return $this->redirect(['/site/index']);
    }

    public function actionDelete(): Response
    {
        if (!Yii::$app->request->isPost) {
            return $this->redirect(['/bankruptcy/index']);
        }

        $confirm = (string) Yii::$app->request->post('confirm_delete', '');
        if ($confirm !== '1') {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Please confirm account deletion.'));
            return $this->redirect(['/bankruptcy/index']);
        }

        /** @var User $user */
        $user = Yii::$app->user->identity;

        Yii::$app->db->createCommand()->update(
            '{{%user}}',
            ['status' => User::STATUS_DELETED],
            ['id' => $user->id]
        )->execute();

        Yii::$app->user->logout();

        Yii::$app->session->setFlash('info', Yii::t('app', 'Account deleted. Goodbye.'));

        return $this->redirect(['/site/login']);
    }
}

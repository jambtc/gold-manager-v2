<?php

declare(strict_types=1);

namespace app\components;

use app\models\Team;
use app\models\User;
use Yii;
use yii\base\ActionFilter;

/**
 * Global filter: redirects any authenticated non-admin user without a team
 * to /bankruptcy/index, regardless of which controller/action they hit.
 */
class BankruptcyCheckFilter extends ActionFilter
{
    /** Routes that must always be accessible, even without a team. */
    private const BYPASS_ROUTES = [
        'bankruptcy/index',
        'bankruptcy/restart',
        'bankruptcy/delete',
        'site/login',
        'site/logout',
        'site/register',
        'site/forgot-password',
        'site/reset-password',
        'site/pending',
        'site/error',
        'admin/',
        'api/',
        'swagger/',
        'test-time/',
        'orchestrator/',
    ];

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        if (Yii::$app->user->isGuest) {
            return true;
        }

        /** @var User $user */
        $user = Yii::$app->user->identity;

        if ($user->isAdmin() || $user->status !== User::STATUS_ACTIVE) {
            return true;
        }

        $route = strtolower($action->controller->id . '/' . $action->id);
        $uniqueId = strtolower($action->uniqueId);

        foreach (self::BYPASS_ROUTES as $bypass) {
            if ($uniqueId === rtrim($bypass, '/') || str_starts_with($uniqueId, rtrim($bypass, '/'))) {
                return true;
            }
        }

        $team = Team::findOne(['user_id' => $user->id]);
        if ($team !== null) {
            return true;
        }

        Yii::$app->response->redirect(['/bankruptcy/index'])->send();
        return false;
    }
}

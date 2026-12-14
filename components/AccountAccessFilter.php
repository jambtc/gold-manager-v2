<?php

declare(strict_types=1);

namespace app\components;

use app\models\User;
use Yii;
use yii\base\ActionFilter;
use yii\web\ForbiddenHttpException;

/** Restrict incomplete accounts without replacing per-controller authorization. */
final class AccountAccessFilter extends ActionFilter
{
    private const RECOVERY_ROUTES = [
        'site/login', 'site/logout', 'site/register', 'site/pending',
        'site/forgot-password', 'site/reset-password', 'site/error', 'site/captcha',
        'site/about', 'site/privacy', 'site/contact', 'site/manual', 'site/stats',
        'api/v1/user/status', 'api/user-status',
        'user/profile', 'user/request-deletion', 'user/cancel-deletion',
        'user/public-profile', 'team/profile', 'share/result',
    ];

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $identity = Yii::$app->user->identity;
        if ($identity === null) {
            return true;
        }
        if ($identity instanceof User && $identity->canAuthenticate()) {
            if ($identity->status === User::STATUS_ACTIVE) {
                return true;
            }
            if (in_array($action->uniqueId, self::RECOVERY_ROUTES, true)) {
                return true;
            }
            if ($action->uniqueId === 'site/index') {
                Yii::$app->response->redirect(['/site/pending']);
                return false;
            }
        }

        throw new ForbiddenHttpException(Yii::t('app', 'Account setup is not complete.'));
    }
}

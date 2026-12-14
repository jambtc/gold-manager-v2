<?php

declare(strict_types=1);

namespace app\controllers;

use app\models\Fixture;
use app\models\User;
use Yii;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\Response;

/** Read-only session authorization for the internal Go stream handshake. */
final class StreamController extends Controller
{
    public function behaviors(): array
    {
        return [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => ['authorize' => ['GET'], 'authorize-notifications' => ['GET']],
            ],
        ];
    }

    public function actionAuthorize(): Response
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_RAW;
        $response->data = '';
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Vary', 'Cookie');
        $identity = Yii::$app->user->identity;
        if ($identity === null) {
            $response->statusCode = 401;
        } elseif (
            !$identity instanceof User || $identity->status !== User::STATUS_ACTIVE
            || !in_array($identity->role, [User::ROLE_MANAGER, User::ROLE_ADMIN], true)
        ) {
            $response->statusCode = 403;
        } else {
            $id = Yii::$app->request->get('fixtureId');
            if (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,9}\z/D', $id) || (int) $id > 2147483647) {
                $response->statusCode = 400;
            } else {
                // Spectating is intentionally cross-team; commands have separate guards.
                $response->statusCode = Fixture::find()->where(['id' => (int) $id])->exists() ? 204 : 404;
            }
        }
        // Never hold a PHP session lock for the lifetime of an SSE connection.
        Yii::$app->session->close();
        return $response;
    }

    /**
     * SIP-0291: the notification channel is always the connecting user's
     * own, never a client-declared id — PHP resolves and returns it itself.
     */
    public function actionAuthorizeNotifications(): Response
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_RAW;
        $response->data = '';
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Vary', 'Cookie');
        $identity = Yii::$app->user->identity;
        if ($identity === null) {
            $response->statusCode = 401;
        } elseif (
            !$identity instanceof User || $identity->status !== User::STATUS_ACTIVE
            || !in_array($identity->role, [User::ROLE_MANAGER, User::ROLE_ADMIN], true)
        ) {
            $response->statusCode = 403;
        } else {
            $response->statusCode = 204;
            $response->headers->set('X-Gm-User-Id', (string) $identity->id);
        }
        // Never hold a PHP session lock for the lifetime of an SSE connection.
        Yii::$app->session->close();
        return $response;
    }
}

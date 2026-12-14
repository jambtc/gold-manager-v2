<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\MatchShareService;
use app\models\Fixture;
use Yii;
use yii\web\Controller;
use yii\web\NotFoundHttpException;

/**
 * SIP-0223 — Public, guest-accessible match-result pages for social sharing.
 *
 * No access filter: these pages are meant to be opened by anyone (and by social crawlers
 * for the Open Graph preview). Safety comes from the HMAC signature in the URL and from the
 * page exposing only the scoreline — never any private manager data.
 */
class ShareController extends Controller
{
    public $layout = 'share';
    public $enableCsrfValidation = false;

    public function actionResult(int $id, string $s = ''): string
    {
        $fixture = Fixture::findOne($id);
        if (
            $fixture === null
            || !MatchShareService::verify($id, $s)
            || !MatchShareService::isShareable($fixture)
        ) {
            throw new NotFoundHttpException(Yii::t('app', 'Result not available.'));
        }

        return $this->render('result', [
            'fixture' => $fixture,
            'data'    => MatchShareService::publicData($fixture),
        ]);
    }
}

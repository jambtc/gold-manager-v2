<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\FixtureViewHelper;
use app\components\FormationStrengthHelper;
use app\models\MatchEvent;
use app\models\MatchState;
use Yii;
use yii\filters\AccessControl;
use yii\web\Controller;
use yii\web\Response;

/**
 * Guest-facing, read-only spectator endpoints.
 * Always resolves the fixture server-side via the Serie A leader lookup —
 * never accepts a fixture id from the request, keeping the surface minimal.
 */
class PublicController extends Controller
{
    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'allow' => true,
                        'actions' => ['replay'],
                        'roles' => ['?', '@'],
                    ],
                ],
            ],
        ];
    }

    public function actionReplay(): string|Response
    {
        $fixture = FixtureViewHelper::getSerieALeaderLastFinishedFixture()['fixture'];
        if (!$fixture) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Replay unavailable: the league leader has no finished matches yet.'));

            return $this->redirect(['/site/index']);
        }

        FixtureViewHelper::ensureUiColors($fixture);

        $existingEvents = MatchEvent::find()
            ->where(['fixture_id' => $fixture->id])
            ->orderBy(['minute' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        $state = MatchState::findOne(['fixture_id' => $fixture->id]);
        if ($state) {
            $state->phase = strtolower($state->phase); // Go worker may write uppercase
        }

        return $this->render('replay', [
            'fixture'        => $fixture,
            'existingEvents' => $existingEvents,
            'state'          => $state,
            'homeStrength'   => FormationStrengthHelper::forFixtureSideLive($fixture, $state, 'home'),
            'awayStrength'   => FormationStrengthHelper::forFixtureSideLive($fixture, $state, 'away'),
            'homeSlots'      => FixtureViewHelper::loadFormationSlots((int)$fixture->home_team_id, $state?->home_formation_id, (int)$fixture->id, 'home'),
            'awaySlots'      => FixtureViewHelper::loadFormationSlots((int)$fixture->away_team_id, $state?->away_formation_id, (int)$fixture->id, 'away'),
        ]);
    }
}

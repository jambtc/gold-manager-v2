<?php

declare(strict_types=1);

namespace app\jobs;

use yii\base\BaseObject;
use yii\queue\JobInterface;
use Yii;

final class RunYouthFixturesJob extends BaseObject implements JobInterface
{
    public function execute($queue): void
    {
        try {
            Yii::$app->db->createCommand('SELECT 1')->execute();
        } catch (\Exception $e) {
            Yii::$app->db->close();
            Yii::$app->db->open();
        }

        Yii::info('RunYouthFixturesJob: start', 'queue');

        $controller = new \app\commands\GameController('game', Yii::$app);
        $code = $controller->actionRunYouthFixtures();

        Yii::info('RunYouthFixturesJob: done exit_code=' . $code, 'queue');
    }
}

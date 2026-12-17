<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

use app\commands\EconomyController;
use Yii;

final class SponsorMarketRefreshTest extends \Codeception\Test\Unit
{
    public function testEmptyLeagueReportsZeroOffers(): void
    {
        $db = Yii::$app->db;
        $db->createCommand('CREATE TEMPORARY TABLE {{%team}} (id INT PRIMARY KEY)')->execute();
        try {
            $db->createCommand(
                'CREATE TEMPORARY TABLE {{%team_sponsor}} (id INT PRIMARY KEY, status VARCHAR(20), ends_at INT)'
            )->execute();
            $controller = new EconomyController('economy', Yii::$app);
            $method = new \ReflectionMethod($controller, 'refreshSponsorMarketForSeason');
            $result = $method->invoke($controller, 1);
            $this->assertSame(0, $result['teams']);
            $this->assertSame(0, $result['offersCreated']);
        } finally {
            $db->createCommand('DROP TEMPORARY TABLE IF EXISTS {{%team_sponsor}}, {{%team}}')->execute();
        }
    }
}

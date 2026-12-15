<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\components\MatchShareService;
use app\controllers\ShareController;
use app\models\Fixture;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * SIP-0223: the public result page renders only for a valid signature on a shareable match,
 * exposes the Open Graph preview, and 404s on anything else.
 */
final class ShareControllerTest extends \Codeception\Test\Unit
{
    private const HOME_ID = 99841;
    private const AWAY_ID = 99842;
    private const LEAGUE_COMP = 99841;
    private const FIN_FIXTURE = 99841;
    private const SCHED_FIXTURE = 99842;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        foreach ([[self::HOME_ID, 'Torrente FC'], [self::AWAY_ID, 'Diamante']] as [$id, $name]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id, 'user_id' => null, 'is_cpu' => 1, 'name' => $name,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::LEAGUE_COMP, 'name' => 'Serie Test', 'season' => 1, 'type' => 'league',
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        foreach ([[self::FIN_FIXTURE, Fixture::STATUS_FINISHED, 2, 3], [self::SCHED_FIXTURE, Fixture::STATUS_SCHEDULED, null, null]] as [$id, $st, $hs, $as]) {
            $db->createCommand()->insert('{{%fixture}}', [
                'id' => $id, 'competition_id' => self::LEAGUE_COMP,
                'home_team_id' => self::HOME_ID, 'away_team_id' => self::AWAY_ID,
                'season' => 1, 'match_date' => $now, 'status' => $st, 'home_score' => $hs, 'away_score' => $as,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%fixture}}', ['id' => [self::FIN_FIXTURE, self::SCHED_FIXTURE]])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::LEAGUE_COMP])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::HOME_ID, self::AWAY_ID]])->execute();
    }

    private function controller(): ShareController
    {
        return new ShareController('share', Yii::$app);
    }

    public function testValidSignatureRendersResultWithOpenGraph(): void
    {
        $sig = MatchShareService::sign(self::FIN_FIXTURE);
        $html = $this->controller()->actionResult(self::FIN_FIXTURE, $sig);

        verify(strpos($html, 'Torrente FC'))->notEquals(false);
        verify(strpos($html, 'Diamante'))->notEquals(false);
        verify(strpos($html, 'og:title'))->notEquals(false);
        verify(strpos($html, 'og:image'))->notEquals(false);
        verify(strpos($html, 'summary_large_image'))->notEquals(false);
    }

    public function testWrongSignatureIs404(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->controller()->actionResult(self::FIN_FIXTURE, 'deadbeefdeadbeef');
    }

    public function testScheduledMatchIs404EvenWithValidSignature(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->controller()->actionResult(self::SCHED_FIXTURE, MatchShareService::sign(self::SCHED_FIXTURE));
    }

    public function testUnknownFixtureIs404(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->controller()->actionResult(99999001, MatchShareService::sign(99999001));
    }
}

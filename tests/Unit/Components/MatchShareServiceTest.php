<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchShareService;
use app\models\Fixture;
use Yii;

/**
 * SIP-0223: signed public share URLs for finished match results.
 */
final class MatchShareServiceTest extends \Codeception\Test\Unit
{
    private const HOME_ID = 99851;
    private const AWAY_ID = 99852;
    private const LEAGUE_COMP = 99851;
    private const YOUTH_COMP = 99852;
    private const FIN_FIXTURE = 99851;   // finished league
    private const SCHED_FIXTURE = 99852; // scheduled league
    private const YOUTH_FIXTURE = 99853; // finished youth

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
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::YOUTH_COMP, 'name' => 'Youth Test', 'season' => 1, 'type' => 'youth',
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $mk = function (int $id, int $comp, int $status, ?int $hs, ?int $as) use ($db, $now) {
            $db->createCommand()->insert('{{%fixture}}', [
                'id' => $id, 'competition_id' => $comp,
                'home_team_id' => self::HOME_ID, 'away_team_id' => self::AWAY_ID,
                'season' => 1, 'match_date' => $now, 'status' => $status, 'home_score' => $hs, 'away_score' => $as,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        };
        $mk(self::FIN_FIXTURE, self::LEAGUE_COMP, Fixture::STATUS_FINISHED, 2, 3);
        $mk(self::SCHED_FIXTURE, self::LEAGUE_COMP, Fixture::STATUS_SCHEDULED, null, null);
        $mk(self::YOUTH_FIXTURE, self::YOUTH_COMP, Fixture::STATUS_FINISHED, 1, 0);
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%fixture}}', ['id' => [self::FIN_FIXTURE, self::SCHED_FIXTURE, self::YOUTH_FIXTURE]])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => [self::LEAGUE_COMP, self::YOUTH_COMP]])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::HOME_ID, self::AWAY_ID]])->execute();
    }

    public function testSignatureVerifiesAndRejectsTampering(): void
    {
        $sig = MatchShareService::sign(self::FIN_FIXTURE);
        verify(strlen($sig))->equals(16);
        verify(MatchShareService::verify(self::FIN_FIXTURE, $sig))->true();
        verify(MatchShareService::verify(self::FIN_FIXTURE, $sig . 'x'))->false();
        verify(MatchShareService::verify(self::FIN_FIXTURE, ''))->false();
        // A signature for one fixture must not validate another.
        verify(MatchShareService::verify(self::SCHED_FIXTURE, $sig))->false();
    }

    public function testShareableOnlyForFinishedNonYouthWithScore(): void
    {
        verify(MatchShareService::isShareable(Fixture::findOne(self::FIN_FIXTURE)))->true();
        verify(MatchShareService::isShareable(Fixture::findOne(self::SCHED_FIXTURE)))->false();
        verify(MatchShareService::isShareable(Fixture::findOne(self::YOUTH_FIXTURE)))->false();
    }

    public function testPublicDataAndOgTitleReflectTheResult(): void
    {
        $fixture = Fixture::findOne(self::FIN_FIXTURE);
        $d = MatchShareService::publicData($fixture);
        verify($d['homeName'])->equals('Torrente FC');
        verify($d['awayName'])->equals('Diamante');
        verify((int) $d['homeScore'])->equals(2);
        verify((int) $d['awayScore'])->equals(3);
        verify($d['competition'])->equals('Serie Test');

        $title = MatchShareService::ogTitle($fixture);
        verify(str_contains($title, 'Torrente FC 2–3 Diamante'))->true();
        verify(str_contains($title, 'Gold Manager'))->true();
    }

    public function testShareUrlCarriesTheSignatureAndFixtureId(): void
    {
        $url = MatchShareService::shareUrl(Fixture::findOne(self::FIN_FIXTURE));
        verify(str_contains($url, 's=' . MatchShareService::sign(self::FIN_FIXTURE)))->true();
        verify(str_contains($url, 'id=' . self::FIN_FIXTURE))->true();
        verify(str_contains($url, 'utm_source=share'))->true();
    }
}

<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\StandingsHelper;
use app\models\Standing;
use Yii;

/**
 * SIP-0217 Fase C (§10) — StandingsHelper::rankOf uses the (points, gd, goals_for) DESC order
 * with standard competition-rank tie handling: teams EXACTLY tied on all three share the same
 * position (unlike rankedWithForm()'s sequential numbering).
 */
final class StandingsRankOfTest extends \Codeception\Test\Unit
{
    private const COMP = 990501;
    private const A = 990511;
    private const B = 990512;
    private const C = 990513;
    private const D = 990514;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP, 'name' => '_rank_league', 'season' => 1,
            'type' => 'league', 'tier' => 1, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        foreach ([self::A, self::B, self::C, self::D] as $team) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $team, 'name' => '_rank_t' . $team, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        // A and B are an EXACT tie (10 pts, gd +5, 8 GF); C is just below; D lower.
        $rows = [
            [self::A, 10, 8, 3],
            [self::B, 10, 8, 3],
            [self::C, 10, 6, 2],
            [self::D, 7, 5, 5],
        ];
        foreach ($rows as [$team, $pts, $gf, $ga]) {
            $db->createCommand()->insert('{{%standing}}', [
                'competition_id' => self::COMP, 'team_id' => $team,
                'points' => $pts, 'goals_for' => $gf, 'goals_against' => $ga,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testExactTieSharesPositionAndOrderHolds(): void
    {
        // A and B are exactly tied → both rank 1; C is 3rd (two teams strictly above), D 4th.
        $this->assertSame(1, StandingsHelper::rankOf(self::COMP, self::A));
        $this->assertSame(1, StandingsHelper::rankOf(self::COMP, self::B));
        $this->assertSame(3, StandingsHelper::rankOf(self::COMP, self::C));
        $this->assertSame(4, StandingsHelper::rankOf(self::COMP, self::D));
    }

    public function testRankOfStandingMatchesRankOf(): void
    {
        $standingC = Standing::findOne(['competition_id' => self::COMP, 'team_id' => self::C]);
        $this->assertSame(3, StandingsHelper::rankOfStanding($standingC));
    }

    public function testUnknownTeamReturnsZero(): void
    {
        $this->assertSame(0, StandingsHelper::rankOf(self::COMP, 88888888));
    }

    public function testDashboardAndStandingUseCanonicalOrder(): void
    {
        $site = (string) file_get_contents(dirname(__DIR__, 3) . '/controllers/SiteController.php');
        $standing = (string) file_get_contents(dirname(__DIR__, 3) . '/controllers/StandingController.php');

        $this->assertStringContainsString('orderBy(StandingsHelper::orderExpression())', $site);
        $this->assertSame(2, substr_count($standing, 'orderBy(StandingsHelper::orderExpression())'));
        $this->assertSame(
            'points DESC, (goals_for - goals_against) DESC, goals_for DESC, team_id ASC',
            StandingsHelper::orderExpression()->expression
        );
    }

    /** Issue #75: before any played match no page may show a position. */
    public function testTablePositionIsNullBeforeTheFirstPlayedMatch(): void
    {
        $this->assertFalse(StandingsHelper::competitionStarted(self::COMP));
        foreach ([self::A, self::B, self::C, self::D] as $team) {
            $standing = Standing::findOne(['competition_id' => self::COMP, 'team_id' => $team]);
            $this->assertNull(StandingsHelper::tablePosition($standing));
        }
        $this->assertFalse(StandingsHelper::rowsStarted(Standing::findAll(['competition_id' => self::COMP])));
    }

    /** Issue #75: the profile position is the table row number, tie included. */
    public function testTablePositionMatchesTheStandingsTableRow(): void
    {
        Yii::$app->db->createCommand()->update('{{%standing}}', ['played' => 4], ['competition_id' => self::COMP])->execute();

        $this->assertTrue(StandingsHelper::competitionStarted(self::COMP));
        $this->assertTrue(StandingsHelper::rowsStarted(Standing::findAll(['competition_id' => self::COMP])));
        $table = [];
        foreach (StandingsHelper::rankedWithForm(self::COMP) as $row) {
            $table[$row['team_id']] = $row['position'];
        }
        // A and B are an exact tie: the lower team_id comes first, everywhere.
        $this->assertSame([self::A => 1, self::B => 2, self::C => 3, self::D => 4], $table);
        foreach ($table as $team => $position) {
            $standing = Standing::findOne(['competition_id' => self::COMP, 'team_id' => $team]);
            $this->assertSame($position, StandingsHelper::tablePosition($standing));
        }
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => self::COMP])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::A, self::B, self::C, self::D]])->execute();
    }
}

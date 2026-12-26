<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\BoardMandateService;
use app\models\BoardMandate;
use app\models\Competition;
use Yii;

/**
 * Issue #80: an active mandate assigned for the league a team has just left is re-targeted
 * to the league it plays now, silently, and assignForTeam() does the same for an existing one.
 */
final class BoardMandateRealignTest extends \Codeception\Test\Unit
{
    private const COMP_B = 990801;
    private const COMP_C = 990802;
    private const TEAM   = 990801;
    private const SEASON = 9;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        foreach ([[self::COMP_B, Competition::TIER_B], [self::COMP_C, Competition::TIER_C]] as [$id, $tier]) {
            $db->createCommand()->insert('{{%competition}}', [
                'id' => $id, 'name' => '_mandate_' . $id, 'season' => self::SEASON,
                'type' => 'league', 'tier' => $tier, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%board_mandate}}', [
            'team_id' => self::TEAM, 'competition_id' => self::COMP_B, 'season' => self::SEASON,
            'objective' => BoardMandate::OBJ_TOP5, 'budget_bonus' => 100000, 'penalty_pct' => 8,
            'status' => BoardMandate::STATUS_ACTIVE, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testRelegatedTeamGetsTheObjectiveOfItsNewLeague(): void
    {
        $mandate = $this->mandate();
        $newsBefore = $this->newsCount();

        $this->assertTrue(BoardMandateService::realignToLeague($mandate, self::COMP_C));

        $fresh = $this->mandate();
        $this->assertSame(self::COMP_C, (int) $fresh->competition_id);
        $this->assertSame(BoardMandate::OBJ_AVOID_RELEGATION, $fresh->objective);
        $this->assertSame(50000, (int) $fresh->budget_bonus);
        $this->assertSame(5, (int) $fresh->penalty_pct);
        $this->assertSame(BoardMandate::STATUS_ACTIVE, $fresh->status);
        $this->assertSame($newsBefore, $this->newsCount(), 'the repair must not send news');
    }

    public function testMandateAlreadyOnTheCurrentLeagueIsLeftAlone(): void
    {
        $this->assertFalse(BoardMandateService::realignToLeague($this->mandate(), self::COMP_B));
        $this->assertSame(BoardMandate::OBJ_TOP5, $this->mandate()->objective);
    }

    public function testClosedMandateIsNeverRewritten(): void
    {
        $mandate = $this->mandate();
        $mandate->status = BoardMandate::STATUS_FAILED;
        $mandate->save(false, ['status']);

        $this->assertFalse(BoardMandateService::realignToLeague($mandate, self::COMP_C));
        $this->assertSame(self::COMP_B, (int) $this->mandate()->competition_id);
    }

    public function testAssignForTeamRetargetsAnExistingMandateOfAnotherLeague(): void
    {
        $returned = BoardMandateService::assignForTeam(self::TEAM, self::COMP_C, self::SEASON);

        $this->assertNotNull($returned);
        $this->assertSame(self::COMP_C, (int) $this->mandate()->competition_id);
        $this->assertSame(1, (int) BoardMandate::find()->where(['team_id' => self::TEAM, 'season' => self::SEASON])->count());
    }

    private function mandate(): BoardMandate
    {
        $mandate = BoardMandate::findOne(['team_id' => self::TEAM, 'season' => self::SEASON]);
        $this->assertNotNull($mandate);

        return $mandate;
    }

    private function newsCount(): int
    {
        return (int) Yii::$app->db->createCommand('SELECT COUNT(*) FROM {{%news_item}}')->queryScalar();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%board_mandate}}', ['team_id' => self::TEAM])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => [self::COMP_B, self::COMP_C]])->execute();
    }
}

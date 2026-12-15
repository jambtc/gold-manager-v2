<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\ScoutingService;
use app\components\ScoutingAiService;
use app\models\ScoutingNeed;
use app\models\ScoutingRecommendation;
use Yii;

final class ScoutingMarketReworkTest extends \Codeception\Test\Unit
{
    private const USER_ID = 994401;
    private const OWN_TEAM_ID = 994401;
    private const OTHER_TEAM_ID = 994402;
    private const OWN_PLAYER_ID = 994401;
    private const DF_PLAYER_ID = 994402;
    private const FW_PLAYER_ID = 994403;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID,
            'username' => '_scouting_market_user_',
            'password_hash' => 'x',
            'auth_key' => 'scout-market',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $db->createCommand()->batchInsert(
            '{{%team}}',
            ['id', 'user_id', 'is_cpu', 'name', 'created_at', 'updated_at'],
            [
                [self::OWN_TEAM_ID, self::USER_ID, 0, '_scouting_own_', $now, $now],
                [self::OTHER_TEAM_ID, null, 1, '_scouting_other_', $now, $now],
            ]
        )->execute();

        $this->insertPlayer(self::OWN_PLAYER_ID, self::OWN_TEAM_ID, 'DF', 90, '_own_high_');
        $this->insertPlayer(self::DF_PLAYER_ID, self::OTHER_TEAM_ID, 'DF', 65, '_other_df_');
        $this->insertPlayer(self::FW_PLAYER_ID, self::OTHER_TEAM_ID, 'FW', 45, '_other_fw_');
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testRoleAndOvrFilterExcludeOwnRoster(): void
    {
        $ids = ScoutingService::prospectQuery(self::OWN_TEAM_ID, 'DF', 60)
            ->select('p.id')
            ->column();

        $this->assertSame([self::DF_PLAYER_ID], array_map('intval', $ids));
    }

    public function testSearchNeedPersistsRoleAndMinimumOverall(): void
    {
        ScoutingService::saveSearchNeed(self::OWN_TEAM_ID, 'WG', 63);

        $this->assertSame(['WG'], ScoutingService::getNeedPositions(self::OWN_TEAM_ID));
        $this->assertSame(63, ScoutingService::getMinimumOverall(self::OWN_TEAM_ID));
    }

    public function testExpiredSuggestionIsDeleted(): void
    {
        $row = new ScoutingRecommendation();
        $row->team_id = self::OWN_TEAM_ID;
        $row->player_id = self::DF_PLAYER_ID;
        $row->source_type = ScoutingRecommendation::SOURCE_CLUB;
        $row->source_ref_id = self::OTHER_TEAM_ID;
        $row->score = 70;
        $row->confidence = 70;
        $row->reason_text = 'test';
        $row->expires_at = time() - 1;
        $row->status = ScoutingRecommendation::STATUS_ACTIVE;
        $row->save(false);

        $this->assertSame(1, ScoutingService::archiveExpiredProspectSuggestions(self::OWN_TEAM_ID));
        $this->assertNull(ScoutingRecommendation::findOne((int) $row->id));
    }

    public function testAiCandidateCountDependsOnScoutTier(): void
    {
        $this->assertSame(0, ScoutingService::aiCandidateLimitForTier(0));
        $this->assertSame(1, ScoutingService::aiCandidateLimitForTier(1));
        $this->assertSame(2, ScoutingService::aiCandidateLimitForTier(2));
        $this->assertSame(3, ScoutingService::aiCandidateLimitForTier(3));
        $this->assertSame(5, ScoutingService::aiCandidateLimitForTier(4));
    }

    public function testAiFallbackRespectsRequestedTierCount(): void
    {
        $previous = getenv('GM_SCOUTING_AI_ENABLED');
        putenv('GM_SCOUTING_AI_ENABLED=0');
        try {
            $candidates = [];
            for ($id = 1; $id <= 6; $id++) {
                $candidates[] = ['player_id' => $id, 'score' => 80 - $id, 'potential_gap' => 10, 'readiness' => 70, 'age' => 20];
            }
            $result = ScoutingAiService::rankProspects(['desired_candidates' => 3], $candidates);
            $this->assertCount(3, $result['ranked']);
        } finally {
            putenv($previous === false ? 'GM_SCOUTING_AI_ENABLED' : 'GM_SCOUTING_AI_ENABLED=' . $previous);
        }
    }

    private function insertPlayer(int $id, int $teamId, string $position, int $skill, string $name): void
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%player}}', [
            'id' => $id,
            'team_id' => $teamId,
            'name' => $name,
            'number' => null,
            'position' => $position,
            'foot' => 'LR',
            'age' => 24,
            'skill_po' => $skill,
            'skill_df' => $skill,
            'skill_cn' => $skill,
            'skill_pa' => $skill,
            'skill_rg' => $skill,
            'skill_cr' => $skill,
            'skill_tc' => $skill,
            'skill_tr' => $skill,
            'general_skill' => $skill,
            'is_youth' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%scouting_recommendation}}', ['team_id' => self::OWN_TEAM_ID])->execute();
        $db->createCommand()->delete('{{%scouting_need}}', ['team_id' => self::OWN_TEAM_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => [self::OWN_PLAYER_ID, self::DF_PLAYER_ID, self::FW_PLAYER_ID]])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::OWN_TEAM_ID, self::OTHER_TEAM_ID]])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }
}

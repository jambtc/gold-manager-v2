<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\YouthAcademyService;
use app\controllers\AcademyController;
use app\models\AcademyScoutRequest;
use app\models\User;
use Yii;

final class YouthScoutingReworkTest extends \Codeception\Test\Unit
{
    private const USER_ID = 994501;
    private const TEAM_ID = 994501;
    private const REQUEST_ID = 994501;
    private const EXPIRED_REQUEST_ID = 994502;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID,
            'username' => '_youth_scouting_user_',
            'role' => 'manager',
            'status' => 'active',
            'language' => 'en-US',
            'password_hash' => 'x',
            'auth_key' => 'youth-scouting',
            'telegram_enabled' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID,
            'user_id' => self::USER_ID,
            'name' => '_youth_scouting_team_',
            'academy_budget' => 100000,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        Yii::$app->db->createCommand()->insert('{{%staff}}', [
            'team_id' => self::TEAM_ID,
            'name' => '_youth_scout_',
            'role' => 'scout',
            'efficiency' => 85,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        Yii::$app->request->setQueryParams([]);
        $this->cleanup();
    }

    public function testGeneratedPoolHasEnoughCandidatesAndCanonicalOverall(): void
    {
        $candidates = YouthAcademyService::buildRecruitmentCandidates(self::TEAM_ID, 25000, 'WG');

        $this->assertCount(YouthAcademyService::RECRUITMENT_POOL_SIZE, $candidates);
        foreach ($candidates as $candidate) {
            $this->assertSame('WG', $candidate['position']);
            $this->assertGreaterThan(0, (int) $candidate['natural_overall']);
        }
    }

    public function testFiltersRoleOverallAndPotentialKeepingOriginalIndex(): void
    {
        $candidates = [
            0 => ['position' => 'DF', 'natural_overall' => 61, 'potential' => 80],
            1 => ['position' => 'DF', 'natural_overall' => 55, 'potential' => 85],
            2 => ['position' => 'WG', 'natural_overall' => 70, 'potential' => 90],
            3 => ['position' => 'DF', 'natural_overall' => 70, 'potential' => 90, 'dismissed' => true],
        ];

        $filtered = YouthAcademyService::filterRecruitmentCandidates($candidates, 'DF', 60, 75);

        $this->assertSame([0], array_keys($filtered));
    }

    public function testExpiredPoolsAreDeletedWithoutArchive(): void
    {
        $this->insertRequest(self::EXPIRED_REQUEST_ID, time() - 1, []);

        $this->assertSame(1, AcademyScoutRequest::deleteExpired());
        $this->assertNull(AcademyScoutRequest::findOne(self::EXPIRED_REQUEST_ID));
    }

    public function testTierFourAiSelectsFiveGeneratedCandidates(): void
    {
        $previous = getenv('GM_SCOUTING_AI_ENABLED');
        putenv('GM_SCOUTING_AI_ENABLED=0');
        try {
            $candidates = YouthAcademyService::buildRecruitmentCandidates(self::TEAM_ID, 50000);
            $this->insertRequest(self::REQUEST_ID, time() + 86400, $candidates);

            $selected = YouthAcademyService::rankRecruitmentCandidatesForTeam(self::TEAM_ID);
            $this->assertSame(5, $selected);

            $request = AcademyScoutRequest::findOne(self::REQUEST_ID);
            $ranked = array_filter(
                json_decode((string) $request?->candidates_json, true) ?: [],
                static fn(array $candidate): bool => (int) ($candidate['ai_rank'] ?? 0) > 0
            );
            $this->assertCount(5, $ranked);
        } finally {
            putenv($previous === false ? 'GM_SCOUTING_AI_ENABLED' : 'GM_SCOUTING_AI_ENABLED=' . $previous);
        }
    }

    public function testScoutingPageRendersFilteredCandidateList(): void
    {
        $candidates = YouthAcademyService::buildRecruitmentCandidates(self::TEAM_ID, 25000, 'WG');
        $this->insertRequest(self::REQUEST_ID, time() + 86400, $candidates);
        $user = User::findIdentity(self::USER_ID);
        $this->assertNotNull($user);
        Yii::$app->user->login($user);
        Yii::$app->request->setQueryParams(['position' => 'WG', 'min_ovr' => 1, 'min_potential' => 1]);

        $controller = new AcademyController('academy', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;
        $html = $controller->actionScouting();

        $this->assertStringContainsString('academy-candidate-table', $html);
        $this->assertStringContainsString('name="min_ovr"', $html);
        $this->assertStringContainsString((string) $candidates[0]['name'], $html);
    }

    /** @param array<int,array<string,mixed>> $candidates */
    private function insertRequest(int $id, int $expiresAt, array $candidates): void
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%academy_scout_request}}', [
            'id' => $id,
            'team_id' => self::TEAM_ID,
            'user_id' => self::USER_ID,
            'status' => AcademyScoutRequest::STATUS_READY,
            'budget_spent' => 50000,
            'ready_at' => $now - 60,
            'expires_at' => $expiresAt,
            'completed_at' => $now - 60,
            'candidates_json' => json_encode($candidates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => $now - 120,
            'updated_at' => $now - 60,
        ])->execute();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%notification_delivery}}', ['user_id' => self::USER_ID])->execute();
        $db->createCommand()->delete('{{%news_item}}', ['user_id' => self::USER_ID])->execute();
        $db->createCommand()->delete('{{%academy_scout_request}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%staff}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }
}

<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\YouthAcademyService;
use app\models\AcademyScoutRequest;
use Yii;

/**
 * SIP-0235 — overdue PENDING scout requests are matured by the reconciliation even when their
 * delayed job was lost; requests not yet due, or already resolved, are left untouched.
 */
final class ScoutRequestSelfHealTest extends \Codeception\Test\Unit
{
    private const TEAM = 990901;
    private const USER = 990990;
    private const R_OVERDUE = 990911;
    private const R_FUTURE = 990912;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER, 'username' => '_scout_u', 'role' => 'manager', 'status' => 'active',
            'password_hash' => 'x', 'auth_key' => 'scoutk', 'access_token' => 'scout-tok',
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM, 'name' => '_scout', 'user_id' => self::USER, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        // Overdue: ready_at in the past, still pending (job never ran).
        $db->createCommand()->insert('{{%academy_scout_request}}', [
            'id' => self::R_OVERDUE, 'team_id' => self::TEAM, 'user_id' => self::USER,
            'status' => AcademyScoutRequest::STATUS_PENDING, 'budget_spent' => 50000,
            'ready_at' => $now - 3600, 'candidates_json' => '{"requested_position":""}',
            'created_at' => $now - 7200, 'updated_at' => $now - 7200,
        ])->execute();

        // Not due yet: ready_at in the future.
        $db->createCommand()->insert('{{%academy_scout_request}}', [
            'id' => self::R_FUTURE, 'team_id' => self::TEAM, 'user_id' => self::USER,
            'status' => AcademyScoutRequest::STATUS_PENDING, 'budget_spent' => 50000,
            'ready_at' => $now + 86400, 'candidates_json' => '{"requested_position":""}',
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testOverdueMaturedFutureLeftAlone(): void
    {
        $matured = YouthAcademyService::reconcileOverdueScoutRequests(self::TEAM);
        $this->assertSame(1, $matured);

        $overdue = AcademyScoutRequest::findOne(self::R_OVERDUE);
        $this->assertSame(AcademyScoutRequest::STATUS_READY, (string) $overdue->status);
        $candidates = json_decode((string) $overdue->candidates_json, true);
        $this->assertIsArray($candidates);
        $this->assertNotEmpty($candidates, 'candidates were built on maturation');
        $this->assertGreaterThan(0, (int) $overdue->completed_at);

        // The not-yet-due request stays pending.
        $future = AcademyScoutRequest::findOne(self::R_FUTURE);
        $this->assertSame(AcademyScoutRequest::STATUS_PENDING, (string) $future->status);
    }

    public function testIdempotent(): void
    {
        YouthAcademyService::reconcileOverdueScoutRequests(self::TEAM);
        $this->assertSame(0, YouthAcademyService::reconcileOverdueScoutRequests(self::TEAM));
    }

    public function testFulfillIgnoresNonPending(): void
    {
        $r = AcademyScoutRequest::findOne(self::R_OVERDUE);
        $r->status = AcademyScoutRequest::STATUS_READY;
        $r->save(false, ['status']);
        $this->assertFalse(YouthAcademyService::fulfillScoutRequest($r));
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%academy_scout_request}}', ['id' => [self::R_OVERDUE, self::R_FUTURE]])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER])->execute();
    }
}

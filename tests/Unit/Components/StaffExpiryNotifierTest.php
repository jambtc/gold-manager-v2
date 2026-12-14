<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\StaffExpiryNotifier;
use app\models\Staff;
use app\models\User;
use Yii;

/**
 * SIP-0252: la notifica di scadenza staff parte una volta a stagione per squadra e non si ripete.
 */
final class StaffExpiryNotifierTest extends \Codeception\Test\Unit
{
    private const USER_ID = 995061;
    private const TEAM_ID = 995061;
    private const COMP_ID = 995061;
    private const STAFF_EXPIRING = 9950611;
    private const STAFF_SAFE = 9950612;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID, 'username' => '_staff_notify_', 'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE, 'password_hash' => 'x', 'auth_key' => 'staff-notify',
            'telegram_enabled' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => self::USER_ID, 'name' => '_staff_notify_team_',
            'budget' => 1_000_000, 'is_cpu' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID, 'name' => '_staff_notify_league_', 'type' => 'league',
            'season' => 2, 'country_code' => 'IT', 'tier' => 1, 'group_number' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        // Uno in scadenza (contract_ends=2 = stagione corrente), uno al sicuro (contract_ends=4).
        foreach ([
            [self::STAFF_EXPIRING, Staff::ROLE_HEAD_COACH, 2],
            [self::STAFF_SAFE, Staff::ROLE_DOCTOR, 4],
        ] as [$id, $role, $ends]) {
            $db->createCommand()->insert('{{%staff}}', [
                'id' => $id, 'team_id' => self::TEAM_ID, 'name' => 'S' . $id, 'role' => $role,
                'ability' => 70, 'experience' => 30, 'age' => 45, 'motivation' => 60,
                'contract_start' => 1, 'contract_ends' => $ends, 'salary' => 40_000,
                'termination_fee' => 0, 'efficiency' => 60, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testNotifiesOncePerSeason(): void
    {
        $notified = StaffExpiryNotifier::run();
        $this->assertSame(1, $notified, 'Una squadra notificata.');

        $this->assertSame(1, $this->staffNewsCount(), 'Una notizia staff creata.');
        $this->assertSame(2, (int) Staff::findOne(self::STAFF_EXPIRING)->expiry_notified_season);
        $this->assertNull(Staff::findOne(self::STAFF_SAFE)->expiry_notified_season, 'Il non-scadente non viene toccato.');

        // Seconda esecuzione: nessuna nuova notifica (dedup per stagione).
        $this->assertSame(0, StaffExpiryNotifier::run());
        $this->assertSame(1, $this->staffNewsCount(), 'Nessun duplicato.');
    }

    private function staffNewsCount(): int
    {
        return (int) Yii::$app->db->createCommand(
            "SELECT COUNT(*) FROM {{%news_item}} WHERE user_id = :u AND category = 'staff'",
            [':u' => self::USER_ID]
        )->queryScalar();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%news_item}}', ['user_id' => self::USER_ID])->execute();
        $db->createCommand()->delete('{{%staff}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }
}

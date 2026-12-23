<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\models\User;
use app\tests\Support\FunctionalTester;
use Yii;

/**
 * Admin orchestrator page: a schedule can be switched on and off from the
 * edit form, not only through the database.
 */
final class OrchestratorScheduleToggleCest
{
    // SIP-0307 lot 13: each schedule is edited inside its own table row.
    private function form(): string
    {
        return '#orch-edit-' . $this->_scheduleId . ' form';
    }

    private int $_adminId = 0;
    private int $_scheduleId = 0;

    public function _before(FunctionalTester $I): void
    {
        $suffix = bin2hex(random_bytes(6));
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username' => 'orch-admin-' . $suffix,
            'password_hash' => Yii::$app->security->generatePasswordHash('test-only', 4),
            'auth_key' => 'test-only-' . $suffix,
            'role' => User::ROLE_ADMIN, 'status' => User::STATUS_ACTIVE,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $this->_adminId = (int) Yii::$app->db->getLastInsertID();

        Yii::$app->db->createCommand()->insert('{{%orchestrator_schedule}}', [
            'job_name' => 'test.toggle_' . $suffix,
            'enabled' => 0,
            'interval_seconds' => 3600,
            'timezone' => 'Europe/Rome',
            'next_run_at' => time() + 3600,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $this->_scheduleId = (int) Yii::$app->db->getLastInsertID();
    }

    public function _after(FunctionalTester $I): void
    {
        Yii::$app->db->createCommand()->delete('{{%orchestrator_schedule}}', ['id' => $this->_scheduleId])->execute();
        User::deleteAll(['id' => $this->_adminId]);
    }

    private function enabled(): int
    {
        return (int) (new \yii\db\Query())->select('enabled')->from('{{%orchestrator_schedule}}')
            ->where(['id' => $this->_scheduleId])->scalar();
    }

    public function formSwitchesScheduleOnAndOff(FunctionalTester $I): void
    {
        $I->amLoggedInAs($this->_adminId);
        $I->amOnRoute('admin/orchestrator');
        $I->seeElement($this->form() . ' input[type=checkbox][name=enabled]');

        $I->submitForm($this->form(), ['id' => $this->_scheduleId, 'enabled' => '1', 'schedule_type' => 'interval', 'interval_seconds' => 3600]);
        $I->assertSame(1, $this->enabled());

        $I->amOnRoute('admin/orchestrator');
        $I->submitForm($this->form(), ['id' => $this->_scheduleId, 'enabled' => '0', 'schedule_type' => 'interval', 'interval_seconds' => 3600]);
        $I->assertSame(0, $this->enabled());
    }

    public function missingFieldKeepsCurrentState(FunctionalTester $I): void
    {
        Yii::$app->db->createCommand()->update('{{%orchestrator_schedule}}', ['enabled' => 1], ['id' => $this->_scheduleId])->execute();

        $I->amLoggedInAs($this->_adminId);
        $I->sendAjaxPostRequest('/admin/orchestrator-save', [
            Yii::$app->request->csrfParam => Yii::$app->request->getCsrfToken(),
            'id' => $this->_scheduleId,
            'schedule_type' => 'interval',
            'interval_seconds' => 3600,
        ]);
        $I->assertSame(1, $this->enabled());
    }
}

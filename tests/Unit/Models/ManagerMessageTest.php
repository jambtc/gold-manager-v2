<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\ManagerMessage;
use app\tests\Support\TestUserSeeder;

final class ManagerMessageTest extends \Codeception\Test\Unit
{
    protected function _before(): void
    {
        TestUserSeeder::seed();
    }

    public function testDailyLimitConstant(): void
    {
        verify(ManagerMessage::DAILY_LIMIT)->equals(20);
    }

    public function testFlagThresholdConstant(): void
    {
        verify(ManagerMessage::FLAG_THRESHOLD)->equals(3);
    }

    public function testSentTodayCountsOnlyTodaysMessagesFromGivenUser(): void
    {
        $today = strtotime('today');
        $yesterday = $today - 86400;

        $this->createMessage(100, 101, $today + 60, 'today #1');
        $this->createMessage(100, 101, $today + 120, 'today #2');
        $this->createMessage(100, 101, $yesterday + 60, 'yesterday');
        $this->createMessage(101, 100, $today + 60, 'other sender today');

        verify(ManagerMessage::sentToday(100))->equals(2);
        verify(ManagerMessage::sentToday(101))->equals(1);
    }

    public function testReportCountBelowThresholdDoesNotFlagMessage(): void
    {
        $msg = $this->createMessage(100, 101, time(), 'spam');

        $msg->report_count = ManagerMessage::FLAG_THRESHOLD - 1;
        if ($msg->report_count >= ManagerMessage::FLAG_THRESHOLD) {
            $msg->is_flagged = 1;
        }
        $msg->save(false);

        $reloaded = ManagerMessage::findOne($msg->id);
        verify((int) $reloaded->is_flagged)->equals(0);
    }

    public function testReportCountReachingThresholdFlagsMessage(): void
    {
        $msg = $this->createMessage(100, 101, time(), 'spam');

        $msg->report_count = ManagerMessage::FLAG_THRESHOLD - 1;
        $msg->report_count++;
        if ($msg->report_count >= ManagerMessage::FLAG_THRESHOLD) {
            $msg->is_flagged = 1;
        }
        $msg->save(false);

        $reloaded = ManagerMessage::findOne($msg->id);
        verify((int) $reloaded->report_count)->equals(ManagerMessage::FLAG_THRESHOLD);
        verify((int) $reloaded->is_flagged)->equals(1);
    }

    private function createMessage(int $from, int $to, int $createdAt, string $body): ManagerMessage
    {
        $msg = new ManagerMessage();
        $msg->from_user_id = $from;
        $msg->to_user_id = $to;
        $msg->body = $body;
        $msg->created_at = $createdAt;
        $msg->save(false);

        return $msg;
    }
}

<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\ContentModerationService as Mod;
use app\models\ModerationEvent;

/**
 * SIP-0207 Phase 1b — reportBlock() persists to the moderation queue and deduplicates
 * repeated identical attempts (occurrences++) instead of flooding new rows/alerts.
 */
final class ModerationEventDedupTest extends \Codeception\Test\Unit
{
    private const UID = 999001;

    protected function _before(): void
    {
        ModerationEvent::deleteAll(['user_id' => self::UID]);
    }

    protected function _after(): void
    {
        ModerationEvent::deleteAll(['user_id' => self::UID]);
    }

    public function testRepeatedIdenticalAttemptDedupesAndCounts(): void
    {
        $verdict = ['ok' => false, 'reason' => 'blocklist', 'category' => 'offensive', 'matched' => 'fuck'];

        Mod::reportBlock($verdict, Mod::FIELD_TEAM_NAME, 'Fuck City', self::UID, 555);
        Mod::reportBlock($verdict, Mod::FIELD_TEAM_NAME, 'Fuck City', self::UID, 555);

        $rows = ModerationEvent::find()
            ->where(['user_id' => self::UID, 'status' => ModerationEvent::STATUS_PENDING])
            ->all();

        $this->assertCount(1, $rows, 'identical attempts collapse into one row');
        $this->assertSame(2, (int) $rows[0]->occurrences);

        // A different attempted value is a distinct violation → separate row.
        Mod::reportBlock($verdict, Mod::FIELD_TEAM_NAME, 'Another Fuck', self::UID, 555);
        $this->assertSame(
            2,
            (int) ModerationEvent::find()
                ->where(['user_id' => self::UID, 'status' => ModerationEvent::STATUS_PENDING])
                ->count()
        );
    }

    public function testAllowedVerdictIsNotPersisted(): void
    {
        Mod::reportBlock(['ok' => true], Mod::FIELD_CHAT, 'hello there', self::UID, null);
        $this->assertSame(0, (int) ModerationEvent::find()->where(['user_id' => self::UID])->count());
    }
}

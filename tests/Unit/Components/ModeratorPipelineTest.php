<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\ContentModerationService as Mod;
use app\models\ModerationEvent;
use app\tests\Support\FakeModeratorClient;

/**
 * SIP-0207 Level 3 — end-to-end moderation pipeline (L1 → L2 → L3 LLM) driven by a fake
 * moderatore client, so the verdict mapping, thresholds and fallback policy are tested
 * deterministically without a real model call.
 */
final class ModeratorPipelineTest extends \Codeception\Test\Unit
{
    private const UID = 999002;

    protected function _before(): void
    {
        ModerationEvent::deleteAll(['user_id' => self::UID]);
        putenv('GM_MODERATOR_ENABLED=1');
        putenv('GM_MODERATOR_FIELDS=chat,team_name');
    }

    protected function _after(): void
    {
        ModerationEvent::deleteAll(['user_id' => self::UID]);
        putenv('GM_MODERATOR_ENABLED');
        putenv('GM_MODERATOR_FIELDS');
        putenv('GM_MODERATOR_FALLBACK');
    }

    private function pendingCount(): int
    {
        return (int) ModerationEvent::find()
            ->where(['user_id' => self::UID, 'status' => ModerationEvent::STATUS_PENDING])
            ->count();
    }

    public function testBlocklistShortCircuitsBeforeLlm(): void
    {
        $fake = new FakeModeratorClient(['status' => 'allowed', 'category' => 'none', 'confidence' => 0.0]);
        $v = Mod::moderate('Fuck City', Mod::FIELD_TEAM_NAME, 'en', self::UID, 7, $fake);

        $this->assertFalse($v['ok']);
        $this->assertSame('blocklist', $v['reason']);
        $this->assertSame(0, $fake->calls, 'L3 must not run once L2 already blocked');
    }

    public function testLlmBlocksHighConfidence(): void
    {
        $fake = new FakeModeratorClient(['status' => 'blocked', 'category' => 'hate', 'confidence' => 0.95]);
        $v = Mod::moderate('Perfectly Normal Club', Mod::FIELD_TEAM_NAME, 'en', self::UID, 7, $fake);

        $this->assertFalse($v['ok']);
        $this->assertSame('llm', $v['reason']);
        $this->assertSame('hate', $v['category']);
        $this->assertSame(1, $fake->calls);
        $this->assertSame(1, $this->pendingCount());
    }

    public function testLlmAllows(): void
    {
        $fake = new FakeModeratorClient(['status' => 'allowed', 'category' => 'none', 'confidence' => 0.1]);
        $v = Mod::moderate('Perfectly Normal Club', Mod::FIELD_TEAM_NAME, 'en', self::UID, 7, $fake);

        $this->assertTrue($v['ok']);
        $this->assertSame(0, $this->pendingCount());
    }

    public function testReviewHoldsChat(): void
    {
        $fake = new FakeModeratorClient(['status' => 'review', 'category' => 'offensive', 'confidence' => 0.6]);
        $v = Mod::moderate('some borderline message', Mod::FIELD_CHAT, 'en', self::UID, null, $fake);

        $this->assertFalse($v['ok'], 'chat under review is held');
        $this->assertSame('llm_review', $v['reason']);
        $this->assertSame(1, $this->pendingCount());
    }

    public function testReviewAllowsButFlagsPersistedName(): void
    {
        $fake = new FakeModeratorClient(['status' => 'review', 'category' => 'offensive', 'confidence' => 0.6]);
        $v = Mod::moderate('Borderline Club', Mod::FIELD_TEAM_NAME, 'en', self::UID, 7, $fake);

        $this->assertTrue($v['ok'], 'a persisted name under review is allowed through…');
        $this->assertTrue($v['flagged'] ?? false, '…but flagged for admin review');
        $this->assertSame(1, $this->pendingCount());
    }

    public function testFallbackHoldsChatOnError(): void
    {
        $fake = new FakeModeratorClient(null, true); // throws
        $v = Mod::moderate('any message', Mod::FIELD_CHAT, 'en', self::UID, null, $fake);

        $this->assertFalse($v['ok']);
        $this->assertSame('llm_unavailable', $v['reason']);
        $this->assertSame(1, $this->pendingCount());
    }

    public function testFallbackAllowsFlaggedNameOnError(): void
    {
        $fake = new FakeModeratorClient(null, true); // throws
        $v = Mod::moderate('Some Club', Mod::FIELD_TEAM_NAME, 'en', self::UID, 7, $fake);

        $this->assertTrue($v['ok']);
        $this->assertTrue($v['flagged'] ?? false);
        $this->assertSame(1, $this->pendingCount());
    }

    public function testGateDisabledSkipsLlm(): void
    {
        putenv('GM_MODERATOR_ENABLED'); // disable
        $fake = new FakeModeratorClient(['status' => 'blocked', 'category' => 'hate', 'confidence' => 0.99]);
        $v = Mod::moderate('Perfectly Normal Club', Mod::FIELD_TEAM_NAME, 'en', self::UID, 7, $fake);

        $this->assertTrue($v['ok'], 'with the gate off, L3 is skipped and clean text passes');
        $this->assertSame(0, $fake->calls);
    }
}

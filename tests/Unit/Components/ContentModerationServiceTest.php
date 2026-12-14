<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\ContentModerationService as Mod;

/**
 * SIP-0207 Phase 1 — content moderation (length/format + normalized blocklist).
 * Pure logic, no DB.
 */
final class ContentModerationServiceTest extends \Codeception\Test\Unit
{
    // ── Level 1: length / format ────────────────────────────────────────────

    public function testCleanTeamNamePasses(): void
    {
        $this->assertTrue(Mod::check('Real Torino', Mod::FIELD_TEAM_NAME)['ok']);
    }

    public function testTooShortAndTooLong(): void
    {
        $this->assertSame('too_short', Mod::check('AB', Mod::FIELD_TEAM_NAME)['reason']);
        $this->assertSame('too_long', Mod::check(str_repeat('a', 31), Mod::FIELD_TEAM_NAME)['reason']);
    }

    public function testBadFormatCharactersAndDoubleSpace(): void
    {
        $this->assertSame('bad_format', Mod::check('Team@Home', Mod::FIELD_TEAM_NAME)['reason']);
        $this->assertSame('bad_format', Mod::check('Real  Madrid', Mod::FIELD_TEAM_NAME)['reason']);
    }

    public function testChatLengthCap(): void
    {
        $this->assertTrue(Mod::check('ciao come stai', Mod::FIELD_CHAT)['ok']);
        $this->assertSame('too_long', Mod::check(str_repeat('x', 2001), Mod::FIELD_CHAT)['reason']);
    }

    // ── Level 2: blocklist ──────────────────────────────────────────────────

    public function testDirectProfanityBlocked(): void
    {
        $v = Mod::check('Fuck City', Mod::FIELD_TEAM_NAME);
        $this->assertFalse($v['ok']);
        $this->assertSame('blocklist', $v['reason']);
        $this->assertSame('offensive', $v['category']);
    }

    public function testItalianAccentedProfanityBlocked(): void
    {
        $v = Mod::check('Merdà', Mod::FIELD_TEAM_NAME);
        $this->assertFalse($v['ok']);
        $this->assertSame('blocklist', $v['reason']);
    }

    public function testLeetspeakBlocked(): void
    {
        $this->assertNotNull(Mod::findBlockedTerm('Sh1t United'));
    }

    public function testSeparatorCamouflageBlocked(): void
    {
        $this->assertSame('fuck', Mod::findBlockedTerm('F.u.c.k'));
        $this->assertSame('fuck', Mod::findBlockedTerm('f u c k'));
    }

    public function testRepeatedLettersBlocked(): void
    {
        $this->assertNotNull(Mod::findBlockedTerm('shiiit'));
    }

    // ── False-positive guards (Scunthorpe problem) ──────────────────────────

    public function testLegitWordsContainingBlockedSubstringPass(): void
    {
        // "Scunthorpe" contains "cunt", "Grape" contains "rape", "class" contains no term.
        $this->assertNull(Mod::findBlockedTerm('Scunthorpe United'));
        $this->assertNull(Mod::findBlockedTerm('Grape'));
        $this->assertTrue(Mod::check('Scunthorpe United', Mod::FIELD_TEAM_NAME)['ok']);
    }

    public function testFindBlockedTermReturnsRootOrNull(): void
    {
        $this->assertSame('fuck', Mod::findBlockedTerm('go fuck yourself'));
        $this->assertNull(Mod::findBlockedTerm('a perfectly clean team name'));
    }
}

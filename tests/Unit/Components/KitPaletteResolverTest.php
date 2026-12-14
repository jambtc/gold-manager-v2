<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\KitPaletteResolver;

/**
 * SIP-0280 step 1: the resolver is the ONE place that decides kit colours from crest colours —
 * these tests pin its acceptance criteria directly (clash detection, alternate selection, number
 * contrast, determinism) without needing a live fixture/match-state fixture.
 */
final class KitPaletteResolverTest extends \Codeception\Test\Unit
{
    public function testDistinctCrestsKeepTheirOwnColorsOnBothSides(): void
    {
        $result = KitPaletteResolver::resolve('#DC2626', '#FFFFFF', '#1D4ED8', '#FACC15');

        $this->assertFalse($result['home']['is_alternate']);
        $this->assertFalse($result['away']['is_alternate']);
        $this->assertSame('#DC2626', $result['home']['kit_left']);
        $this->assertSame('#FFFFFF', $result['home']['kit_right']);
        $this->assertSame('#1D4ED8', $result['away']['kit_left']);
        $this->assertSame('#FACC15', $result['away']['kit_right']);
    }

    public function testIdenticalCrestsGiveAwayAnAlternateNeverGreen(): void
    {
        $result = KitPaletteResolver::resolve('#DC2626', '#FFFFFF', '#DC2626', '#FFFFFF');

        $this->assertTrue($result['away']['is_alternate']);
        // Home always keeps its own crest identity, even though away collided.
        $this->assertSame('#DC2626', $result['home']['kit_left']);
        $this->assertSame('#FFFFFF', $result['home']['kit_right']);
        // Away's crest colors (for the scoreboard) are untouched — only the kit changed.
        $this->assertSame('#DC2626', $result['away']['crest_left']);
        $this->assertSame('#FFFFFF', $result['away']['crest_right']);
        $this->assertNotSame('#DC2626', $result['away']['kit_left']);
        $this->assertFalse($this->looksGreen($result['away']['kit_left']));
    }

    public function testInvertedCrestPanelsStillCountAsAClash(): void
    {
        // Same two colours, swapped left/right — a human sees "the same kit", so this must clash
        // even though position-by-position red!=white and white!=red (SIP-0280 decision #2).
        $result = KitPaletteResolver::resolve('#DC2626', '#FFFFFF', '#FFFFFF', '#DC2626');

        $this->assertTrue($result['away']['is_alternate']);
    }

    public function testNearIdenticalShadesOfTheSameHueStillClash(): void
    {
        // Two different-but-close reds on both panels — not byte-identical, but perceptually the
        // same kit (SIP-0280: "confronto stringa/ordine non sufficiente").
        $result = KitPaletteResolver::resolve('#DC2626', '#FFFFFF', '#EF4444', '#F8FAFC');

        $this->assertTrue($result['away']['is_alternate']);
    }

    public function testGreenHomeKitKeepsItsOwnIdentity(): void
    {
        // A green crest never gets swapped out for home (SIP-0280 decision #4) — only non-green
        // ALTERNATES are forbidden from being green, home is never given an alternate at all.
        $result = KitPaletteResolver::resolve('#16A34A', '#FFFFFF', '#1D4ED8', '#FACC15');

        $this->assertFalse($result['home']['is_alternate']);
        $this->assertSame('#16A34A', $result['home']['kit_left']);
    }

    public function testAlternateCandidatesAreNeverGreen(): void
    {
        $palette = [
            ['#DC2626', '#FFFFFF'],
            ['#1D4ED8', '#FFFFFF'],
            ['#000000', '#FFFFFF'],
            ['#F97316', '#111827'],
            ['#581C87', '#E9D5FF'],
        ];
        foreach ($palette as [$left, $right]) {
            $result = KitPaletteResolver::resolve($left, $right, $left, $right);
            $this->assertTrue($result['away']['is_alternate'], "expected a clash for $left/$right vs itself");
            $this->assertFalse($this->looksGreen($result['away']['kit_left']), "alternate left {$result['away']['kit_left']} looks green");
            $this->assertFalse($this->looksGreen($result['away']['kit_right']), "alternate right {$result['away']['kit_right']} looks green");
        }
    }

    public function testMissingOrInvalidHexFallsBackToTeamDefaults(): void
    {
        $result = KitPaletteResolver::resolve(null, '', '#not-a-color', null);

        $this->assertSame(\app\models\Team::DEFAULT_COLOR_LEFT, strtolower($result['home']['kit_left']));
        $this->assertSame(\app\models\Team::DEFAULT_COLOR_RIGHT, strtolower($result['home']['kit_right']));
    }

    public function testResolutionIsDeterministicAcrossCalls(): void
    {
        $a = KitPaletteResolver::resolve('#DC2626', '#FFFFFF', '#DC2626', '#FFFFFF');
        $b = KitPaletteResolver::resolve('#DC2626', '#FFFFFF', '#DC2626', '#FFFFFF');

        $this->assertSame($a, $b);
    }

    public function testGoalkeeperKitsAreDistinctFromEachOtherAndFromOutfieldKits(): void
    {
        $result = KitPaletteResolver::resolve('#DC2626', '#FFFFFF', '#1D4ED8', '#FACC15');

        $this->assertNotSame($result['gk']['home']['body'], $result['gk']['away']['body']);
        $this->assertNotSame($result['gk']['home']['body'], $result['home']['kit_left']);
        $this->assertNotSame($result['gk']['away']['body'], $result['away']['kit_left']);
        $this->assertSame($result['gk']['home']['body'], $result['gk']['home']['shine']);
        $this->assertSame($result['gk']['away']['body'], $result['gk']['away']['shine']);
    }

    public function testNumberColorHasSufficientContrastAgainstTheKitBody(): void
    {
        $dark = KitPaletteResolver::resolve('#111827', '#FFFFFF', '#1D4ED8', '#FACC15');
        $light = KitPaletteResolver::resolve('#FDE68A', '#FFFFFF', '#1D4ED8', '#FACC15');

        $this->assertSame('#FFFFFF', $dark['home']['number_color'], 'a dark shirt gets a white number');
        $this->assertSame('#111827', $light['home']['number_color'], 'a pale shirt gets a dark number');
    }

    public function testResolverVersionIsReportedInTheResult(): void
    {
        $result = KitPaletteResolver::resolve('#DC2626', '#FFFFFF', '#1D4ED8', '#FACC15');

        $this->assertSame(KitPaletteResolver::CURRENT_VERSION, $result['resolver_version']);
    }

    public function testGreenAwayGetsAlternateAndBothPanelsAvoidGrass(): void
    {
        $result = KitPaletteResolver::resolve('#DC2626', '#FFFFFF', '#118F43', '#139447');
        self::assertTrue($result['away']['is_alternate']);
        foreach (['kit_left', 'kit_right'] as $key) { self::assertFalse($this->looksGreen($result['away'][$key])); }
        self::assertSame('#118F43', $result['away']['crest_left']);
    }

    public function testVersionOneRemainsAvailableAndUnknownVersionIsRejected(): void
    {
        $legacy = KitPaletteResolver::resolve('#DC2626', '#FFFFFF', '#118F43', '#139447', 1);
        self::assertSame(1, $legacy['resolver_version']);
        self::assertFalse($legacy['away']['is_alternate']);
        $this->expectException(\InvalidArgumentException::class);
        KitPaletteResolver::resolve(null, null, null, null, 999);
    }

    // ── test-only helpers ────────────────────────────────────────────────────────────────────

    private function looksGreen(string $hex): bool
    {
        $hex = ltrim($hex, '#');
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));
        return $g > $r + 20 && $g > $b + 20;
    }
}

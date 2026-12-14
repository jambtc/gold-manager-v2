<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\InfrastructureImageHelper as Img;

/**
 * SIP-0239 — procedural infrastructure visuals: always a valid SVG, richer with the level,
 * empty plot at level 0, type-specific accent.
 */
final class InfrastructureImageTest extends \Codeception\Test\Unit
{
    private function isSvg(string $s): bool
    {
        return str_starts_with($s, '<svg') && str_ends_with(trim($s), '</svg>');
    }

    public function testStadiumIsValidSvgAndGrowsWithLevel(): void
    {
        $low = Img::stadiumSvg(1);
        $high = Img::stadiumSvg(6);

        $this->assertTrue($this->isSvg($low));
        $this->assertTrue($this->isSvg($high));
        $this->assertGreaterThan(substr_count($low, '<'), substr_count($high, '<'), 'higher level is richer');
    }

    public function testInfraEmptyPlotAtLevelZero(): void
    {
        $plot = Img::infraSvg('medical_center', 0);
        $this->assertTrue($this->isSvg($plot));
        $this->assertStringContainsString('stroke-dasharray', $plot, 'level 0 is a dashed empty plot');
    }

    public function testInfraBuildingGrowsWithLevel(): void
    {
        $l1 = Img::infraSvg('performance_lab', 1);
        $l5 = Img::infraSvg('performance_lab', 5);

        $this->assertTrue($this->isSvg($l1));
        $this->assertGreaterThan(substr_count($l1, '<'), substr_count($l5, '<'));
    }

    public function testTypeAccentApplied(): void
    {
        // medical center uses its red accent somewhere in the drawing.
        $this->assertStringContainsString('#ef4444', Img::infraSvg('medical_center', 3));
        // an unknown type still renders a valid svg (gold fallback).
        $this->assertTrue($this->isSvg(Img::infraSvg('unknown_type', 2)));
    }
}

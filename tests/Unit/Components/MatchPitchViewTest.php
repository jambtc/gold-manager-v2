<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use Yii;
use yii\web\View;

final class MatchPitchViewTest extends \Codeception\Test\Unit
{
    public function testStructuredLineupsAndFallbackAreEscapedWithoutTwoDimensionalPitch(): void
    {
        $html = (new View())->renderFile(Yii::getAlias('@app/views/fixture/_pitch_grid_combined.php'), [
            'homeName' => '<script>Home</script>',
            'homeSlots' => [64 => ['player_id' => 7, 'name' => '<img src=x onerror=alert(1)>', 'number' => 1, 'position' => 'GK']],
        ]);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('pitch-zone', $html);
        $this->assertStringNotContainsString('pitch-2d', $html);
        $this->assertStringContainsString('id="pitch-lineups"', $html);
        $this->assertStringContainsString('id="pitch-lineups" open hidden', $html);
        $this->assertStringContainsString('role="status" hidden', $html);
        $this->assertStringContainsString('<noscript>', $html);
        preg_match('/data-lineups="([^"]+)"/', $html, $matches);
        $data = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(7, $data['home']['players'][0]['player_id']);
        $this->assertSame(64, $data['home']['players'][0]['zone']);
        $this->assertSame('<img src=x onerror=alert(1)>', $data['home']['players'][0]['name']);
    }
}

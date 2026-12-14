<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\models\FormationSlot;
use app\models\Player;
use Yii;
use yii\web\View;

final class FormationPitchViewTest extends \Codeception\Test\Unit
{
    public function testAllZonesAreAccessibleWithoutHiddenTwoDimensionalPitch(): void
    {
        $player = new Player(['id' => 3, 'name' => '<img src=x onerror=alert(1)>']);
        $slot = new FormationSlot(['player_id' => 3]);
        $slot->populateRelation('player', $player);
        $html = (new View())->renderFile(Yii::getAlias('@app/views/formation/_pitch_3d.php'), ['activeSlots' => [60 => $slot]]);
        $this->assertSame(64, substr_count($html, '<option value='));
        $this->assertStringNotContainsString('pitch-grid', $html);
        $this->assertStringNotContainsString('pitch-zone', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('data-zone="60"', $html);
        $this->assertStringContainsString('data-player-id="3"', $html);
        $this->assertStringContainsString('formation-slot-list', $html);
        $this->assertStringContainsString('id="formation-text-controls"', $html);
        $this->assertStringContainsString('id="formation-text-controls" hidden', $html);
        $this->assertStringContainsString('role="status" hidden', $html);
        $this->assertStringContainsString('<noscript>', $html);
    }
}

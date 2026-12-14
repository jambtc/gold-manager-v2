<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchEngine;
use app\models\Formation;

final class MatchEngineMarkingTrainingTest extends \Codeception\Test\Unit
{
    public function testProfileUsesOnlySelectedMarkingLevel(): void
    {
        $engine = new class extends MatchEngine {
            public function profile(Formation $formation, array $training): array
            {
                return $this->buildFormationTacticProfile($formation, $training, [
                    'gate' => ['GK' => 1.0, 'DF' => 1.0, 'MF' => 1.0, 'FW' => 1.0],
                ]);
            }
        };
        $formation = new Formation();
        $formation->tactic = 'balanced';
        $formation->trained_tactic = '';
        $formation->offside_trap = 0;
        $formation->marking = 'man';

        $profile = $engine->profile($formation, ['marcatura_uomo' => 20, 'marcatura_zona' => 90]);
        $this->assertSame('man', $profile['marking']);
        $this->assertSame(20, $profile['marking_level']);

        $formation->marking = 'zone';
        $profile = $engine->profile($formation, ['marcatura_uomo' => 20, 'marcatura_zona' => 90]);
        $this->assertSame('zone', $profile['marking']);
        $this->assertSame(90, $profile['marking_level']);
    }
}

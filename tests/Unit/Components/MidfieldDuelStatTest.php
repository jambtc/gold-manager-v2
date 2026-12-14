<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\models\MatchEvent;

/**
 * The post-match "midfield wins" stat was always 0-0: the code counted an event type
 * (`midfield_win`) that the match engine never emits. Both engines — Go and the PHP fallback —
 * emit `midfield_duel`, with team_side as the side that won that duel. These tests pin the
 * constant to the real event and guard the two sides against drifting apart again.
 */
final class MidfieldDuelStatTest extends \Codeception\Test\Unit
{
    public function testConstantMatchesTheEventTheEngineActuallyEmits(): void
    {
        $this->assertSame('midfield_duel', MatchEvent::TYPE_MIDFIELD_DUEL);
    }

    public function testThePhpEngineEmitsThatExactType(): void
    {
        $engine = (string) file_get_contents(dirname(__DIR__, 3) . '/components/MatchEngine.php');
        $this->assertStringContainsString("'midfield_duel'", $engine, 'PHP engine must emit midfield_duel');
    }

    public function testThePostMatchStatCountsThatExactType(): void
    {
        $service = (string) file_get_contents(dirname(__DIR__, 3) . '/components/PostMatchAnalysisService.php');
        $this->assertStringContainsString('TYPE_MIDFIELD_DUEL', $service, 'the stat must count the duel event');
        $this->assertStringNotContainsString('TYPE_MIDFIELD_WIN', $service, 'the ghost event type must be gone');
        $this->assertStringNotContainsString("'midfield_win'", $service);
    }

    public function testTheGhostConstantIsFullyRetired(): void
    {
        $this->assertFalse(
            defined(MatchEvent::class . '::TYPE_MIDFIELD_WIN'),
            'TYPE_MIDFIELD_WIN matched no real event and must not come back'
        );
    }
}

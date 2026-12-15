<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\PostMatchAnalysisService;
use app\models\MatchEvent;

/**
 * The post-match "midfield wins" stat was always 0-0: the code counted an event type
 * (`midfield_win`) that the match engine never emits. Both engines — Go and the PHP fallback —
 * emit `midfield_duel`. Wins are now read from the recorded `match_stats`, and a duel without
 * them makes the count incomplete. These tests pin the constant to the real event and guard the
 * two sides against drifting apart again.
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

    public function testThePostMatchStatRecognisesThatExactType(): void
    {
        $measured = [
            'minute' => 10,
            'type' => MatchEvent::TYPE_GOAL,
            'team_side' => 'home',
            'detail' => '{"match_stats":{"version":1,"midfield_winner":"home","attack_side":"home"}}',
        ];
        $unmeasured = static fn(string $type): array => [
            'minute' => 20,
            'type' => $type,
            'team_side' => 'away',
            'detail' => '{}',
        ];
        $midfield = static fn(array $events): ?array => PostMatchAnalysisService::phaseFacts($events)['midfield'];

        $this->assertSame(['home' => 1, 'away' => 0], $midfield([$measured]));
        $this->assertNull(
            $midfield([$measured, $unmeasured(MatchEvent::TYPE_MIDFIELD_DUEL)]),
            'a duel without recorded stats must make the count incomplete'
        );
        $this->assertSame(
            ['home' => 1, 'away' => 0],
            $midfield([$measured, $unmeasured('midfield_win')]),
            'the ghost event type must not be recognised'
        );
    }

    public function testTheGhostConstantIsFullyRetired(): void
    {
        $this->assertFalse(
            defined(MatchEvent::class . '::TYPE_MIDFIELD_WIN'),
            'TYPE_MIDFIELD_WIN matched no real event and must not come back'
        );
    }
}

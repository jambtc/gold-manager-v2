<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CupCompetitionService;

/**
 * SIP-0258: il sorteggio casa/trasferta dei tie di coppa è deterministico, simmetrico e vario, così
 * una squadra non resta sempre in trasferta per sola posizione nel tabellone.
 */
final class CupHomeAwayDrawTest extends \Codeception\Test\Unit
{
    public function testDeterministicAndSymmetric(): void
    {
        $a = CupCompetitionService::drawHomeSwap(5, 2, 33, 81);
        $b = CupCompetitionService::drawHomeSwap(5, 2, 33, 81);
        $this->assertSame($a, $b, 'Stesso input → stesso esito (idempotente).');

        // Indipendente dall'ordine della coppia.
        $this->assertSame(
            CupCompetitionService::drawHomeSwap(5, 2, 33, 81),
            CupCompetitionService::drawHomeSwap(5, 2, 81, 33)
        );
    }

    public function testProducesBothOrientations(): void
    {
        $swaps = 0;
        $keeps = 0;
        for ($opp = 100; $opp < 140; $opp++) {
            if (CupCompetitionService::drawHomeSwap(5, 1, 33, $opp)) {
                $swaps++;
            } else {
                $keeps++;
            }
        }
        // Entrambe le orientazioni compaiono: nessun bias sistematico "sempre fuori".
        $this->assertGreaterThan(0, $swaps);
        $this->assertGreaterThan(0, $keeps);
    }

    public function testVariesAcrossRoundsForSameTeam(): void
    {
        // La stessa squadra contro lo stesso avversario cambia orientazione tra i turni.
        $orientations = [];
        for ($round = 1; $round <= 6; $round++) {
            $orientations[] = CupCompetitionService::drawHomeSwap(5, $round, 33, 81);
        }
        $this->assertContains(true, $orientations);
        $this->assertContains(false, $orientations);
    }
}

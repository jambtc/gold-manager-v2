<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FormationStrengthHelper;

/**
 * SIP-0215 cross-language contract: an official match is run by the Go engine, which freezes
 * its StrengthProfile v2 as JSON at kickoff; the PHP UI then reads that JSON to draw the
 * finished-match badge. If the Go struct tags and the PHP reader ever disagree on a key, the
 * badge would silently read zero with nothing failing.
 *
 * The Go side pins its output keys in worker-go/engine/sip0215_kickoff_strength_test.go
 * (TestKickoffProfileJSONKeysMatchThePhpContract). This is the PHP mirror: the exact JSON the
 * Go struct marshals must decode into the right badge here. The fixture below is byte-for-byte
 * the "home" profile from kickoffTestProfiles() in that Go test — keep them in sync.
 */
final class KickoffProfileCrossLanguageTest extends \Codeception\Test\Unit
{
    /** The JSON exactly as Go's json.Marshal(strengthProfileV2) writes it at kickoff. */
    private function goKickoffJson(): string
    {
        return json_encode([
            'version'  => '2.2.0',
            'mode'     => 'live',
            'starters' => 11,
            'gk'       => 61,
            'def'      => ['l' => 51, 'c' => 53, 'r' => 52, 'overall' => 52],
            'mid'      => ['l' => 47, 'c' => 49, 'r' => 48, 'overall' => 48],
            'att'      => ['l' => 55, 'c' => 59, 'r' => 57, 'overall' => 57],
            'shot'     => 64,
            'cross'    => 51,
            'overall'  => 53,
        ]);
    }

    public function testUiReadsTheExactGoKickoffJson(): void
    {
        $profile = json_decode($this->goKickoffJson(), true);
        $badge = FormationStrengthHelper::fromEngineProfileV2($profile, 'kickoff');

        $this->assertSame(53, $badge['overall']);
        $this->assertSame(61, $badge['dept']['GK']);
        $this->assertSame(52, $badge['dept']['DF'], 'DF must read def.overall');
        $this->assertSame(48, $badge['dept']['MF'], 'MF must read mid.overall');
        $this->assertSame(57, $badge['dept']['FW'], 'FW must read att.overall');
        $this->assertSame(64, $badge['shot']);
        $this->assertSame(51, $badge['cross']);
        $this->assertSame(11, $badge['starters']);
        $this->assertSame('kickoff', $badge['mode']);
        $this->assertSame('2.2.0', $badge['version']);
    }

    public function testLaneBreakdownSurvivesTheRoundTrip(): void
    {
        $profile = json_decode($this->goKickoffJson(), true);
        $badge = FormationStrengthHelper::fromEngineProfileV2($profile, 'kickoff');

        // The per-lane values (l/c/r) must arrive intact, not just the overall.
        $this->assertSame(['l' => 51, 'c' => 53, 'r' => 52, 'overall' => 52], $badge['lane']['def']);
        $this->assertSame(['l' => 55, 'c' => 59, 'r' => 57, 'overall' => 57], $badge['lane']['att']);
    }

    /**
     * The real regression guard: if the Go struct renamed a key (say gk -> keeper), the reader
     * here would fall back to 0. So a profile that is entirely non-zero in Go must never decode
     * to a zero department — a zero here means a key stopped matching.
     */
    public function testNoDepartmentSilentlyFallsBackToZero(): void
    {
        $profile = json_decode($this->goKickoffJson(), true);
        $badge = FormationStrengthHelper::fromEngineProfileV2($profile, 'kickoff');

        foreach (['GK', 'DF', 'MF', 'FW'] as $dept) {
            if ($dept === 'WG') {
                continue;
            }
            $this->assertGreaterThan(0, $badge['dept'][$dept], "{$dept} decoded to 0 — a Go/PHP key stopped matching");
        }
        $this->assertGreaterThan(0, $badge['shot']);
        $this->assertGreaterThan(0, $badge['cross']);
    }
}

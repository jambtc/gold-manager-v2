<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\StrengthProfileV2;
use app\components\FormationStrengthHelper;
use app\components\MatchEngine;
use app\components\PitchZoneHelper;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\Player;

final class StrengthProfileV2Test extends \Codeception\Test\Unit
{
    public function testSharedGoldenCases(): void
    {
        $path = dirname(__DIR__, 3) . '/resources/strength/strength-profile-v2-golden.json';
        $fixture = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $tolerance = (float) $fixture['tolerance'];

        foreach ($fixture['cases'] as $case) {
            $actual = StrengthProfileV2::evaluate($case['slots'], (bool) $case['live']);
            $this->assertProfileEquals(
                $case['expected'],
                $actual,
                $tolerance,
                (string) $case['name']
            );
        }
    }

    /**
     * `excluded_modifiers` is prose inside a config file: no code reads it, so nothing could
     * contradict it — and it drifted. It claimed `style` was excluded while `style_fit` was
     * being applied (audit 2026-07-17).
     *
     * This ties the claim to something the compiler knows: anything the evaluator accepts as
     * an INPUT is applied by definition, and cannot honestly be listed as excluded.
     */
    public function testExcludedModifiersCannotListAnEvaluatorInput(): void
    {
        $excluded = StrengthProfileV2::config()['excluded_modifiers'];
        $this->assertNotEmpty($excluded);

        $inputs = array_map(
            static fn(\ReflectionParameter $p): string => strtolower($p->getName()),
            (new \ReflectionMethod(StrengthProfileV2::class, 'evaluate'))->getParameters()
        );

        foreach ($excluded as $modifier) {
            $this->assertNotContains(
                strtolower((string) $modifier),
                $inputs,
                "'{$modifier}' is declared excluded, but evaluate() takes it as an input: it is applied."
            );
        }
    }

    public function testContractWeightsAreNormalized(): void
    {
        $config = StrengthProfileV2::config();
        foreach ($config['skill_weights'] as $component => $weights) {
            $this->assertEqualsWithDelta(1.0, array_sum($weights), 0.000001, $component);
        }
        $this->assertEqualsWithDelta(1.0, array_sum($config['overall_weights']), 0.000001);
    }

    public function testBalancedElevenAppliesValidMatchingFeet(): void
    {
        $slots = [
            $this->slot('GK', 'GK', 'C'),
            $this->slot('DF', 'DF', 'L', 'L'),
            $this->slot('DF', 'DF', 'C'),
            $this->slot('DF', 'DF', 'C'),
            $this->slot('DF', 'DF', 'R'),
            $this->slot('MF', 'MF', 'L', 'L'),
            $this->slot('MF', 'MF', 'C'),
            $this->slot('MF', 'MF', 'C'),
            $this->slot('MF', 'MF', 'R'),
            $this->slot('FW', 'FW', 'C'),
            $this->slot('FW', 'FW', 'C'),
        ];

        $profile = StrengthProfileV2::evaluate($slots);

        $this->assertSame('2.3.0', $profile['version']);
        $this->assertSame(11, $profile['starters']);
        $this->assertSame(50.0, $profile['gk']);
        // Defenders and central forwards are untouched by the lateral role affinity
        // (SIP-0215): DF is neutral out wide and both FWs stand in the middle.
        // SIP-0269: this XI's counts (4 DF, 4 MF, 2 FW; 1/2/1 per lane) sit exactly at the depth
        // factor's reference points, so F(n)=1 everywhere here and every number below is
        // unaffected by the numerical-superiority factor — this is the "neutral formation"
        // baseline the reference values were chosen against, not a gap in coverage.
        $this->assertSame(50.75, $profile['def']['overall']);
        $this->assertSame(50.0, $profile['att']['overall']);
        // The wide midfielders now pay 0.97: 50 x 1.03 (matching foot) x 0.97 = 49.955,
        // averaged with the two central 50.0 -> 49.9775.
        $this->assertSame(49.9775, $profile['mid']['overall']);
        $this->assertSame(50.0, $profile['shot']);
        $this->assertSame(49.985, $profile['cross']);
        $this->assertSame(50.179625, $profile['overall']);
        $this->assertSame(35.0, $profile['att']['l']);
        $this->assertSame(35.0, $profile['att']['r']);
    }

    public function testLiveReadinessIsSeparateFromBaseProfile(): void
    {
        $slot = $this->slot('FW', 'FW', 'C', 'R', 0, 0, 0);
        $base = StrengthProfileV2::evaluate([$slot], false);
        $live = StrengthProfileV2::evaluate([$slot], true);

        // SIP-0269: a single FW (n=1) is below the FW depth reference (r_FW=2), so both base and
        // live are scaled by the same depth factor (~0.913913) versus the pre-SIP-0269 50.0/30.375.
        $this->assertSame(45.691573, $base['att']['overall']);
        $this->assertEqualsWithDelta(27.75763, $live['att']['overall'], 0.000001);
        $this->assertLessThan($base['overall'], $live['overall']);
    }

    public function testFootAndExperienceEffectsStayBounded(): void
    {
        $matching = $this->slot('DF', 'DF', 'L', 'L');
        $wrong = $this->slot('DF', 'DF', 'L', 'R');
        $experienced = $matching;
        $experienced['quadrant_bonus'] = 10;
        $experienced['cell_bonus'] = 3;

        $matchingProfile = StrengthProfileV2::evaluate([$matching], false);
        $wrongProfile = StrengthProfileV2::evaluate([$wrong], false);
        $experiencedProfile = StrengthProfileV2::evaluate([$experienced], false);

        // SIP-0269: a single DF (n=1) is far below the DF depth reference (r_DF=4); the factor
        // (1/4)^0.14 ~= 0.8236 clamps to the configured floor 0.90, so both figures and their
        // difference below are scaled by exactly 0.90 versus the pre-SIP-0269 51.5/49.0/3.25.
        $this->assertSame(46.35, $matchingProfile['def']['overall']);
        $this->assertSame(44.1, $wrongProfile['def']['overall']);
        $this->assertEqualsWithDelta(2.925, $experiencedProfile['def']['overall'] - $matchingProfile['def']['overall'], 0.000001);
    }

    public function testInvertedWingerIsNeutral(): void
    {
        // The point of the inverted winger: a right-footed WG on the left pays no
        // wrong-foot penalty, while a right-footed FORWARD on the same cell does.
        // Asserted on the factor itself, so the lateral role affinity (SIP-0215) cannot
        // silently mask a regression here the way a bare total would.
        $winger = StrengthProfileV2::slotBreakdown($this->slot('WG', 'FW', 'L', 'R'), false);
        $forward = StrengthProfileV2::slotBreakdown($this->slot('FW', 'FW', 'L', 'R'), false);

        $this->assertSame(1.0, $winger['lane_fit'], 'inverted winger must be neutral');
        $this->assertLessThan(1.0, $forward['lane_fit'], 'a forward on his wrong side must pay');
    }

    /**
     * SIP-0215: without a lateral role affinity a winger was strictly dominated — a cell's
     * expected role comes from its row alone, so a wing cell asked for a forward and a real
     * forward outscored the winger even out on the flank.
     */
    public function testWingerBeatsForwardOnTheFlankButNotInTheMiddle(): void
    {
        $flankWinger = StrengthProfileV2::slotBreakdown($this->slot('WG', 'FW', 'R', 'R'), false);
        $flankForward = StrengthProfileV2::slotBreakdown($this->slot('FW', 'FW', 'R', 'R'), false);
        $this->assertGreaterThan($flankForward['score'], $flankWinger['score'], 'the flank is the winger\'s home');

        $centreWinger = StrengthProfileV2::slotBreakdown($this->slot('WG', 'FW', 'C', 'R'), false);
        $centreForward = StrengthProfileV2::slotBreakdown($this->slot('FW', 'FW', 'C', 'R'), false);
        $this->assertGreaterThan($centreWinger['score'], $centreForward['score'], 'the centre stays the forward\'s');
    }

    public function testLaneRoleAffinityOnlyAppliesToLateralLanes(): void
    {
        foreach (['GK', 'DF', 'MF', 'WG', 'FW'] as $role) {
            $centre = StrengthProfileV2::slotBreakdown($this->slot($role, 'MF', 'C'), false);
            $this->assertSame(1.0, $centre['lane_role_fit'], "{$role} must be untouched in the centre");
        }
        // Defenders are neutral out wide too: the game has no full-back role to reward.
        $this->assertSame(1.0, StrengthProfileV2::slotBreakdown($this->slot('DF', 'DF', 'L'), false)['lane_role_fit']);
    }

    public function testTechnicalStaffBoostsDepartmentWithoutApplyingCoachGate(): void
    {
        $staff = [
            'technical_percent' => ['GK' => 0, 'DF' => 4, 'MF' => 0, 'FW' => 0],
            'coach_style' => 'defensive',
            'coach_efficiency' => 100,
            'gate' => ['GK' => 1, 'DF' => 1.05, 'MF' => 1, 'FW' => 0.97],
        ];

        $profile = StrengthProfileV2::evaluate(
            [$this->slot('DF', 'DF', 'L', 'L')],
            false,
            $staff
        );

        // SIP-0269: single-DF n=1 clamps to the same 0.90 depth floor as above (53.56 * 0.90).
        $this->assertSame(48.204, $profile['def']['overall']);
        $this->assertSame(4.0, $profile['staff']['technical_percent']['DF']);
        $this->assertSame(1.05, $profile['staff']['gate']['DF']);
        $this->assertSame('defensive', $profile['staff']['coach_style']);
    }

    public function testUnknownFootIsRejectedByProfileAndPlayerModel(): void
    {
        $player = new Player(['foot' => '']);
        $this->assertFalse($player->validate(['foot']));

        $player->foot = 'X';
        $this->assertFalse($player->validate(['foot']));

        foreach (Player::VALID_FEET as $foot) {
            $player->foot = $foot;
            $this->assertTrue($player->validate(['foot']), $foot);
        }

        $this->expectException(\InvalidArgumentException::class);
        StrengthProfileV2::evaluate([$this->slot('GK', 'GK', 'C', '')], false);
    }

    public function testOccupancyReducesOverallOnly(): void
    {
        $profile = StrengthProfileV2::evaluate([$this->slot('GK', 'GK', 'C')], false);
        $this->assertSame(50.0, $profile['gk']);
        $this->assertEqualsWithDelta(3.318182, $profile['overall'], 0.000001);
        // SIP-0269: an empty department (n=0 here for DF/MF/FW) keeps the explicit empty-department
        // fallback untouched — no power/factor applied at all.
        $this->assertSame(0, $profile['depth']['mid']['count']);
        $this->assertSame(1.0, $profile['depth']['mid']['depth_factor']);
        $this->assertSame(35.0, $profile['depth']['mid']['effective']);
    }

    /**
     * SIP-0269 core property: at equal per-slot quality, five midfielders outscore three in the
     * department (and central-lane) effective value, with a limited (not runaway) advantage — the
     * SIP's own explicit acceptance criterion, isolated from any DF/FW trade-off.
     */
    public function testDepthFactorGivesFiveMidfieldersAnAdvantageOverThreeAtEqualQuality(): void
    {
        $mf = static fn(string $lane, string $foot) => [
            'player_role' => 'MF', 'expected_role' => 'MF', 'lane' => $lane, 'foot' => $foot,
            'skills' => ['po' => 50, 'df' => 50, 'cn' => 50, 'pa' => 50, 'rg' => 50, 'cr' => 50, 'tc' => 50, 'tr' => 50],
            'form' => 100, 'freshness' => 100, 'condition' => 100,
        ];
        $three = StrengthProfileV2::evaluate([$mf('L', 'L'), $mf('C', 'R'), $mf('R', 'R')], true);
        $five = StrengthProfileV2::evaluate(
            [$mf('L', 'L'), $mf('C', 'R'), $mf('C', 'R'), $mf('C', 'R'), $mf('R', 'R')],
            true
        );

        $this->assertGreaterThan($three['mid']['overall'], $five['mid']['overall']);
        // "Limited advantage": within the configured cap (+/-10% of quality either side), not a
        // runaway multiplier — quality still dominates, depth is a modifier on top of it.
        $ratio = $five['mid']['overall'] / $three['mid']['overall'];
        $this->assertLessThan(1.15, $ratio, 'five-vs-three MF advantage should stay limited, not runaway');
        // Same quality, no DF/FW occupants either side: only mid moved, def/att are the same empty
        // fallback in both cases — the numerical advantage is confined to the department it came from.
        $this->assertSame($three['def']['overall'], $five['def']['overall']);
        $this->assertSame($three['att']['overall'], $five['att']['overall']);
    }

    /**
     * F(reference) = 1 exactly, for any alpha — the depth factor must be a true no-op at the
     * configured neutral formation size (SIP-0269's "F(r)=1" property).
     */
    public function testDepthFactorIsNeutralAtItsReferenceCount(): void
    {
        $df = static fn(string $lane, string $foot) => [
            'player_role' => 'DF', 'expected_role' => 'DF', 'lane' => $lane, 'foot' => $foot,
            'skills' => ['po' => 50, 'df' => 50, 'cn' => 50, 'pa' => 50, 'rg' => 50, 'cr' => 50, 'tc' => 50, 'tr' => 50],
            'form' => 100, 'freshness' => 100, 'condition' => 100,
        ];
        // r_DF = 4 in the current contract: exactly 4 defenders must leave quality untouched.
        $profile = StrengthProfileV2::evaluate(
            [$df('L', 'L'), $df('C', 'R'), $df('C', 'R'), $df('R', 'R')],
            true
        );
        $this->assertSame(1.0, $profile['depth']['def']['depth_factor']);
        $this->assertSame($profile['depth']['def']['quality'], $profile['depth']['def']['effective']);
    }

    /**
     * The GK department never carries a depth factor — SIP-0269 explicitly keeps it out of scope.
     * Also confirms shot/cross (which read the per-slot MF/FW scores directly, not the department
     * aggregate) are unaffected by how many players occupy the department they's drawn from.
     */
    public function testDepthFactorNeverAppliesToGoalkeeperOrShotCross(): void
    {
        $fw = static fn() => [
            'player_role' => 'FW', 'expected_role' => 'FW', 'lane' => 'C', 'foot' => 'R',
            'skills' => ['po' => 50, 'df' => 50, 'cn' => 50, 'pa' => 50, 'rg' => 50, 'cr' => 50, 'tc' => 50, 'tr' => 50],
            'form' => 100, 'freshness' => 100, 'condition' => 100,
        ];
        $one = StrengthProfileV2::evaluate([$fw()], true);
        $three = StrengthProfileV2::evaluate([$fw(), $fw(), $fw()], true);

        $this->assertSame(['def', 'mid', 'att'], array_keys($one['depth']), 'GK must never get a depth entry');
        // shot uses max() over identical per-slot scores: more identical forwards cannot change it.
        $this->assertSame($one['shot'], $three['shot']);
        $this->assertSame($one['cross'], $three['cross']);
    }

    public function testFormationAdapterNormalizesStoredDisplayAndInjectedExperience(): void
    {
        $player = new Player([
            'id' => 77,
            'position' => 'DF',
            'foot' => 'L',
            'skill_po' => 50,
            'skill_df' => 50,
            'skill_cn' => 50,
            'skill_pa' => 50,
            'skill_rg' => 50,
            'skill_cr' => 50,
            'skill_tc' => 50,
            'skill_tr' => 50,
            'form' => 0,
            'freshness' => 0,
            'condition' => 0,
        ]);
        $slot = new FormationSlot([
            'zone' => PitchZoneHelper::encodeStoredDisplayZone(44),
        ]);
        $slot->populateRelation('player', $player);

        $profile = FormationStrengthHelper::engineProfileV2([$slot], false, [
            77 => ['quadrant_bonus' => 10.0, 'cell_bonus' => 3.0],
        ]);

        $this->assertSame(1, $profile['starters']);
        $this->assertSame(54.75, $profile['def']['l']);
        $this->assertSame(38.325, $profile['def']['c']);
        $this->assertSame('base', $profile['mode']);
    }

    public function testHistoricalSnapshotCanIncludePlayerSuspendedAfterMatch(): void
    {
        $player = new Player([
            'id' => 78,
            'position' => 'DF',
            'foot' => 'R',
            'skill_po' => 50,
            'skill_df' => 60,
            'skill_cn' => 50,
            'skill_pa' => 50,
            'skill_rg' => 50,
            'skill_cr' => 50,
            'skill_tc' => 50,
            'skill_tr' => 50,
            'form' => 100,
            'freshness' => 100,
            'condition' => 100,
            'suspended_matches' => 1,
        ]);
        $slot = new FormationSlot(['zone' => PitchZoneHelper::encodeStoredDisplayZone(44)]);
        $slot->populateRelation('player', $player);

        $current = FormationStrengthHelper::engineProfileV2([$slot], false, []);
        $historical = FormationStrengthHelper::engineProfileV2(
            [$slot],
            false,
            [],
            null,
            'balanced',
            true
        );

        $this->assertSame(0, $current['starters']);
        $this->assertSame(1, $historical['starters']);
    }

    public function testPhpMatchEngineExposesSameDiagnosticProfile(): void
    {
        $player = new Player([
            'id' => 79,
            'position' => 'DF',
            'foot' => 'L',
            'skill_po' => 50,
            'skill_df' => 50,
            'skill_cn' => 50,
            'skill_pa' => 50,
            'skill_rg' => 50,
            'skill_cr' => 50,
            'skill_tc' => 50,
            'skill_tr' => 50,
            'form' => 100,
            'freshness' => 100,
            'condition' => 100,
        ]);
        $slot = new FormationSlot(['zone' => PitchZoneHelper::encodeStoredDisplayZone(44)]);
        $slot->populateRelation('player', $player);
        $formation = new Formation(['id' => 900]);
        $formation->populateRelation('slots', [$slot]);

        $profile = (new MatchEngine())->diagnosticStrengthProfileV2($formation, false, [
            79 => ['quadrant_bonus' => 10.0, 'cell_bonus' => 3.0],
        ]);

        $this->assertSame('2.3.0', $profile['version']);
        $this->assertSame('base', $profile['mode']);
        $this->assertSame(54.75, $profile['def']['l']);
    }

    private function slot(
        string $playerRole,
        string $expectedRole,
        string $lane,
        string $foot = 'R',
        int $form = 100,
        int $freshness = 100,
        int $condition = 100
    ): array {
        return [
            'player_role' => $playerRole,
            'expected_role' => $expectedRole,
            'lane' => $lane,
            'foot' => $foot,
            'skills' => [
                'po' => 50, 'df' => 50, 'cn' => 50, 'pa' => 50,
                'rg' => 50, 'cr' => 50, 'tc' => 50, 'tr' => 50,
            ],
            'form' => $form,
            'freshness' => $freshness,
            'condition' => $condition,
        ];
    }

    private function assertProfileEquals(
        array $expected,
        array $actual,
        float $tolerance,
        string $path
    ): void {
        foreach ($expected as $key => $expectedValue) {
            $currentPath = $path . '.' . $key;
            $this->assertArrayHasKey($key, $actual, $currentPath);
            if (is_array($expectedValue)) {
                $this->assertProfileEquals($expectedValue, $actual[$key], $tolerance, $currentPath);
                continue;
            }
            if (is_float($expectedValue) || is_int($expectedValue)) {
                $this->assertEqualsWithDelta((float) $expectedValue, (float) $actual[$key], $tolerance, $currentPath);
                continue;
            }
            $this->assertSame($expectedValue, $actual[$key], $currentPath);
        }
    }
}

<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\PlayerAttributeHelper;
use app\components\TrainingPlayerHelper;
use app\models\Player;
use app\models\PlayerTalent;

final class PlayerTalentCatalogTest extends \Codeception\Test\Unit
{
    public function testCatalogContainsOnlyActionTalents(): void
    {
        $expected = [
            'creativita', 'dribbling', 'velocita', 'visione', 'marcatura',
            'riflessi', 'finalizzazione', 'freddezza', 'calci_piazzati', 'colpo_di_testa',
        ];

        $this->assertSame($expected, PlayerTalent::CODES);
        $this->assertSame($expected, array_keys(PlayerAttributeHelper::talentDefinitions()));
        foreach (['leadership', 'tenacia', 'disciplina', 'resistenza'] as $characterConcept) {
            $this->assertNotContains($characterConcept, PlayerTalent::CODES);
        }
    }

    public function testModelRejectsCharacterConceptAsTalent(): void
    {
        $talent = new PlayerTalent(['code' => 'disciplina']);
        $talent->validate(['code']);
        $this->assertTrue($talent->hasErrors('code'));

        $talent->code = 'marcatura';
        $talent->clearErrors();
        $talent->validate(['code']);
        $this->assertFalse($talent->hasErrors('code'));
    }

    public function testRoleCatalogDefinesCanonicalPrimaryTalents(): void
    {
        $catalog = PlayerAttributeHelper::talentRoleCatalog();

        $this->assertSame(['GK', 'DF', 'MF', 'WG', 'FW'], array_keys($catalog));
        $this->assertSame(3, $catalog['GK']['riflessi']);
        $this->assertSame(3, $catalog['DF']['marcatura']);
        $this->assertSame(3, $catalog['DF']['colpo_di_testa']);
        $this->assertSame(3, $catalog['MF']['creativita']);
        $this->assertSame(3, $catalog['MF']['visione']);
        $this->assertSame(3, $catalog['WG']['dribbling']);
        $this->assertSame(3, $catalog['WG']['velocita']);
        $this->assertSame(3, $catalog['FW']['finalizzazione']);
        $this->assertSame(3, $catalog['FW']['freddezza']);
    }

    public function testInitialTalentWeightsFavorRoleAffinity(): void
    {
        $gk = PlayerAttributeHelper::initialTalentWeightsForPosition('gk');
        $df = PlayerAttributeHelper::initialTalentWeightsForPosition('DF');
        $mf = PlayerAttributeHelper::initialTalentWeightsForPosition('MF');

        // Issue #87: a goalkeeper draws only goalkeeper talents.
        $this->assertSame(['riflessi' => 20], $gk);
        $this->assertSame(20, $df['marcatura']);
        $this->assertSame(5, $df['velocita']);
        $this->assertSame(2, $df['visione']);
        // Issue #87: the goalkeeper-only talent is never drawn for an outfield player.
        $this->assertArrayNotHasKey('riflessi', $df);
        $this->assertSame(20, $mf['creativita']);
        $this->assertSame(5, $mf['dribbling']);
        $this->assertSame(2, $mf['marcatura']);

        $unknown = PlayerAttributeHelper::initialTalentWeightsForPosition('UNKNOWN');
        $this->assertSame([1], array_values(array_unique($unknown)));
    }

    public function testInitialTalentPickerCapsAtTwoAndNeverDuplicates(): void
    {
        foreach (['GK', 'DF', 'MF', 'WG', 'FW'] as $position) {
            // Issue #87: a goalkeeper has a single talent it can own.
            $expected = $position === 'GK' ? 1 : 2;
            for ($i = 0; $i < 20; $i++) {
                $picked = PlayerAttributeHelper::pickInitialTalentCodes($position, 10);
                $this->assertCount($expected, $picked);
                $this->assertCount($expected, array_unique($picked));
                $this->assertSame([], array_diff($picked, PlayerTalent::CODES));
            }
        }
    }

    public function testTrainingSignalsUseDedicatedAllocationFields(): void
    {
        // SIP-0313: each talent reads its own alloc_<code> field only, independent of position
        // and of every other talent's or base skill's allocation.
        $row = array_fill_keys(TrainingPlayerHelper::fields(), 0);
        $row['alloc_creativita'] = 73;
        $row['alloc_rg'] = 100;
        $this->assertSame(73.0, PlayerAttributeHelper::talentTrainingSignal('creativita', 'MF', $row));

        $heading = array_fill_keys(TrainingPlayerHelper::fields(), 0);
        $heading['alloc_colpo_di_testa'] = 42;
        $this->assertSame(42.0, PlayerAttributeHelper::talentTrainingSignal('colpo_di_testa', 'DF', $heading));
        $this->assertSame(42.0, PlayerAttributeHelper::talentTrainingSignal('colpo_di_testa', 'MF', $heading));
        $this->assertSame(
            PlayerAttributeHelper::talentTrainingSources('colpo_di_testa', 'WG'),
            PlayerAttributeHelper::talentTrainingSources('colpo_di_testa', 'FW')
        );
    }

    public function testIndirectFactorIsContinuousAboveStableAllocation(): void
    {
        $row = array_fill_keys(TrainingPlayerHelper::fields(), 0);
        $row['alloc_riflessi'] = 5;
        $this->assertSame(0.0, PlayerAttributeHelper::talentTrainingFactor('riflessi', 'GK', $row));

        $row['alloc_riflessi'] = 50;
        $atFifty = PlayerAttributeHelper::talentTrainingFactor('riflessi', 'GK', $row);
        $this->assertEqualsWithDelta(45 / 95, $atFifty, 0.000001);

        $row['alloc_riflessi'] = 100;
        $this->assertSame(1.0, PlayerAttributeHelper::talentTrainingFactor('riflessi', 'GK', $row));
        $this->assertGreaterThan($atFifty, 1.0);
    }

    public function testSetPiecesHasInclusiveDirectThreshold(): void
    {
        $row = array_fill_keys(TrainingPlayerHelper::fields(), 0);
        $row['alloc_calci_piazzati'] = 49;
        $this->assertSame(0.0, PlayerAttributeHelper::talentTrainingFactor('calci_piazzati', 'FW', $row));

        $row['alloc_calci_piazzati'] = 50;
        $this->assertSame(0.5, PlayerAttributeHelper::talentTrainingFactor('calci_piazzati', 'FW', $row));

        $row['alloc_calci_piazzati'] = 100;
        $this->assertSame(1.0, PlayerAttributeHelper::talentTrainingFactor('calci_piazzati', 'FW', $row));
    }

    public function testDailyXpUsesConfiguredSeasonLengthWithoutRoundingLoss(): void
    {
        $previous = getenv('GM_SEASON_DAYS');
        putenv('GM_SEASON_DAYS=100');
        try {
            $this->assertEqualsWithDelta(0.01, PlayerAttributeHelper::talentDailyXp(1.0), 0.000001);
            $this->assertEqualsWithDelta(0.00625, PlayerAttributeHelper::talentDailyXp(0.5, 1.0, 1.25), 0.000001);
        } finally {
            $previous === false
                ? putenv('GM_SEASON_DAYS')
                : putenv('GM_SEASON_DAYS=' . $previous);
        }
    }

    public function testLevelUpRollIsInjectableAndConsumesCompletedXp(): void
    {
        $previous = getenv('GM_TALENT_LEVEL_UP_CHANCE');
        putenv('GM_TALENT_LEVEL_UP_CHANCE=65');
        try {
            $success = PlayerAttributeHelper::advanceTalentProgress(0.995, 0.01, 1, static fn(): int => 65);
            $this->assertSame(['level' => 2, 'progress_xp' => 0.005, 'attempted' => true, 'leveled' => true], $success);

            $failure = PlayerAttributeHelper::advanceTalentProgress(0.995, 0.01, 1, static fn(): int => 66);
            $this->assertSame(['level' => 1, 'progress_xp' => 0.005, 'attempted' => true, 'leveled' => false], $failure);

            $maxLevel = PlayerAttributeHelper::advanceTalentProgress(0.9, 1.5, 3, static fn(): int => 1);
            $this->assertSame(['level' => 3, 'progress_xp' => 0.0, 'attempted' => false, 'leveled' => false], $maxLevel);
        } finally {
            $previous === false
                ? putenv('GM_TALENT_LEVEL_UP_CHANCE')
                : putenv('GM_TALENT_LEVEL_UP_CHANCE=' . $previous);
        }
    }

    public function testGateMultiplierScalesByPlayerDimension(): void
    {
        // SIP-0313: each talent's dedicated budget still needs a real Player dimension
        // to reach full effectiveness, otherwise two talents at the same alloc value
        // would train identically regardless of the player's actual state.
        $fresh = new Player(['freshness' => 100]);
        $tired = new Player(['freshness' => 0]);
        $this->assertSame(1.0, PlayerAttributeHelper::talentGateMultiplier('riflessi', $fresh));
        $this->assertSame(0.5, PlayerAttributeHelper::talentGateMultiplier('riflessi', $tired));
        $this->assertSame(1.0, PlayerAttributeHelper::talentGateMultiplier('velocita', $fresh));

        $fit = new Player(['condition' => 100]);
        $unfit = new Player(['condition' => 0]);
        $this->assertSame(1.0, PlayerAttributeHelper::talentGateMultiplier('colpo_di_testa', $fit));
        $this->assertSame(0.5, PlayerAttributeHelper::talentGateMultiplier('colpo_di_testa', $unfit));

        $happy = new Player(['morale' => 100]);
        $sad = new Player(['morale' => 0]);
        $this->assertSame(1.0, PlayerAttributeHelper::talentGateMultiplier('dribbling', $happy));
        $this->assertSame(0.5, PlayerAttributeHelper::talentGateMultiplier('dribbling', $sad));
        $this->assertSame(1.0, PlayerAttributeHelper::talentGateMultiplier('finalizzazione', $happy));
        $this->assertSame(1.0, PlayerAttributeHelper::talentGateMultiplier('creativita', $happy));

        $veteran = new Player(['experience' => 70]);
        $rookie = new Player(['experience' => 0]);
        $this->assertSame(1.0, PlayerAttributeHelper::talentGateMultiplier('visione', $veteran));
        $this->assertSame(0.0, PlayerAttributeHelper::talentGateMultiplier('visione', $rookie));
        $this->assertSame(1.0, PlayerAttributeHelper::talentGateMultiplier('marcatura', $veteran));
        $this->assertEqualsWithDelta(1.0, PlayerAttributeHelper::talentGateMultiplier('calci_piazzati', $veteran), 0.000001);

        $stable = new Player(['morale_low_weeks' => 0]);
        $crisis = new Player(['morale_low_weeks' => 2]);
        $this->assertSame(1.0, PlayerAttributeHelper::talentGateMultiplier('freddezza', $stable));
        $this->assertSame(0.6, PlayerAttributeHelper::talentGateMultiplier('freddezza', $crisis));

        $this->assertSame(1.0, PlayerAttributeHelper::talentGateMultiplier('unknown_code', $stable));
    }

    public function testTrainingFactorAppliesGateOnlyWhenPlayerGiven(): void
    {
        $row = array_fill_keys(TrainingPlayerHelper::fields(), 0);
        $row['alloc_dribbling'] = 100;
        $this->assertSame(1.0, PlayerAttributeHelper::talentTrainingFactor('dribbling', 'WG', $row));

        $lowMorale = new Player(['morale' => 0]);
        $this->assertSame(0.5, PlayerAttributeHelper::talentTrainingFactor('dribbling', 'WG', $row, $lowMorale));

        $zeroSignal = array_fill_keys(TrainingPlayerHelper::fields(), 0);
        $this->assertSame(0.0, PlayerAttributeHelper::talentTrainingFactor('dribbling', 'WG', $zeroSignal, $lowMorale));
    }

    public function testYouthRolePresetsProduceRelevantTalentSignals(): void
    {
        foreach (['GK' => 'riflessi', 'DF' => 'marcatura', 'MF' => 'creativita', 'WG' => 'dribbling', 'FW' => 'finalizzazione'] as $position => $talent) {
            $preset = TrainingPlayerHelper::automaticRolePreset($position, 100);
            $this->assertGreaterThan(
                0.0,
                PlayerAttributeHelper::talentTrainingFactor($talent, $position, $preset),
                $position . ' preset should train ' . $talent
            );
        }
    }
}

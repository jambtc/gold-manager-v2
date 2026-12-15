<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FormationAutoHelper;
use app\components\FormationStrengthHelper;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\Player;
use app\models\Team;
use Yii;

/**
 * Regression test: auto-assign must never place Primavera (is_youth=1)
 * players into the senior team's formation.
 */
final class FormationAutoHelperTest extends \Codeception\Test\Unit
{
    private const TEAM_ID = 99950;
    private const FORMATION_ID = 99950;
    private const YOUTH_PLAYER_ID = 999520;

    protected function _before(): void
    {
        $this->cleanup();

        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID,
            'name' => '_test_autoassign_',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%formation}}', [
            'id' => self::FORMATION_ID,
            'team_id' => self::TEAM_ID,
            'is_youth' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        // 11 senior players covering 4-4-2: 1 GK, 4 DF, 4 MF, 2 FW
        $seniorPositions = ['GK', 'DF', 'DF', 'DF', 'DF', 'MF', 'MF', 'MF', 'MF', 'FW', 'FW'];
        foreach ($seniorPositions as $i => $pos) {
            $db->createCommand()->insert('{{%player}}', [
                'id' => 999500 + $i + 1,
                'team_id' => self::TEAM_ID,
                'name' => "Senior $pos $i",
                'number' => null,
                'position' => $pos,
                'is_youth' => 0,
                'general_skill' => 50,
                'skill_tr' => 50, 'skill_tc' => 50, 'skill_cr' => 50,
                'skill_pa' => 50, 'skill_rg' => 50, 'skill_cn' => 50,
                'skill_df' => 50, 'skill_po' => 50,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        // Youth (Primavera) FW with much higher skills than any senior FW.
        $db->createCommand()->insert('{{%player}}', [
            'id' => self::YOUTH_PLAYER_ID,
            'team_id' => self::TEAM_ID,
            'name' => 'Youth Star FW',
            'number' => null,
            'position' => 'FW',
            'is_youth' => 1,
            'general_skill' => 95,
            'skill_tr' => 95, 'skill_tc' => 95, 'skill_cr' => 95,
            'skill_pa' => 95, 'skill_rg' => 95, 'skill_cn' => 95,
            'skill_df' => 95, 'skill_po' => 95,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%formation_slot}}', ['formation_id' => self::FORMATION_ID])->execute();
        $db->createCommand()->delete('{{%formation}}', ['id' => self::FORMATION_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }

    public function testCustomModuleCapturesOnlyPositionsAndSharesAssignmentAndRanking(): void
    {
        $team = Team::findOne(self::TEAM_ID);
        $formation = Formation::findOne(self::FORMATION_ID);
        $helper = new FormationAutoHelper();
        $helper->autoAssign($formation, $team, '4-4-2', 'balanced');
        $layout = json_decode(\app\models\FormationModule::layoutFromFormation($formation), true);
        $layout['zones'][array_search(51, $layout['zones'], true)] = 57;
        sort($layout['zones']);
        $custom = new \app\models\FormationModule(['team_id' => $team->id, 'name' => 'My shape',
            'version' => 1, 'layout' => json_encode($layout)]);
        self::assertTrue($custom->save());
        self::assertSame(['version', 'format', 'zones'], array_keys(json_decode($custom->layout, true)));
        $formation->effort_level = 100;
        $formation->save(false);
        $result = $helper->autoAssign($formation, $team, $custom->key(), 'offensive', 'man', 0);
        self::assertSame(11, $result['assigned']);
        self::assertSame((int) $custom->id, (int) $formation->custom_module_id);
        self::assertSame(100, (int) $formation->effort_level);
        self::assertSame('man', $formation->marking);
        $captured = \app\models\FormationModule::layoutFromFormation($formation);
        self::assertSame($layout['zones'], json_decode($captured, true)['zones']);
        $before = $formation->attributes;
        $ranking = $helper->findBestFormation($team)['ranking'];
        $personal = array_values(array_filter($ranking, static fn(array $r): bool => $r['module'] === $custom->key()));
        self::assertCount(1, $personal);
        self::assertSame('My shape', $personal[0]['module_name']);
        self::assertSame($before, Formation::findOne(self::FORMATION_ID)->attributes);
        self::assertNotContains($custom->key(), array_column($helper->findBestFormation($team, false, [], false)['ranking'], 'module'));
        $formation->is_snapshot = 1;
        try {
            $helper->autoAssign($formation, $team, $custom->key(), 'balanced');
            self::fail('Snapshot must not be modified');
        } catch (\InvalidArgumentException) {
            self::assertSame($captured, \app\models\FormationModule::layoutFromFormation(Formation::findOne(self::FORMATION_ID)));
        }
        $formation->is_snapshot = 0;
        $custom->delete();
        $formation->refresh();
        self::assertNull($formation->custom_module_id);
        self::assertSame($captured, \app\models\FormationModule::layoutFromFormation($formation));
    }

    public function testCustomModuleValidationAndOwnerScope(): void
    {
        $zones = [64, 10, 21, 22, 23, 31, 32, 33, 51, 52, 53];
        $module = new \app\models\FormationModule(['team_id' => self::TEAM_ID, 'name' => 'Layout', 'version' => 1,
            'layout' => json_encode(['version' => 1, 'format' => 'display-v1', 'zones' => $zones])]);
        self::assertTrue($module->save());
        self::assertCount(1, array_filter($module->slots(), static fn(array $s): bool => $s['role'] === 'GK'));
        self::assertSame('FW', $module->slots()[1]['role'], 'Display cell 10 is not canonical GK 10');
        foreach ([array_fill(0, 11, 64), array_fill(0, 11, 1), [64]] as $invalid) {
            $copy = new \app\models\FormationModule(['team_id' => self::TEAM_ID, 'name' => 'Bad', 'layout' => json_encode(['version' => 1, 'format' => 'display-v1', 'zones' => $invalid])]);
            self::assertFalse($copy->validate());
        }
        foreach (['', '<script>', str_repeat('x', 61), 'Layout'] as $name) {
            $copy = new \app\models\FormationModule(['team_id' => self::TEAM_ID, 'name' => $name, 'layout' => $module->layout, 'version' => 1]);
            self::assertFalse($copy->validate());
        }
        $this->expectException(\InvalidArgumentException::class);
        FormationAutoHelper::resolveModule($module->key(), self::TEAM_ID + 1);
    }

    private function insertSeniorPlayer(int $id, string $position, string $name): void
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%player}}', [
            'id' => $id,
            'team_id' => self::TEAM_ID,
            'name' => $name,
            'number' => null,
            'position' => $position,
            'is_youth' => 0,
            'general_skill' => 50,
            'skill_tr' => 50, 'skill_tc' => 50, 'skill_cr' => 50,
            'skill_pa' => 50, 'skill_rg' => 50, 'skill_cn' => 50,
            'skill_df' => 50, 'skill_po' => 50,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    // -----------------------------------------------------------------------
    // balanceGap — raw dept spread
    // -----------------------------------------------------------------------

    public function testBalanceGapReturnsZeroWhenFewerThanTwoDepts(): void
    {
        $s = ['overall' => 40, 'dept' => ['GK' => 0, 'DF' => 0, 'MF' => 0, 'FW' => 60, 'WG' => 0], 'starters' => 2];
        verify(FormationAutoHelper::balanceGap($s))->equals(0.0);
    }

    public function testBalanceGapComputesMaxMinusMin(): void
    {
        $s = ['overall' => 50, 'dept' => ['GK' => 45, 'DF' => 30, 'MF' => 32, 'FW' => 74, 'WG' => 0], 'starters' => 11];
        verify(FormationAutoHelper::balanceGap($s))->equalsWithDelta(44.0, 0.001);
    }

    // -----------------------------------------------------------------------
    // balancePenalty — SIP-0203 penalty extracted
    // -----------------------------------------------------------------------

    public function testBalancePenaltyZeroWhenGapBelowThreshold(): void
    {
        // gap=17, threshold=20 → no penalty
        $s = ['overall' => 57, 'dept' => ['GK' => 50, 'DF' => 48, 'MF' => 51, 'FW' => 65, 'WG' => 0], 'starters' => 11];
        verify(FormationAutoHelper::balancePenalty($s))->equalsWithDelta(0.0, 0.001);
    }

    public function testBalancePenaltyActiveWhenGapExceedsThreshold(): void
    {
        // gap=44, threshold=20, alpha=0.5 → penalty=12.0
        $s = ['overall' => 62, 'dept' => ['GK' => 45, 'DF' => 30, 'MF' => 32, 'FW' => 74, 'WG' => 0], 'starters' => 11];
        verify(FormationAutoHelper::balancePenalty($s))->equalsWithDelta(12.0, 0.001);
    }

    // -----------------------------------------------------------------------
    // finalFormationScore — combined engine + penalty + occupancy
    // -----------------------------------------------------------------------

    public function testFinalFormationScoreFullSquadNoGap(): void
    {
        // SIP-0241: balanced defence (DF >= offensive push) → no gap AND no defensive-vulnerability
        // penalty; occupancy=1.0; score = engineAlignedScore exactly.
        $s = ['overall' => 54, 'dept' => ['GK' => 52, 'DF' => 55, 'MF' => 52, 'FW' => 58, 'WG' => 0], 'starters' => 11];
        $expected = FormationAutoHelper::engineAlignedScore($s);
        verify(FormationAutoHelper::finalFormationScore($s))->equalsWithDelta($expected, 0.001);
    }

    public function testFinalFormationScoreAppliesGapPenalty(): void
    {
        // SIP-0241: score subtracts both the gap penalty and the defensive-vulnerability penalty.
        $s = ['overall' => 62, 'dept' => ['GK' => 45, 'DF' => 30, 'MF' => 32, 'FW' => 74, 'WG' => 0], 'starters' => 11];
        $engine  = FormationAutoHelper::engineAlignedScore($s);
        $penalty = FormationAutoHelper::balancePenalty($s);
        $defVuln = FormationAutoHelper::defensiveVulnerabilityPenalty($s);
        $expected = ($engine - $penalty - $defVuln) * 1.0; // starters=11
        verify(FormationAutoHelper::finalFormationScore($s))->equalsWithDelta($expected, 0.001);
    }

    public function testFinalFormationScoreAppliesOccupancyPenalty(): void
    {
        $full = ['overall' => 54, 'dept' => ['GK' => 52, 'DF' => 52, 'MF' => 52, 'FW' => 52, 'WG' => 0], 'starters' => 11];
        $part = ['overall' => 54, 'dept' => ['GK' => 52, 'DF' => 52, 'MF' => 52, 'FW' => 52, 'WG' => 0], 'starters' => 10];

        $scoreFull = FormationAutoHelper::finalFormationScore($full);
        $scorePart = FormationAutoHelper::finalFormationScore($part);

        // 10/11 squad must score less than 11/11
        verify($scorePart)->lessThan($scoreFull);
        // Ratio must be ~10/11
        verify($scorePart / $scoreFull)->equalsWithDelta(10.0 / 11.0, 0.001);
    }

    public function testFinalFormationScoreOffensiveBeatsUltraOffensive(): void
    {
        $ultraOff = ['overall' => 62, 'dept' => ['GK' => 45, 'DF' => 30, 'MF' => 32, 'FW' => 74, 'WG' => 0], 'starters' => 11];
        $offensive = ['overall' => 57, 'dept' => ['GK' => 50, 'DF' => 48, 'MF' => 51, 'FW' => 65, 'WG' => 0], 'starters' => 11];

        verify(FormationAutoHelper::finalFormationScore($offensive))
            ->greaterThan(FormationAutoHelper::finalFormationScore($ultraOff));
    }

    // -----------------------------------------------------------------------
    // compositeScore backward compat — still uses balancePenalty internally
    // -----------------------------------------------------------------------

    public function testCompositeScoreStillWorksAfterRefactor(): void
    {
        // gap=44, alpha=0.5, tau=20 → penalty=12; overall=62 → composite=50
        $s = ['overall' => 62, 'dept' => ['GK' => 45, 'DF' => 30, 'MF' => 32, 'FW' => 74, 'WG' => 0], 'starters' => 11];
        verify(FormationAutoHelper::compositeScore($s))->equalsWithDelta(50.0, 0.001);
    }

    public function testAutoAssignExcludesYouthPlayersFromSeniorFormation(): void
    {
        $team = Team::findOne(self::TEAM_ID);
        $formation = Formation::findOne(self::FORMATION_ID);

        $result = (new FormationAutoHelper())->autoAssign($formation, $team, '4-4-2', 'balanced');

        verify($result['assigned'])->equals(11);

        $assignedPlayerIds = FormationSlot::find()
            ->select('player_id')
            ->where(['formation_id' => self::FORMATION_ID])
            ->column();

        verify(in_array(self::YOUTH_PLAYER_ID, array_map('intval', $assignedPlayerIds), true))->false();
    }

    public function testFourOneThreeTwoCanBeAssignedAndDetected(): void
    {
        $formation = Formation::findOne(self::FORMATION_ID);
        $team = Team::findOne(self::TEAM_ID);

        $result = (new FormationAutoHelper())->autoAssign(
            $formation,
            $team,
            '4-1-3-2',
            'balanced'
        );

        $this->assertSame(11, $result['assigned']);
        $this->assertSame('4-1-3-2', $result['module']);
        $this->assertSame('4-1-3-2', FormationAutoHelper::detectModule($formation));
    }

    public function testAutoAssignExcludesInjuredPlayersFromSeniorFormation(): void
    {
        $injuredId = 999502;
        Yii::$app->db->createCommand()->update('{{%player}}', [
            'injury_weeks' => 4,
            'injury_type' => 'medio',
        ], ['id' => $injuredId])->execute();

        $team = Team::findOne(self::TEAM_ID);
        $formation = Formation::findOne(self::FORMATION_ID);
        verify($team)->notNull();
        verify($formation)->notNull();

        $result = (new FormationAutoHelper())->autoAssign($formation, $team, '4-4-2', 'balanced');
        $assignedIds = array_map('intval', FormationSlot::find()
            ->select('player_id')
            ->where(['formation_id' => self::FORMATION_ID])
            ->column());

        $this->assertNotContains($injuredId, $assignedIds);
        verify((int) $result['assigned'])->equals(10);
        verify((int) $result['missing'])->equals(1);
    }

    public function testBestFormationRankingPreservesTemplateDepartments(): void
    {
        $team = Team::findOne(self::TEAM_ID);
        $result = (new FormationAutoHelper())->findBestFormation($team);

        $row = null;
        foreach ($result['ranking'] as $candidate) {
            if ($candidate['module'] === '4-4-2') {
                $row = $candidate;
                break;
            }
        }

        verify($row !== null)->true();
        verify($row['strength']['starters'])->equals(11);

        $departments = $row['strength']['dept'];
        $this->assertNotSame(35, (int) $departments['GK'], 'GK must not use the empty-department fallback');
        foreach (['DF', 'MF', 'FW'] as $department) {
            $this->assertGreaterThan(
                35,
                (int) $departments[$department],
                "{$department} must come from its assigned template players"
            );
        }
    }

    public function testTopDisplayScoreResultsKeepsAllRoundedTiesOnly(): void
    {
        $ranking = [
            ['module' => '4-4-2', 'score' => 60.40],
            ['module' => '4-3-3', 'score' => 60.10],
            ['module' => '3-5-2', 'score' => 59.50],
            ['module' => '5-4-1', 'score' => 59.49],
        ];

        $top = FormationAutoHelper::topDisplayScoreResults($ranking);

        $this->assertSame(['4-4-2', '4-3-3', '3-5-2'], array_column($top, 'module'));
    }

    public function testBestFormationIsReadOnlyAndMatchesAppliedFormation(): void
    {
        $team = Team::findOne(self::TEAM_ID);
        $formation = Formation::findOne(self::FORMATION_ID);
        $updatedAt = (int) $formation->getAttribute('updated_at');
        $helper = new FormationAutoHelper();

        $best = $helper->findBestFormation($team);

        verify(FormationSlot::find()->where(['formation_id' => self::FORMATION_ID])->count())->equals('0');
        verify((int) Formation::findOne(self::FORMATION_ID)->getAttribute('updated_at'))->equals($updatedAt);

        $applied = $helper->autoAssign(
            $formation,
            $team,
            $best['module'],
            $best['tactic'],
            'zone',
            1,
            $best['focus']
        );
        verify($applied['assigned'])->equals(11);

        $slots = FormationSlot::find()
            ->with('player')
            ->where(['formation_id' => self::FORMATION_ID])
            ->all();
        verify(FormationStrengthHelper::calculate($formation, $slots))->equals($best['ranking'][0]['strength']);
    }

    public function testWingersCanFillForwardSlotsWithoutDedicatedWgSlots(): void
    {
        Yii::$app->db->createCommand()->delete('{{%player}}', [
            'team_id' => self::TEAM_ID,
            'position' => 'FW',
            'is_youth' => 0,
        ])->execute();
        $this->insertSeniorPlayer(999531, 'WG', 'Left Winger');
        $this->insertSeniorPlayer(999532, 'WG', 'Right Winger');

        $result = (new FormationAutoHelper())->autoAssign(
            Formation::findOne(self::FORMATION_ID),
            Team::findOne(self::TEAM_ID),
            '4-4-2',
            'balanced'
        );

        verify($result['assigned'])->equals(11);
        verify($result['missing'])->equals(0);
        $assigned = array_map('intval', FormationSlot::find()
            ->select('player_id')
            ->where(['formation_id' => self::FORMATION_ID])
            ->column());
        $this->assertContains(999531, $assigned);
        $this->assertContains(999532, $assigned);
    }

    public function testForwardPlayersCannotFillDedicatedWgSlots(): void
    {
        $result = (new FormationAutoHelper())->autoAssign(
            Formation::findOne(self::FORMATION_ID),
            Team::findOne(self::TEAM_ID),
            '4-4-2w',
            'balanced'
        );

        verify($result['assigned'])->equals(9);
        verify($result['missing_by_role']['WG'])->equals(2);
    }

    // -----------------------------------------------------------------------
    // compositeScore — pure-math tests, no DB required
    // -----------------------------------------------------------------------

    public function testCompositeScoreNoPenaltyWhenGapBelowThreshold(): void
    {
        // gap = 65 - 48 = 17, below default τ=20 → no penalty
        $strength = ['overall' => 57, 'dept' => ['GK' => 50, 'DF' => 48, 'MF' => 51, 'FW' => 65, 'WG' => 0], 'starters' => 11];
        verify(FormationAutoHelper::compositeScore($strength))->equals(57.0);
    }

    public function testCompositeScorePenaltyWhenGapExceedsThreshold(): void
    {
        // gap = 74 - 30 = 44; penalty = 0.5 × (44 - 20) = 12; composite = 62 - 12 = 50
        $strength = ['overall' => 62, 'dept' => ['GK' => 45, 'DF' => 30, 'MF' => 32, 'FW' => 74, 'WG' => 0], 'starters' => 11];
        verify(FormationAutoHelper::compositeScore($strength))->equals(50.0);
    }

    public function testCompositeScoreExactlyAtThresholdNoPenalty(): void
    {
        // gap = 20 exactly → max(0, 20-20) = 0 → no penalty
        $strength = ['overall' => 54, 'dept' => ['GK' => 50, 'DF' => 50, 'MF' => 70, 'FW' => 70, 'WG' => 0], 'starters' => 11];
        verify(FormationAutoHelper::compositeScore($strength))->equals(54.0);
    }

    public function testCompositeScoreWgIgnoredInGapCalculation(): void
    {
        // WG=95 must not widen the gap; only GK/DF/MF/FW matter. gap = 65-48 = 17 < 20
        $strength = ['overall' => 57, 'dept' => ['GK' => 50, 'DF' => 48, 'MF' => 51, 'FW' => 65, 'WG' => 95], 'starters' => 11];
        verify(FormationAutoHelper::compositeScore($strength))->equals(57.0);
    }

    public function testCompositeScoreBalancedFormationUnchanged(): void
    {
        // gap = 58 - 52 = 6 < τ → composite == overall
        $strength = ['overall' => 54, 'dept' => ['GK' => 52, 'DF' => 53, 'MF' => 52, 'FW' => 58, 'WG' => 0], 'starters' => 11];
        verify(FormationAutoHelper::compositeScore($strength))->equals(54.0);
    }

    public function testCompositeScoreFallbackWhenFewerThanTwoDeptValuesNonZero(): void
    {
        // Only FW > 0: < 2 values → no penalty, return overall
        $strength = ['overall' => 30, 'dept' => ['GK' => 0, 'DF' => 0, 'MF' => 0, 'FW' => 80, 'WG' => 0], 'starters' => 2];
        verify(FormationAutoHelper::compositeScore($strength))->equals(30.0);
    }

    // -----------------------------------------------------------------------
    // engineAlignedScore — weights MID=35%, ATT=30%, DEF=25%, GK=10%
    // -----------------------------------------------------------------------

    public function testEngineAlignedScoreAppliesEngineWeights(): void
    {
        // GK=50, DF=50, MF=50, FW=50 → 50*(0.10+0.25+0.35+0.30) = 50.0
        $strength = ['overall' => 50, 'dept' => ['GK' => 50, 'DF' => 50, 'MF' => 50, 'FW' => 50, 'WG' => 0], 'starters' => 11];
        verify(FormationAutoHelper::engineAlignedScore($strength))->equalsWithDelta(50.0, 0.001);
    }

    public function testEngineAlignedScoreMidDominanceBeatsAttDominance(): void
    {
        // ultra_off scenario: high FW, low MF/DF
        $ultraOff = ['overall' => 62, 'dept' => ['GK' => 45, 'DF' => 30, 'MF' => 32, 'FW' => 74, 'WG' => 0], 'starters' => 11];
        // mid-heavy: moderate att, strong mid
        $midHeavy = ['overall' => 55, 'dept' => ['GK' => 50, 'DF' => 52, 'MF' => 70, 'FW' => 54, 'WG' => 0], 'starters' => 11];

        verify(FormationAutoHelper::engineAlignedScore($midHeavy))
            ->greaterThan(FormationAutoHelper::engineAlignedScore($ultraOff));
    }

    public function testEngineAlignedScoreIgnoresWg(): void
    {
        // WG=95 must not affect score
        $base = ['overall' => 50, 'dept' => ['GK' => 50, 'DF' => 50, 'MF' => 50, 'FW' => 50, 'WG' => 0], 'starters' => 11];
        $withWg = ['overall' => 50, 'dept' => ['GK' => 50, 'DF' => 50, 'MF' => 50, 'FW' => 50, 'WG' => 95], 'starters' => 11];
        verify(FormationAutoHelper::engineAlignedScore($base))->equalsWithDelta(
            FormationAutoHelper::engineAlignedScore($withWg),
            0.001
        );
    }

    public function testEngineAlignedScoreOffensiveBetterThanUltraOffensiveEngineWeights(): void
    {
        // Offensive (MF=51) should beat ultra_offensive (MF=32) in engine-aligned scoring
        $ultraOff = ['overall' => 62, 'dept' => ['GK' => 45, 'DF' => 30, 'MF' => 32, 'FW' => 74, 'WG' => 0], 'starters' => 11];
        $offensive = ['overall' => 57, 'dept' => ['GK' => 50, 'DF' => 48, 'MF' => 51, 'FW' => 65, 'WG' => 0], 'starters' => 11];

        verify(FormationAutoHelper::engineAlignedScore($offensive))
            ->greaterThan(FormationAutoHelper::engineAlignedScore($ultraOff));
    }

    public function testCompositeScoreOffensiveBetterThanUltraOffensiveWhenDefenseWeak(): void
    {
        $ultraOff = ['overall' => 62, 'dept' => ['GK' => 45, 'DF' => 30, 'MF' => 32, 'FW' => 74, 'WG' => 0], 'starters' => 11];
        $offensive = ['overall' => 57, 'dept' => ['GK' => 50, 'DF' => 48, 'MF' => 51, 'FW' => 65, 'WG' => 0], 'starters' => 11];

        verify(FormationAutoHelper::compositeScore($offensive))
            ->greaterThan(FormationAutoHelper::compositeScore($ultraOff));
    }

    public function testAutoAssignYouthOnlyUsesOnlyYouthPlayers(): void
    {
        $team = Team::findOne(self::TEAM_ID);
        $formation = Formation::findOne(self::FORMATION_ID);

        $result = (new FormationAutoHelper())->autoAssign($formation, $team, '4-4-2', 'balanced', 'zone', 1, '', true);

        $assignedPlayerIds = array_map('intval', FormationSlot::find()
            ->select('player_id')
            ->where(['formation_id' => self::FORMATION_ID])
            ->column());

        verify($result['total_players'])->equals(1);
        verify(in_array(self::YOUTH_PLAYER_ID, $assignedPlayerIds, true))->true();
        foreach ($assignedPlayerIds as $id) {
            verify($id)->equals(self::YOUTH_PLAYER_ID);
        }
    }
}

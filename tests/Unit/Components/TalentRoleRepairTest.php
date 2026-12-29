<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\PlayerAttributeHelper;
use app\components\TalentRoleRepair;
use app\components\TrainingPlayerHelper;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * Issue #87: "Reflexes" is a goalkeeper-only talent. Outfield players can no longer draw or
 * train it, and the ones who own it get a primary talent of their role at the same level.
 */
final class TalentRoleRepairTest extends Unit
{
    private ?Transaction $transaction = null;
    private int $teamId;

    protected function _before(): void
    {
        $this->transaction = Yii::$app->db->beginTransaction();
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'name' => 'Talent87-' . bin2hex(random_bytes(4)), 'budget' => 0, 'user_id' => null,
            'is_cpu' => 1, 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $this->teamId = (int) Yii::$app->db->getLastInsertID();
    }

    protected function _after(): void
    {
        $this->transaction?->rollBack();
        $this->transaction = null;
    }

    /** @param array<string,int> $talents code => level */
    private function player(string $position, array $talents): int
    {
        $db = Yii::$app->db;
        $now = time();
        $db->createCommand()->insert('{{%player}}', [
            'team_id' => $this->teamId, 'is_youth' => 0, 'name' => 'P87 ' . $position, 'position' => $position,
            'age' => 25, 'general_skill' => 50, 'number' => null, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $id = (int) $db->getLastInsertID();
        foreach ($talents as $code => $level) {
            $db->createCommand()->insert('{{%player_talent}}', [
                'player_id' => $id, 'code' => $code, 'level' => $level, 'progress_weeks' => 3,
                'progress_xp' => 0.42, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }

        return $id;
    }

    /** @return array<string,array{level:int,xp:float}> */
    private function talentsOf(int $playerId): array
    {
        $out = [];
        $rows = (new \yii\db\Query())->from('{{%player_talent}}')->where(['player_id' => $playerId])->all();
        foreach ($rows as $r) {
            $out[(string) $r['code']] = ['level' => (int) $r['level'], 'xp' => (float) $r['progress_xp']];
        }
        ksort($out);

        return $out;
    }

    public function testOutfieldDrawNeverOffersReflexesAndGoalkeeperDrawsOnlyIt(): void
    {
        foreach (['DF', 'MF', 'WG', 'FW'] as $position) {
            $this->assertArrayNotHasKey('riflessi', PlayerAttributeHelper::initialTalentWeightsForPosition($position), $position);
        }
        $this->assertSame(['riflessi' => 20], PlayerAttributeHelper::initialTalentWeightsForPosition('GK'));
        $this->assertSame(['riflessi'], PlayerAttributeHelper::pickInitialTalentCodes('GK', 2));
    }

    public function testOutfieldTrainingHasNoReflexesShare(): void
    {
        foreach (['DF', 'MF', 'WG', 'FW'] as $position) {
            $this->assertSame(0, TrainingPlayerHelper::rolePreset($position)['alloc_riflessi'], $position);
            $limited = TrainingPlayerHelper::applyRoleLimits(['alloc_riflessi' => 40, 'alloc_marcatura' => 30], $position);
            $this->assertSame(['alloc_riflessi' => 0, 'alloc_marcatura' => 30], $limited, $position);
        }
        $gk = TrainingPlayerHelper::rolePreset('GK');
        $this->assertSame(50, $gk['alloc_riflessi']);
        $this->assertSame(10, $gk['alloc_calci_piazzati'], 'set pieces also trains skill_cp');
        $this->assertSame(0, $gk['alloc_dribbling']);
        $limited = TrainingPlayerHelper::applyRoleLimits(['alloc_riflessi' => 40, 'alloc_dribbling' => 30, 'alloc_calci_piazzati' => 30], 'GK');
        $this->assertSame(40, $limited['alloc_riflessi']);
        $this->assertSame(0, $limited['alloc_dribbling']);
        $this->assertSame(30, $limited['alloc_calci_piazzati'], 'set pieces also trains skill_cp');
        $this->assertSame(
            ['alloc_creativita', 'alloc_dribbling', 'alloc_velocita', 'alloc_visione', 'alloc_marcatura',
                'alloc_finalizzazione', 'alloc_freddezza', 'alloc_colpo_di_testa'],
            TrainingPlayerHelper::roleBlockedFields('GK')
        );
        $this->assertSame(['alloc_riflessi'], TrainingPlayerHelper::roleBlockedFields('FW'));
    }

    public function testReplacementIsAnUnownedPrimaryTalentOfTheRole(): void
    {
        $this->assertContains(TalentRoleRepair::replacementCode('DF', 7, []), ['marcatura', 'colpo_di_testa']);
        $this->assertSame('colpo_di_testa', TalentRoleRepair::replacementCode('DF', 7, ['marcatura', 'riflessi']));
        $this->assertSame('marcatura', TalentRoleRepair::replacementCode('DF', 8, ['colpo_di_testa']));
        // Both primary talents owned: the next affinity level is used.
        $this->assertSame('velocita', TalentRoleRepair::replacementCode('DF', 9, ['marcatura', 'colpo_di_testa']));
        $this->assertNull(TalentRoleRepair::replacementCode('XX', 9, []));
        // The player id spreads the choice over the primary talents.
        $this->assertNotSame(TalentRoleRepair::replacementCode('FW', 10, []), TalentRoleRepair::replacementCode('FW', 11, []));
    }

    public function testRepairConvertsOutfieldReflexesAndStripsGoalkeeperOutfieldTalents(): void
    {
        $df = $this->player('DF', ['riflessi' => 2, 'marcatura' => 1]);
        $mf = $this->player('MF', ['riflessi' => 1]);
        $gk = $this->player('GK', ['riflessi' => 3, 'dribbling' => 2]);
        $gkNoReflexes = $this->player('GK', ['visione' => 1]);

        $plan = TalentRoleRepair::plan([$df, $mf, $gk, $gkNoReflexes]);
        $this->assertCount(4, $plan);
        $result = TalentRoleRepair::apply($plan);
        $this->assertSame(['converted' => 2, 'removed' => 2], $result);
        // No free Reflexes for the keeper who did not have it.
        $this->assertSame([], $this->talentsOf($gkNoReflexes));

        $this->assertSame([
            'colpo_di_testa' => ['level' => 2, 'xp' => 0.42],
            'marcatura' => ['level' => 1, 'xp' => 0.42],
        ], $this->talentsOf($df));
        $mfTalents = $this->talentsOf($mf);
        $this->assertCount(1, $mfTalents);
        $this->assertContains(array_key_first($mfTalents), ['creativita', 'visione']);
        $this->assertSame(['riflessi' => ['level' => 3, 'xp' => 0.42]], $this->talentsOf($gk));

        // A second run finds nothing left to change.
        $this->assertSame([], TalentRoleRepair::plan([$df, $mf, $gk, $gkNoReflexes]));
    }
}

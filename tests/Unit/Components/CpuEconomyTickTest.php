<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\commands\EconomyController;

/**
 * SIP-0209 #17: the per-team CPU maintenance scope. cpuTeamsQuery() must add an
 * `id` filter only when _cpuTickOnlyTeamId is set, so the same cycle code runs for
 * one team (per-team economy tick) or all teams (null = unchanged).
 */
final class CpuEconomyTickTest extends \Codeception\Test\Unit
{
    private EconomyController $ec;
    private \ReflectionMethod $query;
    private \ReflectionProperty $scope;

    protected function _before(): void
    {
        $this->ec = new EconomyController('economy', \Yii::$app);
        $this->query = new \ReflectionMethod($this->ec, 'cpuTeamsQuery');
        $this->query->setAccessible(true);
        $this->scope = new \ReflectionProperty($this->ec, '_cpuTickOnlyTeamId');
        $this->scope->setAccessible(true);
    }

    public function testDefaultScopeIsNull(): void
    {
        $this->assertNull($this->scope->getValue($this->ec));
    }

    public function testNullScopeQueriesAllCpuTeams(): void
    {
        $this->scope->setValue($this->ec, null);
        /** @var \yii\db\ActiveQuery $q */
        $q = $this->query->invoke($this->ec);
        // andFilterWhere(['id' => null]) is a no-op; retired CPU clubs stay excluded.
        $this->assertSame(['is_cpu' => 1, 'is_active' => 1], $q->where);
    }

    public function testTeamScopeAddsIdFilter(): void
    {
        $this->scope->setValue($this->ec, 23);
        /** @var \yii\db\ActiveQuery $q */
        $q = $this->query->invoke($this->ec);
        // andFilterWhere merges into an AND with the id predicate.
        $this->assertSame(['and', ['is_cpu' => 1, 'is_active' => 1], ['id' => 23]], $q->where);
        // Upstream (orchestrator endpoint + actionCpuEconomyTick findOne) guarantees
        // the scope is a real team id > 0, so andFilterWhere never sees a stray 0.
    }
}

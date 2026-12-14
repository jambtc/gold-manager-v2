<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

use app\commands\EconomyController;
use app\models\Player;
use app\models\PlayerPool;
use Yii;

/**
 * SIP-0292: a share of newly generated free agents must be "luxury" entries
 * (higher OVR, veteran age) instead of all of them being capped rookies.
 */
final class PlayerPoolLuxuryGenerationTest extends \Codeception\Test\Unit
{
    private EconomyController $ec;
    private \ReflectionMethod $maintainPlayerPool;
    private ?string $previousPercent = null;

    protected function _before(): void
    {
        $this->ec = new EconomyController('economy', Yii::$app);
        $this->maintainPlayerPool = new \ReflectionMethod($this->ec, 'maintainPlayerPool');
        $this->previousPercent = getenv('GM_TRANSFER_POOL_LUXURY_PERCENT') ?: null;
    }

    protected function _after(): void
    {
        if ($this->previousPercent === null) {
            putenv('GM_TRANSFER_POOL_LUXURY_PERCENT');
        } else {
            putenv('GM_TRANSFER_POOL_LUXURY_PERCENT=' . $this->previousPercent);
        }
    }

    public function testFullLuxuryPercentProducesOnlyHighOvrFreeAgents(): void
    {
        putenv('GM_TRANSFER_POOL_LUXURY_PERCENT=100');

        $before = (int) PlayerPool::find()->max('id');
        $currentFreeAgents = $this->currentFreeAgentCount();
        $result = $this->maintainPlayerPool->invoke($this->ec, $currentFreeAgents + 5);
        $this->assertSame(5, $result['generated']);

        $newRows = PlayerPool::find()->where(['>', 'id', $before])->all();
        $this->assertCount(5, $newRows);

        foreach ($newRows as $row) {
            $player = Player::findOne((int) $row->player_id);
            $this->assertNotNull($player);
            $this->assertGreaterThanOrEqual(58, (int) $player->general_skill, 'luxury entry must clear the old 60 cap range');
            $this->assertLessThanOrEqual(80, (int) $player->general_skill);
            $this->assertGreaterThanOrEqual(24, (int) $player->age, 'luxury entries read as veterans, not 17-21yo rookies');
            $this->assertLessThanOrEqual(33, (int) $player->age);
        }

        $this->cleanupGenerated($newRows);
    }

    public function testZeroLuxuryPercentKeepsLegacyRookieRange(): void
    {
        putenv('GM_TRANSFER_POOL_LUXURY_PERCENT=0');

        $before = (int) PlayerPool::find()->max('id');
        $currentFreeAgents = $this->currentFreeAgentCount();
        $result = $this->maintainPlayerPool->invoke($this->ec, $currentFreeAgents + 5);
        $this->assertSame(5, $result['generated']);

        $newRows = PlayerPool::find()->where(['>', 'id', $before])->all();
        $this->assertCount(5, $newRows);

        foreach ($newRows as $row) {
            $player = Player::findOne((int) $row->player_id);
            $this->assertNotNull($player);
            $this->assertLessThanOrEqual(60, (int) $player->general_skill, 'without the luxury quota, the legacy 60 cap must hold');
            $this->assertGreaterThanOrEqual(17, (int) $player->age);
            $this->assertLessThanOrEqual(21, (int) $player->age);
        }

        $this->cleanupGenerated($newRows);
    }

    private function currentFreeAgentCount(): int
    {
        return (int) PlayerPool::find()
            ->alias('pp')
            ->innerJoin(['p' => Player::tableName()], 'p.id = pp.player_id')
            ->where(['p.team_id' => null])
            ->andWhere(['>', 'pp.expires_at', time()])
            ->count();
    }

    /** @param PlayerPool[] $rows */
    private function cleanupGenerated(array $rows): void
    {
        $playerIds = array_map(static fn(PlayerPool $row): int => (int) $row->player_id, $rows);
        $poolIds = array_map(static fn(PlayerPool $row): int => (int) $row->id, $rows);
        PlayerPool::deleteAll(['id' => $poolIds]);
        Player::deleteAll(['id' => $playerIds]);
    }
}

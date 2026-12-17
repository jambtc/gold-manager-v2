<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

use app\commands\EconomyController;
use app\components\FreeAgentGenerator;
use app\models\Player;
use app\models\PlayerPool;
use app\models\Team;
use Yii;

/**
 * SIP-0302: one pool size for every job, free agents in three OVR bands, and CPU rosters
 * refilled without touching the pool.
 */
final class PlayerPoolMaintenanceTest extends \Codeception\Test\Unit
{
    private const CPU_TEAM_ID = 99761;
    private const BOUND_KEYS = ['GM_TRANSFER_POOL_MIN_PLAYERS', 'GM_TRANSFER_POOL_TARGET_PLAYERS', 'GM_TRANSFER_POOL_MAX_PLAYERS'];

    private EconomyController $_ec;
    /** @var array<string,string|false> */
    private array $_previousEnv = [];
    private \yii\db\Transaction $_tx;

    protected function _before(): void
    {
        foreach (self::BOUND_KEYS as $key) {
            $this->_previousEnv[$key] = getenv($key);
            putenv($key);
        }
        // Rolled back in _after(): the pool is emptied to start from a known size.
        $this->_tx = Yii::$app->db->beginTransaction();
        PlayerPool::deleteAll();
        $this->_ec = new EconomyController('economy', Yii::$app);
    }

    protected function _after(): void
    {
        $this->_tx->rollBack();
        foreach ($this->_previousEnv as $key => $value) {
            putenv($value === false ? $key : "$key=$value");
        }
    }

    public function testScheduledRefreshKeepsTheSameBoundsAsTheOtherJobs(): void
    {
        $refresh = new \ReflectionMethod($this->_ec, 'actionGenerateYouth');
        $this->assertNull($refresh->getParameters()[0]->getDefaultValue(), 'no forced target: it used to cut the pool to 50');

        $this->assertSame(['generated' => 110, 'pool' => 110], $this->maintain());
        $this->assertSame(['generated' => 0, 'pool' => 110], $this->maintain());
    }

    public function testOverflowIsCutToTheMaximum(): void
    {
        $this->maintain(150);
        $this->assertSame(['generated' => 0, 'pool' => 140], $this->maintain());
    }

    public function testGeneratedPoolFollowsTheBands(): void
    {
        $this->maintain(50);

        $byBand = [];
        foreach (PlayerPool::find()->with('player')->all() as $row) {
            $band = match (true) {
                (int) $row->player->age <= 21 => FreeAgentGenerator::BAND_PROSPECT,
                $row->player->getNaturalOverall() > 65 => FreeAgentGenerator::BAND_TOP,
                default => 'ready or 65',
            };
            $byBand[$band] = ($byBand[$band] ?? 0) + 1;
            $this->assertGreaterThan(0, (int) $row->asking_fee);
            $this->assertGreaterThan(0, (int) $row->salary_ask);
            $this->assertGreaterThan((int) $row->available_since, (int) $row->expires_at);
        }

        $this->assertSame(20, $byBand[FreeAgentGenerator::BAND_PROSPECT]);
        $this->assertGreaterThan(0, $byBand[FreeAgentGenerator::BAND_TOP] ?? 0);
        $this->assertLessThanOrEqual(10, $byBand[FreeAgentGenerator::BAND_TOP]);
    }

    public function testCpuRosterIsRefilledWithoutTakingFreeAgents(): void
    {
        $this->maintain(20);
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'id' => self::CPU_TEAM_ID, 'name' => '_test_pool_cpu_', 'budget' => 50_000_000,
            'is_cpu' => 1, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        (new \ReflectionProperty($this->_ec, '_cpuTickOnlyTeamId'))->setValue($this->_ec, self::CPU_TEAM_ID);

        $filled = (new \ReflectionMethod($this->_ec, 'maintainCpuRosters'))->invoke($this->_ec, 18);

        $this->assertSame(18, $filled);
        $this->assertSame(18, (int) Player::find()->where(['team_id' => self::CPU_TEAM_ID])->count());
        $this->assertSame(20, (int) PlayerPool::find()->count());
        $this->assertSame(50_000_000, (int) Team::findOne(self::CPU_TEAM_ID)->budget);
    }

    /** @return array{generated:int,pool:int} */
    private function maintain(?int $target = null): array
    {
        return (new \ReflectionMethod($this->_ec, 'maintainPlayerPool'))->invoke($this->_ec, $target);
    }
}

<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchEngine;
use app\models\Fixture;
use app\models\MatchState;
use Codeception\Test\Unit;
use Yii;

final class MatchEngineTickLockTest extends Unit
{
    public function testContendedLockDoesNotInitializeState(): void
    {
        $fixture = new Fixture(['id' => -random_int(1, 100000000)]);
        $lock = 'gm.match.tick.' . $fixture->id;
        $config = require dirname(__DIR__, 3) . '/config/test_db.php';
        // Codeception shares PDOs between Yii connections; contention needs a real second session.
        $other = new \PDO($config['dsn'], $config['username'], $config['password']);
        self::assertSame('gold_manager_test', $other->query('SELECT DATABASE()')->fetchColumn());
        self::assertNotSame(
            (int) Yii::$app->db->createCommand('SELECT CONNECTION_ID()')->queryScalar(),
            (int) $other->query('SELECT CONNECTION_ID()')->fetchColumn()
        );
        $engine = $this->engineWithFinishedState(0);
        try {
            $acquire = $other->prepare('SELECT GET_LOCK(?, 0)');
            $acquire->execute([$lock]);
            self::assertSame(1, (int) $acquire->fetchColumn());
            self::assertSame([], $engine->advanceTick($fixture));
            self::assertSame(0, $engine->stateReads);
        } finally {
            $release = $other->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lock]);
        }
    }

    /** @dataProvider clockVersions */
    public function testLegacyAndVersionedTicksReleaseSharedLock(int $version): void
    {
        $fixture = new Fixture(['id' => -random_int(1, 100000000)]);
        $lock = 'gm.match.tick.' . $fixture->id;
        $engine = $this->engineWithFinishedState($version);
        self::assertSame([], $engine->advanceTick($fixture));
        self::assertGreaterThan(0, $engine->stateReads);
        self::assertSame(1, (int) Yii::$app->db->createCommand('SELECT IS_FREE_LOCK(:lock)', [':lock' => $lock])->queryScalar());
    }

    public function testInitializationErrorReleasesSharedLock(): void
    {
        $fixture = new Fixture(['id' => -random_int(1, 100000000)]);
        $lock = 'gm.match.tick.' . $fixture->id;
        $engine = new class extends MatchEngine {
            protected function ensureState(Fixture $fixture): MatchState
            {
                throw new \RuntimeException('Test initialization failure');
            }
        };
        try {
            $engine->advanceTick($fixture);
            self::fail('Initialization failure must propagate');
        } catch (\RuntimeException $error) {
            self::assertSame('Test initialization failure', $error->getMessage());
        }
        self::assertSame(1, (int) Yii::$app->db->createCommand('SELECT IS_FREE_LOCK(:lock)', [':lock' => $lock])->queryScalar());
    }

    public static function clockVersions(): array
    {
        return [[0], [1]];
    }

    /** @dataProvider clockVersions */
    public function testPhpCannotSkipPendingGoEffects(int $version): void
    {
        $fixture = new Fixture(['id' => -random_int(1, 100000000)]);
        $state = new class (['fixture_id' => $fixture->id, 'phase' => 'finished',
            'clock_version' => $version, 'pending_tick_effects' => '{}']) extends MatchState {
            public function attributes(): array
            {
                return array_values(array_unique(array_merge(parent::attributes(), ['pending_tick_effects'])));
            }
        };
        $engine = new class ($state) extends MatchEngine {
            public function __construct(private MatchState $state)
            {
                parent::__construct();
            }

            protected function ensureState(Fixture $fixture): MatchState
            {
                return $this->state;
            }
        };
        try {
            $engine->advanceTick($fixture);
            self::fail('PHP must not advance past a pending Go plan');
        } catch (\RuntimeException $error) {
            self::assertSame('Pending Go tick effects must be consumed by the Go engine', $error->getMessage());
        }
        self::assertSame(1, (int) Yii::$app->db->createCommand(
            'SELECT IS_FREE_LOCK(:lock)',
            [':lock' => 'gm.match.tick.' . $fixture->id]
        )->queryScalar());
    }

    /** @return MatchEngine&object{stateReads: int} */
    private function engineWithFinishedState(int $version): MatchEngine
    {
        return new class ($version) extends MatchEngine {
            public int $stateReads = 0;

            public function __construct(private int $version)
            {
                parent::__construct();
            }

            protected function ensureState(Fixture $fixture): MatchState
            {
                $this->stateReads++;
                return new MatchState([
                    'fixture_id' => $fixture->id,
                    'phase' => 'finished',
                    'clock_version' => $this->version,
                ]);
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\SeasonHelper;
use app\models\ClubInfrastructure;
use app\models\Stadium;
use app\models\Team;
use app\models\TeamTransaction;
use Codeception\Test\Unit;
use Yii;
use yii\base\Event;
use yii\base\ModelEvent;
use yii\db\Transaction;

final class InfrastructureUpgradeAtomicityTest extends Unit
{
    private ?Transaction $_transaction = null;
    private int $_teamId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'name' => 'Upgrade atomicity ' . bin2hex(random_bytes(6)),
            'is_cpu' => 1, 'is_active' => 0, 'budget' => 1000000,
            'season_upgrades_season' => SeasonHelper::currentSeason(),
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $this->_teamId = (int) Yii::$app->db->getLastInsertID();
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    private function building(string $type): ClubInfrastructure
    {
        $building = new ClubInfrastructure(['team_id' => $this->_teamId, 'type' => $type, 'level' => 0]);
        $this->assertTrue($building->save(false));
        return ClubInfrastructure::findOne($building->id);
    }

    private function stadium(): Stadium
    {
        $stadium = new Stadium(['team_id' => $this->_teamId, 'name' => 'Atomicity stadium', 'level' => 1, 'capacity' => 10000, 'upgrade_cost' => 100000]);
        $this->assertTrue($stadium->save(false));
        return Stadium::findOne($stadium->id);
    }

    private function assertWallet(int $budget, int $ledger, int $facilities, int $stadiums = 0, int $amenities = 0): void
    {
        $team = Team::findOne($this->_teamId);
        $this->assertSame($budget, (int) $team->budget);
        $this->assertSame($ledger, (int) TeamTransaction::find()->where(['team_id' => $this->_teamId])->sum('amount'));
        $this->assertSame($facilities, (int) $team->facility_upgrades);
        $this->assertSame($stadiums, (int) $team->stadium_upgrades);
        $this->assertSame($amenities, (int) $team->stadium_amenity_upgrades);
    }

    public function testStaleTeamsCannotLoseDebitsOrFacilityCounts(): void
    {
        $medical = $this->building('medical_center');
        $physio = $this->building('physio_room');
        $this->assertNotSame($medical->team, $physio->team);
        $this->assertTrue($medical->startConstruction());
        $this->assertTrue($physio->startConstruction());
        $this->assertWallet(910000, -90000, 2);
        $this->assertTrue($medical->isUnderConstruction());
        $this->assertTrue($physio->isUnderConstruction());
    }

    public function testDifferentGroupsPreserveEachOthersCounts(): void
    {
        $stadium = $this->stadium();
        $parking = $this->building('parking');
        $medical = $this->building('medical_center');
        $this->assertInstanceOf(Team::class, $stadium->team);
        $this->assertInstanceOf(Team::class, $parking->team);
        $this->assertInstanceOf(Team::class, $medical->team);
        $this->assertTrue($stadium->startConstruction());
        $this->assertTrue($parking->startConstruction());
        $this->assertTrue($medical->startConstruction());
        $this->assertWallet(790000, -210000, 1, 1, 1);
    }

    /** @dataProvider assetProvider */
    public function testDuplicateStaleAssetCannotStartTwice(bool $stadium): void
    {
        $first = $stadium ? $this->stadium() : $this->building('medical_center');
        $second = $first::findOne($first->id);
        $this->assertInstanceOf(Team::class, $first->team);
        $this->assertInstanceOf(Team::class, $second->team);
        $this->assertTrue($first->startConstruction());
        $this->assertFalse($second->startConstruction());
        $this->assertWallet($stadium ? 900000 : 950000, $stadium ? -100000 : -50000, $stadium ? 0 : 1, $stadium ? 1 : 0);
    }

    public static function assetProvider(): array
    {
        return [[false], [true]];
    }

    public function testBudgetIsCheckedFromDatabaseNotCachedRelation(): void
    {
        $medical = $this->building('medical_center');
        $this->assertInstanceOf(Team::class, $medical->team);
        Team::updateAll(['budget' => 49999], ['id' => $this->_teamId]);
        $this->assertFalse($medical->startConstruction());
        $this->assertWallet(49999, 0, 0);
    }

    public function testCapCannotBeExceededByStaleInstances(): void
    {
        Team::updateAll(['facility_upgrades' => 3], ['id' => $this->_teamId]);
        $medical = $this->building('medical_center');
        $physio = $this->building('physio_room');
        $this->assertInstanceOf(Team::class, $medical->team);
        $this->assertInstanceOf(Team::class, $physio->team);
        $this->assertTrue($medical->startConstruction());
        $this->assertFalse($physio->startConstruction());
        $this->assertWallet(950000, -50000, 4);
    }

    public function testCounterConsumptionUsesCurrentStateAcrossGroupsAndSeasonReset(): void
    {
        Team::updateAll(['facility_upgrades' => 4, 'stadium_upgrades' => 2, 'academy_upgrades' => 2, 'stadium_amenity_upgrades' => 3], ['id' => $this->_teamId]);
        $first = Team::findOne($this->_teamId);
        $second = Team::findOne($this->_teamId);
        $season = SeasonHelper::currentSeason() + 1;
        $this->assertTrue($first->consumeSeasonUpgrade($season, Team::UPGRADE_GROUP_FACILITY));
        $this->assertTrue($second->consumeSeasonUpgrade($season, Team::UPGRADE_GROUP_STADIUM));
        $this->assertWallet(1000000, 0, 1, 1);
        $this->assertSame(0, (int) Team::findOne($this->_teamId)->academy_upgrades);
    }

    public function testStandaloneCounterRejectsStaleCapConsumption(): void
    {
        Team::updateAll(['facility_upgrades' => 3], ['id' => $this->_teamId]);
        $first = Team::findOne($this->_teamId);
        $second = Team::findOne($this->_teamId);
        $season = SeasonHelper::currentSeason();
        $this->assertTrue($first->consumeSeasonUpgrade($season, Team::UPGRADE_GROUP_FACILITY));
        $this->assertFalse($second->consumeSeasonUpgrade($season, Team::UPGRADE_GROUP_FACILITY));
        $this->assertWallet(1000000, 0, 4);
    }

    /** @dataProvider assetProvider */
    public function testExactBudgetCanStartWithoutNegativeWallet(bool $stadium): void
    {
        $asset = $stadium ? $this->stadium() : $this->building('medical_center');
        $cost = $stadium ? 100000 : 50000;
        Team::updateAll(['budget' => $cost], ['id' => $this->_teamId]);
        $this->assertTrue($asset->startConstruction());
        $this->assertWallet(0, -$cost, $stadium ? 0 : 1, $stadium ? 1 : 0);
    }

    public function testExpiredConstructionAndPendingDemolitionCannotBeOverwritten(): void
    {
        $building = $this->building('medical_center');
        ClubInfrastructure::updateAll(['build_ends_at' => time() - 1], ['id' => $building->id]);
        $this->assertFalse($building->startConstruction());
        ClubInfrastructure::updateAll(['build_ends_at' => null, 'demolition_ends_at' => time() - 1], ['id' => $building->id]);
        $this->assertFalse($building->startConstruction());
        $stadium = $this->stadium();
        Stadium::updateAll(['construction_ends_at' => time() - 1], ['id' => $stadium->id]);
        $this->assertFalse($stadium->startConstruction());
        $this->assertWallet(1000000, 0, 0);
    }

    public function testMaximumAndUndefinedStadiumPriceCannotStart(): void
    {
        $building = $this->building('medical_center');
        ClubInfrastructure::updateAll(['level' => ClubInfrastructure::getMaxLevel('medical_center')], ['id' => $building->id]);
        $this->assertFalse($building->startConstruction());
        $stadium = $this->stadium();
        Stadium::updateAll(['upgrade_cost' => 0], ['id' => $stadium->id]);
        $this->assertFalse($stadium->startConstruction());
        $this->assertWallet(1000000, 0, 0);
    }

    /** @dataProvider failureProvider */
    public function testPersistenceFailureRollsBackWholeUpgrade(bool $stadium, string $stage): void
    {
        $asset = $stadium ? $this->stadium() : $this->building('medical_center');
        $class = match ($stage) {
            'wallet' => Team::class,
            'ledger' => TeamTransaction::class,
            default => $asset::class,
        };
        $eventName = $stage === 'ledger' ? TeamTransaction::EVENT_BEFORE_INSERT : $class::EVENT_BEFORE_UPDATE;
        $handler = static function (ModelEvent $event): void {
            $event->isValid = false;
        };
        Event::on($class, $eventName, $handler);
        try {
            try {
                $result = $asset->startConstruction();
                $this->assertFalse($result, 'A rejected persistence hook cannot report success');
            } catch (\RuntimeException) {
                // A failed write may surface as an exception, but cannot partially commit.
            }
        } finally {
            Event::off($class, $eventName, $handler);
        }
        $this->assertWallet(1000000, 0, 0);
        $asset->refresh();
        $this->assertFalse($asset->isUnderConstruction());
    }

    public static function failureProvider(): array
    {
        return [[false, 'wallet'], [false, 'ledger'], [false, 'asset'], [true, 'wallet'], [true, 'ledger'], [true, 'asset']];
    }

    // ── DEP-06: demolition start/completion and stadium rename ───────────────

    public function testStaleDemolitionCannotStartTwice(): void
    {
        $building = $this->building('medical_center');
        ClubInfrastructure::updateAll(['level' => 1], ['id' => $building->id]);
        $first = ClubInfrastructure::findOne($building->id);
        $second = ClubInfrastructure::findOne($building->id);
        $this->assertTrue($first->startDemolition());
        $this->assertFalse($second->startDemolition());
    }

    public function testStaleDemolitionCompletionCannotDoubleRefund(): void
    {
        $building = $this->building('medical_center');
        ClubInfrastructure::updateAll(['level' => 1, 'demolition_ends_at' => time() - 1], ['id' => $building->id]);
        $first = ClubInfrastructure::findOne($building->id);
        $second = ClubInfrastructure::findOne($building->id);

        $refund = $first->checkAndCompleteDemolition();

        $this->assertSame(20000, $refund);
        $this->assertFalse($second->checkAndCompleteDemolition());
        $this->assertWallet(1020000, 20000, 0);
        $this->assertSame(0, (int) ClubInfrastructure::findOne($building->id)->level);
    }

    /** @dataProvider demolitionFailureProvider */
    public function testDemolitionCompletionPersistenceFailureRollsBackRefund(string $stage): void
    {
        $building = $this->building('medical_center');
        ClubInfrastructure::updateAll(['level' => 1, 'demolition_ends_at' => time() - 1], ['id' => $building->id]);
        $class = match ($stage) {
            'wallet' => Team::class,
            'ledger' => TeamTransaction::class,
            default => ClubInfrastructure::class,
        };
        $eventName = $stage === 'ledger' ? TeamTransaction::EVENT_BEFORE_INSERT : $class::EVENT_BEFORE_UPDATE;
        $handler = static function (ModelEvent $event): void {
            $event->isValid = false;
        };
        Event::on($class, $eventName, $handler);
        try {
            try {
                $result = $building->checkAndCompleteDemolition();
                $this->assertFalse($result, 'A rejected persistence hook cannot report success');
            } catch (\RuntimeException) {
                // A failed write may surface as an exception, but cannot partially commit.
            }
        } finally {
            Event::off($class, $eventName, $handler);
        }
        $this->assertWallet(1000000, 0, 0);
        $building->refresh();
        $this->assertSame(1, (int) $building->level);
        $this->assertNotNull($building->demolition_ends_at);
    }

    public static function demolitionFailureProvider(): array
    {
        return [['wallet'], ['ledger'], ['asset']];
    }

    public function testStaleRenameCannotDoubleCharge(): void
    {
        $first = $this->stadium();
        $second = Stadium::findOne($first->id);
        $this->assertInstanceOf(Team::class, $first->team);
        $this->assertInstanceOf(Team::class, $second->team);
        $this->assertTrue($first->rename('First Name', $first->team));
        $this->assertFalse($second->rename('Second Name', $second->team));
        $this->assertWallet(950000, -50000, 0);
        $this->assertSame('First Name', Stadium::findOne($first->id)->name);
    }

    public function testRenameRejectsMismatchedTeam(): void
    {
        $stadium = $this->stadium();
        $foreignTeam = new Team(['name' => 'Rename foreign ' . bin2hex(random_bytes(6)), 'is_cpu' => 1, 'is_active' => 0, 'budget' => 1000000]);
        $this->assertTrue($foreignTeam->save(false));

        $this->assertFalse($stadium->rename('Should not apply', $foreignTeam));
        $this->assertWallet(1000000, 0, 0);
    }

    /** @dataProvider renameFailureProvider */
    public function testRenamePersistenceFailureRollsBackDebit(string $stage): void
    {
        $stadium = $this->stadium();
        $class = match ($stage) {
            'wallet' => Team::class,
            'ledger' => TeamTransaction::class,
            default => Stadium::class,
        };
        $eventName = $stage === 'ledger' ? TeamTransaction::EVENT_BEFORE_INSERT : $class::EVENT_BEFORE_UPDATE;
        $handler = static function (ModelEvent $event): void {
            $event->isValid = false;
        };
        Event::on($class, $eventName, $handler);
        try {
            try {
                $result = $stadium->rename('Renamed', $stadium->team);
                $this->assertFalse($result, 'A rejected persistence hook cannot report success');
            } catch (\RuntimeException) {
                // A failed write may surface as an exception, but cannot partially commit.
            }
        } finally {
            Event::off($class, $eventName, $handler);
        }
        $this->assertWallet(1000000, 0, 0);
        $stadium->refresh();
        $this->assertNotSame('Renamed', $stadium->name);
        $this->assertNull($stadium->name_changed_at);
    }

    public static function renameFailureProvider(): array
    {
        return [['wallet'], ['ledger'], ['asset']];
    }
}

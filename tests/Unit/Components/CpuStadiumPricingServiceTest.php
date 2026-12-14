<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CpuStadiumPricingService;
use app\models\Competition;
use app\models\Stadium;
use app\models\Team;
use Yii;

/**
 * SIP-0209 — CPU competitive ticket pricing: tier/level calibration (pure) and the
 * DB-backed run() that repriced only-when-changed (idempotent).
 */
final class CpuStadiumPricingServiceTest extends \Codeception\Test\Unit
{
    private const COMP    = 990101;
    private const CPU     = 990102;
    private const STADIUM = 990103;

    // ── targetPrice (pure calibration) ──────────────────────────────────────

    public function testTierOrderingHigherDivisionCostsMore(): void
    {
        $a = CpuStadiumPricingService::targetPrice(Competition::TIER_A, 1);
        $b = CpuStadiumPricingService::targetPrice(Competition::TIER_B, 1);
        $c = CpuStadiumPricingService::targetPrice(Competition::TIER_C, 1);

        $this->assertGreaterThan($b, $a);
        $this->assertGreaterThan($c, $b);
        // All clearly above the seeded static default (15).
        $this->assertGreaterThan(15, $c);
    }

    public function testLevelRaisesPrice(): void
    {
        $l1 = CpuStadiumPricingService::targetPrice(Competition::TIER_B, 1);
        $l5 = CpuStadiumPricingService::targetPrice(Competition::TIER_B, 5);

        $this->assertSame(
            $l1 + 4 * CpuStadiumPricingService::LEVEL_STEP,
            $l5
        );
    }

    public function testClampedToRealisticBounds(): void
    {
        // Absurd level cannot exceed the realistic CPU ceiling (below the human cap of 200).
        $this->assertSame(
            CpuStadiumPricingService::MAX_PRICE,
            CpuStadiumPricingService::targetPrice(Competition::TIER_A, 999)
        );
        // Unknown tier falls back to the tier-B base, never below the floor.
        $this->assertGreaterThanOrEqual(
            CpuStadiumPricingService::MIN_PRICE,
            CpuStadiumPricingService::targetPrice(999, 1)
        );
    }

    // ── run() (DB-backed, idempotent) ───────────────────────────────────────

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP, 'name' => 'Serie Test Pricing', 'season' => 1,
            'type' => 'league', 'tier' => Competition::TIER_A,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%team}}', [
            'id' => self::CPU, 'user_id' => null, 'is_cpu' => 1, 'name' => '_pricing_cpu',
            'budget' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%standing}}', [
            'competition_id' => self::COMP, 'team_id' => self::CPU,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%stadium}}', [
            'id' => self::STADIUM, 'team_id' => self::CPU, 'name' => '_pricing_stadium',
            'capacity' => 10000, 'level' => 3, 'ticket_price' => 15,
            'friendly_ticket_price' => 10, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testRunSetsTierLevelPriceAndIsIdempotent(): void
    {
        $team = Team::findOne(self::CPU);
        $this->assertNotNull($team);

        $expected = CpuStadiumPricingService::targetPrice(Competition::TIER_A, 3); // 45 + 2*6 = 57

        $updated = CpuStadiumPricingService::run([$team]);
        $this->assertSame(1, $updated);
        $this->assertSame($expected, (int) Stadium::findOne(self::STADIUM)->ticket_price);

        // Second pass: price already at target → no write.
        $team->refresh();
        $again = CpuStadiumPricingService::run([$team]);
        $this->assertSame(0, $again);
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%stadium}}', ['id' => self::STADIUM])->execute();
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => self::COMP])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::CPU])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP])->execute();
    }
}

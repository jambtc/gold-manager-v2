<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\commands\EconomyController;
use app\models\Competition;
use Codeception\Test\Unit;
use ReflectionMethod;
use Yii;

final class SeasonPromotionCountryTest extends Unit
{
    private const SOURCE_ID = 998601;
    private const TARGET_ID = 998602;
    private const FOREIGN_ID = 998603;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        foreach ([
            [self::SOURCE_ID, '_promotion_it_c', 'IT', Competition::TIER_C, 1],
            // Target league may already have rolled over before source league.
            [self::TARGET_ID, '_promotion_it_b', 'IT', Competition::TIER_B, 2],
            [self::FOREIGN_ID, '_promotion_gb_b', 'GB', Competition::TIER_B, 1],
        ] as [$id, $name, $country, $tier, $season]) {
            Yii::$app->db->createCommand()->insert('{{%competition}}', [
                'id' => $id,
                'name' => $name,
                'season' => $season,
                'type' => Competition::TYPE_LEAGUE,
                'country_code' => $country,
                'tier' => $tier,
                'group_number' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testPromotionNeverCrossesCountryWhenTargetSeasonAlreadyAdvanced(): void
    {
        $source = Competition::findOne(self::SOURCE_ID);
        self::assertNotNull($source);

        $method = new ReflectionMethod(EconomyController::class, 'findTargetCompetition');
        $target = $method->invoke(
            new EconomyController('economy', Yii::$app),
            $source,
            Competition::TIER_B
        );

        self::assertInstanceOf(Competition::class, $target);
        self::assertSame(self::TARGET_ID, (int) $target->id);
        self::assertSame('IT', (string) $target->country_code);
    }

    private function cleanup(): void
    {
        Yii::$app->db->createCommand()->delete('{{%competition}}', [
            'id' => [self::SOURCE_ID, self::TARGET_ID, self::FOREIGN_ID],
        ])->execute();
    }
}

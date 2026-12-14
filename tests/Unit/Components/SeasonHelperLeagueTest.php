<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\SeasonHelper;
use Yii;

/**
 * SIP-0217 Fase B (§3/§4) — the "current season" is anchored on the LEAGUE backbone:
 * currentLeagueSeason() picks the highest `type = league` season and a higher-numbered cup
 * competition must NOT perturb it. currentSeason() delegates to the same source.
 */
final class SeasonHelperLeagueTest extends \Codeception\Test\Unit
{
    private const LEAGUE = 990401;
    private const CUP    = 990402;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        // League at a very high season, above any fixture data already present.
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::LEAGUE, 'name' => '_sh_league', 'season' => 990,
            'type' => 'league', 'tier' => 1, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        // A cup with an EVEN HIGHER season number — must be ignored by the league anchor.
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::CUP, 'name' => '_sh_cup', 'season' => 995,
            'type' => 'cup', 'tier' => 1, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testCurrentLeagueSeasonIgnoresHigherCup(): void
    {
        $this->assertSame(990, SeasonHelper::currentLeagueSeason());
    }

    public function testCurrentSeasonDelegatesToLeague(): void
    {
        $this->assertSame(SeasonHelper::currentLeagueSeason(), SeasonHelper::currentSeason());
        $this->assertSame(990, SeasonHelper::currentSeason());
    }

    private function cleanup(): void
    {
        Yii::$app->db->createCommand()->delete('{{%competition}}', ['id' => [self::LEAGUE, self::CUP]])->execute();
    }
}

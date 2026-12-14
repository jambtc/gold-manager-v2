<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\{FixtureLiveDataService, KitPaletteResolver, MatchKitService};
use app\models\{Competition, Fixture, MatchState, Team};
use Codeception\Test\Unit;
use Yii;

final class MatchKitServiceTest extends Unit
{
    private function fixture(): array
    {
        $home = new Team(['name' => '_kit_home', 'color_left' => '#DC2626', 'color_right' => '#FFFFFF']);
        $away = new Team(['name' => '_kit_away', 'color_left' => '#FFFFFF', 'color_right' => '#DC2626']);
        self::assertTrue($home->save(false)); self::assertTrue($away->save(false));
        $competition = new Competition(['name' => '_kit_test', 'type' => 'friendly', 'season' => 1, 'tier' => 'C', 'country_code' => 'IT']);
        self::assertTrue($competition->save(false));
        $fixture = new Fixture(['home_team_id' => $home->id, 'away_team_id' => $away->id,
            'competition_id' => $competition->id, 'match_date' => time(), 'status' => 'playing']);
        self::assertTrue($fixture->save(false));
        $state = new MatchState(['fixture_id' => $fixture->id, 'phase' => 'first_half']);
        self::assertTrue($state->save(false));
        return [$fixture, $state, $home];
    }

    public function testKickoffSnapshotIsIdempotentAndSurvivesCrestChange(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$fixture, $state, $home] = $this->fixture();
            MatchKitService::freeze($fixture, $state);
            $raw = $state->kit_snapshot;
            $original = MatchKitService::palette($fixture, $state);
            self::assertTrue($original['away']['is_alternate']);
            $home->color_left = '#000000'; $home->color_right = '#FACC15'; $home->save(false);
            $fixture->refresh();
            MatchKitService::freeze($fixture, $state);
            self::assertSame($raw, $state->kit_snapshot);
            self::assertSame($original, MatchKitService::palette($fixture, $state));
            $payload = FixtureLiveDataService::getFormationsPayload((int) $fixture->id);
            self::assertSame($original['home'], $payload['home']['kit']);
            self::assertSame($original['gk']['away'], $payload['away']['goalkeeper_kit']);
            self::assertSame('#DC2626', $payload['home']['color_left']);
        } finally { $tx->rollBack(); }
    }

    public function testHistoricalFixtureWithoutSnapshotAndMalformedColorsAreSafe(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$fixture, $state] = $this->fixture();
            self::assertSame(KitPaletteResolver::CURRENT_VERSION, MatchKitService::palette($fixture, $state)['resolver_version']);
            self::assertNull($state->kit_snapshot);
            $state->kit_snapshot = json_encode(['resolver_version' => 1,
                'home' => ['"><script>', ['bad']], 'away' => [null, '#FFFFFF']]);
            $palette = MatchKitService::palette($fixture, $state);
            self::assertSame(1, $palette['resolver_version']);
            foreach (['home', 'away'] as $side) {
                foreach (['crest_left','crest_right','kit_left','kit_right','number_color'] as $key) {
                    self::assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $palette[$side][$key]);
                }
            }
            $state->kit_snapshot = '{broken';
            self::assertSame(2, MatchKitService::palette($fixture, $state)['resolver_version']);
        } finally { $tx->rollBack(); }
    }
}

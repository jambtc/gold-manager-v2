<?php

declare(strict_types=1);

namespace app\components;

use app\models\{Fixture, MatchState, Team};
use Yii;

/** Raw crest snapshot only; all presentation decisions remain in the versioned PHP resolver. */
final class MatchKitService
{
    public static function freeze(Fixture $fixture, MatchState $state): void
    {
        $snapshot = ['resolver_version' => KitPaletteResolver::CURRENT_VERSION,
            'home' => [$fixture->homeTeam->color_left, $fixture->homeTeam->color_right],
            'away' => [$fixture->awayTeam->color_left, $fixture->awayTeam->color_right]];
        Yii::$app->db->createCommand()->update(MatchState::tableName(),
            ['kit_snapshot' => json_encode($snapshot)], ['fixture_id' => $fixture->id, 'kit_snapshot' => null])->execute();
        $state->kit_snapshot = MatchState::find()->select('kit_snapshot')->where(['fixture_id' => $fixture->id])->scalar() ?: null;
    }

    public static function palette(Fixture $fixture, ?MatchState $state = null): array
    {
        $state ??= MatchState::findOne(['fixture_id' => $fixture->id]);
        $data = json_decode((string) ($state->kit_snapshot ?? ''), true);
        if (is_array($data) && is_int($data['resolver_version'] ?? null)
            && KitPaletteResolver::supportsVersion($data['resolver_version'])
            && is_array($data['home'] ?? null) && count($data['home']) === 2
            && is_array($data['away'] ?? null) && count($data['away']) === 2) {
            $color = static fn($value, string $fallback): string => Team::sanitizeHexColor(is_string($value) ? $value : null, $fallback);
            return KitPaletteResolver::resolve(
                $color($data['home'][0] ?? null, Team::DEFAULT_COLOR_LEFT), $color($data['home'][1] ?? null, Team::DEFAULT_COLOR_RIGHT),
                $color($data['away'][0] ?? null, Team::DEFAULT_COLOR_LEFT), $color($data['away'][1] ?? null, Team::DEFAULT_COLOR_RIGHT), $data['resolver_version']);
        }
        return KitPaletteResolver::resolveForTeams($fixture->homeTeam, $fixture->awayTeam);
    }
}

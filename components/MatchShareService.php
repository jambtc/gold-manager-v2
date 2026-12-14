<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use Yii;
use yii\helpers\Url;

/**
 * SIP-0223 — Social sharing of match results (Feature A1).
 *
 * A finished match gets a public, brand-safe result page reachable only with a signed URL:
 * the signature is an HMAC of the fixture id, so links cannot be enumerated and no share
 * token needs to be stored. The page exposes only the scoreline and competition — never any
 * private manager data.
 */
final class MatchShareService
{
    /** Competition types whose results are not offered for public sharing. */
    private const NON_SHAREABLE_TYPES = ['youth'];

    /** The app name is not configured on Yii::$app, so brand it explicitly here. */
    public const APP_NAME = 'Gold Manager';

    private static function secret(): string
    {
        $key = Yii::$app->has('request') ? (string) (Yii::$app->request->cookieValidationKey ?? '') : '';

        return $key !== '' ? $key : 'gold-manager-share';
    }

    public static function sign(int $fixtureId): string
    {
        return substr(hash_hmac('sha256', 'gm-share-fixture:' . $fixtureId, self::secret()), 0, 16);
    }

    public static function verify(int $fixtureId, string $signature): bool
    {
        return hash_equals(self::sign($fixtureId), $signature);
    }

    /** Only finished, non-youth matches with a recorded score may be shared. */
    public static function isShareable(Fixture $fixture): bool
    {
        return (int) $fixture->status === Fixture::STATUS_FINISHED
            && !in_array((string) ($fixture->competition->type ?? ''), self::NON_SHAREABLE_TYPES, true)
            && $fixture->home_score !== null
            && $fixture->away_score !== null;
    }

    /** Absolute, signed, UTM-tagged URL the manager posts to their socials. */
    public static function shareUrl(Fixture $fixture): string
    {
        return Url::to([
            '/share/result',
            'id' => (int) $fixture->id,
            's'  => self::sign((int) $fixture->id),
            'utm_source'   => 'share',
            'utm_medium'   => 'social',
            'utm_campaign' => 'match_result',
        ], true);
    }

    /**
     * Public-safe view of the result: teams, score, competition, date. Nothing private.
     *
     * @return array<string,mixed>
     */
    public static function publicData(Fixture $fixture): array
    {
        return [
            'homeName'    => (string) ($fixture->homeTeam->name ?? '?'),
            'awayName'    => (string) ($fixture->awayTeam->name ?? '?'),
            'homeScore'   => (int) $fixture->home_score,
            'awayScore'   => (int) $fixture->away_score,
            'competition' => (string) ($fixture->competition->name ?? ''),
            'date'        => date('d/m/Y', (int) $fixture->match_date),
        ];
    }

    public static function ogTitle(Fixture $fixture): string
    {
        $d = self::publicData($fixture);

        return sprintf(
            '%s %d–%d %s · %s',
            $d['homeName'],
            $d['homeScore'],
            $d['awayScore'],
            $d['awayName'],
            self::APP_NAME
        );
    }

    public static function ogDescription(Fixture $fixture): string
    {
        $d = self::publicData($fixture);
        $head = $d['competition'] !== '' ? $d['competition'] . ' · ' . $d['date'] : $d['date'];

        return $head . ' — ' . Yii::t('app', 'Follow the career on Gold Manager.');
    }
}

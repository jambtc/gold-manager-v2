<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use Yii;

/**
 * SIP-0315 phase 1: match weather as stored game data.
 *
 * A fixture carries a stable, untranslated weather code. It is decided ahead of
 * kickoff (when the match enters the 24h window, or at creation when closer) and
 * never changes once set. Label and pitch text are translated at display time in
 * the viewer's language.
 *
 * Phase 2/3: the pitch condition scales how well each side's trained tactic works.
 * The Go engine (worker-go/engine/weather.go) and the youth engine (MatchEngine)
 * use the same table; keep the two in sync.
 */
final class MatchWeather
{
    public const SUNNY = 'sunny';
    public const OVERCAST = 'overcast';
    public const WINDY = 'windy';
    public const RAIN = 'rain';
    public const FOG = 'fog';
    public const COLD = 'cold';

    /** @var list<string> */
    public const CODES = [self::SUNNY, self::OVERCAST, self::WINDY, self::RAIN, self::FOG, self::COLD];

    /** Neutral code used when nothing else is available (it will carry no tactical effect). */
    public const NEUTRAL = self::OVERCAST;

    public const ASSIGN_WINDOW_SECONDS = 86400;

    /** Upper bound of fixtures handled by one periodic pass. */
    private const BATCH_LIMIT = 2000;

    /**
     * Default weights per season of the kickoff month; overridable with the
     * `matchWeatherWeights` application param (same shape).
     *
     * @var array<string, array<string, int>>
     */
    public const DEFAULT_WEIGHTS = [
        'winter' => ['sunny' => 15, 'overcast' => 25, 'windy' => 12, 'rain' => 22, 'fog' => 10, 'cold' => 16],
        'spring' => ['sunny' => 30, 'overcast' => 25, 'windy' => 15, 'rain' => 20, 'fog' => 5, 'cold' => 5],
        'summer' => ['sunny' => 55, 'overcast' => 20, 'windy' => 10, 'rain' => 14, 'fog' => 1, 'cold' => 0],
        'autumn' => ['sunny' => 20, 'overcast' => 28, 'windy' => 14, 'rain' => 24, 'fog' => 12, 'cold' => 2],
    ];

    /**
     * Effectiveness multiplier of the trained tactic per weather (absent = 1). The
     * training level is multiplied before any tactic gate reads it, so two sides with
     * the same tactic stay level. Mirror of weatherTacticMultipliers in weather.go.
     *
     * @var array<string, array<string, float>>
     */
    public const TACTIC_MULTIPLIERS = [
        self::SUNNY => ['possesso' => 1.5, 'palla_bassa' => 1.5, 'ampiezza_fasce' => 1.5, 'pressing' => 0.5],
        self::RAIN => ['pressing' => 1.5, 'possesso' => 0.5, 'palla_bassa' => 0.5, 'contropiede' => 0.5],
        self::WINDY => ['palla_bassa' => 1.5, 'attacco_centrale' => 1.5, 'lancio_lungo' => 0.25],
        self::FOG => ['pressing' => 1.5, 'attacco_centrale' => 1.5, 'lancio_lungo' => 0.5],
        self::COLD => ['catenaccio' => 1.5, 'palla_bassa' => 1.5, 'contropiede' => 0.5, 'pressing' => 0.5],
    ];

    /** @var array<string, float> offside-trap level multiplier (harder to hold the line) */
    public const OFFSIDE_TRAP_MULTIPLIERS = [self::FOG => 0.5];

    /**
     * Long-shot window multiplier of the Go engine. The youth engine has no long-shot
     * phase, so this is listed for the record and for the tactic hints of phase 4.
     *
     * @var array<string, float>
     */
    public const LONG_SHOT_MULTIPLIERS = [self::RAIN => 1.25, self::WINDY => 0.75];

    /** @var array<string, string> Bootstrap Icons class per weather code (phase 4). */
    public const ICONS = [
        self::SUNNY => 'bi-sun',
        self::OVERCAST => 'bi-clouds',
        self::WINDY => 'bi-wind',
        self::RAIN => 'bi-cloud-rain-heavy',
        self::FOG => 'bi-cloud-fog2',
        self::COLD => 'bi-thermometer-snow',
    ];

    /** Icon class, or null for a missing/unknown code. */
    public static function icon(?string $code): ?string
    {
        return self::ICONS[(string) $code] ?? null;
    }

    /**
     * Translated names of the eight trained tactics, keyed by training column.
     *
     * @return array<string, string>
     */
    public static function tacticLabels(): array
    {
        return [
            'pressing' => Yii::t('app', 'Pressing'),
            'contropiede' => Yii::t('app', 'Counter-attack'),
            'possesso' => Yii::t('app', 'Ball Possession'),
            'palla_bassa' => Yii::t('app', 'Low Ball'),
            'lancio_lungo' => Yii::t('app', 'Long Ball'),
            'catenaccio' => Yii::t('app', 'Catenaccio'),
            'ampiezza_fasce' => Yii::t('app', 'Wing Play'),
            'attacco_centrale' => Yii::t('app', 'Central Attack'),
        ];
    }

    /**
     * Phase 4: what the forecast does to the tactics, read from the same tables the
     * engines use. Null when the weather is not decided yet.
     *
     * @return array{code:string,label:string,icon:string,favoured:list<string>,penalised:list<string>,heated:bool}|null
     */
    public static function tacticHint(?string $code, bool $heatedPitch = false): ?array
    {
        if (!self::isValid($code)) {
            return null;
        }
        $code = (string) $code;
        $labels = self::tacticLabels();
        $favoured = [];
        $penalised = [];
        foreach (self::TACTIC_MULTIPLIERS[$code] ?? [] as $tactic => $multiplier) {
            if ($multiplier > 1.0) {
                $favoured[] = $labels[$tactic] ?? $tactic;
            } elseif ($multiplier < 1.0) {
                $penalised[] = $labels[$tactic] ?? $tactic;
            }
        }
        if (self::offsideTrapMultiplier($code) < 1.0) {
            $penalised[] = Yii::t('app', 'Offside Trap');
        }
        $heated = $heatedPitch && $penalised !== [] && in_array($code, [self::COLD, self::RAIN], true);

        return [
            'code' => $code,
            'label' => (string) self::label($code),
            'icon' => (string) self::icon($code),
            'favoured' => $favoured,
            'penalised' => $penalised,
            'heated' => $heated,
        ];
    }

    /** A heated pitch halves the cold and rain penalties of the side playing at home on it. */
    public static function tacticMultiplier(?string $code, string $tactic, bool $heatedPitch = false): float
    {
        $multiplier = self::TACTIC_MULTIPLIERS[(string) $code][$tactic] ?? 1.0;
        if ($heatedPitch && $multiplier < 1.0 && in_array($code, [self::COLD, self::RAIN], true)) {
            $multiplier = 1.0 - (1.0 - $multiplier) / 2;
        }

        return $multiplier;
    }

    public static function offsideTrapMultiplier(?string $code): float
    {
        return self::OFFSIDE_TRAP_MULTIPLIERS[(string) $code] ?? 1.0;
    }

    /** Code the engines simulate with: the stored one, or the neutral one when missing. */
    public static function simulationCode(?string $code): string
    {
        return self::isValid($code) ? (string) $code : self::NEUTRAL;
    }

    /** Built heated pitch that is not in failure (same rule as the Go engine). */
    public static function teamHasHeatedPitch(int $teamId): bool
    {
        if ($teamId <= 0) {
            return false;
        }

        return (new \yii\db\Query())
            ->from('{{%club_infrastructure}}')
            ->where([
                'team_id' => $teamId,
                'type' => \app\models\ClubInfrastructure::TYPE_HEATED_PITCH,
                'failure_active' => 0,
            ])
            ->andWhere(['>', 'level', 0])
            ->exists();
    }

    public static function isValid(?string $code): bool
    {
        return $code !== null && in_array($code, self::CODES, true);
    }

    /** Translated weather name, or null for a missing/unknown code. */
    public static function label(?string $code): ?string
    {
        return match ($code) {
            self::SUNNY => Yii::t('app', 'Sunny'),
            self::OVERCAST => Yii::t('app', 'Overcast'),
            self::WINDY => Yii::t('app', 'Windy'),
            self::RAIN => Yii::t('app', 'Rainy'),
            self::FOG => Yii::t('app', 'Foggy'),
            self::COLD => Yii::t('app', 'Cold'),
            default => null,
        };
    }

    /** Translated pitch description, or null for a missing/unknown code. */
    public static function pitchLabel(?string $code): ?string
    {
        return match ($code) {
            self::SUNNY => Yii::t('app', 'dry and fast pitch'),
            self::OVERCAST => Yii::t('app', 'firm, even surface'),
            self::WINDY => Yii::t('app', 'swirling wind across the pitch'),
            self::RAIN => Yii::t('app', 'heavy, slippery pitch'),
            self::FOG => Yii::t('app', 'low visibility on the pitch'),
            self::COLD => Yii::t('app', 'frozen turf, tricky footing'),
            default => null,
        };
    }

    /** Season of the kickoff month, in the application time zone. */
    public static function seasonOf(int $timestamp): string
    {
        $month = (int) (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone(Yii::$app->timeZone))
            ->format('n');

        return match (true) {
            $month === 12 || $month <= 2 => 'winter',
            $month <= 5 => 'spring',
            $month <= 8 => 'summer',
            default => 'autumn',
        };
    }

    /**
     * Weights for a season: the configured ones when valid, otherwise the defaults.
     *
     * @return array<string, int>
     */
    public static function weights(string $season): array
    {
        $default = self::DEFAULT_WEIGHTS[$season] ?? self::DEFAULT_WEIGHTS['spring'];
        $configured = Yii::$app->params['matchWeatherWeights'][$season] ?? null;
        if (!is_array($configured)) {
            return $default;
        }

        $weights = [];
        foreach (self::CODES as $code) {
            $value = $configured[$code] ?? 0;
            $weights[$code] = is_int($value) && $value > 0 ? $value : 0;
        }

        return array_sum($weights) > 0 ? $weights : $default;
    }

    /**
     * Weighted draw for a kickoff time.
     *
     * @param (callable(int, int): int)|null $random returns an int in [min, max]; defaults to random_int
     */
    public static function pick(int $matchDate, ?callable $random = null): string
    {
        $weights = self::weights(self::seasonOf($matchDate));
        $roll = ($random ?? 'random_int')(1, array_sum($weights));
        foreach ($weights as $code => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return $code;
            }
        }

        return self::NEUTRAL;
    }

    public static function isDue(int $matchDate, int $now): bool
    {
        return $matchDate <= $now + self::ASSIGN_WINDOW_SECONDS;
    }

    /**
     * Periodic pass: gives a weather code to every scheduled fixture inside the
     * 24h window that has none yet. Idempotent: a fixture with a code is never
     * touched, finished or live fixtures are skipped.
     *
     * @return int number of fixtures that received a code
     */
    public static function assignDue(?int $now = null): int
    {
        $now ??= time();
        $rows = Fixture::find()
            ->select(['id', 'match_date'])
            ->where(['status' => Fixture::STATUS_SCHEDULED, 'weather' => null])
            ->andWhere(['<=', 'match_date', $now + self::ASSIGN_WINDOW_SECONDS])
            ->orderBy(['match_date' => SORT_ASC, 'id' => SORT_ASC])
            ->limit(self::BATCH_LIMIT)
            ->asArray()
            ->all();

        $byCode = [];
        foreach ($rows as $row) {
            $byCode[self::pick((int) $row['match_date'])][] = (int) $row['id'];
        }

        $assigned = 0;
        foreach ($byCode as $code => $ids) {
            $assigned += Fixture::updateAll(
                ['weather' => $code],
                ['id' => $ids, 'weather' => null, 'status' => Fixture::STATUS_SCHEDULED]
            );
        }

        return $assigned;
    }

    /**
     * The fixture's code, assigning one first when it is missing and the match is
     * not finished. A concurrent writer wins: the stored value is always returned.
     */
    public static function ensureFor(Fixture $fixture): ?string
    {
        if (self::isValid($fixture->weather)) {
            return $fixture->weather;
        }
        if ((int) $fixture->status === Fixture::STATUS_FINISHED) {
            return null;
        }

        Fixture::updateAll(
            ['weather' => self::pick((int) $fixture->match_date)],
            ['id' => (int) $fixture->id, 'weather' => null]
        );
        $stored = Fixture::find()->select('weather')->where(['id' => (int) $fixture->id])->scalar();
        $code = is_string($stored) && self::isValid($stored) ? $stored : null;
        // Already persisted: keep the model clean so a later save() does not rewrite it.
        $fixture->setAttribute('weather', $code);
        $fixture->setOldAttribute('weather', $code);

        return $code;
    }
}

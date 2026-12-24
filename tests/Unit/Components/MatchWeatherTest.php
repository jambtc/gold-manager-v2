<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FixtureViewHelper;
use app\components\MatchWeather;
use app\components\UserLanguage;
use app\models\Fixture;
use app\models\MatchEvent;
use Yii;

/**
 * SIP-0315 phase 1: the weather is a stored code decided before kickoff, never
 * changed once set, and translated only when shown.
 */
final class MatchWeatherTest extends \Codeception\Test\Unit
{
    private const COMP_ID = 931500;
    private const HOME_ID = 931501;
    private const AWAY_ID = 931502;

    private ?\yii\db\Transaction $transaction = null;
    /** @var array<string, mixed>|null */
    private ?array $savedWeights = null;

    protected function _after(): void
    {
        $this->transaction?->rollBack();
        $this->transaction = null;
        if ($this->savedWeights !== null) {
            Yii::$app->params['matchWeatherWeights'] = $this->savedWeights;
            $this->savedWeights = null;
        }
    }

    public function testEveryCodeHasALabelAndPitchTextInBothLanguages(): void
    {
        foreach (['en-US', 'it-IT'] as $lang) {
            foreach (MatchWeather::CODES as $code) {
                [$label, $pitch] = UserLanguage::runIn($lang, static fn (): array => [
                    MatchWeather::label($code),
                    MatchWeather::pitchLabel($code),
                ]);
                $this->assertNotSame('', (string) $label, "$lang/$code label");
                $this->assertNotSame('', (string) $pitch, "$lang/$code pitch");
            }
        }
        $this->assertSame('Piovoso', UserLanguage::runIn('it-IT', static fn () => MatchWeather::label('rain')));
        $this->assertSame('Rainy', UserLanguage::runIn('en-US', static fn () => MatchWeather::label('rain')));
    }

    public function testUnknownOrMissingCodeHasNoLabel(): void
    {
        foreach ([null, '', 'piovoso', 'rainy', 'snow'] as $code) {
            $this->assertNull(MatchWeather::label($code));
            $this->assertNull(MatchWeather::pitchLabel($code));
            $this->assertFalse(MatchWeather::isValid($code));
        }
    }

    public function testSeasonFollowsTheKickoffMonth(): void
    {
        $at = static fn (string $date): int => (new \DateTimeImmutable($date, new \DateTimeZone(Yii::$app->timeZone)))->getTimestamp();
        $this->assertSame('winter', MatchWeather::seasonOf($at('2026-01-15 15:00')));
        $this->assertSame('winter', MatchWeather::seasonOf($at('2026-12-01 00:30')));
        $this->assertSame('spring', MatchWeather::seasonOf($at('2026-04-10 18:00')));
        $this->assertSame('summer', MatchWeather::seasonOf($at('2026-07-20 21:00')));
        $this->assertSame('autumn', MatchWeather::seasonOf($at('2026-10-05 15:00')));
    }

    public function testPickWalksTheSeasonWeights(): void
    {
        $july = (new \DateTimeImmutable('2026-07-20 21:00', new \DateTimeZone(Yii::$app->timeZone)))->getTimestamp();
        $weights = MatchWeather::weights('summer');
        $total = array_sum($weights);

        $this->assertSame('sunny', MatchWeather::pick($july, static fn (int $min, int $max): int => $min));
        $seen = [];
        for ($roll = 1; $roll <= $total; $roll++) {
            $code = MatchWeather::pick($july, static fn (): int => $roll);
            $seen[$code] = ($seen[$code] ?? 0) + 1;
        }
        // Every roll maps to exactly its code's weight; a zero-weight code never comes out.
        foreach ($weights as $code => $weight) {
            $this->assertSame($weight, $seen[$code] ?? 0, "summer/$code");
        }
        $this->assertArrayNotHasKey(MatchWeather::COLD, $seen);
    }

    public function testInvalidConfiguredWeightsFallBackToDefaults(): void
    {
        $this->savedWeights = Yii::$app->params['matchWeatherWeights'] ?? [];
        Yii::$app->params['matchWeatherWeights'] = [
            'winter' => ['sunny' => 0, 'rain' => -5, 'fog' => 'x'],
            'summer' => ['sunny' => 1, 'snow' => 99],
        ];

        $this->assertSame(MatchWeather::DEFAULT_WEIGHTS['winter'], MatchWeather::weights('winter'));
        $this->assertSame(
            ['sunny' => 1, 'overcast' => 0, 'windy' => 0, 'rain' => 0, 'fog' => 0, 'cold' => 0],
            MatchWeather::weights('summer'),
            'unknown codes are ignored, missing ones weigh zero'
        );
        $this->assertSame(MatchWeather::DEFAULT_WEIGHTS['autumn'], MatchWeather::weights('autumn'));
    }

    public function testAssignDueOnlyTouchesScheduledFixturesInsideTheWindowWithoutWeather(): void
    {
        $now = 1_800_000_000;
        $this->seedTeams();
        $due = $this->insertFixture($now + 3600);
        $edge = $this->insertFixture($now + MatchWeather::ASSIGN_WINDOW_SECONDS);
        $later = $this->insertFixture($now + MatchWeather::ASSIGN_WINDOW_SECONDS + 1);
        $kept = $this->insertFixture($now + 600, ['weather' => MatchWeather::FOG]);
        $finished = $this->insertFixture($now - 7200, ['status' => Fixture::STATUS_FINISHED]);
        $live = $this->insertFixture($now - 600, ['status' => Fixture::STATUS_PLAYING]);

        $this->assertSame(2, MatchWeather::assignDue($now));
        $this->assertTrue(MatchWeather::isValid($this->weatherOf($due)));
        $this->assertTrue(MatchWeather::isValid($this->weatherOf($edge)));
        $this->assertNull($this->weatherOf($later), 'outside the 24h window');
        $this->assertSame(MatchWeather::FOG, $this->weatherOf($kept), 'an assigned code never changes');
        $this->assertNull($this->weatherOf($finished), 'finished fixtures are never given weather');
        $this->assertNull($this->weatherOf($live), 'the periodic pass only handles scheduled fixtures');

        $first = $this->weatherOf($due);
        $this->assertSame(0, MatchWeather::assignDue($now), 'idempotent');
        $this->assertSame($first, $this->weatherOf($due));
    }

    public function testNewFixtureInsideTheWindowGetsWeatherAtCreation(): void
    {
        $this->seedTeams();
        $soon = $this->newFixture(time() + 900);
        $this->assertTrue($soon->save(), json_encode($soon->getErrors()) ?: '');
        $this->assertTrue(MatchWeather::isValid($this->weatherOf((int) $soon->id)));

        $far = $this->newFixture(time() + 3 * 86400);
        $this->assertTrue($far->save());
        $this->assertNull($this->weatherOf((int) $far->id), 'far fixtures wait for the periodic pass');
    }

    public function testUnknownCodeIsRejectedByValidation(): void
    {
        $fixture = new Fixture(['weather' => 'piovoso']);
        $fixture->validate(['weather']);
        $this->assertTrue($fixture->hasErrors('weather'));
    }

    public function testEnsureForAssignsOnceAndNeverOnFinishedFixtures(): void
    {
        $this->seedTeams();
        $id = $this->insertFixture(time() + 3 * 86400);
        $fixture = Fixture::findOne($id);
        $this->assertNotNull($fixture);

        $code = MatchWeather::ensureFor($fixture);
        $this->assertTrue(MatchWeather::isValid($code));
        $this->assertSame($code, $this->weatherOf($id));
        $this->assertSame([], $fixture->getDirtyAttributes(['weather']), 'already persisted');

        Fixture::updateAll(['weather' => MatchWeather::COLD], ['id' => $id]);
        $this->assertSame($code, MatchWeather::ensureFor($fixture), 'a model that has a code keeps it');

        $finishedId = $this->insertFixture(time() - 7200, ['status' => Fixture::STATUS_FINISHED]);
        $finished = Fixture::findOne($finishedId);
        $this->assertNotNull($finished);
        $this->assertNull(MatchWeather::ensureFor($finished));
        $this->assertNull($this->weatherOf($finishedId));
    }

    public function testFallbackPreMatchNarratesTheStoredWeatherInTheFixtureLanguage(): void
    {
        $this->seedTeams();
        $id = $this->insertFixture(time() + 600, ['weather' => MatchWeather::RAIN, 'language' => 'en-US']);
        $fixture = Fixture::findOne($id);
        $this->assertNotNull($fixture);

        UserLanguage::runIn('it-IT', static fn () => FixtureViewHelper::ensurePreMatchEvent($fixture));

        $event = MatchEvent::findOne(['fixture_id' => $id, 'type' => 'pre_match']);
        $this->assertNotNull($event);
        $detail = json_decode((string) $event->detail, true);
        $this->assertSame('rainy', $detail['weather'] ?? null, 'fixture language, lower case inside the sentence');
        $this->assertSame('heavy, slippery pitch', $detail['field_condition'] ?? null);
        $this->assertSame(MatchWeather::RAIN, $this->weatherOf($id), 'the stored code is not redrawn');
    }

    private function seedTeams(): void
    {
        $this->transaction = Yii::$app->db->beginTransaction();
        $db = Yii::$app->db;
        $now = time();
        foreach ([self::HOME_ID, self::AWAY_ID] as $teamId) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $teamId,
                'name' => '_weather_' . $teamId,
                'country_code' => 'IT',
                'is_cpu' => 1,
                'budget' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID,
            'name' => '_weather_league_',
            'type' => 'league',
            'season' => 1,
            'country_code' => 'IT',
            'tier' => 2,
            'group_number' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    /** @param array<string, mixed> $extra */
    private function insertFixture(int $matchDate, array $extra = []): int
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%fixture}}', array_merge([
            'competition_id' => self::COMP_ID,
            'home_team_id' => self::HOME_ID,
            'away_team_id' => self::AWAY_ID,
            'match_date' => $matchDate,
            'status' => Fixture::STATUS_SCHEDULED,
            'season' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ], $extra))->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }

    private function newFixture(int $matchDate): Fixture
    {
        return new Fixture([
            'competition_id' => self::COMP_ID,
            'home_team_id' => self::HOME_ID,
            'away_team_id' => self::AWAY_ID,
            'match_date' => $matchDate,
            'status' => Fixture::STATUS_SCHEDULED,
        ]);
    }

    private function weatherOf(int $id): ?string
    {
        $value = Fixture::find()->select('weather')->where(['id' => $id])->scalar();

        return is_string($value) ? $value : null;
    }
}

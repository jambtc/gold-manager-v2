<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchEngine;
use app\components\MatchWeather;
use app\models\Formation;
use Yii;

/**
 * SIP-0315 phases 2-3: the weather scales the trained tactic in the youth engine with
 * the same table as the Go engine, and the two tables cannot drift apart.
 */
final class MatchWeatherTacticsTest extends \Codeception\Test\Unit
{
    private ?\yii\db\Transaction $transaction = null;

    protected function _after(): void
    {
        $this->transaction?->rollBack();
        $this->transaction = null;
    }

    public function testTableMatchesTheGoEngine(): void
    {
        $go = (string) file_get_contents(dirname(__DIR__, 3) . '/worker-go/engine/weather.go');
        $this->assertSame(self::TACTIC_TABLE, $this->goTacticTable($go), 'weather.go weatherTacticMultipliers');
        $this->assertSame(MatchWeather::TACTIC_MULTIPLIERS, $this->goTacticTable($go));
        $this->assertSame(MatchWeather::OFFSIDE_TRAP_MULTIPLIERS, $this->goFlatMap($go, 'weatherOffsideTrapMultipliers'));
        $this->assertSame(MatchWeather::LONG_SHOT_MULTIPLIERS, $this->goFlatMap($go, 'weatherLongShotMultipliers'));
    }

    public function testHeatedPitchHalvesOnlyColdAndRainPenalties(): void
    {
        $this->assertSame(0.75, MatchWeather::tacticMultiplier('rain', 'possesso', true));
        $this->assertSame(0.75, MatchWeather::tacticMultiplier('cold', 'pressing', true));
        $this->assertSame(1.5, MatchWeather::tacticMultiplier('rain', 'pressing', true), 'bonuses are untouched');
        $this->assertSame(0.5, MatchWeather::tacticMultiplier('sunny', 'pressing', true), 'only cold and rain');
        $this->assertSame(0.25, MatchWeather::tacticMultiplier('windy', 'lancio_lungo', true));
        $this->assertSame(0.5, MatchWeather::tacticMultiplier('rain', 'possesso', false));
    }

    public function testOvercastMissingAndUnknownCodesAreNeutral(): void
    {
        foreach (['overcast', null, '', 'piovoso'] as $code) {
            $this->assertSame(1.0, MatchWeather::tacticMultiplier($code, 'pressing', true));
            $this->assertSame(1.0, MatchWeather::offsideTrapMultiplier($code));
        }
        $this->assertSame(MatchWeather::NEUTRAL, MatchWeather::simulationCode(null));
        $this->assertSame(MatchWeather::NEUTRAL, MatchWeather::simulationCode('piovoso'));
        $this->assertSame('rain', MatchWeather::simulationCode('rain'));
    }

    public function testYouthProfileScalesTheTrainedTactic(): void
    {
        $neutral = $this->profile('possesso', 80, 'overcast');
        $sunny = $this->profile('possesso', 80, 'sunny');
        $rain = $this->profile('possesso', 80, 'rain');
        $rainHeated = $this->profile('possesso', 80, 'rain', true);

        $this->assertEqualsWithDelta(1.0 + 0.10 * 0.8, $neutral['mid_mult'], 1e-9);
        $this->assertEqualsWithDelta(1.0 + 0.10 * 1.2, $sunny['mid_mult'], 1e-9, 'level 80 x 1.5 = 120');
        $this->assertEqualsWithDelta(1.0 + 0.10 * 0.4, $rain['mid_mult'], 1e-9);
        $this->assertEqualsWithDelta(1.0 + 0.10 * 0.6, $rainHeated['mid_mult'], 1e-9);
        $this->assertSame(120, $sunny['focus_level']);
        $this->assertSame(1.5, $sunny['weather_tactic_mult']);
    }

    public function testWeatherNeverTouchesASideWithoutTrainedTactic(): void
    {
        foreach (MatchWeather::CODES as $code) {
            $profile = $this->profile('', 0, $code);
            $this->assertSame(1.0, $profile['mid_mult'], $code);
            $this->assertSame(1.0, $profile['attack_mult'], $code);
            $this->assertSame(1.0, $profile['def_mult'], $code);
        }
    }

    public function testFogWeakensTheOffsideTrapOnly(): void
    {
        $fog = $this->profile('fuorigioco', 100, 'fog');
        $this->assertSame(0.5, $fog['weather_trap_mult']);
        $this->assertSame(1.0, $fog['weather_tactic_mult'], 'the trained fuorigioco itself is not scaled twice');
        $this->assertSame(1.0, $this->profile('fuorigioco', 100, 'rain')['weather_trap_mult']);
    }

    public function testShiftOnADepartmentStaysInsideTheCeiling(): void
    {
        $tactics = ['pressing', 'contropiede', 'possesso', 'palla_bassa', 'lancio_lungo', 'catenaccio', 'fuorigioco', 'ampiezza_fasce', 'attacco_centrale'];
        foreach (MatchWeather::CODES as $code) {
            foreach ($tactics as $tactic) {
                $base = $this->profile($tactic, 100, 'overcast');
                $scaled = $this->profile($tactic, 100, $code);
                foreach (['mid_mult', 'attack_mult', 'def_mult'] as $key) {
                    $this->assertLessThanOrEqual(0.08 + 1e-9, abs($scaled[$key] - $base[$key]), "$code/$tactic/$key");
                }
            }
        }
    }

    public function testHeatedPitchNeedsABuiltWorkingStructure(): void
    {
        $this->transaction = Yii::$app->db->beginTransaction();
        $db = Yii::$app->db;
        $now = time();
        foreach ([931601 => [2, 0], 931602 => [0, 0], 931603 => [3, 1]] as $teamId => [$level, $failure]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $teamId, 'name' => '_heat_' . $teamId, 'country_code' => 'IT',
                'is_cpu' => 1, 'budget' => 0, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
            $db->createCommand()->insert('{{%club_infrastructure}}', [
                'team_id' => $teamId, 'type' => 'heated_pitch', 'level' => $level,
                'failure_active' => $failure, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }

        $this->assertTrue(MatchWeather::teamHasHeatedPitch(931601));
        $this->assertFalse(MatchWeather::teamHasHeatedPitch(931602), 'not built');
        $this->assertFalse(MatchWeather::teamHasHeatedPitch(931603), 'in failure');
        $this->assertFalse(MatchWeather::teamHasHeatedPitch(931604), 'no row');
    }

    /** Same table as the SIP, written out once more on purpose. */
    private const TACTIC_TABLE = [
        'sunny' => ['possesso' => 1.5, 'palla_bassa' => 1.5, 'ampiezza_fasce' => 1.5, 'pressing' => 0.5],
        'rain' => ['pressing' => 1.5, 'possesso' => 0.5, 'palla_bassa' => 0.5, 'contropiede' => 0.5],
        'windy' => ['palla_bassa' => 1.5, 'attacco_centrale' => 1.5, 'lancio_lungo' => 0.25],
        'fog' => ['pressing' => 1.5, 'attacco_centrale' => 1.5, 'lancio_lungo' => 0.5],
        'cold' => ['catenaccio' => 1.5, 'palla_bassa' => 1.5, 'contropiede' => 0.5, 'pressing' => 0.5],
    ];

    /** @return array<string, mixed> */
    private function profile(string $tactic, int $level, string $weather, bool $heated = false): array
    {
        $engine = new class extends MatchEngine {
            /** @return array<string, mixed> */
            public function profileWithWeather(Formation $formation, array $training, string $weather, bool $heated): array
            {
                return $this->buildFormationTacticProfile($formation, $training, [
                    'gate' => ['GK' => 1.0, 'DF' => 1.0, 'MF' => 1.0, 'FW' => 1.0],
                ], $weather, $heated);
            }
        };
        $formation = new Formation();
        $formation->tactic = 'balanced';
        $formation->trained_tactic = $tactic;
        $formation->offside_trap = 1;

        return $engine->profileWithWeather($formation, $tactic === '' ? [] : [$tactic => $level], $weather, $heated);
    }

    /** @return array<string, array<string, float>> */
    private function goTacticTable(string $go): array
    {
        $this->assertSame(1, preg_match('/var weatherTacticMultipliers = map\[string\]map\[string\]float64\{(.*?)\n\}/s', $go, $block));
        preg_match_all('/"(\w+)":\s*\{([^}]*)\}/', $block[1], $rows, PREG_SET_ORDER);
        $table = [];
        foreach ($rows as [, $code, $body]) {
            $table[$code] = $this->pairs($body);
        }

        return $table;
    }

    /** @return array<string, float> */
    private function goFlatMap(string $go, string $name): array
    {
        $this->assertSame(1, preg_match('/var ' . $name . ' = map\[string\]float64\{([^}]*)\}/', $go, $match), $name);

        return $this->pairs($match[1]);
    }

    /** @return array<string, float> */
    private function pairs(string $body): array
    {
        preg_match_all('/"(\w+)":\s*([0-9.]+)/', $body, $pairs, PREG_SET_ORDER);
        $out = [];
        foreach ($pairs as [, $key, $value]) {
            $out[$key] = (float) $value;
        }

        return $out;
    }
}

<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

use app\commands\EconomyController;

/**
 * SIP-0176/0225 audit (2026-09-16): production `cpu_ai_decision` rows showed the small local LLM
 * (qwen2:1.5b) frequently using the wrong payload key for two decision types — "formation"/
 * "new_formation" instead of "module" (251 failed decisions), and "id"/"player"/"from_player_id"
 * instead of "player_id" for contract_renew/contract_terminate (28 failed decisions). These two
 * pure resolvers are the safety net applied on top of the system-prompt fix.
 */
final class CpuAiPayloadAliasesTest extends \Codeception\Test\Unit
{
    private \ReflectionMethod $moduleResolver;
    private \ReflectionMethod $playerIdResolver;

    protected function _before(): void
    {
        $ec = new EconomyController('economy', \Yii::$app);
        $this->moduleResolver = new \ReflectionMethod($ec, 'resolveAiFormationModule');
        $this->moduleResolver->setAccessible(true);
        $this->playerIdResolver = new \ReflectionMethod($ec, 'resolveAiPlayerId');
        $this->playerIdResolver->setAccessible(true);
    }

    /** @dataProvider formationPayloads */
    public function testResolveAiFormationModuleAcceptsRealProductionVariants(array $payload, string $expected): void
    {
        $this->assertSame($expected, $this->moduleResolver->invoke(null, $payload));
    }

    public function formationPayloads(): array
    {
        return [
            'documented key' => [['module' => '4-3-3'], '4-3-3'],
            'formation key (dominant LLM variant)' => [['formation' => '3-4-3'], '3-4-3'],
            'new_formation key' => [['new_formation' => '4-4-2'], '4-4-2'],
            'module takes priority over formation' => [['module' => '4-4-2', 'formation' => '3-4-3'], '4-4-2'],
            'extra noise keys ignored' => [['team_id' => 96, 'formation' => '4-3-1-2'], '4-3-1-2'],
            'trims whitespace' => [['formation' => ' 4-3-3 '], '4-3-3'],
        ];
    }

    /** @dataProvider malformedFormationPayloads */
    public function testResolveAiFormationModuleRejectsNonStringValues(array $payload): void
    {
        $this->assertSame('', $this->moduleResolver->invoke(null, $payload));
    }

    public function malformedFormationPayloads(): array
    {
        return [
            'array instead of module string' => [['new_formation' => ['GK', 'DF', 'MF', 'FW']]],
            'no recognized key' => [['reason' => 'tactical optimization']],
            'empty string' => [['module' => '']],
            'empty payload' => [[]],
        ];
    }

    /** @dataProvider playerIdPayloads */
    public function testResolveAiPlayerIdAcceptsRealProductionVariants(array $payload, int $expected): void
    {
        $this->assertSame($expected, $this->playerIdResolver->invoke(null, $payload));
    }

    public function playerIdPayloads(): array
    {
        return [
            'documented key' => [['player_id' => 592], 592],
            'id key' => [['pos' => 'MF', 'id' => 592, 'salary' => 251700], 592],
            'player key' => [['player' => 6872, 'new_team' => null], 6872],
            'from_player_id key' => [['from_player_id' => 3181, 'player_position' => 'FW'], 3181],
            'player_id takes priority' => [['player_id' => 1, 'id' => 2], 1],
        ];
    }

    /** @dataProvider invalidPlayerIdPayloads */
    public function testResolveAiPlayerIdRejectsInvalidValues(array $payload): void
    {
        $this->assertSame(0, $this->playerIdResolver->invoke(null, $payload));
    }

    public function invalidPlayerIdPayloads(): array
    {
        return [
            'no recognized key' => [['from_id' => 7980, 'to_id' => 7982]],
            'zero id' => [['player_id' => 0]],
            'negative id' => [['player_id' => -5]],
            'non-numeric' => [['player_id' => 'GK']],
            'empty payload' => [[]],
        ];
    }
}

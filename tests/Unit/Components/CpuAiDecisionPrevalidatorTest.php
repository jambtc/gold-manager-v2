<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CpuAiDecisionPrevalidator;

/**
 * SIP-0300: decisions the team facts already prove inapplicable are discarded before they
 * are persisted; everything else passes through unchanged.
 */
final class CpuAiDecisionPrevalidatorTest extends \Codeception\Test\Unit
{
    private const STAFF = ['head_coach', 'doctor'];
    private const MODULES = ['4-4-2', '4-3-3'];
    private const CONTRACTS = [101, 102];

    /** @param array<string,mixed> $payload */
    private function reason(string $type, array $payload): ?string
    {
        return CpuAiDecisionPrevalidator::discardReason(
            ['type' => $type, 'payload' => $payload],
            self::STAFF,
            self::MODULES,
            self::CONTRACTS
        );
    }

    /** @dataProvider decisions */
    public function testDiscardReason(string $type, array $payload, ?string $expected): void
    {
        $this->assertSame($expected, $this->reason($type, $payload));
    }

    /** @return array<string,array{0:string,1:array<string,mixed>,2:?string}> */
    public function decisions(): array
    {
        return [
            'fire without role' => ['staff_fire', [], 'Invalid staff role for dismissal'],
            'fire head coach' => ['staff_fire', ['role' => 'head_coach'], 'Invalid staff role for dismissal'],
            'fire role not on staff' => ['staff_fire', ['role' => 'fitness_coach'], 'Staff member for requested role not found'],
            'fire role as array' => ['staff_fire', ['role' => ['doctor']], 'Invalid staff role for dismissal'],
            'fire role on staff' => ['staff_fire', ['role' => 'doctor'], null],
            'hire unknown role' => ['staff_hire_role', ['role' => 'chef'], 'Invalid or missing staff role'],
            'hire covered role' => ['staff_hire_role', ['role' => 'doctor'], 'Requested staff role already covered'],
            'hire missing role' => ['staff_hire_role', ['role' => 'fitness_coach'], null],
            'formation unknown module' => ['formation', ['module' => '9-0-1'], 'Invalid or missing formation module'],
            'formation zone array' => ['formation', ['module' => ['GK']], 'Invalid or missing formation module'],
            'formation alias key' => ['formation', ['formation' => '4-3-3'], null],
            'renew without player' => ['contract_renew', [], 'Invalid contract player id'],
            'renew foreign contract' => ['contract_renew', ['player_id' => 999], 'Active contract does not belong to CPU team'],
            'renew own contract alias' => ['contract_renew', ['id' => '101'], null],
            'terminate foreign contract' => ['contract_terminate', ['player_id' => 999], 'Active contract does not belong to CPU team'],
            'terminate own contract' => ['contract_terminate', ['player_id' => 102], null],
            'other types pass' => ['transfer_sell', [], null],
        ];
    }
}

<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CpuAiClient;
use app\components\CpuAiDecisionParser;

final class CpuAiClientTest extends \Codeception\Test\Unit
{
    public function testAnswerLengthIsCapped(): void
    {
        $request = CpuAiClient::request(['team' => ['id' => 7]]);

        $this->assertSame(500, $request['options']['num_predict']);
        $this->assertFalse($request['stream']);
        $this->assertSame('{"team":{"id":7}}', $request['messages'][1]['content']);
    }

    public function testAnswerCutByTheCapYieldsNoDecisions(): void
    {
        $cut = '{"decisions":[{"type":"staff_hire_role","payload":{"role":"doctor"},"rationale":"Hire"},{"type":"staff_';

        $this->assertSame([], CpuAiDecisionParser::parse($cut));
    }
}

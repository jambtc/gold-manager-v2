<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\OrchestratorHealthService;

final class OrchestratorHealthServiceTest extends \Codeception\Test\Unit
{
    private const NOW = 1_000_000;

    /** @return array<string,mixed> */
    private function schedule(array $overrides = []): array
    {
        return array_merge([
            'enabled' => 1,
            'schedule_type' => 'interval',
            'interval_seconds' => 300,
            'next_run_at' => self::NOW + 300,
            'created_at' => self::NOW - 3600,
        ], $overrides);
    }

    /** @return array<string,mixed> */
    private function runRow(array $overrides = []): array
    {
        return array_merge([
            'status' => 'ok',
            'started_at' => self::NOW - 10,
            'finished_at' => self::NOW - 9,
            'error_text' => null,
            'metrics_json' => '{"response":"{\\"ok\\":true,\\"result\\":{\\"applied\\":1}}"}',
        ], $overrides);
    }

    public function testRecentApplicationSuccessIsHealthy(): void
    {
        $health = OrchestratorHealthService::evaluateSchedule(
            $this->schedule(),
            $this->runRow(),
            self::NOW - 10,
            self::NOW
        );

        verify($health['status'])->equals('ok');
        verify($health['reason'])->equals('healthy');
    }

    public function testHttpSuccessWithApplicationFailureIsCritical(): void
    {
        $run = $this->runRow([
            'metrics_json' => '{"response":"{\\"ok\\":false,\\"error\\":\\"domain failed\\"}"}',
        ]);
        $health = OrchestratorHealthService::evaluateSchedule(
            $this->schedule(),
            $run,
            self::NOW - 10,
            self::NOW
        );

        verify($health['status'])->equals('critical');
        verify($health['reason'])->equals('application_failed');
    }

    public function testSkippedApplicationIsWarning(): void
    {
        $run = $this->runRow([
            'metrics_json' => '{"response":"{\\"ok\\":true,\\"skipped\\":true}"}',
        ]);
        $health = OrchestratorHealthService::evaluateSchedule(
            $this->schedule(),
            $run,
            self::NOW - 10,
            self::NOW
        );

        verify($health['status'])->equals('warning');
        verify($health['reason'])->equals('application_skipped');
    }

    public function testMissingApplicationOutcomeIsWarning(): void
    {
        $health = OrchestratorHealthService::evaluateSchedule(
            $this->schedule(),
            $this->runRow(['metrics_json' => '{"response":"not-json"}']),
            self::NOW - 10,
            self::NOW
        );

        verify($health['status'])->equals('warning');
        verify($health['reason'])->equals('application_unknown');
    }

    public function testNoSuccessForTwoWindowsIsCritical(): void
    {
        $health = OrchestratorHealthService::evaluateSchedule(
            $this->schedule(),
            null,
            null,
            self::NOW
        );

        verify($health['status'])->equals('critical');
        verify($health['reason'])->equals('no_success');
    }

    public function testStaleSuccessUsesScheduleSpecificWindow(): void
    {
        $health = OrchestratorHealthService::evaluateSchedule(
            $this->schedule(['schedule_type' => 'daily_at']),
            $this->runRow(['started_at' => self::NOW - 200000]),
            self::NOW - 172801,
            self::NOW
        );

        verify($health['status'])->equals('critical');
        verify($health['reason'])->equals('success_stale');
    }

    public function testLatestFailedRunOverridesRecentPreviousSuccess(): void
    {
        $health = OrchestratorHealthService::evaluateSchedule(
            $this->schedule(),
            $this->runRow(['status' => 'failed', 'error_text' => 'boom']),
            self::NOW - 100,
            self::NOW
        );

        verify($health['status'])->equals('critical');
        verify($health['reason'])->equals('last_run_failed');
        verify($health['detail'])->equals('boom');
    }

    public function testDisabledScheduleDoesNotRaiseFailure(): void
    {
        $health = OrchestratorHealthService::evaluateSchedule(
            $this->schedule(['enabled' => 0]),
            null,
            null,
            self::NOW
        );

        verify($health['status'])->equals('disabled');
    }

}

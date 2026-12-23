<?php

declare(strict_types=1);

namespace app\components;

/**
 * Holds a response until a minimum time has passed, plus a small random
 * margin, so that two branches of the same action (for example "account
 * exists" and "account does not exist") take about the same time.
 */
final class ResponseTimeFloor
{
    /**
     * @param float $startedAt value of microtime(true) taken when the work began
     * @param int $floorMs minimum total time in milliseconds
     * @param int $jitterMs upper bound of the random extra time in milliseconds
     * @param callable(int):void|null $sleep receives microseconds; defaults to usleep
     * @return int microseconds actually waited
     */
    public static function wait(float $startedAt, int $floorMs, int $jitterMs = 0, ?callable $sleep = null): int
    {
        $targetUs = max(0, $floorMs) * 1000 + ($jitterMs > 0 ? random_int(0, $jitterMs * 1000) : 0);
        $elapsedUs = (int) round((microtime(true) - $startedAt) * 1_000_000);
        $waitUs = $targetUs - $elapsedUs;
        if ($waitUs <= 0) {
            return 0;
        }
        ($sleep ?? static function (int $us): void { usleep($us); })($waitUs);
        return $waitUs;
    }
}

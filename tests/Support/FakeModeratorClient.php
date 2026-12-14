<?php

declare(strict_types=1);

namespace app\tests\Support;

use app\components\ModeratorClientInterface;

/**
 * SIP-0207 Level 3 — deterministic stand-in for the LLM moderatore, used to drive the
 * moderation pipeline in tests without a real model call.
 */
final class FakeModeratorClient implements ModeratorClientInterface
{
    public int $calls = 0;

    public function __construct(private ?array $result, private bool $throw = false)
    {
    }

    public function moderate(string $text, string $field, string $lang): array
    {
        $this->calls++;
        if ($this->throw) {
            throw new \RuntimeException('simulated moderator outage');
        }

        return $this->result ?? ['status' => 'allowed', 'category' => 'none', 'confidence' => 0.0];
    }
}

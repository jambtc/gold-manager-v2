<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0225 Phase 1: seam so the CPU AI strategy flow can be driven by a fake client in
 * tests, without a real HTTP call to the LLM.
 */
interface CpuAiClientInterface
{
    /**
     * Send a team context array to the model and return the raw content string
     * (empty string on any error).
     */
    public function chat(array $context): string;
}

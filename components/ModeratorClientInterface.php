<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0207 Level 3: seam so the LLM moderation gate can be driven by a fake client in tests,
 * without a real HTTP call to the model.
 */
interface ModeratorClientInterface
{
    /**
     * Ask the dedicated "moderatore" model to judge a piece of user text.
     *
     * @return array{status:string, category:string, confidence:float}
     *         status ∈ {allowed, review, blocked}
     * @throws \RuntimeException when the model is unreachable, times out, or returns an
     *         unparseable answer — the caller then applies the configured fallback policy.
     */
    public function moderate(string $text, string $field, string $lang): array;
}

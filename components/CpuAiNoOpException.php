<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0300: a valid CPU AI decision that has nothing to act on right now (no surplus player
 * to list, no transfer offer possible, no staff candidate). Closed as skipped, never retried.
 */
final class CpuAiNoOpException extends \RuntimeException
{
}

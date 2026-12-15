<?php

declare(strict_types=1);

namespace app\components;

use app\models\CpuAiDecision;
use app\models\Staff;

/**
 * SIP-0300: rejects CPU AI decisions that the team facts already prove inapplicable, before
 * they are persisted. Pure functions: the caller passes the team facts it already loaded.
 */
final class CpuAiDecisionPrevalidator
{
    /** Staff roles the CPU AI may ask to hire. */
    public const HIRABLE_ROLES = [
        Staff::ROLE_HEAD_COACH,
        Staff::ROLE_ASSISTANT_COACH,
        Staff::ROLE_GOALKEEPING_COACH,
        Staff::ROLE_FITNESS_COACH,
        Staff::ROLE_DOCTOR,
    ];

    /**
     * @param array{type:string,payload:array<mixed>} $decision
     * @param list<string> $staffRoles roles currently on the team staff
     * @param list<string> $modules formation modules available to the team
     * @param list<int> $contractPlayerIds players holding an active contract with the team
     * @return string|null the discard reason, or null when the decision may be persisted
     */
    public static function discardReason(
        array $decision,
        array $staffRoles,
        array $modules,
        array $contractPlayerIds
    ): ?string {
        $payload = $decision['payload'];
        $role = is_string($payload['role'] ?? null) ? trim($payload['role']) : '';

        switch ($decision['type']) {
            case CpuAiDecision::TYPE_STAFF_FIRE:
                if ($role === '' || $role === Staff::ROLE_HEAD_COACH) {
                    return 'Invalid staff role for dismissal';
                }
                return in_array($role, $staffRoles, true) ? null : 'Staff member for requested role not found';

            case CpuAiDecision::TYPE_STAFF_HIRE_ROLE:
                if (!in_array($role, self::HIRABLE_ROLES, true)) {
                    return 'Invalid or missing staff role';
                }
                return in_array($role, $staffRoles, true) ? 'Requested staff role already covered' : null;

            case CpuAiDecision::TYPE_FORMATION:
                return in_array(self::formationModule($payload), $modules, true)
                    ? null
                    : 'Invalid or missing formation module';

            case CpuAiDecision::TYPE_CONTRACT_RENEW:
            case CpuAiDecision::TYPE_CONTRACT_TERMINATE:
                $playerId = self::playerId($payload);
                if ($playerId <= 0) {
                    return 'Invalid contract player id';
                }
                return in_array($playerId, $contractPlayerIds, true)
                    ? null
                    : 'Active contract does not belong to CPU team';

            default:
                return null;
        }
    }

    /**
     * SIP-0176/0225 audit (2026-09-16): the small local LLM (qwen2:1.5b) rarely uses the exact
     * "module" key the system prompt asks for: production data shows "formation" (~70%) and
     * "new_formation" (~20%) as the dominant variants. Non-string values are rejected.
     *
     * @param array<mixed> $payload
     */
    public static function formationModule(array $payload): string
    {
        foreach (['module', 'formation', 'new_formation'] as $key) {
            $v = $payload[$key] ?? null;
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }
        return '';
    }

    /**
     * SIP-0176/0225 audit (2026-09-16): same LLM key drift for the player id: "id", "player"
     * and "from_player_id" are used instead of "player_id".
     *
     * @param array<mixed> $payload
     */
    public static function playerId(array $payload): int
    {
        foreach (['player_id', 'id', 'player', 'from_player_id'] as $key) {
            $v = $payload[$key] ?? null;
            if (is_numeric($v) && (int) $v > 0) {
                return (int) $v;
            }
        }
        return 0;
    }
}

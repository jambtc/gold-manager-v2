<?php

declare(strict_types=1);

namespace app\components;

use app\models\Formation;
use app\models\FormationSlot;
use app\models\ManMarking;
use app\models\Player;
use Yii;

final class FormationAvailabilityService
{
    /**
     * Remove unavailable players from a mutable formation and clear every
     * assignment that still references them.
     *
     * @return int[] removed player IDs
     */
    public static function pruneUnavailablePlayers(Formation $formation): array
    {
        if ((int) ($formation->is_snapshot ?? 0) === 1) {
            return [];
        }

        $slots = $formation->getSlots()->with('player')->all();
        $removedIds = [];
        $slotIds = [];

        foreach ($slots as $slot) {
            $player = $slot->player;
            if ($player instanceof Player && FormationStrengthHelper::isAvailable($player)) {
                continue;
            }

            $slotIds[] = (int) $slot->id;
            if ($player instanceof Player) {
                $removedIds[] = (int) $player->id;
            }
        }

        $removedIds = array_values(array_unique(array_filter($removedIds)));
        if ($slotIds === []) {
            return $removedIds;
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            FormationSlot::deleteAll(['id' => $slotIds]);

            $roleFields = [
                'captain_player_id',
                'penalty_player_id',
                'freekick_player_id',
                'corner_player_id',
            ];
            $changedFields = [];
            foreach ($roleFields as $field) {
                if (in_array((int) ($formation->$field ?? 0), $removedIds, true)) {
                    $formation->$field = null;
                    $changedFields[] = $field;
                }
            }
            if ($changedFields !== []) {
                $formation->save(false, $changedFields);
            }

            foreach ($removedIds as $playerId) {
                ManMarking::clearForPlayer($playerId);
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            throw $e;
        }

        return $removedIds;
    }
}

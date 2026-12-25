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
     * Removes one player from every mutable (non-snapshot) formation: the
     * slot, the four role fields, and both sides of man marking. Call this
     * whenever a player leaves a squad (sale, loan, release, contract
     * expiry, retirement) so no stale reference survives in a saved lineup.
     * Snapshot formations (finished-fixture history) are left untouched.
     *
     * @return int[] formation IDs that were changed
     */
    public static function removePlayerFromFormations(int $playerId): array
    {
        return self::removePlayersFromFormations([$playerId]);
    }

    /**
     * Bulk variant of removePlayerFromFormations, for season-rollover batches.
     *
     * @param int[] $playerIds
     * @return int[] formation IDs that were changed
     */
    public static function removePlayersFromFormations(array $playerIds): array
    {
        $playerIds = array_values(array_unique(array_filter(array_map('intval', $playerIds))));
        if ($playerIds === []) {
            return [];
        }

        $roleFields = ['captain_player_id', 'penalty_player_id', 'freekick_player_id', 'corner_player_id'];

        $slotFormationIds = FormationSlot::find()
            ->select('formation_id')
            ->distinct()
            ->where(['player_id' => $playerIds])
            ->andWhere(['formation_id' => Formation::find()->select('id')->where(['is_snapshot' => 0])])
            ->column();
        $roleConditions = ['or'];
        foreach ($roleFields as $field) {
            $roleConditions[] = [$field => $playerIds];
        }
        $roleFormationIds = Formation::find()
            ->select('id')
            ->where(['is_snapshot' => 0])
            ->andWhere($roleConditions)
            ->column();

        $formationIds = array_values(array_unique(array_map('intval', array_merge($slotFormationIds, $roleFormationIds))));
        if ($formationIds === []) {
            return [];
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            FormationSlot::deleteAll(['and',
                ['player_id' => $playerIds],
                ['formation_id' => $formationIds],
            ]);

            foreach ($roleFields as $field) {
                Formation::updateAll([$field => null], ['and', ['id' => $formationIds], [$field => $playerIds]]);
            }

            foreach ($playerIds as $playerId) {
                ManMarking::clearForPlayer($playerId);
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            throw $e;
        }

        return $formationIds;
    }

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

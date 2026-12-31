<?php

declare(strict_types=1);

namespace app\components;

use app\models\{Formation, FormationModule, FormationPreset, FormationSlot, ManMarking, Player};
use Yii;
use yii\web\{BadRequestHttpException, ConflictHttpException, NotFoundHttpException};

final class FormationPresetService
{
    public function listing(int $teamId): array
    {
        $rows = FormationPreset::find()->where(['team_id' => $teamId])->indexBy('slot_index')->all();
        $result = [];
        for ($slot = 1; $slot <= 3; $slot++) {
            $row = $rows[$slot] ?? null;
            $result[] = ['slot' => $slot, 'name' => $row?->name, 'version' => (int) ($row->version ?? 0), 'occupied' => $row?->payload !== null];
        }
        return $result;
    }
    public function preview(int $teamId, int $slot): array
    {
        $preset = $this->record($teamId, $slot);
        return $this->inspect($preset);
    }
    public function mutate(int $teamId, int $slot, int $version, string $action, ?string $name = null, ?array $settings = null): array
    {
        $this->checkSlot($slot);
        $tx = Yii::$app->db->beginTransaction();
        try {
            // Serializes creation of previously empty slots, including version-zero writes.
            Yii::$app->db->createCommand('SELECT id FROM {{%team}} WHERE id = :id FOR UPDATE', [':id' => $teamId])->queryScalar();
            Yii::$app->db->createCommand('SELECT id FROM {{%formation_preset}} WHERE team_id = :team AND slot_index = :slot FOR UPDATE', [':team' => $teamId, ':slot' => $slot])->queryScalar();
            $preset = FormationPreset::findOne(['team_id' => $teamId, 'slot_index' => $slot]);
            if ((int) ($preset->version ?? 0) !== $version) {
                throw new ConflictHttpException(Yii::t('app', 'Saved lineup changed. Reload and retry.'));
            }
            if (!$preset && $action !== 'save') {
                throw new NotFoundHttpException();
            }
            $preset ??= new FormationPreset(['team_id' => $teamId, 'slot_index' => $slot, 'version' => 0]);
            if ($action === 'save' || $action === 'load') {
                $formation = $this->lockedFormation($teamId);
                if ($action === 'save') {
                    if ($settings === null) {
                        throw new BadRequestHttpException();
                    }
                    try {
                        $settings = FormationPreset::settings($settings);
                        $preset->payload = $this->capture($formation, $settings);
                    } catch (\InvalidArgumentException) {
                        throw new BadRequestHttpException(Yii::t('app', 'Invalid lineup or tactical settings.'));
                    }
                    $formation->setAttributes($settings, false);
                    if (!$formation->save()) {
                        throw new BadRequestHttpException(Yii::t('app', 'Invalid lineup or tactical settings.'));
                    }
                    $preset->name = $name;
                } else {
                    if ($preset->payload === null) {
                        throw new NotFoundHttpException();
                    }
                    try {
                        $data = $preset->data();
                    } catch (\InvalidArgumentException) {
                        throw new BadRequestHttpException(Yii::t('app', 'Invalid lineup or tactical settings.'));
                    }
                    $players = $this->lockedPlayers(array_column($data['slots'], 'player_id'));
                    $preview = $this->inspect($preset, $players);
                    if (!$preview['valid']) {
                        $tx->rollBack();
                        return ['success' => false, 'message' => Yii::t('app', 'Saved lineup has unavailable players.'), 'preview' => $preview];
                    }
                    $formation->setAttributes($data['settings'] + $data['roles'], false);
                    $formation->custom_module_id = null;
                    $formation->name = 'Custom ' . $preset->name;
                    $zones = array_column($data['slots'], 'zone');
                    sort($zones, SORT_NUMERIC);
                    foreach (FormationAutoHelper::moduleOptions() as $module) {
                        $template = array_column(FormationAutoHelper::moduleLayout($module), 'zone');
                        sort($template, SORT_NUMERIC);
                        if ($template === $zones) {
                            $formation->name = 'Auto ' . $module;
                            break;
                        }
                    }
                    $custom = $data['custom_module_id'] === null ? null : FormationModule::findOne(['id' => $data['custom_module_id'], 'team_id' => $teamId]);
                    if ($custom) {
                        $template = array_column($custom->slots(), 'zone');
                        sort($template, SORT_NUMERIC);
                        if ($template === $zones) {
                            $formation->custom_module_id = $custom->id;
                            $formation->name = 'Custom ' . $custom->name;
                        }
                    }
                    if (!$formation->save()) {
                        throw new BadRequestHttpException(Yii::t('app', 'Invalid lineup or tactical settings.'));
                    }
                    FormationSlot::deleteAll(['formation_id' => $formation->id]);
                    foreach ($data['slots'] as $entry) {
                        $row = new FormationSlot(['formation_id' => $formation->id, 'player_id' => $entry['player_id'],
                            'zone' => $entry['zone'] === 64 ? 64 : PitchZoneHelper::encodeStoredDisplayZone($entry['zone'])]);
                        if (!$row->save()) {
                            throw new BadRequestHttpException();
                        }
                    }
                    ManMarking::pruneForFormation($teamId, (int) $formation->id, true);
                }
            } elseif ($action === 'rename') {
                if ($preset->payload === null) {
                    throw new NotFoundHttpException();
                }
                $preset->name = $name;
            } elseif ($action === 'clear') {
                // Preserve monotonic versions: delete/recreate would permit stale overwrites (ABA).
                $preset->name = null;
                $preset->payload = null;
            } else {
                throw new BadRequestHttpException();
            }
            if ($action !== 'load') {
                $preset->version++;
                if (!$preset->save()) {
                    throw new BadRequestHttpException(Yii::t('app', 'Invalid saved lineup name.'));
                }
            }
            $strength = isset($formation) ? $this->strength($formation) : null;
            $tx->commit();
            AdminActivityService::record(
                'formation',
                'formation.preset.' . $action,
                'Saved lineup updated.',
                [],
                ['team_id' => $teamId, 'source' => 'formation', 'source_id' => (int) $preset->id]
            );
            return ['success' => true, 'slots' => $this->listing($teamId), 'strength' => $strength];
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            throw $e;
        }
    }
    private function lockedFormation(int $teamId): Formation
    {
        $row = Yii::$app->db->createCommand('SELECT * FROM {{%formation}} WHERE team_id = :team AND is_active = 1 AND is_youth = 0 AND is_snapshot = 0 ORDER BY id LIMIT 1 FOR UPDATE', [':team' => $teamId])->queryOne();
        if (!$row) {
            throw new NotFoundHttpException();
        }
        $formation = new Formation();
        Formation::populateRecord($formation, $row);
        return $formation;
    }
    private function capture(Formation $formation, array $settings): string
    {
        $rows = Yii::$app->db->createCommand('SELECT * FROM {{%formation_slot}} WHERE formation_id = :id ORDER BY zone FOR UPDATE', [':id' => $formation->id])->queryAll();
        $players = $this->lockedPlayers(array_column($rows, 'player_id'));
        $slots = [];
        foreach ($rows as $slot) {
            if (!$slot['player_id'] || !PitchZoneHelper::isOnPitch((int) $slot['zone'])) {
                continue;
            }
            $player = $players[(int) $slot['player_id']] ?? null;
            if (
                !$player || (int) $player->team_id !== (int) $formation->team_id || (int) $player->is_youth !== 0
                || PitchZoneHelper::isGoalkeeperZone((int) $slot['zone']) !== (strtoupper($player->position) === 'GK')
            ) {
                throw new \InvalidArgumentException('Invalid saved players.');
            }
            $slots[] = ['zone' => PitchZoneHelper::toLegacyDisplayZone((int) $slot['zone']), 'player_id' => (int) $player->id,
                'name' => $player->name, 'position' => strtoupper($player->position)];
        }
        $roles = [];
        foreach (FormationPreset::ROLE_FIELDS as $role) {
            $roles[$role] = $formation->$role ? (int) $formation->$role : null;
        }
        $payload = json_encode(['version' => 1, 'format' => 'display-v1', 'slots' => $slots, 'settings' => $settings,
            'roles' => $roles, 'custom_module_id' => $formation->custom_module_id ? (int) $formation->custom_module_id : null], JSON_THROW_ON_ERROR);
        (new FormationPreset(['payload' => $payload]))->data();
        return $payload;
    }
    /** Null uses read-only preview; a map uses current, locked rows during application. */
    private function inspect(FormationPreset $preset, ?array $players = null): array
    {
        try {
            $data = $preset->data();
        } catch (\InvalidArgumentException) {
            throw new BadRequestHttpException(Yii::t('app', 'Invalid lineup or tactical settings.'));
        }
        $rows = [];
        $valid = true;
        foreach ($data['slots'] as $slot) {
            $player = $players === null ? Player::findOne(['id' => $slot['player_id'], 'team_id' => $preset->team_id, 'is_youth' => 0]) : ($players[$slot['player_id']] ?? null);
            $problem = null;
            if (!$player || (int) $player->team_id !== (int) $preset->team_id || (int) $player->is_youth !== 0) {
                $problem = Yii::t('app', 'Player no longer in the senior squad.');
            } elseif (($slot['zone'] === PitchZoneHelper::DISPLAY_GK_ZONE) !== (strtoupper($player->position) === 'GK')) {
                $problem = Yii::t('app', 'Incompatible goalkeeper position.');
            } elseif (!FormationStrengthHelper::isAvailable($player)) {
                $problem = Yii::t('app', 'Player injured or suspended.');
            }
            if ($problem !== null) {
                $valid = false;
            }
            $rows[] = $slot + ['number' => $player && (int) $player->team_id === (int) $preset->team_id ? (int) $player->number : null, 'problem' => $problem];
        }
        return ['slot' => (int) $preset->slot_index, 'version' => (int) $preset->version, 'name' => $preset->name,
            'valid' => $valid, 'players' => $rows, 'settings' => $data['settings'], 'roles' => $data['roles']];
    }
    private function record(int $teamId, int $slot): FormationPreset
    {
        $this->checkSlot($slot);
        $preset = FormationPreset::findOne(['team_id' => $teamId, 'slot_index' => $slot]);
        if (!$preset || $preset->payload === null) {
            throw new NotFoundHttpException();
        }
        return $preset;
    }
    private function strength(Formation $formation): array
    {
        $rows = Yii::$app->db->createCommand('SELECT * FROM {{%formation_slot}} WHERE formation_id = :id ORDER BY zone FOR UPDATE', [':id' => $formation->id])->queryAll();
        $players = $this->lockedPlayers(array_column($rows, 'player_id'));
        $slots = [];
        foreach ($rows as $row) {
            $slot = new FormationSlot();
            FormationSlot::populateRecord($slot, $row);
            $slot->populateRelation('player', $players[(int) $slot->player_id] ?? null);
            $slots[] = $slot;
        }
        // Issue #151: loading a lineup can leave the goal empty; Tactics updates its notice live.
        return FormationStrengthHelper::calculate($formation, $slots)
            + ['keeper' => FormationStrengthHelper::hasKeeperInGoal($slots)];
    }
    /** InnoDB repeatable-read must not re-read old AR snapshots after acquiring locks. */
    private function lockedPlayers(array $ids): array
    {
        $ids = array_unique(array_map('intval', array_filter($ids)));
        sort($ids, SORT_NUMERIC);
        $players = [];
        foreach ($ids as $id) {
            $row = Yii::$app->db->createCommand('SELECT * FROM {{%player}} WHERE id = :id FOR UPDATE', [':id' => $id])->queryOne();
            if ($row) {
                $player = new Player();
                Player::populateRecord($player, $row);
                $players[$id] = $player;
            }
        }
        return $players;
    }
    private function checkSlot(int $slot): void
    {
        if ($slot < 1 || $slot > 3) {
            throw new BadRequestHttpException();
        }
    }
}

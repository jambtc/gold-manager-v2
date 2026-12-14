<?php

declare(strict_types=1);

namespace app\components;

use app\models\Formation;
use app\models\FormationSlot;
use app\models\ManMarking;
use app\models\Player;
use app\models\PlayerTalent;
use app\models\Team;
use Yii;

class FormationAutoHelper
{
    private const ROLE_ORDER = ['GK', 'DF', 'MF', 'WG', 'FW'];

    /**
     * SIP-0212: bonus added to a (player, zone) score when the player's preferred
     * foot matches the zone's lane (left-footed → left lane, right-footed → right
     * lane). Small on purpose (medium impact): breaks ties / places lateral players
     * on the correct side without overriding a clearly stronger player.
     */
    /** @var array<string, array<int, array{zone:int, role:string}>>|null */
    private static ?array $moduleTemplateCache = null;

    private static function moduleTemplate(): array
    {
        if (self::$moduleTemplateCache !== null) {
            return self::$moduleTemplateCache;
        }

        // Display zones: 7 cols × 9 rows. Zone = (row-1)*7 + col.
        // Row 1 = attack (top), row 9 = defense (bottom). GK = 64.
        // col: 1=far-left, 2=left, 3=center-left, 4=center, 5=center-right, 6=right, 7=far-right
        $d = static fn(int $row, int $col): int => ($row - 1) * 7 + $col;

        self::$moduleTemplateCache = [
            '4-4-2' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(5, 2), 'role' => 'MF'],
                ['zone' => $d(5, 3), 'role' => 'MF'],
                ['zone' => $d(5, 5), 'role' => 'MF'],
                ['zone' => $d(5, 6), 'role' => 'MF'],
                ['zone' => $d(2, 3), 'role' => 'FW'],
                ['zone' => $d(2, 5), 'role' => 'FW'],
            ],
            '4-4-2w' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(5, 3), 'role' => 'MF'],
                ['zone' => $d(5, 5), 'role' => 'MF'],
                ['zone' => $d(4, 1), 'role' => 'WG'],
                ['zone' => $d(4, 7), 'role' => 'WG'],
                ['zone' => $d(2, 3), 'role' => 'FW'],
                ['zone' => $d(2, 5), 'role' => 'FW'],
            ],
            '4-3-3' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(5, 2), 'role' => 'MF'],
                ['zone' => $d(5, 4), 'role' => 'MF'],
                ['zone' => $d(5, 6), 'role' => 'MF'],
                ['zone' => $d(2, 2), 'role' => 'FW'],
                ['zone' => $d(2, 4), 'role' => 'FW'],
                ['zone' => $d(2, 6), 'role' => 'FW'],
            ],
            '4-3-3w' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(5, 2), 'role' => 'MF'],
                ['zone' => $d(5, 4), 'role' => 'MF'],
                ['zone' => $d(5, 6), 'role' => 'MF'],
                ['zone' => $d(3, 2), 'role' => 'WG'],
                ['zone' => $d(2, 4), 'role' => 'FW'],
                ['zone' => $d(3, 6), 'role' => 'WG'],
            ],
            '3-5-2' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 4), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(6, 1), 'role' => 'MF'],
                ['zone' => $d(5, 3), 'role' => 'MF'],
                ['zone' => $d(5, 4), 'role' => 'MF'],
                ['zone' => $d(5, 5), 'role' => 'MF'],
                ['zone' => $d(6, 7), 'role' => 'MF'],
                ['zone' => $d(2, 3), 'role' => 'FW'],
                ['zone' => $d(2, 5), 'role' => 'FW'],
            ],
            '3-5-2w' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 4), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(5, 1), 'role' => 'WG'],
                ['zone' => $d(5, 3), 'role' => 'MF'],
                ['zone' => $d(5, 4), 'role' => 'MF'],
                ['zone' => $d(5, 5), 'role' => 'MF'],
                ['zone' => $d(5, 7), 'role' => 'WG'],
                ['zone' => $d(2, 3), 'role' => 'FW'],
                ['zone' => $d(2, 5), 'role' => 'FW'],
            ],
            '5-3-2' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 1), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 4), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 7), 'role' => 'DF'],
                ['zone' => $d(5, 2), 'role' => 'MF'],
                ['zone' => $d(5, 4), 'role' => 'MF'],
                ['zone' => $d(5, 6), 'role' => 'MF'],
                ['zone' => $d(2, 3), 'role' => 'FW'],
                ['zone' => $d(2, 5), 'role' => 'FW'],
            ],
            '4-2-3-1' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(6, 3), 'role' => 'MF'],
                ['zone' => $d(6, 5), 'role' => 'MF'],
                ['zone' => $d(4, 2), 'role' => 'MF'],
                ['zone' => $d(4, 4), 'role' => 'MF'],
                ['zone' => $d(4, 6), 'role' => 'MF'],
                ['zone' => $d(2, 4), 'role' => 'FW'],
            ],
            '4-2-3-1w' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(6, 3), 'role' => 'MF'],
                ['zone' => $d(6, 5), 'role' => 'MF'],
                ['zone' => $d(4, 1), 'role' => 'WG'],
                ['zone' => $d(4, 4), 'role' => 'MF'],
                ['zone' => $d(4, 7), 'role' => 'WG'],
                ['zone' => $d(2, 4), 'role' => 'FW'],
            ],
            '4-5-1' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(5, 1), 'role' => 'MF'],
                ['zone' => $d(5, 3), 'role' => 'MF'],
                ['zone' => $d(5, 4), 'role' => 'MF'],
                ['zone' => $d(5, 5), 'role' => 'MF'],
                ['zone' => $d(5, 7), 'role' => 'MF'],
                ['zone' => $d(2, 4), 'role' => 'FW'],
            ],
            '4-5-1w' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(5, 1), 'role' => 'WG'],
                ['zone' => $d(5, 3), 'role' => 'MF'],
                ['zone' => $d(5, 4), 'role' => 'MF'],
                ['zone' => $d(5, 5), 'role' => 'MF'],
                ['zone' => $d(5, 7), 'role' => 'WG'],
                ['zone' => $d(2, 4), 'role' => 'FW'],
            ],
            '3-4-3' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 4), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(5, 2), 'role' => 'MF'],
                ['zone' => $d(5, 3), 'role' => 'MF'],
                ['zone' => $d(5, 5), 'role' => 'MF'],
                ['zone' => $d(5, 6), 'role' => 'MF'],
                ['zone' => $d(2, 2), 'role' => 'FW'],
                ['zone' => $d(2, 4), 'role' => 'FW'],
                ['zone' => $d(2, 6), 'role' => 'FW'],
            ],
            '3-4-3w' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 4), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(5, 2), 'role' => 'MF'],
                ['zone' => $d(5, 3), 'role' => 'MF'],
                ['zone' => $d(5, 5), 'role' => 'MF'],
                ['zone' => $d(5, 6), 'role' => 'MF'],
                ['zone' => $d(2, 1), 'role' => 'WG'],
                ['zone' => $d(2, 4), 'role' => 'FW'],
                ['zone' => $d(2, 7), 'role' => 'WG'],
            ],
            '4-1-4-1' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(6, 4), 'role' => 'MF'],
                ['zone' => $d(4, 2), 'role' => 'MF'],
                ['zone' => $d(4, 3), 'role' => 'MF'],
                ['zone' => $d(4, 5), 'role' => 'MF'],
                ['zone' => $d(4, 6), 'role' => 'MF'],
                ['zone' => $d(2, 4), 'role' => 'FW'],
            ],
            '4-3-2-1' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(5, 2), 'role' => 'MF'],
                ['zone' => $d(5, 4), 'role' => 'MF'],
                ['zone' => $d(5, 6), 'role' => 'MF'],
                ['zone' => $d(3, 3), 'role' => 'FW'],
                ['zone' => $d(3, 5), 'role' => 'FW'],
                ['zone' => $d(2, 4), 'role' => 'FW'],
            ],
            '5-4-1' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 1), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 4), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 7), 'role' => 'DF'],
                ['zone' => $d(5, 2), 'role' => 'MF'],
                ['zone' => $d(5, 3), 'role' => 'MF'],
                ['zone' => $d(5, 5), 'role' => 'MF'],
                ['zone' => $d(5, 6), 'role' => 'MF'],
                ['zone' => $d(2, 4), 'role' => 'FW'],
            ],
            '4-1-3-2' => [
                ['zone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'role' => 'GK'],
                ['zone' => $d(8, 2), 'role' => 'DF'],
                ['zone' => $d(8, 3), 'role' => 'DF'],
                ['zone' => $d(8, 5), 'role' => 'DF'],
                ['zone' => $d(8, 6), 'role' => 'DF'],
                ['zone' => $d(6, 4), 'role' => 'MF'],
                ['zone' => $d(4, 2), 'role' => 'MF'],
                ['zone' => $d(4, 4), 'role' => 'MF'],
                ['zone' => $d(4, 6), 'role' => 'MF'],
                ['zone' => $d(2, 3), 'role' => 'FW'],
                ['zone' => $d(2, 5), 'role' => 'FW'],
            ],
        ];

        return self::$moduleTemplateCache;
    }

    /** @return string[] */
    public static function moduleOptions(): array
    {
        return array_keys(self::moduleTemplate());
    }

    /**
     * Canonical display layout for one module.
     *
     * @return list<array{zone:int,role:string}>
     */
    public static function moduleLayout(string $module): array
    {
        $module = self::normalizeModule($module);
        return self::moduleTemplate()[$module];
    }

    /** @return string[] */
    public static function tacticOptions(): array
    {
        return [
            'ultra_defensive', 'very_defensive', 'defensive',
            'balanced',
            'offensive', 'very_offensive', 'ultra_offensive',
        ];
    }

    public static function normalizeModule(string $module): string
    {
        $module = trim($module);
        return isset(self::moduleTemplate()[$module]) ? $module : '4-4-2';
    }

    /** @return array{key:string,name:string,slots:list<array{zone:int,role:string}>,custom_id:int|null} */
    public static function resolveModule(string $module, int $teamId): array
    {
        if ($module === 'current') { throw new \InvalidArgumentException('Choose a saved or standard module.'); }
        if (str_starts_with($module, 'custom:')) {
            if (!preg_match('/^custom:([1-9][0-9]{0,9})$/D', $module, $match)) { throw new \InvalidArgumentException('Invalid custom module.'); }
            $record = \app\models\FormationModule::findOne(['id' => $match[1], 'team_id' => $teamId]);
            if (!$record) { throw new \InvalidArgumentException('Custom module not found.'); }
            return ['key' => $record->key(), 'name' => $record->name, 'slots' => $record->slots(), 'custom_id' => (int) $record->id];
        }
        $key = self::normalizeModule($module);
        return ['key' => $key, 'name' => $key, 'slots' => self::moduleLayout($key), 'custom_id' => null];
    }

    /** Detects the module (e.g. "4-3-3") matching a formation's slot zones. Falls back to "4-4-2". */
    public static function detectModule(Formation $formation): string
    {
        $zones = array_map(
            static function ($zone): int {
                $zone = (int) $zone;
                return PitchZoneHelper::isStoredDisplayZone($zone)
                    ? PitchZoneHelper::decodeStoredDisplayZone($zone)
                    : $zone;
            },
            FormationSlot::find()
                ->select('zone')
                ->where(['formation_id' => $formation->id])
                ->column()
        );
        sort($zones);

        foreach (self::moduleTemplate() as $module => $template) {
            $tplZones = array_map(static fn(array $t): int => (int) $t['zone'], $template);
            sort($tplZones);
            if ($zones === $tplZones) {
                return $module;
            }
        }

        return '4-4-2';
    }

    public static function normalizeTactic(string $tactic): string
    {
        $tactic = trim($tactic);
        if ($tactic === 'all_out_attack') {
            return 'ultra_offensive';
        }
        return in_array($tactic, self::tacticOptions(), true) ? $tactic : 'balanced';
    }

    public function normalizeMarking(string $marking): string
    {
        $marking = trim($marking);
        return in_array($marking, ['zone', 'man'], true) ? $marking : 'zone';
    }

    public function normalizeTrainedTactic(string $trainedTactic): ?string
    {
        $allowed = ['pressing', 'contropiede', 'possesso', 'palla_bassa', 'lancio_lungo', 'catenaccio', 'fuorigioco', 'ampiezza_fasce', 'attacco_centrale'];
        $trainedTactic = trim($trainedTactic);
        return in_array($trainedTactic, $allowed, true) ? $trainedTactic : null;
    }

    /**
     * Auto-assign 11 starters based on module + tactic + player readiness.
     * Role-constrained: each slot accepts only players with matching base position.
     *
     * @return array{
     *   assigned:int,
     *   module:string,
     *   tactic:string,
     *   total_players:int,
     *   missing:int,
     *   missing_by_role:array<string,int>
     * }
     */
    public function autoAssign(
        Formation $formation,
        Team $team,
        string $module,
        string $tactic,
        string $marking = 'zone',
        int $offsideTrap = 1,
        string $trainedTactic = '',
        bool $youthOnly = false
    ): array {
        if ((int) $formation->team_id !== (int) $team->id || (int) $formation->is_snapshot !== 0) {
            throw new \InvalidArgumentException('Editable team formation required.');
        }
        $resolved = self::resolveModule($module, (int) $team->id);
        if ($youthOnly && $resolved['custom_id'] !== null) { throw new \InvalidArgumentException('Senior module required.'); }
        $module = $resolved['key'];
        $tactic = self::normalizeTactic($tactic);
        $marking = $this->normalizeMarking($marking);
        $offsideTrap = $offsideTrap > 0 ? 1 : 0;
        $trainedTactic = $this->normalizeTrainedTactic($trainedTactic);
        $slotsTemplate = $resolved['slots'];

        $playersQuery = Player::find()
            ->where(['team_id' => $team->id])
            ->orderBy(['general_skill' => SORT_DESC, 'position' => SORT_ASC, 'id' => SORT_ASC]);
        $playersQuery->andWhere(['is_youth' => $youthOnly ? 1 : 0]);
        $players = $playersQuery->all();
        $totalPlayers = count($players);

        if ($totalPlayers === 0) {
            FormationSlot::deleteAll(['formation_id' => $formation->id]);
            $formation->name = $resolved['custom_id'] === null ? 'Auto ' . $module : 'Custom ' . $resolved['name'];
            $formation->custom_module_id = $resolved['custom_id'];
            $formation->tactic = $tactic;
            $formation->marking = $marking;
            $formation->offside_trap = $offsideTrap;
            $formation->trained_tactic = $trainedTactic;
            $formation->save(false, ['name', 'custom_module_id', 'tactic', 'marking', 'offside_trap', 'trained_tactic', 'updated_at']);
            ManMarking::pruneForFormation((int) $team->id, (int) $formation->id);
            return [
                'assigned' => 0,
                'module' => $module,
                'tactic' => $tactic,
                'total_players' => 0,
                'missing' => 11,
                'missing_by_role' => ['GK' => 1, 'DF' => 0, 'MF' => 0, 'WG' => 0, 'FW' => 0],
            ];
        }

        $tacticTraining = $this->loadTacticTraining($team->id);

        $availablePlayers = array_values(array_filter(
            $players,
            static fn(Player $p): bool => FormationStrengthHelper::isAvailable($p)
        ));
        $talentsByPlayer = $this->loadTalentsByPlayer($availablePlayers);
        $experienceByPlayer = (new PlayerExperienceService())->getBonusMatrixForPlayers(
            array_map(static fn(Player $player): int => (int) $player->id, $availablePlayers)
        );
        $playersByRole = $this->groupPlayersByRole($availablePlayers);
        $slotsByRole = $this->groupTemplateSlotsByRole($slotsTemplate);
        $assignments = $this->assignPlayersToTemplate(
            $slotsTemplate,
            $playersByRole,
            $tactic,
            $trainedTactic,
            $tacticTraining,
            $talentsByPlayer,
            $experienceByPlayer
        );

        $tx = Yii::$app->db->beginTransaction();
        try {
            FormationSlot::deleteAll(['formation_id' => $formation->id]);
            foreach ($assignments as $row) {
                $storeZone = $row['zone'];
                if ($storeZone >= 1 && $storeZone <= 63) {
                    $storeZone = PitchZoneHelper::encodeStoredDisplayZone($storeZone);
                }
                Yii::$app->db->createCommand()->insert(FormationSlot::tableName(), [
                    'formation_id' => $formation->id,
                    'zone' => $storeZone,
                    'player_id' => $row['player_id'],
                ])->execute();
            }

            $formation->name = $resolved['custom_id'] === null ? 'Auto ' . $module : 'Custom ' . $resolved['name'];
            $formation->custom_module_id = $resolved['custom_id'];
            $formation->tactic = $tactic;
            $formation->marking = $marking;
            $formation->offside_trap = $offsideTrap;
            $formation->trained_tactic = $trainedTactic;
            $formation->updated_at = time();
            if (!$formation->save(false, ['name', 'custom_module_id', 'tactic', 'marking', 'offside_trap', 'trained_tactic', 'updated_at'])) {
                throw new \RuntimeException('Cannot save assigned formation.');
            }
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }

        ManMarking::pruneForFormation((int) $team->id, (int) $formation->id);

        $assigned = count($assignments);
        $assignedByRole = ['GK' => 0, 'DF' => 0, 'MF' => 0, 'WG' => 0, 'FW' => 0];
        foreach ($assignments as $row) {
            $zoneRole = (string) $row['role'];
            if (isset($assignedByRole[$zoneRole])) {
                $assignedByRole[$zoneRole]++;
            }
        }
        $missingByRole = ['GK' => 0, 'DF' => 0, 'MF' => 0, 'WG' => 0, 'FW' => 0];
        foreach (self::ROLE_ORDER as $role) {
            $required = count($slotsByRole[$role] ?? []);
            $missingByRole[$role] = max(0, $required - ($assignedByRole[$role] ?? 0));
        }

        return [
            'assigned' => $assigned,
            'module' => $module,
            'tactic' => $tactic,
            'total_players' => $totalPlayers,
            'missing' => max(0, 11 - $assigned),
            'missing_by_role' => $missingByRole,
        ];
    }

    /**
     * Tests all modules and tactics, returns the best combination.
     * Does NOT save — caller decides whether to apply via autoAssign().
     *
     * @param array{dept?:array{GK?:int,DF?:int,MF?:int,FW?:int}} $opponentStrength optional opponent dept strengths for matchup-aware scoring
     * @return array{module:string, tactic:string, focus:string, score:float, alternatives:array, ranking:array}
     */
    public function findBestFormation(Team $team, bool $youthOnly = false, array $opponentStrength = [], bool $includePersonal = true): array
    {
        $players = Player::find()
            ->where(['team_id' => $team->id, 'is_youth' => $youthOnly ? 1 : 0])
            ->andWhere(['or', ['injury_weeks' => null], ['injury_weeks' => 0]])
            ->andWhere(['or', ['suspended_matches' => null], ['suspended_matches' => 0]])
            ->all();

        if (empty($players)) {
            return ['module' => '4-4-2', 'tactic' => 'balanced', 'focus' => '', 'score' => 0, 'alternatives' => [], 'ranking' => []];
        }

        $templates = self::moduleTemplate(); $moduleNames = [];
        if (!$youthOnly && $includePersonal) {
            foreach (\app\models\FormationModule::find()->where(['team_id' => $team->id])->orderBy(['id' => SORT_ASC])->each() as $custom) {
                $templates[$custom->key()] = $custom->slots(); $moduleNames[$custom->key()] = $custom->name;
            }
        }
        $tacticTraining = $this->loadTacticTraining((int) $team->id);
        $talentsByPlayer = $this->loadTalentsByPlayer($players);
        $experienceByPlayer = (new PlayerExperienceService())->getBonusMatrixForPlayers(
            array_map(static fn(Player $player): int => (int) $player->id, $players)
        );

        $playersByRole = $this->groupPlayersByRole($players);

        $trainedTactics = ['pressing', 'contropiede', 'possesso', 'palla_bassa', 'lancio_lungo', 'catenaccio', 'fuorigioco', 'ampiezza_fasce', 'attacco_centrale'];
        $bestTrainedTactics = [];
        foreach ($trainedTactics as $tt) {
            $level = (int) ($tacticTraining[$tt] ?? 0);
            if ($level >= 15) {
                $bestTrainedTactics[$tt] = $level;
            }
        }
        arsort($bestTrainedTactics);
        $bestFocus = !empty($bestTrainedTactics) ? array_key_first($bestTrainedTactics) : '';

        $allTactics = self::tacticOptions();

        $results = [];
        foreach ($templates as $module => $template) {
            $bestScore = -999;
            $bestTactic = 'balanced';

            foreach ($allTactics as $tactic) {
                $assignments = $this->assignPlayersToTemplate(
                    $template,
                    $playersByRole,
                    $tactic,
                    $bestFocus,
                    $tacticTraining,
                    $talentsByPlayer,
                    $experienceByPlayer
                );

                $tempFormation = new Formation();
                $tempFormation->team_id = $team->id;
                $tempFormation->tactic = $tactic;
                $tempFormation->trained_tactic = $bestFocus;

                $tempSlots = [];
                foreach ($assignments as $assignment) {
                    $slot = new FormationSlot();
                    // Module templates use display cells (1..63), whose numeric
                    // values can collide with canonical engine zones (10, 21..23,
                    // 31..33, ...). Preserve their coordinate system explicitly.
                    $zone = (int) $assignment['zone'];
                    $slot->zone = $zone >= 1 && $zone <= 63
                        ? PitchZoneHelper::encodeStoredDisplayZone($zone)
                        : $zone;
                    $slot->populateRelation('player', $assignment['player']);
                    $tempSlots[] = $slot;
                }

                $engineStrength = FormationStrengthHelper::calculate(
                    $tempFormation,
                    $tempSlots,
                    true,
                    true
                );
                $score = self::finalFormationScore($engineStrength)
                    + self::matchupBonus($engineStrength, $opponentStrength);

                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestTactic = $tactic;
                    $bestStrength = $engineStrength;
                }
            }

            $results[] = [
                'module'   => $module,
                'module_name' => $moduleNames[$module] ?? $module,
                'tactic'   => $bestTactic,
                'focus'    => $bestFocus,
                'score'    => round($bestScore, 2),
                'strength' => $bestStrength ?? [],
            ];
        }

        usort($results, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

        $best = $results[0];
        return [
            'module'       => $best['module'],
            'tactic'       => $best['tactic'],
            'focus'        => $best['focus'],
            'score'        => $best['score'],
            'alternatives' => array_slice($results, 1, 2),
            'ranking'      => $results,
        ];
    }

    /**
     * Keep every formation tied at the highest score shown to the manager.
     * Ranking calculations retain decimals, while the UI intentionally shows
     * whole numbers; equivalence must therefore use the same rounding.
     *
     * @param array<int,array<string,mixed>> $ranking
     * @return array<int,array<string,mixed>>
     */
    public static function topDisplayScoreResults(array $ranking): array
    {
        if ($ranking === []) {
            return [];
        }

        $topScore = (int) round((float) ($ranking[0]['score'] ?? 0));
        return array_values(array_filter(
            $ranking,
            static fn(array $item): bool => (int) round((float) ($item['score'] ?? 0)) === $topScore
        ));
    }

    /**
     * @param Player[] $players
     * @return array<string,Player[]>
     */
    private function groupPlayersByRole(array $players): array
    {
        $playersByRole = ['GK' => [], 'DF' => [], 'MF' => [], 'WG' => [], 'FW' => []];
        foreach ($players as $player) {
            $role = strtoupper((string) $player->position);
            if (!isset($playersByRole[$role])) {
                continue;
            }
            $playersByRole[$role][] = $player;
            if ($role === 'WG') {
                // Wingers first compete for dedicated WG slots and may fall back
                // to FW slots. Other cross-role substitutions stay forbidden.
                $playersByRole['FW'][] = $player;
            }
        }
        return $playersByRole;
    }

    /**
     * @return array<string,int[]>
     */
    private function groupTemplateSlotsByRole(array $template): array
    {
        $slotsByRole = ['GK' => [], 'DF' => [], 'MF' => [], 'WG' => [], 'FW' => []];
        foreach ($template as $slot) {
            $role = strtoupper((string) ($slot['role'] ?? ''));
            if (isset($slotsByRole[$role])) {
                $slotsByRole[$role][] = (int) $slot['zone'];
            }
        }
        return $slotsByRole;
    }

    /**
     * Shared hard-role, lane-aware assignment used by autoAssign() and
     * findBestFormation().
     *
     * @param array<string,Player[]> $playersByRole
     * @param array<string,int> $tacticTraining
     * @param array<int,array<string,int>> $talentsByPlayer
     * @param array<int,array{quadrant:array<string,float>,cell:array<int,float>}> $experienceByPlayer
     * @return array<int,array{zone:int,player_id:int,player:Player,role:string,score:float}>
     */
    private function assignPlayersToTemplate(
        array $template,
        array $playersByRole,
        string $tactic,
        ?string $trainedTactic,
        array $tacticTraining,
        array $talentsByPlayer,
        array $experienceByPlayer
    ): array {
        $slotsByRole = $this->groupTemplateSlotsByRole($template);
        $assignments = [];
        $assignedPlayers = [];

        foreach (self::ROLE_ORDER as $role) {
            $zones = $slotsByRole[$role] ?? [];
            $candidates = $playersByRole[$role] ?? [];
            if (empty($zones) || empty($candidates)) {
                continue;
            }

            $eligible = [];
            $playersById = [];
            $scoreMatrix = [];
            foreach ($candidates as $player) {
                $playerId = (int) $player->id;
                if (isset($assignedPlayers[$playerId]) || isset($playersById[$playerId])) {
                    continue;
                }
                $eligible[] = $player;
                $playersById[$playerId] = $player;
                foreach ($zones as $zone) {
                    $scoreMatrix[$playerId][$zone] = $this->scorePlayerForSlot(
                        $player,
                        $role,
                        (int) $zone,
                        $tactic,
                        $trainedTactic,
                        $tacticTraining,
                        $talentsByPlayer[$playerId] ?? [],
                        $experienceByPlayer[$playerId] ?? ['quadrant' => [], 'cell' => []]
                    );
                }
            }

            foreach ($this->optimalRoleAssignment($zones, $eligible, $scoreMatrix) as $row) {
                $playerId = (int) $row['player_id'];
                $zone = (int) $row['zone'];
                if (!isset($playersById[$playerId])) {
                    continue;
                }
                $assignedPlayers[$playerId] = true;
                $assignments[] = [
                    'zone' => $zone,
                    'player_id' => $playerId,
                    'player' => $playersById[$playerId],
                    'role' => $role,
                    'score' => (float) ($scoreMatrix[$playerId][$zone] ?? 0.0),
                ];
            }
        }

        return $assignments;
    }

    /**
     * Canonical player/slot scorer shared by every automatic formation flow.
     *
     * @param array<string,int> $tacticTraining
     * @param array<string,int> $talents
     * @param array{quadrant:array<string,float>,cell:array<int,float>} $experience
     */
    private function scorePlayerForSlot(
        Player $player,
        string $role,
        int $displayZone,
        string $tactic,
        ?string $trainedTactic,
        array $tacticTraining,
        array $talents,
        array $experience
    ): float {
        $zone = PitchZoneHelper::normalizeDisplayZone($displayZone);
        $lane = PitchZoneHelper::laneCode($zone);
        $quadrant = QuadrantHelper::zoneToQuadrant($zone);
        $cell = PitchZoneHelper::toLegacyDisplayZone($zone);
        $breakdown = StrengthProfileV2::slotBreakdown([
            'player_role' => (string) $player->position,
            'expected_role' => $role === 'WG' ? 'FW' : $role,
            'lane' => $lane,
            'foot' => (string) $player->foot,
            'skills' => [
                'po' => (float) $player->skill_po,
                'df' => (float) $player->skill_df,
                'cn' => (float) $player->skill_cn,
                'pa' => (float) $player->skill_pa,
                'rg' => (float) $player->skill_rg,
                'cr' => (float) $player->skill_cr,
                'tc' => (float) $player->skill_tc,
                'tr' => (float) $player->skill_tr,
            ],
            'form' => (float) $player->form,
            'freshness' => (float) $player->freshness,
            'condition' => (float) $player->condition,
            'quadrant_bonus' => (float) ($experience['quadrant'][$quadrant] ?? 0.0),
            'cell_bonus' => (float) ($experience['cell'][$cell] ?? 0.0),
        ], true, null, $tactic);

        $score = (float) $breakdown['score'];
        $score += $this->tacticScore($player, $role, $tactic, $tacticTraining);
        $score += $this->focusScore($player, $role, $trainedTactic, $tacticTraining, $talents);

        return round($score, 3);
    }

    /**
     * Exact assignment of a line's zones to distinct players, maximising total
     * score. Dynamic programming keeps complexity O(players * 2^zones * zones),
     * so every eligible player is considered without a greedy candidate cap.
     *
     * @param int[]                              $zones
     * @param Player[]                           $players
     * @param array<int, array<int, float>>      $scoreMatrix  [playerId][zone] => score
     * @return array<int, array{zone:int, player_id:int}>
     */
    private function optimalRoleAssignment(array $zones, array $players, array $scoreMatrix): array
    {
        $numZones = count($zones);
        if ($numZones === 0 || empty($players)) {
            return [];
        }

        usort($players, static fn(Player $a, Player $b): int => (int) $a->id <=> (int) $b->id);
        $states = [0 => ['total' => 0.0, 'assignments' => []]];
        foreach ($players as $player) {
            $playerId = (int) $player->id;
            $next = $states;
            foreach ($states as $mask => $state) {
                foreach ($zones as $zoneIndex => $zone) {
                    $bit = 1 << $zoneIndex;
                    if (($mask & $bit) !== 0) {
                        continue;
                    }
                    $newMask = $mask | $bit;
                    $newTotal = $state['total'] + (float) ($scoreMatrix[$playerId][$zone] ?? 0.0);
                    if (isset($next[$newMask]) && $next[$newMask]['total'] >= $newTotal) {
                        continue;
                    }
                    $newAssignments = $state['assignments'];
                    $newAssignments[] = ['zone' => (int) $zone, 'player_id' => $playerId];
                    $next[$newMask] = [
                        'total' => $newTotal,
                        'assignments' => $newAssignments,
                    ];
                }
            }
            $states = $next;
        }

        $bestMask = 0;
        $bestCount = 0;
        $bestTotal = -INF;
        foreach ($states as $mask => $state) {
            $count = 0;
            for ($i = 0; $i < $numZones; $i++) {
                if (($mask & (1 << $i)) !== 0) {
                    $count++;
                }
            }
            if ($count < $bestCount || ($count === $bestCount && $state['total'] <= $bestTotal)) {
                continue;
            }
            $bestMask = $mask;
            $bestCount = $count;
            $bestTotal = $state['total'];
        }

        $assignments = $states[$bestMask]['assignments'] ?? [];
        usort($assignments, static function (array $a, array $b) use ($zones): int {
            $aIndex = array_search($a['zone'], $zones, true);
            $bIndex = array_search($b['zone'], $zones, true);
            return $aIndex <=> $bIndex;
        });

        return $assignments;
    }

    /**
     * @param array<string, int> $training
     */
    private function tacticScore(Player $player, string $role, string $tactic, array $training): float
    {
        $isOffensive = in_array($tactic, ['offensive', 'very_offensive', 'ultra_offensive', 'all_out_attack'], true);
        $isDefensive = in_array($tactic, ['defensive', 'very_defensive', 'ultra_defensive'], true);

        if ($isOffensive) {
            $base = ($player->skill_tr * 0.05) + ($player->skill_tc * 0.04) + ($player->skill_cr * 0.03);
            $roleBonus = ($role === 'FW' || $role === 'WG' || $player->position === 'WG') ? 4.0 : ($role === 'MF' ? 1.8 : 0.0);
            $trainBonus = (($training['contropiede'] ?? 0) + ($training['palla_bassa'] ?? 0)) * 0.02;
            return $base + $roleBonus + $trainBonus;
        }

        if ($isDefensive) {
            $base = ($player->skill_df * 0.06) + ($player->skill_cn * 0.04) + ($player->skill_po * 0.05);
            $roleBonus = ($role === 'DF' || $role === 'GK') ? 4.0 : 0.0;
            $trainBonus = (($training['catenaccio'] ?? 0) + ($training['fuorigioco'] ?? 0)) * 0.02;
            return $base + $roleBonus + $trainBonus;
        }

        $base = ($player->skill_pa * 0.04) + ($player->skill_rg * 0.04) + ($player->skill_cn * 0.02);
        $roleBonus = ($role === 'MF') ? 2.0 : (($role === 'WG' || $player->position === 'WG') ? 1.0 : 0.0);
        $trainBonus = (($training['possesso'] ?? 0) + ($training['pressing'] ?? 0)) * 0.015;
        return $base + $roleBonus + $trainBonus;
    }

    /**
     * Apply additional ranking for the selected trained tactic focus.
     * Keeps impact bounded to avoid overriding base positional quality.
     *
     * @param array<string,int> $training
     * @param array<string,int> $talents
     */
    private function focusScore(
        Player $player,
        string $role,
        ?string $trainedTactic,
        array $training,
        array $talents
    ): float {
        if ($trainedTactic === null || $trainedTactic === '') {
            return 0.0;
        }

        $focusLevel = max(0, min(100, (int) ($training[$trainedTactic] ?? 0)));
        if ($focusLevel <= 0) {
            return 0.0;
        }

        $focusFactor = $focusLevel / 100.0;
        $freshnessFactor = ((int) $player->freshness) / 100.0;
        $conditionFactor = ((int) $player->condition) / 100.0;
        $energy = ($freshnessFactor + $conditionFactor) / 2.0;

        $talentLv = static fn(string $code): int => max(0, min(3, (int) ($talents[$code] ?? 0)));

        $profile = 0.0;
        $roleBonus = 0.0;
        switch ($trainedTactic) {
            case 'lancio_lungo':
                $profile = ($player->skill_tr * 0.05)
                    + ($player->skill_tc * 0.04)
                    + ($player->skill_pa * 0.03)
                    + ($player->skill_cr * 0.02)
                    + ($energy * 2.0)
                    + ($talentLv('velocita') * 0.9)
                    + ($talentLv('finalizzazione') * 0.6)
                    + ($talentLv('visione') * 0.5);
                $roleBonus = $role === 'FW' ? 2.0 : ($role === 'MF' ? 1.0 : 0.0);
                break;

            case 'catenaccio':
                $profile = ($player->skill_df * 0.05)
                    + ($player->skill_cn * 0.05)
                    + ($player->skill_po * 0.03)
                    + ($energy * 3.0)
                    + ($talentLv('marcatura') * 0.9);
                $roleBonus = ($role === 'DF' || $role === 'GK') ? 2.0 : 0.0;
                break;

            case 'pressing':
                $profile = ($player->skill_cn * 0.05)
                    + ($player->skill_df * 0.03)
                    + ($player->skill_rg * 0.02)
                    + ($freshnessFactor * 2.3)
                    + ($conditionFactor * 2.3);
                $roleBonus = $role === 'MF' ? 1.5 : ($role === 'FW' ? 1.0 : 0.5);
                break;

            case 'contropiede':
                $profile = ($player->skill_tr * 0.05)
                    + ($player->skill_tc * 0.04)
                    + ($player->skill_pa * 0.03)
                    + ($player->skill_cr * 0.02)
                    + ($energy * 1.8)
                    + ($talentLv('velocita') * 0.9)
                    + ($talentLv('dribbling') * 0.6)
                    + ($talentLv('finalizzazione') * 0.6);
                $roleBonus = ($role === 'FW' || $role === 'MF') ? 1.8 : 0.0;
                break;

            case 'possesso':
                $profile = ($player->skill_pa * 0.05)
                    + ($player->skill_rg * 0.05)
                    + ($player->skill_tc * 0.03)
                    + ($energy * 1.6)
                    + ($talentLv('visione') * 0.8)
                    + ($talentLv('creativita') * 0.8);
                $roleBonus = $role === 'MF' ? 2.0 : 0.5;
                break;

            case 'palla_bassa':
                $profile = ($player->skill_pa * 0.05)
                    + ($player->skill_tc * 0.05)
                    + ($player->skill_rg * 0.03)
                    + ($freshnessFactor * 1.6)
                    + ($talentLv('visione') * 0.6)
                    + ($talentLv('dribbling') * 0.6)
                    + ($talentLv('freddezza') * 0.5);
                $roleBonus = $role === 'MF' ? 2.0 : ($role === 'DF' ? 0.8 : 0.5);
                break;

            case 'fuorigioco':
                $profile = ($player->skill_df * 0.05)
                    + ($player->skill_cn * 0.04)
                    + ($player->skill_po * 0.03)
                    + ($conditionFactor * 2.0)
                    + ($talentLv('marcatura') * 0.6);
                $roleBonus = ($role === 'DF' || $role === 'GK') ? 1.8 : 0.0;
                break;

            case 'ampiezza_fasce':
                $profile = ($player->skill_cr * 0.05)
                    + ($player->skill_tr * 0.04)
                    + ($player->skill_tc * 0.03)
                    + ($freshnessFactor * 2.0)
                    + ($talentLv('velocita') * 0.8)
                    + ($talentLv('dribbling') * 0.7);
                $roleBonus = $player->position === 'WG' ? 2.5 : ($role === 'MF' ? 1.8 : ($role === 'FW' ? 1.0 : 0.4));
                break;

            case 'attacco_centrale':
                $profile = ($player->skill_rg * 0.05)
                    + ($player->skill_pa * 0.04)
                    + ($player->skill_tc * 0.04)
                    + ($player->skill_tr * 0.03)
                    + ($energy * 1.8)
                    + ($talentLv('visione') * 0.8)
                    + ($talentLv('creativita') * 0.7)
                    + ($talentLv('finalizzazione') * 0.5);
                $roleBonus = $role === 'MF' ? 2.0 : ($player->position === 'WG' ? 0.8 : ($role === 'FW' ? 1.6 : 0.2));
                break;
        }

        $raw = $profile + $roleBonus;
        $scaled = $raw * (0.15 + (0.45 * $focusFactor));

        return round(max(-2.0, min(7.0, $scaled)), 3);
    }

    /**
     * @param Player[] $players
     * @return array<int,array<string,int>>
     */
    private function loadTalentsByPlayer(array $players): array
    {
        $ids = [];
        foreach ($players as $player) {
            $pid = (int) $player->id;
            if ($pid > 0) {
                $ids[] = $pid;
            }
        }
        $ids = array_values(array_unique($ids));
        if (empty($ids)) {
            return [];
        }

        $rows = PlayerTalent::find()
            ->where(['player_id' => $ids])
            ->all();

        $map = [];
        foreach ($rows as $row) {
            $pid = (int) $row->player_id;
            $code = (string) $row->code;
            $level = max(1, min(3, (int) $row->level));
            $map[$pid][$code] = $level;
        }

        return $map;
    }

    /**
     * @return array<string, int>
     */
    private function loadTacticTraining(int $teamId): array
    {
        $row = Yii::$app->db->createCommand(
            'SELECT pressing, contropiede, possesso, palla_bassa, lancio_lungo, catenaccio, fuorigioco,
                    ampiezza_fasce, attacco_centrale
             FROM {{%training_tactic}}
             WHERE team_id = :teamId
             ORDER BY season DESC
             LIMIT 1',
            [':teamId' => $teamId]
        )->queryOne();

        if (!$row) {
            return [];
        }

        return [
            'pressing'           => (int) ($row['pressing'] ?? 0),
            'contropiede'        => (int) ($row['contropiede'] ?? 0),
            'possesso'           => (int) ($row['possesso'] ?? 0),
            'palla_bassa'        => (int) ($row['palla_bassa'] ?? 0),
            'lancio_lungo'       => (int) ($row['lancio_lungo'] ?? 0),
            'catenaccio'         => (int) ($row['catenaccio'] ?? 0),
            'fuorigioco'         => (int) ($row['fuorigioco'] ?? 0),
            'ampiezza_fasce'     => (int) ($row['ampiezza_fasce'] ?? 0),
            'attacco_centrale'   => (int) ($row['attacco_centrale'] ?? 0),
        ];
    }

    /**
     * Raw dept gap: max(GK,DF,MF,FW) - min(GK,DF,MF,FW). Returns 0 if fewer than 2 depts filled.
     *
     * @param array{overall:int, dept:array<string,int>, starters:int} $strength
     */
    /**
     * Matchup bonus: how well this formation's dept profile counters the opponent.
     * Positive = better matchup, negative = worse.
     * Bounded to ±10 to avoid dominating the base score.
     *
     * @param array{dept?:array<string,int>} $myStrength
     * @param array{dept?:array<string,int>} $oppStrength
     */
    public static function matchupBonus(array $myStrength, array $oppStrength): float
    {
        if (empty($oppStrength['dept'])) {
            return 0.0;
        }
        $my  = $myStrength['dept']  ?? [];
        $opp = $oppStrength['dept'] ?? [];

        $myAtt  = max(1.0, (float) ($my['FW'] ?? 1));
        $myMid  = max(1.0, (float) ($my['MF'] ?? 1));
        $myDef  = max(1.0, (float) ($my['DF'] ?? 1));
        $oppAtt = max(1.0, (float) ($opp['FW'] ?? 1));
        $oppMid = max(1.0, (float) ($opp['MF'] ?? 1));
        $oppDef = max(1.0, (float) ($opp['DF'] ?? 1));

        $attEff  = ($myAtt  / $oppDef - 1.0) * 8.0;
        $midEff  = ($myMid  / $oppMid - 1.0) * 6.0;
        $defVuln = ($oppAtt / $myDef  - 1.0) * 8.0;

        return max(-10.0, min(10.0, $attEff + $midEff - $defVuln));
    }

    public static function balanceGap(array $strength): float
    {
        $dept   = $strength['dept'] ?? [];
        // SIP-0241: outfield only (exclude GK) so the attack-vs-defence spread isn't masked
        // by the goalkeeper's value.
        $values = array_values(array_filter([
            (float) ($dept['DF'] ?? 0),
            (float) ($dept['MF'] ?? 0),
            (float) ($dept['FW'] ?? 0),
        ], static fn(float $v): bool => $v > 0));

        return count($values) >= 2 ? max($values) - min($values) : 0.0;
    }

    /**
     * Balance penalty from SIP-0203: α × max(0, gap − τ).
     *
     * @param array{overall:int, dept:array<string,int>, starters:int} $strength
     */
    public static function balancePenalty(array $strength): float
    {
        $gap = self::balanceGap($strength);
        return self::balanceGapAlpha() * max(0.0, $gap - self::balanceGapThreshold());
    }

    /**
     * Legacy composite score (SIP-0203). Kept for backward-compat tests.
     * Uses overall (tactic-weighted) minus balance penalty.
     *
     * @param array{overall:int, dept:array<string,int>, starters:int} $strength
     */
    public static function compositeScore(array $strength): float
    {
        $overall = (float) ($strength['overall'] ?? 0);
        $values  = array_values(array_filter([
            (float) (($strength['dept'] ?? [])['GK'] ?? 0),
            (float) (($strength['dept'] ?? [])['DF'] ?? 0),
            (float) (($strength['dept'] ?? [])['MF'] ?? 0),
            (float) (($strength['dept'] ?? [])['FW'] ?? 0),
        ], static fn(float $v): bool => $v > 0));

        if (count($values) < 2) {
            return $overall;
        }

        return $overall - self::balancePenalty($strength);
    }

    /**
     * Primary formation score aligned to the Go engine weights (SIP-0204).
     * Weights: MID=35% (possession gate), ATT=30%, DEF=25%, GK=10%.
     * WG is excluded — its contribution is already counted inside MF and FW by the strength helper.
     *
     * @param array{overall:int, dept:array<string,int>, starters:int} $strength
     */
    public static function engineAlignedScore(array $strength): float
    {
        $dept = $strength['dept'] ?? [];
        $gk   = (float) ($dept['GK'] ?? 0);
        $def  = (float) ($dept['DF'] ?? 0);
        $mid  = (float) ($dept['MF'] ?? 0);
        $att  = (float) ($dept['FW'] ?? 0);
        return $gk * 0.10 + $def * 0.25 + $mid * 0.35 + $att * 0.30;
    }

    /**
     * Final formation score (SIP-0205): engine-aligned weights − balance penalty × occupancy.
     * This is the primary score used by findBestFormation().
     *
     * @param array{overall:int, dept:array<string,int>, starters:int} $strength
     */
    public static function finalFormationScore(array $strength): float
    {
        $engine    = self::engineAlignedScore($strength);
        $penalty   = self::balancePenalty($strength);
        // SIP-0241: also penalise a defence that lags the attacking push, so a strong-attack /
        // weak-defence lineup no longer outscores a balanced one of similar overall strength.
        $defVuln   = self::defensiveVulnerabilityPenalty($strength);
        $occupancy = max(0.0, min(1.0, ((int) ($strength['starters'] ?? 0)) / 11.0));
        return ($engine - $penalty - $defVuln) * $occupancy;
    }

    /**
     * SIP-0241: penalty proportional to how far the defence (DF) sits below the average of the
     * offensive departments (MF, FW). Zero when the defence keeps up. Weight is env-tunable.
     */
    public static function defensiveVulnerabilityPenalty(array $strength): float
    {
        $dept = $strength['dept'] ?? [];
        $def = (float) ($dept['DF'] ?? 0);
        $mid = (float) ($dept['MF'] ?? 0);
        $att = (float) ($dept['FW'] ?? 0);
        if ($def <= 0 || $mid <= 0 || $att <= 0) {
            return 0.0;
        }

        $offensivePush = ($mid + $att) / 2.0;
        return self::defensiveVulnerabilityAlpha() * max(0.0, $offensivePush - $def);
    }

    public static function defensiveVulnerabilityAlpha(): float
    {
        $raw = trim((string) getenv('GM_DEF_VULN_ALPHA'));
        if ($raw === '') {
            return 0.5;
        }
        return max(0.0, min(2.0, (float) $raw));
    }

    public static function balanceGapThreshold(): float
    {
        $raw = trim((string) getenv('GM_BALANCE_GAP_THRESHOLD'));
        if ($raw === '') {
            return 20.0;
        }
        return max(0.0, min(50.0, (float) $raw));
    }

    public static function balanceGapAlpha(): float
    {
        $raw = trim((string) getenv('GM_BALANCE_GAP_ALPHA'));
        if ($raw === '') {
            return 0.5;
        }
        return max(0.0, min(2.0, (float) $raw));
    }
}

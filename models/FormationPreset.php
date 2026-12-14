<?php

declare(strict_types=1);

namespace app\models;

use app\components\FormationAutoHelper;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $team_id
 * @property int $slot_index
 * @property string|null $name
 * @property string|null $payload
 * @property int $version
 */
final class FormationPreset extends ActiveRecord
{
    public const ROLE_FIELDS = ['captain_player_id', 'penalty_player_id', 'freekick_player_id', 'corner_player_id'];
    public static function tableName(): string
    {
        return '{{%formation_preset}}';
    }
    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }
    public function rules(): array
    {
        return [
            [['team_id', 'slot_index', 'version'], 'required'],
            [['team_id', 'version'], 'integer', 'min' => 1],
            ['slot_index', 'integer', 'min' => 1, 'max' => 3],
            ['name', 'filter', 'filter' => static fn($v) => is_string($v) ? trim($v) : $v],
            ['name', 'string', 'min' => 1, 'max' => 60],
            ['name', 'match', 'pattern' => '/^[^<>\x00-\x1F\x7F]+$/u'],
            ['payload', 'validatePayload', 'skipOnEmpty' => false],
        ];
    }
    public function validatePayload(): void
    {
        if ($this->name === null && $this->payload === null) {
            return;
        }
        try {
            if ($this->name === null || $this->name === '' || !$this->payload) {
                throw new \InvalidArgumentException('Invalid saved lineup.');
            }
            $this->data();
        } catch (\InvalidArgumentException $e) {
            $this->addError('payload', $e->getMessage());
        }
    }
    public static function settings(array $settings): array
    {
        $keys = ['tactic', 'marking', 'offside_trap', 'trained_tactic', 'effort_level'];
        if (count($settings) !== count($keys) || array_diff($keys, array_keys($settings))) {
            throw new \InvalidArgumentException('Invalid tactical settings.');
        }
        $helper = new FormationAutoHelper();
        if (
            !is_string($settings['tactic']) || !in_array($settings['tactic'], FormationAutoHelper::tacticOptions(), true)
            || !in_array($settings['marking'], ['zone', 'man'], true)
            || !in_array($settings['offside_trap'], [0, 1], true)
            || !in_array($settings['effort_level'], [0, 25, 50, 75, 100], true)
            || ($settings['trained_tactic'] !== null && (!is_string($settings['trained_tactic'])
                || $helper->normalizeTrainedTactic($settings['trained_tactic']) !== $settings['trained_tactic']))
        ) {
            throw new \InvalidArgumentException('Invalid tactical settings.');
        }
        return $settings;
    }
    public function data(): array
    {
        if (!is_string($this->payload) || strlen($this->payload) > 32768) {
            throw new \InvalidArgumentException('Invalid saved lineup.');
        }
        try {
            $data = json_decode($this->payload, true, 12, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Invalid saved lineup.');
        }
        $keys = ['version', 'format', 'slots', 'settings', 'roles', 'custom_module_id'];
        if (
            !is_array($data) || count($data) !== count($keys) || array_diff($keys, array_keys($data))
            || $data['version'] !== 1 || $data['format'] !== 'display-v1'
            || !is_array($data['slots']) || !array_is_list($data['slots']) || count($data['slots']) !== 11
            || !is_array($data['settings']) || !is_array($data['roles'])
            || ($data['custom_module_id'] !== null && (!is_int($data['custom_module_id']) || $data['custom_module_id'] < 1))
        ) {
            throw new \InvalidArgumentException('Invalid saved lineup.');
        }
        self::settings($data['settings']);
        $zones = [];
        $players = [];
        foreach ($data['slots'] as $slot) {
            if (
                !is_array($slot) || count($slot) !== 4 || array_diff(['zone', 'player_id', 'name', 'position'], array_keys($slot))
                || !is_int($slot['zone']) || !is_int($slot['player_id']) || $slot['player_id'] < 1
                || isset($players[$slot['player_id']]) || !is_string($slot['name']) || mb_strlen($slot['name']) > 255
                || !in_array($slot['position'], ['GK', 'DF', 'MF', 'WG', 'FW'], true)
            ) {
                throw new \InvalidArgumentException('Invalid saved players.');
            }
            $players[$slot['player_id']] = true;
            $zones[] = $slot['zone'];
        }
        (new FormationModule(['layout' => json_encode(['version' => 1, 'format' => 'display-v1', 'zones' => $zones], JSON_THROW_ON_ERROR)]))->slots();
        if (count($data['roles']) !== 4 || array_diff(self::ROLE_FIELDS, array_keys($data['roles']))) {
            throw new \InvalidArgumentException('Invalid saved roles.');
        }
        foreach ($data['roles'] as $id) {
            if ($id !== null && (!is_int($id) || !isset($players[$id]))) {
                throw new \InvalidArgumentException('Invalid saved roles.');
            }
        }
        return $data;
    }
}

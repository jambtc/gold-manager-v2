<?php

declare(strict_types=1);

namespace app\components;

use app\models\Player;
use app\models\PlayerTalent;

final class PlayerAttributeHelper
{
    /** @var array<string,array<string,float>> Each talent now trains from its own dedicated allocation field (independent budget per SIP-0313), not a shared base-skill pool. */
    private const TALENT_TRAINING_SIGNALS = [
        'creativita' => ['alloc_creativita' => 1.00],
        'dribbling' => ['alloc_dribbling' => 1.00],
        'velocita' => ['alloc_velocita' => 1.00],
        'visione' => ['alloc_visione' => 1.00],
        'marcatura' => ['alloc_marcatura' => 1.00],
        'riflessi' => ['alloc_riflessi' => 1.00],
        'finalizzazione' => ['alloc_finalizzazione' => 1.00],
        'freddezza' => ['alloc_freddezza' => 1.00],
        'calci_piazzati' => ['alloc_calci_piazzati' => 1.00],
        'colpo_di_testa' => ['alloc_colpo_di_testa' => 1.00],
    ];

    /** @var array<string,string> talent code => Player dimension gating its growth (SIP-0313), so 2+ talents no longer share one capped budget. */
    private const TALENT_GATE_SOURCE = [
        'calci_piazzati' => 'experience',
        'riflessi' => 'freshness',
        'velocita' => 'freshness',
        'colpo_di_testa' => 'condition',
        'dribbling' => 'morale',
        'finalizzazione' => 'morale',
        'creativita' => 'morale',
        'visione' => 'experience',
        'marcatura' => 'experience',
        'freddezza' => 'morale_crisis',
    ];

    private const TALENT_AFFINITY_WEIGHTS = [
        0 => 1,
        1 => 2,
        2 => 5,
        3 => 20,
    ];

    /** @var array<string,array<string,int>> */
    private const TALENT_ROLE_CATALOG = [
        'GK' => [
            'riflessi' => 3,
        ],
        'DF' => [
            'marcatura' => 3,
            'colpo_di_testa' => 3,
            'velocita' => 2,
            'visione' => 1,
            'freddezza' => 1,
            'calci_piazzati' => 1,
        ],
        'MF' => [
            'creativita' => 3,
            'visione' => 3,
            'dribbling' => 2,
            'freddezza' => 2,
            'calci_piazzati' => 2,
            'marcatura' => 1,
            'velocita' => 1,
            'finalizzazione' => 1,
            'colpo_di_testa' => 1,
        ],
        'WG' => [
            'dribbling' => 3,
            'velocita' => 3,
            'creativita' => 2,
            'visione' => 2,
            'finalizzazione' => 2,
            'freddezza' => 2,
            'calci_piazzati' => 2,
            'colpo_di_testa' => 2,
        ],
        'FW' => [
            'finalizzazione' => 3,
            'freddezza' => 3,
            'dribbling' => 2,
            'velocita' => 2,
            'calci_piazzati' => 2,
            'colpo_di_testa' => 2,
            'creativita' => 1,
            'visione' => 1,
        ],
    ];

    /** @return array<int,array{key:string,label:string,value:int}> */
    public static function technicalAttributes(Player $player): array
    {
        return [
            ['key' => 'skill_po', 'label' => \Yii::t('app', 'Saves'),     'value' => (int) $player->skill_po],
            ['key' => 'skill_df', 'label' => \Yii::t('app', 'Defence'),   'value' => (int) $player->skill_df],
            ['key' => 'skill_cn', 'label' => \Yii::t('app', 'Tackles'),   'value' => (int) $player->skill_cn],
            ['key' => 'skill_pa', 'label' => \Yii::t('app', 'Passes'),    'value' => (int) $player->skill_pa],
            ['key' => 'skill_rg', 'label' => \Yii::t('app', 'Playmaker'), 'value' => (int) $player->skill_rg],
            ['key' => 'skill_cr', 'label' => \Yii::t('app', 'Cross'),     'value' => (int) $player->skill_cr],
            ['key' => 'skill_tc', 'label' => \Yii::t('app', 'Technique'), 'value' => (int) $player->skill_tc],
            ['key' => 'skill_tr', 'label' => \Yii::t('app', 'Shot'),      'value' => (int) $player->skill_tr],
        ];
    }

    /** @return array<int,array{key:string,label:string,value:int,is_percent:bool}> */
    public static function formAttributes(Player $player): array
    {
        return [
            ['key' => 'form',       'label' => \Yii::t('app', 'Form'),       'value' => (int) $player->form,      'is_percent' => true],
            ['key' => 'freshness',  'label' => \Yii::t('app', 'Freshness'), 'value' => (int) $player->freshness, 'is_percent' => true],
            ['key' => 'condition',  'label' => \Yii::t('app', 'Condition'), 'value' => (int) $player->condition, 'is_percent' => true],
            ['key' => 'experience', 'label' => \Yii::t('app', 'Experience'),'value' => (int) $player->experience,'is_percent' => false],
        ];
    }

    private const FRESHNESS_AGE_YOUNG_MAX = 21;
    private const FRESHNESS_AGE_PRIME_MAX = 28;
    private const FRESHNESS_AGE_VETERAN_MAX = 32;
    private const FRESHNESS_AGE_YOUNG_MULT = 0.90;
    private const FRESHNESS_AGE_PRIME_MULT = 1.00;
    private const FRESHNESS_AGE_VETERAN_MULT = 1.07;
    private const FRESHNESS_AGE_OLDER_MULT = 1.15;

    /**
     * Match freshness cost by age. Young players recover the same way as before,
     * but spend less freshness during the match; older players spend more.
     */
    public static function matchFreshnessAgeMultiplier(int $age): float
    {
        $age = max(15, min(99, $age));
        $config = self::matchFreshnessAgeConfig();

        return match (true) {
            $age <= $config['young_max'] => $config['young_mult'],
            $age <= $config['prime_max'] => $config['prime_mult'],
            $age <= $config['veteran_max'] => $config['veteran_mult'],
            default => $config['older_mult'],
        };
    }

    /**
     * @return array{young_max:int,prime_max:int,veteran_max:int,young_mult:float,prime_mult:float,veteran_mult:float,older_mult:float}
     */
    private static function matchFreshnessAgeConfig(): array
    {
        $youngMax = self::boundedIntEnv(
            'GM_FRESHNESS_AGE_YOUNG_MAX',
            self::FRESHNESS_AGE_YOUNG_MAX,
            15,
            60
        );
        $primeMax = self::boundedIntEnv(
            'GM_FRESHNESS_AGE_PRIME_MAX',
            self::FRESHNESS_AGE_PRIME_MAX,
            15,
            60
        );
        $veteranMax = self::boundedIntEnv(
            'GM_FRESHNESS_AGE_VETERAN_MAX',
            self::FRESHNESS_AGE_VETERAN_MAX,
            15,
            60
        );

        if (!($youngMax < $primeMax && $primeMax < $veteranMax)) {
            $youngMax = self::FRESHNESS_AGE_YOUNG_MAX;
            $primeMax = self::FRESHNESS_AGE_PRIME_MAX;
            $veteranMax = self::FRESHNESS_AGE_VETERAN_MAX;
        }

        $youngMult = self::boundedFloatEnv(
            'GM_FRESHNESS_AGE_YOUNG_MULT',
            self::FRESHNESS_AGE_YOUNG_MULT,
            0.50,
            0.99
        );
        $primeMult = self::boundedFloatEnv(
            'GM_FRESHNESS_AGE_PRIME_MULT',
            self::FRESHNESS_AGE_PRIME_MULT,
            0.75,
            1.25
        );
        $veteranMult = self::boundedFloatEnv(
            'GM_FRESHNESS_AGE_VETERAN_MULT',
            self::FRESHNESS_AGE_VETERAN_MULT,
            0.75,
            1.50
        );
        $olderMult = self::boundedFloatEnv(
            'GM_FRESHNESS_AGE_OLDER_MULT',
            self::FRESHNESS_AGE_OLDER_MULT,
            1.01,
            1.50
        );

        if (!($youngMult < $primeMult && $primeMult <= $veteranMult && $veteranMult < $olderMult)) {
            $youngMult = self::FRESHNESS_AGE_YOUNG_MULT;
            $primeMult = self::FRESHNESS_AGE_PRIME_MULT;
            $veteranMult = self::FRESHNESS_AGE_VETERAN_MULT;
            $olderMult = self::FRESHNESS_AGE_OLDER_MULT;
        }

        return [
            'young_max' => $youngMax,
            'prime_max' => $primeMax,
            'veteran_max' => $veteranMax,
            'young_mult' => $youngMult,
            'prime_mult' => $primeMult,
            'veteran_mult' => $veteranMult,
            'older_mult' => $olderMult,
        ];
    }

    private static function boundedIntEnv(string $key, int $default, int $min, int $max): int
    {
        $raw = trim((string) getenv($key));
        if ($raw === '' || filter_var($raw, FILTER_VALIDATE_INT) === false) {
            return $default;
        }

        $value = (int) $raw;

        return ($value >= $min && $value <= $max) ? $value : $default;
    }

    private static function boundedFloatEnv(string $key, float $default, float $min, float $max): float
    {
        $raw = trim((string) getenv($key));
        if ($raw === '' || !is_numeric($raw)) {
            return $default;
        }

        $value = (float) $raw;

        return ($value >= $min && $value <= $max) ? $value : $default;
    }

    /**
     * Ordina per: ruolo (GK→DF→MF→WG→FW), poi OVR (getNaturalOverall) desc, poi
     * form/freshness/condition desc come spareggi. Ordine canonico SIP-0210 #3.
     *
     * Era copiato identico in tre punti (training, team view, contract view). Il terzo
     * ordina Contract, non Player: per questo l'estrattore opzionale ricava il Player
     * dall'elemento (identità di default). general_skill — l'ordinamento grezzo lato DB —
     * è un'altra cosa e non passa di qui.
     *
     * @template T
     * @param T[] $items
     * @param (callable(T):Player)|null $playerOf estrae il Player dall'elemento; identità se null
     * @return T[]
     */
    public static function sortByPositionAndOvr(array $items, ?callable $playerOf = null): array
    {
        $playerOf ??= static fn($item) => $item;
        $order = ['GK' => 0, 'DF' => 1, 'MF' => 2, 'WG' => 3, 'FW' => 4];

        usort($items, static function ($a, $b) use ($order, $playerOf): int {
            $pa = $playerOf($a);
            $pb = $playerOf($b);
            $ra = $order[strtoupper((string) $pa->position)] ?? 9;
            $rb = $order[strtoupper((string) $pb->position)] ?? 9;
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            return [(int) $pb->getNaturalOverall(), (int) $pb->form, (int) $pb->freshness, (int) $pb->condition]
                <=> [(int) $pa->getNaturalOverall(), (int) $pa->form, (int) $pa->freshness, (int) $pa->condition];
        });

        return $items;
    }

    /**
     * Talenti indipendenti dal carattere.
     * Max 2 per giocatore, livello 1..3.
     *
     * @return array<int,array{code:string,label:string,level:int,score:int}>
     */
    public static function talents(Player $player, int $max = 2): array
    {
        $max = max(1, min(2, $max));
        if ((int) $player->id <= 0) {
            return [];
        }

        $rows = PlayerTalent::find()
            ->where(['player_id' => (int) $player->id])
            ->orderBy(['level' => SORT_DESC, 'code' => SORT_ASC])
            ->all();

        $out = [];
        foreach ($rows as $talent) {
            $score = (int) round(((int) $talent->level / 3) * 100);
            $out[] = [
                'code'  => (string) $talent->code,
                'label' => \Yii::t('app', self::talentDefinitions()[(string) $talent->code]['label'] ?? ucfirst((string) $talent->code)),
                'level' => max(1, min(3, (int) $talent->level)),
                'score' => $score,
            ];
        }

        return array_slice($out, 0, $max);
    }

    /** Assign initial role-weighted talents (0..2) only if player has none yet. */
    public static function ensureInitialTalents(Player $player): int
    {
        if ((int) $player->id <= 0) {
            return 0;
        }

        $existing = (int) PlayerTalent::find()->where(['player_id' => (int) $player->id])->count();
        if ($existing > 0) {
            return 0;
        }

        $roll = random_int(1, 100);
        $count = $roll <= 35 ? 0 : ($roll <= 82 ? 1 : 2);
        if ($count === 0) {
            return 0;
        }

        $picked = self::pickInitialTalentCodes((string) $player->position, $count);
        $now = time();
        $created = 0;

        foreach ($picked as $code) {
            $t = new PlayerTalent();
            $t->player_id = (int) $player->id;
            $t->code = (string) $code;
            $t->level = 1;
            $t->progress_weeks = 0;
            $t->progress_xp = 0.0;
            $t->created_at = $now;
            $t->updated_at = $now;
            if ($t->save()) {
                $created++;
            }
        }

        return $created;
    }

    /** @return array<string,array<string,int>> */
    public static function talentRoleCatalog(): array
    {
        return self::TALENT_ROLE_CATALOG;
    }

    /** Issue #87: talents the engine only reads for the goalkeeper. */
    public const GOALKEEPER_ONLY_TALENTS = ['riflessi'];

    /**
     * Issue #87: an outfield player can never own a goalkeeper-only talent, and a goalkeeper
     * owns only those (the engine reads nothing else for the keeper).
     */
    public static function talentFitsPosition(string $code, string $position): bool
    {
        $goalkeeperOnly = in_array($code, self::GOALKEEPER_ONLY_TALENTS, true);

        return strtoupper(trim($position)) === 'GK' ? $goalkeeperOnly : !$goalkeeperOnly;
    }

    /** @return array<string,int> talent code => weighted draw value */
    public static function initialTalentWeightsForPosition(string $position): array
    {
        $affinities = self::TALENT_ROLE_CATALOG[strtoupper(trim($position))] ?? [];
        $weights = [];
        foreach (array_keys(self::talentDefinitions()) as $code) {
            if (!self::talentFitsPosition($code, $position)) {
                continue;
            }
            $affinity = max(0, min(3, (int) ($affinities[$code] ?? 0)));
            $weights[$code] = self::TALENT_AFFINITY_WEIGHTS[$affinity];
        }

        return $weights;
    }

    /** @return string[] */
    public static function pickInitialTalentCodes(string $position, int $count): array
    {
        $count = max(0, min(2, $count));
        $weights = self::initialTalentWeightsForPosition($position);
        $picked = [];

        while (count($picked) < $count && $weights !== []) {
            $draw = random_int(1, array_sum($weights));
            foreach ($weights as $code => $weight) {
                $draw -= $weight;
                if ($draw > 0) {
                    continue;
                }

                $picked[] = $code;
                unset($weights[$code]);
                break;
            }
        }

        return $picked;
    }

    /**
     * @param array<string,mixed> $trainingRow
     * @param (callable(int,int):int)|null $randomInt
     */
    public static function progressTalentsDaily(
        Player $player,
        array $trainingRow,
        float $infrastructureGrowthMod = 1.0,
        ?callable $randomInt = null
    ): int
    {
        if ((int) $player->id <= 0) {
            return 0;
        }

        $leveled = 0;
        $talents = PlayerTalent::find()->where(['player_id' => (int) $player->id])->all();
        foreach ($talents as $talent) {
            $level = max(1, min(3, (int) $talent->level));
            if ($level >= 3) {
                continue;
            }
            $trainingFactor = self::talentTrainingFactor(
                (string) $talent->code,
                (string) $player->position,
                $trainingRow,
                $player
            );
            if ($trainingFactor <= 0.0) {
                continue;
            }

            $physMod = PhysicalHelper::physicalTalentGrowthMod(
                (int) ($player->height_cm ?? 180),
                (int) ($player->weight_kg ?? 75),
                (string) $talent->code
            );
            $dailyXp = self::talentDailyXp($trainingFactor, $physMod, $infrastructureGrowthMod);
            $result = self::advanceTalentProgress(
                (float) $talent->progress_xp,
                $dailyXp,
                $level,
                $randomInt
            );
            $talent->level = $result['level'];
            $talent->progress_xp = $result['progress_xp'];
            // Temporary rollback mirror. progress_xp remains point of truth.
            $talent->progress_weeks = (int) round($result['progress_xp'] * 100);
            $leveled += $result['leveled'] ? 1 : 0;
            $talent->updated_at = time();
            $talent->save(false, ['level', 'progress_xp', 'progress_weeks', 'updated_at']);
        }

        return $leveled;
    }

    /** @return array<string,float> allocation field => weight */
    public static function talentTrainingSources(string $code, string $position): array
    {
        return self::TALENT_TRAINING_SIGNALS[$code] ?? [];
    }

    /** @param array<string,mixed> $trainingRow */
    public static function talentTrainingSignal(string $code, string $position, array $trainingRow): float
    {
        $signal = 0.0;
        foreach (self::talentTrainingSources($code, $position) as $field => $weight) {
            $allocation = max(0, min(100, (int) ($trainingRow[$field] ?? 0)));
            $signal += $allocation * $weight;
        }

        return max(0.0, min(100.0, $signal));
    }

    /** @param array<string,mixed> $trainingRow */
    public static function talentTrainingFactor(string $code, string $position, array $trainingRow, ?Player $player = null): float
    {
        $signal = self::talentTrainingSignal($code, $position, $trainingRow);
        $factor = $code === 'calci_piazzati'
            ? ($signal < 50.0 ? 0.0 : $signal / 100.0)
            : max(0.0, min(1.0, ($signal - 5.0) / 95.0));

        if ($factor > 0.0 && $player !== null) {
            $factor *= self::talentGateMultiplier($code, $player);
        }

        return $factor;
    }

    /** SIP-0313: scales a talent's training factor by a real Player dimension, so each talent has its own ceiling instead of a shared alloc budget. */
    public static function talentGateMultiplier(string $code, Player $player): float
    {
        $source = self::TALENT_GATE_SOURCE[$code] ?? null;

        return match ($source) {
            'freshness' => 0.5 + 0.5 * max(0, min(100, (int) $player->freshness)) / 100.0,
            'condition' => 0.5 + 0.5 * max(0, min(100, (int) $player->condition)) / 100.0,
            'morale' => 0.5 + 0.5 * max(0, min(100, (int) $player->morale)) / 100.0,
            'experience' => max(0.0, min(1.0, (int) $player->experience / 70.0)),
            'morale_crisis' => (int) $player->morale_low_weeks >= 1 ? 0.6 : 1.0,
            default => 1.0,
        };
    }

    public static function talentLevelUpChance(): int
    {
        $raw = trim((string) getenv('GM_TALENT_LEVEL_UP_CHANCE'));
        if ($raw !== '' && ctype_digit($raw)) {
            return max(1, min(100, (int) $raw));
        }

        return 65;
    }

    public static function talentDailyXp(
        float $trainingFactor,
        float $physicalGrowthMod = 1.0,
        float $infrastructureGrowthMod = 1.0
    ): float {
        return (max(0.0, min(1.0, $trainingFactor)) / SeasonHelper::seasonDays())
            * max(0.0, $physicalGrowthMod)
            * max(1.0, min(1.25, $infrastructureGrowthMod));
    }

    /**
     * @param (callable(int,int):int)|null $randomInt
     * @return array{level:int,progress_xp:float,attempted:bool,leveled:bool}
     */
    public static function advanceTalentProgress(
        float $currentXp,
        float $dailyXp,
        int $level,
        ?callable $randomInt = null
    ): array {
        $level = max(1, min(3, $level));
        if ($level >= 3) {
            return ['level' => 3, 'progress_xp' => 0.0, 'attempted' => false, 'leveled' => false];
        }

        $xp = max(0.0, min(0.9999, $currentXp)) + max(0.0, $dailyXp);
        if ($xp < 1.0) {
            return [
                'level' => $level,
                'progress_xp' => round($xp, 4),
                'attempted' => false,
                'leveled' => false,
            ];
        }

        $randomInt ??= static fn(int $min, int $max): int => random_int($min, $max);
        $leveled = $randomInt(1, 100) <= self::talentLevelUpChance();
        $newLevel = $leveled ? min(3, $level + 1) : $level;
        $remainingXp = $newLevel >= 3 ? 0.0 : max(0.0, min(0.9999, $xp - 1.0));

        return [
            'level' => $newLevel,
            'progress_xp' => round($remainingXp, 4),
            'attempted' => true,
            'leveled' => $leveled,
        ];
    }

    /** @return array<string,array{label:string}> */
    public static function talentDefinitions(): array
    {
        // SIP-0208: action talents only (passive personality talents removed).
        return [
            'creativita'     => ['label' => 'Creativity'],
            'dribbling'      => ['label' => 'Dribbling'],
            'velocita'       => ['label' => 'Speed'],
            'visione'        => ['label' => 'Vision'],
            'marcatura'      => ['label' => 'Marking'],
            'riflessi'       => ['label' => 'Reflexes'],
            'finalizzazione' => ['label' => 'Finishing'],
            'freddezza'      => ['label' => 'Composure'],
            'calci_piazzati' => ['label' => 'Set Pieces'],
            'colpo_di_testa' => ['label' => 'Heading'],
        ];
    }
}

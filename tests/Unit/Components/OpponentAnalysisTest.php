<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\OpponentAnalysisService;
use app\models\Fixture;
use ReflectionMethod;

/**
 * SIP-0216: the formation suggestions are computed deterministically and only
 * explained by the LLM, so the model must never be able to add, drop or re-rank them.
 */
final class OpponentAnalysisTest extends \Codeception\Test\Unit
{
    public function testRequestWindowRequiresScheduledFutureFixture(): void
    {
        $now = 1_800_000_000;

        $future = new Fixture(['status' => Fixture::STATUS_SCHEDULED, 'match_date' => $now + 60]);
        $started = new Fixture(['status' => Fixture::STATUS_PLAYING, 'match_date' => $now - 1]);
        $finished = new Fixture(['status' => Fixture::STATUS_FINISHED, 'match_date' => $now - 3600]);
        $overdue = new Fixture(['status' => Fixture::STATUS_SCHEDULED, 'match_date' => $now]);

        $this->assertTrue(OpponentAnalysisService::isRequestWindowOpen($future, $now));
        $this->assertFalse(OpponentAnalysisService::isRequestWindowOpen($started, $now));
        $this->assertFalse(OpponentAnalysisService::isRequestWindowOpen($finished, $now));
        $this->assertFalse(OpponentAnalysisService::isRequestWindowOpen($overdue, $now));
    }

    /**
     * @param array<int,mixed> $args
     */
    private function invoke(string $method, array $args): mixed
    {
        $ref = new ReflectionMethod(OpponentAnalysisService::class, $method);
        $ref->setAccessible(true);

        return $ref->invokeArgs(null, $args);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function suggested(): array
    {
        return [
            ['id' => 1, 'module' => '4-4-2', 'tactic_label' => 'Bilanciata'],
            ['id' => 2, 'module' => '4-3-3', 'tactic_label' => 'Offensiva'],
        ];
    }

    public function testRationaleIsKeyedBySuggestionId(): void
    {
        $out = $this->invoke('sanitizeLineupRationale', [
            [
                ['id' => 2, 'why' => 'Attacks their weak midfield.'],
                ['id' => 1, 'why' => 'Matches their midfield.'],
            ],
            $this->suggested(),
        ]);

        $this->assertSame([2 => 'Attacks their weak midfield.', 1 => 'Matches their midfield.'], $out);
    }

    public function testRationaleForUnsuggestedFormationIsDropped(): void
    {
        // The model invented a third formation: it must not reach the UI.
        $out = $this->invoke('sanitizeLineupRationale', [
            [
                ['id' => 1, 'why' => 'Solid.'],
                ['id' => 9, 'why' => 'Hallucinated 5-3-2.'],
            ],
            $this->suggested(),
        ]);

        $this->assertSame([1 => 'Solid.'], $out);
    }

    public function testEmptyOrMalformedEntriesAreDropped(): void
    {
        $out = $this->invoke('sanitizeLineupRationale', [
            [
                ['id' => 1, 'why' => '   '],
                ['id' => 2],
                'not-an-array',
                ['why' => 'no id'],
            ],
            $this->suggested(),
        ]);

        $this->assertSame([], $out);
    }

    public function testNoSuggestionsMeansNoRationale(): void
    {
        // Tier 0: the analyst suggests nothing, so nothing may be explained.
        $out = $this->invoke('sanitizeLineupRationale', [
            [['id' => 1, 'why' => 'Should not appear.']],
            [],
        ]);

        $this->assertSame([], $out);
    }

    public function testRecentFormationHistoryGrowsWithAnalystTier(): void
    {
        $this->assertSame(0, $this->invoke('recentFormationLimit', [0]));
        $this->assertSame(1, $this->invoke('recentFormationLimit', [1]));
        $this->assertSame(2, $this->invoke('recentFormationLimit', [2]));
        $this->assertSame(3, $this->invoke('recentFormationLimit', [3]));
        $this->assertSame(5, $this->invoke('recentFormationLimit', [4]));
        $this->assertSame(5, $this->invoke('recentFormationLimit', [99]));
    }

    public function testPromptUsesRecentFormationsAsEvidenceNotCertainty(): void
    {
        $prompt = $this->invoke('buildPrompt', [[
            'detail_tier' => 4,
            'language' => 'en-US',
            'suggested_lineups' => [],
            'recent_formations' => [[
                'fixture_id' => 91,
                'match_date' => 1_800_000_000,
                'opponent' => 'Test FC',
                'venue' => 'away',
                'module' => '4-3-3w',
                'goals_for' => 2,
                'goals_against' => 1,
            ]],
        ]]);

        $this->assertStringContainsString('4-3-3w', $prompt);
        $this->assertStringContainsString('formations actually used', $prompt);
        $this->assertStringContainsString('never claim it proves what they will use next', $prompt);
    }

    public function testPromptLeavesOutPlayerScoresKeyedById(): void
    {
        $prompt = $this->invoke('buildPrompt', [[
            'detail_tier' => 3,
            'language' => 'en-US',
            'suggested_lineups' => [],
            'strength' => [
                'dept' => ['DF' => 61],
                'players' => [721 => ['score' => 62, 'staff_multiplier' => 1.0192]],
            ],
        ]]);

        $this->assertStringContainsString('"departments":{"Defense":61}', $prompt);
        $this->assertStringNotContainsString('staff_multiplier', $prompt);
    }

    /** Their centre is the weak side of the defence, their right flank the strong one. */
    private const STRONG_FLANKS = [
        'dept' => ['GK' => 60, 'DF' => 65, 'MF' => 57, 'WG' => 0, 'FW' => 55],
        'lane' => [
            'def' => ['l' => 64, 'c' => 60, 'r' => 70, 'overall' => 65],
            'att' => ['l' => 44, 'c' => 63, 'r' => 44, 'overall' => 55],
        ],
    ];

    /**
     * The model called flanks rated 64 and 70 weak and advised attacking them, so the rated
     * facts are written in code.
     */
    public function testStrongFlanksAreNeverPresentedAsTheZoneToAttack(): void
    {
        $this->assertSame([
            'strengths' => [
                'Reparto più forte: Difesa (65).',
                'Difesa: punto più forte fascia destra (70).',
                'Attacco: punto più forte centro (63).',
            ],
            'weaknesses' => [
                'Reparto più debole: Attacco (55).',
                'Difesa: punto più debole centro (60).',
                'Attacco: punto più debole fascia sinistra, fascia destra (44).',
            ],
            'zones' => [
                'Zona da attaccare: centro della loro difesa (per noi: centro).',
                'Zona da proteggere da parte nostra: centro, dove il loro attacco è più forte.',
            ],
        ], $this->invoke('buildFindings', [self::STRONG_FLANKS, 'it-IT']));
    }

    public function testZonesAreMirroredForTheManager(): void
    {
        $zones = $this->invoke('buildFindings', [[
            'lane' => [
                'def' => ['l' => 50, 'c' => 60, 'r' => 62],
                'att' => ['l' => 66, 'c' => 60, 'r' => 55],
            ],
        ], 'en-US'])['zones'];

        $this->assertSame([
            'Zone to attack: left side of their defence (for us: right side).',
            'Zone to protect on our side: right side, where their attack is strongest.',
        ], $zones);
    }

    public function testBalancedOrMissingRatingsYieldNoFindings(): void
    {
        $none = ['strengths' => [], 'weaknesses' => [], 'zones' => []];

        $this->assertSame($none, $this->invoke('buildFindings', [['lane' => ['def' => ['l' => 60, 'c' => 61, 'r' => 62]]], 'en-US']));
        $this->assertSame($none, $this->invoke('buildFindings', [['lane' => ['def' => ['l' => 0, 'c' => 0, 'r' => 0]]], 'en-US']));
        $this->assertSame($none, $this->invoke('buildFindings', [[], 'en-US']));
    }

    /** The wrong sentences are real answers of the analysis model. */
    public function testModelCannotContradictTheRatedFacts(): void
    {
        $report = $this->invoke('composeReport', [[
            'summary' => 'Gioca in un sistema difensivo bilanciato. La fascia sinistra è debole.',
            'strengths' => ['Difesa centrale solida con valutazione 60.'],
            'weaknesses' => ['Difesa a sinistra è la più debole con valutazione 64.'],
            'counter_measures' => [
                'Concentrarsi sulla fascia destra per sfruttare la loro debolezza difensiva.',
                'Pressare il centrocampo, il reparto che costruisce il gioco.',
                'Mantenere la pressione sul centro per impedire loro di costruire gioco.',
            ],
            'danger_players' => ['Gianluca Ferri: pericoloso su punizione.', ['not' => 'text'], ' '],
            'coach_read' => ['Tende a cambiare tattica in partita.'],
            'lineup_rationale' => [
                ['id' => 1, 'why' => 'Equilibrio contro la loro struttura.'],
                ['id' => 2, 'why' => 'Massimizza l’attacco contro la loro debolezza centrale.'],
            ],
        ], self::STRONG_FLANKS, $this->suggested(), 3, true, 'it-IT']);

        $this->assertSame('Gioca in un sistema difensivo bilanciato.', $report['summary']);
        $this->assertNotContains('Difesa centrale solida con valutazione 60.', $report['strengths']);
        $this->assertContains('Difesa: punto più debole centro (60).', $report['weaknesses']);
        $this->assertSame([
            'Zona da attaccare: centro della loro difesa (per noi: centro).',
            'Zona da proteggere da parte nostra: centro, dove il loro attacco è più forte.',
            'Pressare il centrocampo, il reparto che costruisce il gioco.',
        ], $report['counter_measures']);
        $this->assertSame(['Gianluca Ferri: pericoloso su punizione.'], $report['danger_players']);
        $this->assertSame([1 => 'Equilibrio contro la loro struttura.'], $report['lineup_rationale']);
    }

    public function testReportKeepsASummaryAndRespectsTheAnalystTier(): void
    {
        $report = $this->invoke('composeReport', [
            ['summary' => 'Attack down the left flank.', 'counter_measures' => ['Press high.'], 'coach_read' => ['Cautious.']],
            self::STRONG_FLANKS, [], 2, true, 'en-US',
        ]);

        $this->assertSame('Strongest department: Defense (65). Weakest department: Attack (55).', $report['summary']);
        $this->assertSame([], $report['counter_measures']);
        $this->assertSame([], $report['coach_read']);
    }

    public function testModelReadsWordsInsteadOfInternalCodes(): void
    {
        $prompt = $this->invoke('buildPrompt', [[
            'detail_tier' => 3,
            'language' => 'it-IT',
            'strength' => [
                'dept' => ['DF' => 61, 'WG' => 0],
                'quadrant' => ['def_l' => 64],
                'lane' => ['def' => ['l' => 64, 'c' => 60, 'r' => 70]],
            ],
            'lineup' => [['name' => 'Bruno Brambilla', 'position' => 'DF', 'ovr' => 60, 'lane' => 3, 'zone' => 33]],
            'special_roles' => ['corner' => ['name' => 'Gianluca Ferri', 'is_auto' => true], 'penalty' => null],
        ]]);
        $data = substr($prompt, strpos($prompt, 'Opponent data:'));

        $this->assertStringContainsString('{"name":"Bruno Brambilla","position":"DF","ovr":60}', $data);
        $this->assertStringContainsString('"special_roles":{"Calci d’angolo":"Gianluca Ferri"}', $data);
        $this->assertStringContainsString('"departments":{"Difesa":61}', $data);
        foreach (['def_l', 'fascia', '"lane"', '"strength"', '"zone"', 'is_auto'] as $code) {
            $this->assertStringNotContainsString($code, $data);
        }
    }

    public function testNotesIgnoreTheUnratedWingerEntry(): void
    {
        $strength = ['dept' => ['GK' => 55, 'DF' => 54, 'MF' => 50, 'WG' => 0, 'FW' => 56]];

        $this->assertSame(['Attack line is the strongest.'], $this->invoke('buildStrengthNotes', [$strength, [], [], [], 0]));
        $this->assertSame(['Midfield line is the most exposed.'], $this->invoke('buildWeaknessNotes', [$strength, [], [], 0]));
    }

    public function testNonArrayPayloadIsTolerated(): void
    {
        $this->assertSame([], $this->invoke('sanitizeLineupRationale', [null, $this->suggested()]));
        $this->assertSame([], $this->invoke('sanitizeLineupRationale', ['garbage', $this->suggested()]));
    }

    public function testPromptAsksForOneRationalePerSuggestion(): void
    {
        $prompt = $this->invoke('buildPrompt', [[
            'detail_tier' => 3,
            'language' => 'en-US',
            'suggested_lineups' => $this->suggested(),
        ]]);

        $this->assertStringContainsString('lineup_rationale', $prompt);
        $this->assertStringContainsString('same id', $prompt);
        $this->assertStringContainsString('never add, drop, rename or reorder them', $prompt);
    }

    public function testPromptForbidsRationaleWhenNothingIsSuggested(): void
    {
        $prompt = $this->invoke('buildPrompt', [[
            'detail_tier' => 0,
            'language' => 'en-US',
            'suggested_lineups' => [],
        ]]);

        $this->assertStringContainsString('lineup_rationale must be an empty array', $prompt);
    }


    /**
     * SIP-0105: reading the opposing coach is scout work, so it must cost a tier-3 analyst.
     */
    public function testCoachReadIsAScoutLevelSectionOnly(): void
    {
        foreach ([0, 1, 2] as $tier) {
            $this->assertNotContains(
                'coach_read',
                $this->invoke('allowedAiSections', [$tier]),
                "tier {$tier} must not unlock the coach read"
            );
        }
        $this->assertContains('coach_read', $this->invoke('allowedAiSections', [3]));
        $this->assertContains('coach_read', $this->invoke('allowedAiSections', [4]));
    }

    /**
     * The coach's numbers must not reach a model that is not allowed to use them: below tier 3
     * he is absent from the payload entirely, so there is nothing to leak.
     */
    public function testCoachNeverReachesThePromptBelowTierThree(): void
    {
        $prompt = $this->invoke('buildPrompt', [[
            'detail_tier' => 1,
            'language' => 'en-US',
            'suggested_lineups' => [],
        ]]);

        $this->assertStringNotContainsString('Tiziano Blanc', $prompt);
    }

    public function testCoachFactsReachThePromptAtTierThree(): void
    {
        $prompt = $this->invoke('buildPrompt', [[
            'detail_tier' => 3,
            'language' => 'en-US',
            'suggested_lineups' => [],
            'coach' => [
                'name' => 'Tiziano Blanc',
                'playing_style' => 'balanced',
                'trait' => 'fitness_guru',
                'ability' => 66,
                'experience' => 43,
                'efficiency' => 46,
            ],
        ]]);

        $this->assertStringContainsString('Tiziano Blanc', $prompt);
        $this->assertStringContainsString('coach_read', $prompt);
    }

    /**
     * The heart of the design: the reactivity CURVE lives in the Go engine and nowhere else.
     * The model is given a tendency, never a schedule — a wrong minute told convincingly in
     * prose would be worse than a wrong number in a table. Match phases stay allowed.
     */
    public function testPromptForbidsTheModelFromInventingTheEnginesNumbers(): void
    {
        $prompt = $this->invoke('buildPrompt', [[
            'detail_tier' => 3,
            'language' => 'en-US',
            'suggested_lineups' => [],
            'coach' => ['name' => 'Tiziano Blanc', 'efficiency' => 46],
        ]]);

        $this->assertStringContainsString('coach_read is QUALITATIVE', $prompt);
        $this->assertStringContainsString('NEVER state a minute, an interval, a threshold', $prompt);
        // Phases are explicitly allowed: "late on" is a read, "from the 67th" is a fabrication.
        $this->assertStringContainsString('match phases are fine', $prompt);
        $this->assertStringContainsString('It is a tendency, not a schedule.', $prompt);
    }


    /**
     * The model is handed labels, never internal codes: given `counter_attack` it quoted the
     * snake_case straight back at the manager. And it writes in the MANAGER's language, so the
     * label must be resolved with that language, not the ambient one.
     */
    public function testCoachStyleReachesTheModelAsALabelNotACode(): void
    {
        $coach = [
            'name' => 'Lauriano Mallamo',
            'playing_style' => \app\models\Staff::styleLabel('counter_attack', 'it-IT'),
            'trait' => \app\models\Staff::traitLabel('fitness_guru', 'it-IT'),
            'ability' => 60, 'experience' => 40, 'efficiency' => 46,
        ];
        $prompt = $this->invoke('buildPrompt', [[
            'detail_tier' => 3,
            'language' => 'it-IT',
            'suggested_lineups' => [],
            'coach' => $coach,
        ]]);

        // The rule names the codes as examples, so only the DATA block may be checked for
        // their absence — that is where a leak would actually reach the model as fact.
        $data = substr($prompt, strpos($prompt, 'Opponent data:'));

        $this->assertStringContainsString('Contropiede', $data);
        $this->assertStringContainsString('Preparatore Atletico', $data);
        $this->assertStringNotContainsString('counter_attack', $data);
        $this->assertStringNotContainsString('fitness_guru', $data);
        $this->assertStringContainsString('Never quote a raw internal code', $prompt);
    }

    /**
     * styleLabel() used to return raw English while its sibling traitLabel() translated, so an
     * Italian manager read "Counter Attack" on the badge. Both must now answer in the language
     * asked for, and neither may echo the code back.
     */
    public function testEveryCoachStyleHasARealLabelInBothLanguages(): void
    {
        foreach (\app\models\Staff::PLAYING_STYLES as $style) {
            foreach (['it-IT', 'en-US'] as $lang) {
                $label = \app\models\Staff::styleLabel($style, $lang);
                $this->assertNotSame($style, $label, "{$style} has no {$lang} label: the code leaks through");
                $this->assertStringNotContainsString('_', $label, "{$style} in {$lang} still looks like a code");
            }
        }
        // An unknown style must degrade, not explode.
        $this->assertSame('', \app\models\Staff::styleLabel('', 'it-IT'));
        $this->assertSame('', \app\models\Staff::traitLabel('', 'it-IT'));
    }

    public function testPromptKeepsTheUserLanguage(): void
    {
        $it = $this->invoke('buildPrompt', [[
            'detail_tier' => 3,
            'language' => 'it-IT',
            'suggested_lineups' => $this->suggested(),
        ]]);
        $en = $this->invoke('buildPrompt', [[
            'detail_tier' => 3,
            'language' => 'en-US',
            'suggested_lineups' => $this->suggested(),
        ]]);

        $this->assertStringContainsString('Rispondi sempre e solo in italiano.', $it);
        $this->assertStringContainsString('Always respond in English.', $en);
        // The instructions themselves are localised too, not just the language line.
        $this->assertStringContainsString('lo stesso id', $it);
    }
}

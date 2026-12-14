<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CommentaryTemplateService;
use app\models\Competition;
use app\models\CupTournament;
use Yii;

final class CommentarySpecialPhasesTest extends \Codeception\Test\Unit
{
    private const PROBE_EVENT = 'sip0246_context_probe';

    protected function _before(): void
    {
        $this->cleanupProbe();
        $now = time();
        foreach ([
            [null, null, 'it-IT', 'generico'],
            ['league', null, 'it-IT', 'campionato'],
            ['champions', null, 'it-IT', 'coppa europea'],
            ['league', null, 'en-US', 'league'],
            [null, 'minus_15', 'it-IT', 'quindici minuti'],
        ] as [$subtype, $gameState, $language, $text]) {
            Yii::$app->db->createCommand()->insert('{{%commentary_template}}', [
                'event_type' => self::PROBE_EVENT,
                'subtype' => $subtype,
                'game_state' => $gameState,
                'weight' => 100,
                'text' => $text,
                'enabled' => 1,
                'language' => $language,
                'created_at' => $now,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        $this->cleanupProbe();
    }

    public function testCompetitionSubtypeCoversLeagueAndBothCups(): void
    {
        $league = new Competition(['type' => Competition::TYPE_LEAGUE, 'country_code' => 'IT']);
        $national = new Competition(['type' => Competition::TYPE_CUP, 'country_code' => 'IT']);
        $champions = new Competition([
            'type' => Competition::TYPE_CUP,
            'country_code' => CupTournament::COUNTRY_INTERNATIONAL,
        ]);

        $this->assertSame('league', CommentaryTemplateService::competitionSubtype($league));
        $this->assertSame('national_cup', CommentaryTemplateService::competitionSubtype($national));
        $this->assertSame('champions', CommentaryTemplateService::competitionSubtype($champions));
    }

    public function testPickerPrefersExactSubtypeAndLanguage(): void
    {
        $this->assertSame(
            'campionato',
            CommentaryTemplateService::pick(self::PROBE_EVENT, 0, [], 'league', 0, '', 'it-IT')
        );
        $this->assertSame(
            'league',
            CommentaryTemplateService::pick(self::PROBE_EVENT, 0, ['_lang' => 'en-US'], 'league', 0, '', 'en-US')
        );
    }

    public function testEmptySubtypeNeverSelectsCompetitionSpecificTemplate(): void
    {
        $this->assertSame(
            'generico',
            CommentaryTemplateService::pick(self::PROBE_EVENT, 0, [], '', 0, '', 'it-IT')
        );
    }

    public function testPickerPrefersExactGameState(): void
    {
        $this->assertSame(
            'quindici minuti',
            CommentaryTemplateService::pick(self::PROBE_EVENT, 0, [], '', 0, 'minus_15', 'it-IT')
        );
    }

    public function testMigrationProvidesBilingualPoolsForEveryEmittedPhase(): void
    {
        foreach (['it-IT', 'en-US'] as $language) {
            $preMatchCount = (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%commentary_template}}
                 WHERE event_type = :event AND language = :language AND enabled = 1',
                [':event' => 'pre_match', ':language' => $language]
            )->queryScalar();
            $extraTimeCount = (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%commentary_template}}
                 WHERE event_type = :event AND language = :language AND enabled = 1',
                [':event' => 'extra_time_start', ':language' => $language]
            )->queryScalar();
            $shootoutCount = (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%commentary_template}}
                 WHERE event_type = :event AND language = :language AND enabled = 1',
                [':event' => 'penalty_shootout', ':language' => $language]
            )->queryScalar();

            $this->assertGreaterThanOrEqual(28, $preMatchCount, $language . ' pre-match pool');
            $this->assertGreaterThanOrEqual(8, $extraTimeCount, $language . ' extra-time pool');
            $this->assertGreaterThanOrEqual(8, $shootoutCount, $language . ' shootout pool');
        }
    }

    public function testSpecialPhaseTokensAreRendered(): void
    {
        $text = CommentaryTemplateService::pick(
            'penalty_shootout',
            120,
            [
                '_lang' => 'en-US',
                'home_team' => 'North FC',
                'away_team' => 'South FC',
                'home_penalties' => '5',
                'away_penalties' => '4',
            ],
            'champions',
            0,
            '',
            'en-US'
        );

        $this->assertNotNull($text);
        $this->assertStringNotContainsString('{', $text);
        $this->assertStringContainsString('5-4', $text);
    }

    private function cleanupProbe(): void
    {
        Yii::$app->db->createCommand()->delete('{{%commentary_template}}', [
            'event_type' => self::PROBE_EVENT,
        ])->execute();
    }
}

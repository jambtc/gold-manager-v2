<?php

declare(strict_types=1);

namespace tests\Unit\Components;

use app\components\AchievementService;
use app\components\SeasonHelper;
use Yii;

/**
 * #101 — the current season comes from the league backbone, never from MIN(season) over all
 * competitions (test and friendly competitions stay at season 1 forever). Training data keeps
 * its own fixed storage key.
 */
final class SeasonReferenceTest extends \Codeception\Test\Unit
{
    private const LEAGUE   = 990501;
    private const FRIENDLY = 990502;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::LEAGUE, 'name' => '_sr_league', 'season' => 991,
            'type' => 'league', 'tier' => 1, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::FRIENDLY, 'name' => '_sr_friendly', 'season' => 1,
            'type' => 'friendly', 'tier' => 1, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testSeasonalAchievementUsesLeagueSeason(): void
    {
        $method = new \ReflectionMethod(AchievementService::class, 'normalizedSeason');

        $this->assertSame(991, $method->invoke(null, 'season_top3', null));
        $this->assertSame(4, $method->invoke(null, 'season_title', 4), 'An explicit season wins.');
        $this->assertSame(0, $method->invoke(null, 'first_win', null), 'Non-seasonal codes stay at 0.');
    }

    public function testTrainingStorageSeasonIsFixed(): void
    {
        $this->assertSame(1, SeasonHelper::TRAINING_STORAGE_SEASON);
    }

    public function testNoSourceReadsMinSeasonOverCompetitions(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];
        foreach (['components', 'controllers', 'commands', 'models', 'views', 'widgets', 'jobs'] as $dir) {
            if (!is_dir($root . '/' . $dir)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $src = (string) file_get_contents($file->getPathname());
                // Code only: comments may still mention the old MIN(season) approach.
                if (preg_match('/MIN\(\s*`?season`?\s*\)\s+FROM|->min\(\s*[\'"]season[\'"]\s*\)/i', $src) === 1) {
                    $offenders[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        $this->assertSame([], $offenders, 'Use SeasonHelper::currentLeagueSeason() or TRAINING_STORAGE_SEASON.');
    }

    private function cleanup(): void
    {
        Yii::$app->db->createCommand()->delete('{{%competition}}', ['id' => [self::LEAGUE, self::FRIENDLY]])->execute();
    }
}

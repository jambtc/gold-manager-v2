<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\LeaguePrizeService;
use app\models\Competition;
use app\models\GameSetting;
use app\models\LeaguePrizeSettingsForm;
use app\models\NewsItem;
use app\models\Team;
use app\models\TeamTransaction;
use Yii;

/**
 * SIP-0224: end-of-season position prizes — tiered amounts, humans only, paid exactly once.
 */
final class LeaguePrizeServiceTest extends \Codeception\Test\Unit
{
    private const U1 = 99811;
    private const U2 = 99812;
    private const H1 = 99811; // champion (human)
    private const CPU = 99813; // 2nd (cpu, skipped)
    private const H2 = 99812; // 3rd (human)
    private const COMP = 99811; // league tier 1
    private const SEASON = 1;
    private const BROADCAST_TITLE = 'The League has updated the prize money';

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        foreach ([self::U1, self::U2] as $uid) {
            $db->createCommand()->insert('{{%user}}', [
                'id' => $uid, 'username' => "_test_prize_{$uid}", 'password_hash' => 'x',
                'auth_key' => 'k', 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%team}}', ['id' => self::H1, 'user_id' => self::U1, 'is_cpu' => 0, 'name' => '_p_h1', 'budget' => 0, 'created_at' => $now, 'updated_at' => $now])->execute();
        $db->createCommand()->insert('{{%team}}', ['id' => self::H2, 'user_id' => self::U2, 'is_cpu' => 0, 'name' => '_p_h2', 'budget' => 0, 'created_at' => $now, 'updated_at' => $now])->execute();
        $db->createCommand()->insert('{{%team}}', ['id' => self::CPU, 'user_id' => null, 'is_cpu' => 1, 'name' => '_p_cpu', 'budget' => 0, 'created_at' => $now, 'updated_at' => $now])->execute();

        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP, 'name' => 'Serie Test A', 'season' => 1, 'type' => 'league',
            'tier' => 1, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    /** Each manager receives the broadcast in their own language. @return list<string> */
    private function broadcastTitles(): array
    {
        return array_values(array_unique(array_map(
            static fn (string $language): string => Yii::t('app', self::BROADCAST_TITLE, [], $language),
            \app\components\LanguageBootstrap::SUPPORTED
        )));
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%news_item}}', ['title' => $this->broadcastTitles()])->execute();
        $db->createCommand()->delete('{{%news_item}}', ['user_id' => [self::U1, self::U2]])->execute();
        $db->createCommand()->delete('{{%team_transaction}}', ['team_id' => [self::H1, self::H2, self::CPU]])->execute();
        $db->createCommand()->delete('{{%league_prize_payout}}', ['competition_id' => self::COMP])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::H1, self::H2, self::CPU]])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => [self::U1, self::U2]])->execute();
    }

    private function budget(int $teamId): int
    {
        return (int) Team::findOne($teamId)->budget;
    }

    public function testPositionPrizeReadsConfiguredAmounts(): void
    {
        verify(LeaguePrizeService::positionPrize(1, 1))->equals(5000000);
        verify(LeaguePrizeService::positionPrize(2, 2))->equals(800000);
        verify(LeaguePrizeService::positionPrize(3, 3))->equals(150000);
    }

    public function testPaysHumansByPositionSkipsCpu(): void
    {
        $ranked = [self::H1, self::CPU, self::H2]; // 1st human, 2nd cpu, 3rd human
        $paid = LeaguePrizeService::payForCompetitionSeason(Competition::findOne(self::COMP), $ranked, self::SEASON);

        verify($paid)->equals(2);
        verify($this->budget(self::H1))->equals(5000000); // tier1 pos1
        verify($this->budget(self::H2))->equals(1000000); // tier1 pos3
        verify($this->budget(self::CPU))->equals(0);       // cpu skipped

        $prizeTx = (int) TeamTransaction::find()
            ->where(['category' => TeamTransaction::CAT_SEASON_PRIZE, 'team_id' => [self::H1, self::H2]])
            ->count();
        verify($prizeTx)->equals(2);
    }

    public function testIsIdempotentOnReRun(): void
    {
        $ranked = [self::H1, self::CPU, self::H2];
        LeaguePrizeService::payForCompetitionSeason(Competition::findOne(self::COMP), $ranked, self::SEASON);
        // A second rollover of the same season must pay nothing more.
        $again = LeaguePrizeService::payForCompetitionSeason(Competition::findOne(self::COMP), $ranked, self::SEASON);

        verify($again)->equals(0);
        verify($this->budget(self::H1))->equals(5000000); // not doubled
        verify($this->budget(self::H2))->equals(1000000);
    }

    public function testPaysConfiguredAmountForEveryTierAndPosition(): void
    {
        $competition = Competition::findOne(self::COMP);
        $expectedAmounts = [
            1 => [1 => 5_000_000, 2 => 2_000_000, 3 => 1_000_000],
            2 => [1 => 2_000_000, 2 => 800_000, 3 => 400_000],
            3 => [1 => 800_000, 2 => 300_000, 3 => 150_000],
        ];

        foreach ($expectedAmounts as $tier => $positions) {
            $competition->tier = $tier;
            $competition->save(false, ['tier']);
            foreach ($positions as $position => $expected) {
                Yii::$app->db->createCommand()->delete('{{%league_prize_payout}}', [
                    'competition_id' => self::COMP,
                    'team_id' => self::H1,
                ])->execute();
                Yii::$app->db->createCommand()->delete('{{%team_transaction}}', ['team_id' => self::H1])->execute();
                Yii::$app->db->createCommand()->update('{{%team}}', ['budget' => 0], ['id' => self::H1])->execute();

                $ranked = array_fill(0, $position - 1, self::CPU);
                $ranked[] = self::H1;
                verify(LeaguePrizeService::payForCompetitionSeason($competition, $ranked, self::SEASON))->equals(1);
                verify($this->budget(self::H1))->equals($expected);
            }
        }
    }

    public function testSkipsNonLeagueCompetition(): void
    {
        $competition = Competition::findOne(self::COMP);
        $competition->type = 'youth';

        verify(LeaguePrizeService::payForCompetitionSeason($competition, [self::H1], self::SEASON))->equals(0);
        verify($this->budget(self::H1))->equals(0);
    }

    public function testGameSettingSetIntReportsChangeAndPersists(): void
    {
        verify(GameSetting::setInt('prize.season.tier1.pos1', 5000000, 1))->false(); // unchanged
        verify(GameSetting::setInt('prize.season.tier1.pos1', 7000000, 1))->true();  // changed
        verify(LeaguePrizeService::positionPrize(1, 1))->equals(7000000);
        $setting = GameSetting::findOne(['setting_key' => 'prize.season.tier1.pos1']);
        verify((int) $setting->updated_by)->equals(1);
        verify((int) $setting->updated_at)->greaterThan(0);
        // restore default so other tests/state stay clean
        GameSetting::setInt('prize.season.tier1.pos1', 5000000, 1);
    }

    public function testSettingsUpdateBroadcastsOnceAndNoOpDoesNotBroadcast(): void
    {
        $form = LeaguePrizeSettingsForm::fromCurrentSettings();
        $form->t3p3 = 151_000;

        $result = LeaguePrizeService::updateSettings($form, self::U1);
        verify($result['changed'])->equals(1);
        verify($result['notified'])->greaterThanOrEqual(2);
        verify(GameSetting::getInt('prize.season.tier3.pos3'))->equals(151_000);
        verify((int) NewsItem::find()->where(['title' => $this->broadcastTitles()])->count())
            ->equals($result['notified']);

        $noOp = LeaguePrizeService::updateSettings(LeaguePrizeSettingsForm::fromCurrentSettings(), self::U1);
        verify($noOp)->equals(['changed' => 0, 'notified' => 0]);
        verify((int) NewsItem::find()->where(['title' => $this->broadcastTitles()])->count())
            ->equals($result['notified']);

        GameSetting::setInt('prize.season.tier3.pos3', 150_000, self::U1);
    }

    public function testInvalidSettingsCannotBePersisted(): void
    {
        $before = LeaguePrizeService::positionPrize(1, 1);
        $form = LeaguePrizeSettingsForm::fromCurrentSettings();
        $form->t1p1 = -1;

        $this->expectException(\InvalidArgumentException::class);
        try {
            LeaguePrizeService::updateSettings($form, self::U1);
        } finally {
            verify(LeaguePrizeService::positionPrize(1, 1))->equals($before);
        }
    }
}

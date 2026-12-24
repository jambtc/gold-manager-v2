<?php

declare(strict_types=1);

namespace app\components;

use app\models\NewsItem;
use app\models\Staff;
use app\models\Team;
use Yii;

/**
 * SIP-0252: avvisa i manager quando un contratto dello staff scade a fine stagione, così possono
 * rinnovarlo prima che il rollover lo elimini. Una notifica per squadra, una sola volta a stagione
 * (flag `staff.expiry_notified_season`), rieseguibile senza spam.
 */
final class StaffExpiryNotifier
{
    /** @return int numero di squadre notificate */
    public static function run(): int
    {
        $season = SeasonHelper::currentLeagueSeason();

        $teams = Team::find()
            ->where(['is_cpu' => 0])
            ->andWhere(['not', ['user_id' => null]])
            ->all();

        $notified = 0;
        foreach ($teams as $team) {
            $expiring = Staff::find()
                ->where(['team_id' => (int) $team->id])
                ->andWhere(['<=', 'contract_ends', $season])
                ->andWhere(['or',
                    ['expiry_notified_season' => null],
                    ['<', 'expiry_notified_season', $season],
                ])
                ->all();
            if ($expiring === []) {
                continue;
            }

            $names = implode(', ', array_map(static fn(Staff $s): string => (string) $s->name, $expiring));
            UserLanguage::run((int) $team->user_id, static fn (): int => NotificationService::notify(
                (int) $team->user_id,
                NewsItem::CAT_STAFF,
                '📄',
                Yii::t('app', 'Staff contracts expiring'),
                Yii::t('app', '{n} staff contract(s) expire at the end of this season: {names}. Renew them to keep them.', [
                    'n' => count($expiring),
                    'names' => $names,
                ]),
                '/staff/view'
            ));

            foreach ($expiring as $member) {
                $member->expiry_notified_season = $season;
                $member->save(false, ['expiry_notified_season']);
            }
            $notified++;
        }

        return $notified;
    }
}

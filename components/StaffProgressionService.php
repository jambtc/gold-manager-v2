<?php

declare(strict_types=1);

namespace app\components;

use app\models\Staff;
use Yii;

final class StaffProgressionService
{
    public function applyWeeklyProgression(): int
    {
        $updated = 0;
        $staffMembers = Staff::find()->all();

        foreach ($staffMembers as $staff) {
            if ($this->shouldGainExperience($staff)) {
                $staff->experience = min(60, (int) $staff->experience + 1);
                $staff->recomputeEfficiency();
                $staff->save(false, ['experience', 'efficiency', 'updated_at']);
                $updated++;
            }
        }

        return $updated;
    }

    private function shouldGainExperience(Staff $staff): bool
    {
        if ((int) $staff->experience >= 60) {
            return false;
        }

        $chance = 20;
        if ((int) $staff->motivation >= 80) {
            $chance += 5;
        }
        if ((int) $staff->ability >= 80) {
            $chance += 5;
        }
        if ((int) $staff->motivation < 40) {
            $chance -= 5;
        }

        return random_int(1, 100) <= max(10, min(35, $chance));
    }
}

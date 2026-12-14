<?php
declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/** Immutable, verified competition title; snapshots survive deletion of source records. */
final class CompetitionHonour extends ActiveRecord
{
    public static function tableName(): string { return '{{%competition_honour}}'; }
}

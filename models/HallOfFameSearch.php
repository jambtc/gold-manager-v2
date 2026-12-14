<?php
declare(strict_types=1);

namespace app\models;

use yii\base\Model;

final class HallOfFameSearch extends Model
{
    public $kind = 'league';
    public $country = '';
    public $tier = '';
    public $group = '';
    public $series = '';
    public $season = '';
    public $q = '';
    public $order = 'desc';
    public $page = 1;

    public function rules(): array
    {
        return [
            [['kind'], 'in', 'range' => ['league', 'national', 'champions']],
            [['country'], 'match', 'pattern' => '/^[A-Z]{2}$/D'],
            [['tier'], 'integer', 'min' => 1, 'max' => 3],
            [['group'], 'integer', 'min' => 1, 'max' => 999],
            [['season', 'page'], 'integer', 'min' => 1, 'max' => 10000],
            [['series'], 'match', 'pattern' => '/^(league:[1-9][0-9]{0,9}|national:[A-Z]{2}|champions:XX)$/D'],
            [['q'], 'string', 'max' => 60],
            [['order'], 'in', 'range' => ['asc', 'desc']],
        ];
    }
}

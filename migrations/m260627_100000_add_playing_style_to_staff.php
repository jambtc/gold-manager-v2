<?php

use yii\db\Migration;

class m260627_100000_add_playing_style_to_staff extends Migration
{
    public function safeUp()
    {
        $this->addColumn('{{%staff}}', 'playing_style', $this->string(20)->null()->after('specialisation'));
        $this->addColumn('{{%staff_market}}', 'playing_style', $this->string(20)->null()->after('role'));

        $knownMap = [
            'difensivista' => 'defensive',
            'offensivista' => 'offensive',
            'tattica'      => 'tactical',
            'equilibrato'  => 'balanced',
        ];
        $this->execute("
            UPDATE {{%staff}} SET playing_style = CASE
                WHEN specialisation = 'difensivista' THEN 'defensive'
                WHEN specialisation = 'offensivista' THEN 'offensive'
                WHEN specialisation = 'tattica'      THEN 'tactical'
                WHEN specialisation = 'equilibrato'  THEN 'balanced'
                ELSE 'balanced'
            END
            WHERE role = 'head_coach'
        ");

        $styles = ['defensive','balanced','offensive','wing_play','tactical','counter_attack','pressing_master'];

        $rows = (new \yii\db\Query())->from('{{%staff}}')
            ->where(['role' => 'head_coach'])
            ->andWhere(['not in', 'specialisation', array_keys($knownMap)])
            ->all();
        foreach ($rows as $row) {
            $this->update('{{%staff}}', ['playing_style' => $styles[array_rand($styles)]], ['id' => $row['id']]);
        }

        $marketRows = (new \yii\db\Query())->from('{{%staff_market}}')->where(['role' => 'head_coach'])->all();
        foreach ($marketRows as $row) {
            $this->update('{{%staff_market}}', ['playing_style' => $styles[array_rand($styles)]], ['id' => $row['id']]);
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%staff}}', 'playing_style');
        $this->dropColumn('{{%staff_market}}', 'playing_style');
    }
}

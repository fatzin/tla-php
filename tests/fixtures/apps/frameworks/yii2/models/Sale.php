<?php

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;
use yii\db\Expression;

class Sale extends ActiveRecord
{
    public static function tableName()
    {
        return 'sales';
    }

    public function behaviors()
    {
        return [['class' => TimestampBehavior::class, 'createdAtAttribute' => 'sold_at', 'updatedAtAttribute' => false, 'value' => new Expression('NOW()')]];
    }
}

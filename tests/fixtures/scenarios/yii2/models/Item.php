<?php

namespace app\models;

use yii\db\ActiveRecord;

/** Every kind of column, and no rules: what a plain table gives. */
class Item extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%item}}';
    }
}

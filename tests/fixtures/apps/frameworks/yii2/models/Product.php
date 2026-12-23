<?php

namespace app\models;

use yii\db\ActiveRecord;

class Product extends ActiveRecord
{
    public static function tableName()
    {
        return 'products';
    }

    public function rules()
    {
        return [
            [['name'], 'required'],
            [['name'], 'string', 'max' => 60],
            [['name'], 'unique'],
            [['price'], 'number', 'min' => 0],
            [['stock'], 'integer', 'min' => 0],
            [['stock'], 'default', 'value' => 0],
        ];
    }

    public function getSales()
    {
        return $this->hasMany(Sale::class, ['product_id' => 'id']);
    }
}

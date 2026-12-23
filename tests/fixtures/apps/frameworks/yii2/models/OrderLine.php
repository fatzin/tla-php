<?php

namespace app\models;

use yii\db\ActiveQuery;
use yii\db\ActiveRecord;

class OrderLine extends ActiveRecord
{
    public static function tableName()
    {
        return 'order_lines';
    }

    public function rules()
    {
        return [
            [['product_id', 'amount'], 'required'],
            [['product_id'], 'integer'],
            [['amount'], 'integer', 'min' => 1],
        ];
    }

    public function fields()
    {
        return ['product' => fn () => $this->product->name, 'amount'];
    }

    public function getProduct(): ActiveQuery
    {
        return $this->hasOne(Product::class, ['id' => 'product_id']);
    }

    public function getOrder(): ActiveQuery
    {
        return $this->hasOne(Order::class, ['id' => 'order_id']);
    }

    public static function add(Order $order, array $values): bool
    {
        return static::getDb()->transaction(function () use ($order, $values): bool {
            if (Product::updateAllCounters(['stock' => -$values['amount']], ['and', ['id' => $values['product_id']], ['>=', 'stock', $values['amount']]]) === 0) {
                return false;
            }
            $line = new static($values);
            $line->price = $line->product->price;
            $line->link('order', $order);
            return true;
        });
    }
}

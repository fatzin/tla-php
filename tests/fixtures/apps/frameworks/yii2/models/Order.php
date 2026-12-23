<?php

namespace app\models;

use app\behaviors\SoftDeleteBehavior;
use Yii;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveQuery;
use yii\db\ActiveRecord;
use yii\db\Expression;

class Order extends ActiveRecord
{
    public static function tableName()
    {
        return 'orders';
    }

    public static function find()
    {
        return parent::find()->where(['orders.deleted_at' => null]);
    }

    public function init()
    {
        parent::init();
        $this->on(SoftDeleteBehavior::EVENT_AFTER, [$this, 'putBack']);
    }

    public function behaviors()
    {
        return ['times' => ['class' => TimestampBehavior::class, 'value' => new Expression('NOW()')], 'soft' => SoftDeleteBehavior::class];
    }

    public function optimisticLock()
    {
        return 'version';
    }

    public function rules()
    {
        return [
            [['user_id'], 'required'],
            [['user_id'], 'integer'],
            [['user_id'], 'exist', 'targetRelation' => 'customer'],
            [['state'], 'default', 'value' => 'open'],
            [['state'], 'in', 'range' => ['open', 'paid', 'sent']],
        ];
    }

    public function fields()
    {
        return ['id', 'state', 'total' => fn () => (float) $this->total, 'version'];
    }

    public function extraFields()
    {
        return ['customer', 'lines'];
    }

    public function getCustomer(): ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    public function getLines(): ActiveQuery
    {
        return $this->hasMany(OrderLine::class, ['order_id' => 'id'])->orderBy('id')->inverseOf('order');
    }

    /** All lines or nothing: each one is a transaction inside of the one of the order. */
    public function place(array $lines): bool
    {
        $transaction = static::getDb()->beginTransaction();
        try {
            $this->version = 1;
            $this->save(false);
            foreach ($lines as $index => $line) {
                if (!OrderLine::add($this, $line)) {
                    $this->addError("lines.{$index}", "Product {$line['product_id']} is sold out");
                    $transaction->rollBack();
                    return false;
                }
            }
            $this->refresh();
            $this->updateAttributes(['total' => $this->getLines()->sum('amount * price')]);
            $transaction->commit();
            return true;
        } catch (\Throwable $error) {
            $transaction->rollBack();
            throw $error;
        }
    }

    public function putBack()
    {
        foreach ($this->lines as $line) {
            $line->product->updateCounters(['stock' => $line->amount]);
        }
        Yii::$app->cache->delete('report');
    }
}

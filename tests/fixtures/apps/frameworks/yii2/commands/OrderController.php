<?php

namespace app\commands;

use app\models\Order;
use yii\console\Controller;
use yii\console\ExitCode;

/** What is done with orders at night. */
class OrderController extends Controller
{
    /** @var bool only says which */
    public $dryRun = false;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['dryRun']);
    }

    public function optionAliases()
    {
        return parent::optionAliases() + ['n' => 'dryRun'];
    }

    /** Cancels the open orders before a day. */
    public function actionExpire(string $day): int
    {
        foreach (Order::find()->andWhere(['state' => 'open'])->andWhere(['<', 'created_at', $day])->orderBy('id')->each() as $order) {
            $this->dryRun || $order->delete();
            $this->stdout("Order {$order->id} of {$order->total} expired\n");
        }
        return ExitCode::OK;
    }
}

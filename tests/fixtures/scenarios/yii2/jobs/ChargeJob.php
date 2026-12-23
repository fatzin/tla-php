<?php

namespace app\jobs;

use app\models\Enrollment;
use Yii;
use yii\base\BaseObject;
use yii\queue\JobInterface;

/** The status is written after the charge: a worker that dies in between charges again. */
class ChargeJob extends BaseObject implements JobInterface
{
    public $enrollmentId;

    public function execute($queue)
    {
        $enrollment = Enrollment::findOne($this->enrollmentId);
        if ($enrollment === null || $enrollment->status === Enrollment::STATUS_PAID) {
            return;
        }
        Yii::$app->gateway->charge($this->key($queue), $enrollment->course->price);
        $enrollment->updateAttributes(['status' => Enrollment::STATUS_PAID]);
    }

    protected function key($queue): string
    {
        return Yii::$app->security->generateRandomString();
    }
}

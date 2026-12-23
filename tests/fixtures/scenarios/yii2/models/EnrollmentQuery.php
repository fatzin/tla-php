<?php

namespace app\models;

use yii\db\ActiveQuery;

class EnrollmentQuery extends ActiveQuery
{
    public function paid()
    {
        return $this->andWhere(['status' => Enrollment::STATUS_PAID]);
    }
}

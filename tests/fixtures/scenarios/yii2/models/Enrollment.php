<?php

namespace app\models;

use yii\db\ActiveQuery;
use yii\db\ActiveRecord;

class Enrollment extends ActiveRecord
{
    const STATUS_PENDING = 'pending';
    const STATUS_PAID = 'paid';

    public static function find()
    {
        return new EnrollmentQuery(static::class);
    }

    public function rules()
    {
        return [
            [['course_id', 'student_id'], 'required'],
            [['course_id', 'student_id'], 'integer'],
            ['status', 'default', 'value' => self::STATUS_PENDING],
            ['status', 'in', 'range' => [self::STATUS_PENDING, self::STATUS_PAID]],
            ['course_id', 'exist', 'targetClass' => Course::class, 'targetAttribute' => ['course_id' => 'id']],
        ];
    }

    public function getCourse(): ActiveQuery
    {
        return $this->hasOne(Course::class, ['id' => 'course_id']);
    }

    public function getStudent(): ActiveQuery
    {
        return $this->hasOne(Student::class, ['id' => 'student_id']);
    }
}

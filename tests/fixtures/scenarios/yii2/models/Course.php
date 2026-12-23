<?php

namespace app\models;

use yii\db\ActiveQuery;
use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property string $title
 * @property int $seats
 * @property int $enrolled
 */
class Course extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%course}}';
    }

    public function rules()
    {
        return [
            [['title', 'seats'], 'required'],
            [['seats', 'enrolled'], 'integer', 'min' => 0],
            ['price', 'number', 'min' => 0],
            ['title', 'string', 'max' => 100],
            ['title', 'trim'],
        ];
    }

    public function getEnrollments(): ActiveQuery
    {
        return $this->hasMany(Enrollment::class, ['course_id' => 'id'])->inverseOf('course');
    }

    public function getStudents()
    {
        return $this->hasMany(Student::class, ['id' => 'student_id'])->via('enrollments');
    }

    public function getTags()
    {
        return $this->hasMany(Tag::class, ['id' => 'tag_id'])->viaTable('{{%course_tag}}', ['course_id' => 'id']);
    }

    public function getFreeSeats()
    {
        return $this->seats - $this->enrolled;
    }
}

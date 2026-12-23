<?php

namespace app\services;

use app\jobs\ChargeJob;
use app\models\Course;
use app\models\Enrollment;
use app\models\VersionedCourse;
use Yii;
use yii\db\StaleObjectException;
use yii\web\ConflictHttpException;
use yii\web\NotFoundHttpException;

class EnrollmentService
{
    /** A transaction does not stop two requests from reading the same count. */
    public function enroll(int $courseId, int $studentId): Enrollment
    {
        return Yii::$app->db->transaction(function () use ($courseId, $studentId) {
            $course = Course::findOne($courseId) ?? throw new NotFoundHttpException('No such course');

            return $this->take($course, $studentId);
        });
    }

    /** Yii has no method for it, so the lock is written in SQL. */
    public function enrollLocked(int $courseId, int $studentId): Enrollment
    {
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $sql = Course::find()->where(['id' => $courseId])->createCommand()->getRawSql();
            $course = Course::findBySql($sql . ' FOR UPDATE')->one();
            $enrollment = $this->take($course, $studentId);
            $transaction->commit();

            return $enrollment;
        } catch (\Throwable $error) {
            $transaction->rollBack();
            throw $error;
        }
    }

    /** The version of the row says that it changed: try again. */
    public function enrollVersioned(int $courseId, int $studentId): Enrollment
    {
        while (true) {
            $transaction = Yii::$app->db->beginTransaction();
            try {
                $enrollment = $this->take(VersionedCourse::findOne($courseId), $studentId);
                $transaction->commit();

                return $enrollment;
            } catch (StaleObjectException) {
                $transaction->rollBack();
            } catch (\Throwable $error) {
                $transaction->rollBack();
                throw $error;
            }
        }
    }

    private function take(Course $course, int $studentId): Enrollment
    {
        if ($course->freeSeats < 1) {
            throw new ConflictHttpException('The course is full');
        }
        $course->enrolled++;
        if (!$course->save()) {
            throw new \RuntimeException(implode(' ', $course->getFirstErrors()));
        }
        $enrollment = new Enrollment(['course_id' => $course->id, 'student_id' => $studentId]);
        $enrollment->save();

        return $enrollment;
    }

    public function requestPayment(Enrollment $enrollment): void
    {
        Yii::$app->queue->push(new ChargeJob(['enrollmentId' => $enrollment->id]));
    }
}

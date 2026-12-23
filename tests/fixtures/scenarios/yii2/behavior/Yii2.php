<?php

namespace Behavior;

use app\models\Course;
use app\models\Enrollment;
use app\models\Student;
use app\models\Tag;
use app\models\VersionedCourse;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;
use Yii;
use yii\base\Event;
use yii\base\UnknownPropertyException;
use yii\db\ActiveRecord;
use yii\db\Exception;
use yii\db\Expression;
use yii\db\IntegrityException;
use yii\db\Query;
use yii\db\StaleObjectException;
use yii\helpers\ArrayHelper;

/** What Yii 2 documents, statement by statement. */
#[Scenario]
class Yii2
{
    private function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    private function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }

    #[Process]
    public function run(): void
    {
        $db = Yii::$app->db;

        // Rules and records
        $course = new Course();
        $this->same(false, $course->save(), 'rules');
        $this->same(['title' => 'Title cannot be blank.', 'seats' => 'Seats cannot be blank.'], $course->getFirstErrors(), 'messages');
        $this->same(true, $course->load(['Course' => ['title' => ' Logic ', 'seats' => '2', 'version' => 9]]), 'load');
        $this->same([null, true], [$course->version, $course->isNewRecord], 'an attribute without a rule is not safe');
        $this->same([true, 1, 'Logic', '2'], [$course->save(), $course->id, $course->title, $course->seats], 'saved, as it was given');
        $course->refresh();
        $this->same([2, 0, '0.00', 2], [$course->seats, $course->enrolled, $course->price, $course->freeSeats], 'as the database has it');
        $this->throws(UnknownPropertyException::class, fn () => $course->nothing, 'unknown property');
        $course->seats = -1;
        $this->same([false, ['Seats must be no less than 0.']], [$course->save(), $course->getErrors('seats')], 'min');
        $course->refresh();
        $ana = new Student(['email' => ' Ana@example.com']);
        $this->same([true, 'ana@example.com', 1767225600], [$ana->save(), $ana->email, $ana->created_at], 'behavior and beforeSave');
        $again = new Student(['email' => 'ana@example.com']);
        $this->same([false, 'Email "ana@example.com" has already been taken.'], [$again->save(), $again->getFirstError('email')], 'unique');
        $error = $this->throws(IntegrityException::class, fn () => $again->save(false), 'without the rules');
        $this->same(['23000', 1062], [$error->getCode(), $error->errorInfo[1]], 'the unique key');
        $this->same([true, 0], [$ana->save(), $ana->update()], 'nothing changed');

        // Finding
        (new Course(['title' => 'Sets', 'seats' => 10, 'enrolled' => 4]))->save();
        $this->same(['Sets', null, 2], [Course::findOne(['title' => 'Sets'])->title, Course::findOne(9), count(Course::findAll([1, 2]))], 'findOne and findAll');
        $this->same(['Sets', 'Logic'], Course::find()->select('title')->orderBy(['seats' => SORT_DESC])->column(), 'column');
        $this->same(1, Course::find()->where(['and', ['>', 'seats', 1], ['or', ['like', 'title', 'og'], ['id' => null]]])->count(), 'operators');
        $this->same(2, Course::find()->where('[[seats]] >= :n', [':n' => 2])->andWhere(['not in', 'id', []])->andFilterWhere(['title' => ''])->count(), 'text, empty lists and filters');
        $this->same(false, Course::find()->where(['id' => []])->exists(), 'no value');
        $this->same([2 => 'Sets'], ArrayHelper::map(Course::find()->where(['between', 'enrolled', 1, 5])->all(), 'id', 'title'), 'between');
        $this->same([false, ['title' => 'Logic']], [(new Query())->from('course')->where(['id' => 9])->one(), (new Query())->select(['title'])->from('{{%course}}')->where(['id' => 1])->one()], 'Query');
        $this->same(12, (int) (new Query())->from('course')->sum('seats'), 'sum');

        // Relations
        $first = new Enrollment(['course_id' => 1, 'student_id' => $ana->id]);
        $this->same([true, 'pending'], [$first->save(), $first->status], 'default');
        $wrong = new Enrollment(['course_id' => 77, 'student_id' => 1]);
        $this->same([false, ['Course Id is invalid.']], [$wrong->save(), array_values($wrong->getFirstErrors())], 'exist');
        (new Enrollment(['course_id' => 2, 'student_id' => 1, 'status' => 'paid']))->save();
        $this->same([1, 'ana@example.com', 0], [count($course->enrollments), $course->students[0]->email, (int) $course->getEnrollments()->paid()->count()], 'hasMany, via and queries');
        $this->same(true, $course->enrollments[0]->course === $course, 'inverseOf');
        $light = new Tag(['name' => 'light']);
        $light->save();
        $course->link('tags', $light);
        $this->same(['light'], ArrayHelper::getColumn(Course::findOne(1)->tags, 'name'), 'viaTable');
        $all = Course::find()->with(['enrollments.student', 'tags'])->all();
        $this->same(['ana@example.com', 'light', []], [$all[1]->enrollments[0]->student->email, $all[0]->tags[0]->name, $all[1]->tags], 'with');
        $this->same(['Sets'], Course::find()->joinWith('enrollments e')->where(['e.status' => 'paid'])->select('course.title')->column(), 'joinWith');
        $this->same([1], array_keys(Enrollment::find()->innerJoinWith('course')->where(['course.title' => 'Logic'])->indexBy('id')->all()), 'innerJoinWith');
        $this->same('Logic', Enrollment::find()->with('course')->asArray()->one()['course']['title'], 'asArray');

        // Only what changed is written
        $stale = Course::findOne(1);
        Course::updateAll(['seats' => 7], ['id' => 1]);
        $stale->title = 'Logic I';
        $stale->save();
        $this->same([7, 2], [Course::findOne(1)->seats, $stale->seats], 'dirty attributes');
        $stale->updateCounters(['enrolled' => 2]);
        $this->same([2, 2], [$stale->enrolled, Course::findOne(1)->enrolled], 'updateCounters');
        $this->same(1, Course::updateAll(['enrolled' => new Expression('enrolled - :n', [':n' => 1])], ['and', 'enrolled >= 2', ['id' => 1]]), 'expression');
        [$one, $two] = [VersionedCourse::findOne(1), VersionedCourse::findOne(1)];
        $one->title = 'One';
        $one->save();
        $this->same(1, $one->version, 'the version goes on');
        $two->title = 'Two';
        $this->throws(StaleObjectException::class, fn () => $two->save(), 'optimistic lock');

        // Events
        $seen = [];
        Event::on(Student::class, ActiveRecord::EVENT_AFTER_UPDATE, function ($event) use (&$seen) { $seen[] = $event->changedAttributes['email']; });
        $ana->email = 'new@example.com';
        $ana->save();
        $this->same(['ana@example.com'], $seen, 'changedAttributes');

        // Transactions
        $this->throws(\DomainException::class, fn () => $db->transaction(function () { Course::deleteAll(); throw new \DomainException(); }), 'rethrown');
        $this->same('2', (string) Course::find()->count(), 'rolled back');
        $outer = $db->beginTransaction();
        $ana->updateAttributes(['email' => 'outer@example.com']);
        $inner = $db->beginTransaction();
        $ana->updateAttributes(['email' => 'inner@example.com']);
        $inner->rollBack();
        $outer->commit();
        $this->same('outer@example.com', Student::findOne(1)->email, 'a savepoint');
        $this->throws(Exception::class, fn () => $outer->commit(), 'inactive');
        $this->same('2', (string) $db->createCommand('SELECT COUNT(*) FROM {{%course}} WHERE id > :id', [':id' => 0])->queryScalar(), 'queryScalar');
        $db->createCommand()->upsert('course', ['id' => 1, 'title' => 'Up', 'seats' => 1], ['seats' => new Expression('seats + 1')])->execute();
        $this->same(8, Course::findOne(1)->seats, 'upsert');
        $db->createCommand()->batchInsert('tag', ['name'], [['a'], ['b']])->execute();
        $this->same(3, (int) Tag::find()->count(), 'batchInsert');
        $this->same([1, 0], [Course::findOne(1)->delete(), (int) Enrollment::find()->where(['course_id' => 1])->count()], 'delete');

        // Components
        $cache = Yii::$app->cache;
        $this->same([false, 5, 5], [$cache->get('n'), $cache->getOrSet('n', fn () => 5, 60), $cache->get('n')], 'cache');
        $mutex = Yii::$app->mutex;
        $this->same([true, false, true, true], [$mutex->acquire('m'), $mutex->acquire('m'), $mutex->release('m'), $mutex->acquire('m')], 'mutex');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}

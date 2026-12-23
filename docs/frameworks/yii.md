# Yii 2 and Yii 3

This page is about calling a class of the application, with stand-ins for Yii. To send requests to the whole application, with its real `vendor/`, see [Checking a route](../routes.md).

## Yii 2

Tables come from `migrations/`, the components from `config/web.php`. A scenario starts the application itself, when the code uses its components:

```php
public function boot(): void
{
    new \yii\web\Application(require __DIR__ . '/../config/web.php');
    Yii::$app->set('gateway', FakeGateway::class);
}
```

<!-- tla: exit 12 -->
```php
<?php

use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;
use yii\db\ActiveRecord;

class Course extends ActiveRecord
{
    public static function tableName()
    {
        return 'course';
    }
}

class Enrollment extends ActiveRecord
{
    public static function tableName()
    {
        return 'enrollment';
    }
}

class Enrollments
{
    public function enroll(int $courseId, int $studentId): bool
    {
        return Yii::$app->db->transaction(function () use ($courseId, $studentId): bool {
            $course = Course::findOne($courseId);
            if (Enrollment::find()->where(['course_id' => $courseId])->count() >= $course->seats) {
                return false;
            }
            $enrollment = new Enrollment();
            $enrollment->course_id = $courseId;
            $enrollment->student_id = $studentId;

            return $enrollment->save();
        });
    }
}

#[Scenario]
class EnrollScenario
{
    public function setUp(): void
    {
        Model::table('course', ['id' => 'integer', 'seats' => 'integer']);
        Model::table('enrollment', ['id' => 'integer', 'course_id' => 'integer', 'student_id' => 'integer']);
        Model::insert('course', ['seats' => 1]);
    }

    #[Process]
    public function ana(Enrollments $enrollments): void
    {
        $enrollments->enroll(1, 1);
    }

    #[Process]
    public function bob(Enrollments $enrollments): void
    {
        $enrollments->enroll(1, 2);
    }

    #[Invariant]
    public function everyoneHasASeat(): bool
    {
        return count(Model::rows('enrollment')) <= 1;
    }
}
```

The rows that count do not exist yet, so the fix locks the course:

<!-- tla: exit 0; replaces Enrollments::enroll -->
```php
public function enroll(int $courseId, int $studentId): bool
{
    return Yii::$app->db->transaction(function () use ($courseId, $studentId): bool {
        $course = Course::findBySql('SELECT * FROM course WHERE id = :id FOR UPDATE', [':id' => $courseId])->one();
        if (Enrollment::find()->where(['course_id' => $courseId])->count() >= $course->seats) {
            return false;
        }
        $enrollment = new Enrollment();
        $enrollment->course_id = $courseId;
        $enrollment->student_id = $studentId;

        return $enrollment->save();
    });
}
```

Modelled: Active Record with relations, rules, events and behaviors, queries, transactions with savepoints, `optimisticLock()`, the queue with its retries, the mutex, the cache,
migrations. Refused: `batch()`, RBAC (bind the component `user` to your own), cache dependencies, commands of Redis, response formats other than JSON.

Good to know:

- **`save()` returns false** when a rule fails. The validator `unique` is a query, and needs a unique key as well.
- **`updateCounters()`** adds in the database, but does not look at the limit. `updateAllCounters(['seats' => -1], ['and', ['id' => 1], ['>', 'seats', 0]])` does, and returns the number of rows.
- **`optimisticLock()`** throws `StaleObjectException` for the second one: catch it and try again.

## Yii 3

The packages yiisoft/db, active-record, mutex, cache and db-migration are modelled. Interfaces of your own get their class by `#[Bind]`, as TLA-PHP does not read the container's
configuration. The schema (`getTableSchema()`) and `unlink()` are refused.

```php
#[Scenario]
final class ImportScenario
{
    #[Process(times: 2)]
    public function import(MutexFactoryInterface $mutexes): void
    {
        $mutex = $mutexes->create('import');
        if (!$mutex->acquire(5)) {
            return;
        }
        Model::step('works');
        $mutex->release();
        Model::record('imported', 1);
    }

    #[AtEnd]
    public function bothImported(): bool
    {
        return count(Model::recorded('imported')) === 2; // false: the wait may time out
    }
}
```

Examples: [yii2](../../tests/fixtures/scenarios/yii2) and [yii3](../../tests/fixtures/scenarios/yii3).

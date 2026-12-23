<?php

namespace Behavior;


use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;
use app\models\Course;
use app\models\Enrollment;
use app\models\Item;
use app\models\Student;
use app\models\VersionedCourse;
use app\models\VersionedItem;
use Yii;
use yii\base\Event;
use yii\db\ActiveRecord;
use yii\db\Exception;
use yii\db\Expression;
use yii\db\IntegrityException;
use yii\db\Query;
use yii\db\StaleObjectException;
use yii\db\Transaction;

/** A course that records the events it gets, and whose handlers are added in the order of the constructor. */
class LoggedCourse extends Course
{
    public static array $log = [];

    public function init()
    {
        parent::init();
        foreach ([self::EVENT_AFTER_FIND, self::EVENT_BEFORE_INSERT, self::EVENT_AFTER_INSERT, self::EVENT_BEFORE_UPDATE, self::EVENT_AFTER_UPDATE, self::EVENT_BEFORE_DELETE, self::EVENT_AFTER_DELETE, self::EVENT_AFTER_REFRESH, self::EVENT_BEFORE_VALIDATE, self::EVENT_AFTER_VALIDATE] as $name) {
            $this->on($name, function ($event) use ($name) { self::$log[] = $name; });
        }
    }

    public function beforeSave($insert)
    {
        self::$log[] = $insert ? 'beforeSave(insert)' : 'beforeSave(update)';

        return parent::beforeSave($insert);
    }

    public function afterSave($insert, $changedAttributes)
    {
        self::$log[] = ($insert ? 'afterSave(insert)' : 'afterSave(update)') . ' ' . implode(',', array_keys($changedAttributes));
        parent::afterSave($insert, $changedAttributes);
    }
}

/** Its operations are transactions of the database. */
class SafeCourse extends Course
{
    public static bool $failAfter = false;

    public function transactions()
    {
        return [self::SCENARIO_DEFAULT => self::OP_ALL];
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        if (self::$failAfter) {
            throw new \RuntimeException('after');
        }
    }
}

/** Counts its runs in a list outside the database; fails the first $failTimes runs. */
class CountingJob extends \yii\base\BaseObject implements \yii\queue\JobInterface
{
    public $failTimes = 0;
    public $tag = 'job';

    public function execute($queue)
    {
        \TlaPhp\Php\Model::record('runs', $this->tag);
        if (count(\TlaPhp\Php\Model::recorded('runs')) <= $this->failTimes) {
            throw new \RuntimeException('fails');
        }
    }
}

/** Decides by itself how often it is tried. */
class FiveTimesJob extends CountingJob implements \yii\queue\RetryableJobInterface
{
    public function getTtr(): int
    {
        return 60;
    }

    public function canRetry(int $attempt, ?\Throwable $error): bool
    {
        return $attempt < 5;
    }
}

class SchoolController extends \yii\web\Controller
{
    public $enableCsrfValidation = false;

    public function actionIndex()
    {
        return 'index';
    }

    public function actionShow(int $id)
    {
        return 'show:' . var_export($id, true);
    }

    public function actionTwo($a, $b = 'B')
    {
        return $a . $b;
    }

    public function beforeAction($action)
    {
        \TlaPhp\Php\Model::record('hooks', 'before ' . $action->id);

        return $action->id === 'stop' ? false : parent::beforeAction($action);
    }

    public function afterAction($action, $result)
    {
        \TlaPhp\Php\Model::record('hooks', 'after ' . $action->id);

        return parent::afterAction($action, $result) . '!';
    }

    public function actionStop()
    {
        return 'never';
    }
}

/** A form whose rules are given by the check. */
class RuleForm extends \yii\base\Model
{
    public $a;
    public $b;
    public $a_repeat;
    public static array $rules = [];
    public static array $labels = [];

    public function rules()
    {
        return self::$rules;
    }

    public function attributeLabels()
    {
        return self::$labels;
    }

    public function checkB($attribute, $params, $validator, $current)
    {
        $this->addError($attribute, 'checkB:' . json_encode([$params, $current]));
    }
}

/** A course with the rules the check gives it. */
class RuleCourse extends Course
{
    public static array $extra = [];

    public function rules()
    {
        return self::$extra;
    }
}




/** Behavior of the framework, as the real one answers it: each scenario below is made of checks that also ran on the real framework. */
abstract class Yii2Check
{
    protected function queueApp(int $attempts, array $more = []): void
    {
        $config = require __DIR__ . '/../config/web.php';
        $config['components']['queue'] = ['class' => 'yii\queue\db\Queue', 'attempts' => $attempts] + $more;
        new \yii\web\Application($config);
    }

    public function boot1(): void
    {
        $this->queueApp(1);
    }

    public function boot3(): void
    {
        $this->queueApp(3);
    }

    public function bootEvents(): void
    {
        $this->queueApp(3);
        foreach (['beforePush', 'afterPush', 'beforeExec', 'afterExec', 'afterError'] as $name) {
            Yii::$app->queue->on($name, function ($event) use ($name) {
                \TlaPhp\Php\Model::record('events', $name . ($event instanceof \yii\queue\ExecEvent ? ' attempt ' . $event->attempt : ''));
                if ($name === 'afterError' && \TlaPhp\Php\Model::recorded('stop') !== []) {
                    $event->retry = false;
                }
            });
        }
    }

    public function boot(): void
    {
        new \yii\web\Application(require __DIR__ . '/../config/web.php');
        LoggedCourse::$log = [];
        SafeCourse::$failAfter = false;
    }

    protected function course(int $seats = 5, string $title = 'Logic', int $enrolled = 0): Course
    {
        $course = new Course(['title' => $title, 'seats' => $seats, 'enrolled' => $enrolled]);
        $course->save();

        return $course;
    }

    protected function item(array $values = []): Item
    {
        $item = new Item($values + ['name' => 'a']);
        $item->save(false);

        return $item;
    }

    protected function second(): \yii\mutex\Mutex
    {
        return new \yii\mutex\MysqlMutex(['db' => new \yii\db\Connection(require __DIR__ . '/../config/db.php')]);
    }

    /** [valid, errors, a, b] of a form with these rules. */
    protected function outcome(array $rules, array $values, $names = null, ?string $scenario = null): array
    {
        RuleForm::$rules = $rules;
        $form = new RuleForm($values);
        if ($scenario !== null) {
            $form->setScenario($scenario);
        }
        $valid = $form->validate($names);

        return [$valid, $form->getErrors(), $form->a, $form->b];
    }

    /** The outcome for each value of attribute a, with the rule of that attribute. */
    protected function matrix(array $rule, array $values): array
    {
        $table = [];
        foreach ($values as $value) {
            $table[] = $this->outcome([array_merge(['a'], $rule)], ['a' => $value]);
        }

        return $table;
    }

    protected function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    protected function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }

    protected function reset(): void
    {
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}

#[Scenario]
final class CV1ValidatorsOfNumbersAndStrings extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v1_validators_of_numbers_and_strings();
        Model::record('done', 1);
    }

    public function check_y2_v1_validators_of_numbers_and_strings()
    {
        $c = new Course(['title' => 'x', 'seats' => '1e2']);
        $this->same([false, ['Seats must be an integer.']], [$c->validate(), $c->getErrors('seats')], 'integer rejects 1e2');
        $c = new Course(['title' => str_repeat('é', 100), 'seats' => ' 12 ', 'price' => '1,5']);
        $this->same([false, ['Price must be a number.'], []], [$c->validate(), $c->getErrors('price'), $c->getErrors('title')], 'a decimal comma; 100 multibyte characters');
        $c = new Course(['title' => str_repeat('é', 101), 'seats' => '-0', 'price' => '.5']);
        $this->same([false, ['Title should contain at most 100 characters.'], []], [$c->validate(), $c->getErrors('title'), $c->getErrors('price')], 'multibyte length');
        $c = new Course(['title' => 'x', 'seats' => 1.0]);
        $this->same([true, []], [$c->validate(), $c->getErrors()], 'a float with an integer value');
        $c = new Course(['title' => 'x', 'seats' => 1.5]);
        $this->same([false, ['Seats must be an integer.']], [$c->validate(), $c->getErrors('seats')], 'a float');
        $c = new Course(['title' => ['a'], 'seats' => true]);
        $this->same([false, ['Title must be a string.'], ['Seats must be an integer.']], [$c->validate(), $c->getErrors('title'), $c->getErrors('seats')], 'an array as a string, a bool as an integer');
    }
}

#[Scenario]
final class CV2ValidatorsRequiredAndTrim extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v2_validators_required_and_trim();
        Model::record('done', 1);
    }

    public function check_y2_v2_validators_required_and_trim()
    {
        $c = new Course(['title' => "  \t ", 'seats' => 0]);
        $this->same([false, ['Title cannot be blank.']], [$c->validate(), $c->getErrors('title')], 'blank after trim, 0 is not empty');
        $this->same("  \t ", $c->title, 'trim does not run on an attribute that has an error');
        $c = new Course(['title' => 'x', 'seats' => '0']);
        $this->same([true, '0'], [$c->validate(), $c->seats], 'zero as text');
        $c = new Course(['title' => 'x', 'seats' => null]);
        $this->same([false, ['Seats cannot be blank.']], [$c->validate(), $c->getErrors('seats')], 'null');
        $c = new Course(['title' => 'x', 'seats' => '']);
        $this->same(['Seats cannot be blank.'], [$c->validate() ? '' : $c->getErrors('seats')[0]], 'empty text');
    }
}

#[Scenario]
final class CV3ValidatorsEmailDefaultInExist extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v3_validators_email_default_in_exist();
        Model::record('done', 1);
    }

    public function check_y2_v3_validators_email_default_in_exist()
    {
        foreach (['a@b.c' => true, 'a@b' => false, 'a b@c.de' => false, 'a..b@c.de' => false, 'a@-b.com' => false, '"a"@b.com' => false, 'user+tag@example.co.uk' => true, 'ü@example.com' => false, 'a@b.c ' => true, 'A@B.COM' => true] as $email => $valid) {
            $s = new Student(['email' => $email]);
            $s->validate(['email']);
            $this->same($valid, !$s->hasErrors('email') || $s->getFirstError('email') !== 'Email is not a valid email address.', "email {$email}");
        }
        $e = new Enrollment(['course_id' => 1, 'student_id' => 1, 'status' => 'refunded']);
        $e->validate(['status']);
        $this->same(['Status is invalid.'], $e->getErrors('status'), 'in');
        $e = new Enrollment(['course_id' => 1, 'student_id' => 1]);
        $e->validate(['status']);
        $this->same('pending', $e->status, 'default is set by validation');
        $this->same(['Course Id is invalid.'], (function () { $e = new Enrollment(['course_id' => 5, 'student_id' => 1]); $e->validate(['course_id']); return $e->getErrors('course_id'); })(), 'exist');
    }
}

#[Scenario]
final class CV4ValidateSubsetAndScenarios extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v4_validate_subset_and_scenarios();
        Model::record('done', 1);
    }

    public function check_y2_v4_validate_subset_and_scenarios()
    {
        $c = new Course();
        $this->same([true, []], [$c->validate(['enrolled']), $c->getErrors()], 'only enrolled is checked');
        $this->same([false, ['title', 'seats']], [$c->validate(), array_keys($c->getErrors())], 'all attributes');
        $c->clearErrors('title');
        $this->same(['seats'], array_keys($c->getErrors()), 'clearErrors of one');
        $c->validate(['title'], false);
        $this->same(['seats', 'title'], array_keys($c->getErrors()), 'validate without clearing errors adds');
        $c->clearErrors('title');
        $c->addError('title', 'Custom.');
        $this->same(['Custom.'], $c->getErrors('title'), 'addError');
        $this->same(['seats' => 'Seats cannot be blank.', 'title' => 'Custom.'], $c->getFirstErrors(), 'first errors');
        $this->same(['Seats cannot be blank.', 'Custom.'], $c->getErrorSummary(true), 'summary');
    }
}

#[Scenario]
final class CV5LoadAndSafeAttributes extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v5_load_and_safe_attributes();
        Model::record('done', 1);
    }

    public function check_y2_v5_load_and_safe_attributes()
    {
        $c = new Course();
        $this->same([false, ['title' => null]], [$c->load(['title' => 'x']), $c->getAttributes(['title'])], 'load needs the form name');
        $this->same(true, $c->load(['title' => 'x', 'seats' => '3', 'id' => 7], ''), 'load with an empty form name');
        $this->same([null, 'x', '3'], [$c->id, $c->title, $c->seats], 'id has no rule: not safe');
        $c->setAttributes(['id' => 9], false);
        $this->same(9, $c->id, 'unsafe on purpose');
        $this->same(['title', 'seats', 'enrolled', 'price'], $c->safeAttributes(), 'safeAttributes');
        $this->same('Course', $c->formName(), 'formName');
    }
}

#[Scenario]
final class CV10Required extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v10_required();
        Model::record('done', 1);
    }

    public function check_y2_v10_required()
    {
        $values = [null, '', '  ', 0, '0', false, [], ['x'], 'x', 0.0];
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A cannot be blank.',
      ),
    ),
    2 => NULL,
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A cannot be blank.',
      ),
    ),
    2 => '',
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A cannot be blank.',
      ),
    ),
    2 => '  ',
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 0,
    3 => NULL,
  ),
  4 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '0',
    3 => NULL,
  ),
  5 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => false,
    3 => NULL,
  ),
  6 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A cannot be blank.',
      ),
    ),
    2 => 
    array (
    ),
    3 => NULL,
  ),
  7 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
      0 => 'x',
    ),
    3 => NULL,
  ),
  8 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'x',
    3 => NULL,
  ),
  9 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 0.0,
    3 => NULL,
  ),
), $this->matrix(['required'], $values), 'v10 required');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A cannot be blank.',
      ),
    ),
    2 => NULL,
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '  ',
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 0,
    3 => NULL,
  ),
  4 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '0',
    3 => NULL,
  ),
  5 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => false,
    3 => NULL,
  ),
  6 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
    ),
    3 => NULL,
  ),
  7 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
      0 => 'x',
    ),
    3 => NULL,
  ),
  8 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'x',
    3 => NULL,
  ),
  9 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 0.0,
    3 => NULL,
  ),
), $this->matrix(['required', 'strict' => true], $values), 'v10 required strict');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be "yes".',
      ),
    ),
    2 => NULL,
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be "yes".',
      ),
    ),
    2 => '',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'yes',
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be "yes".',
      ),
    ),
    2 => 'no',
    3 => NULL,
  ),
  4 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be "yes".',
      ),
    ),
    2 => 0,
    3 => NULL,
  ),
  5 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => true,
    3 => NULL,
  ),
), $this->matrix(['required', 'requiredValue' => 'yes'], [null, '', 'yes', 'no', 0, true]), 'v10 requiredValue');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 1,
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '1',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => true,
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be "1".',
      ),
    ),
    2 => 'x',
    3 => NULL,
  ),
  4 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be "1".',
      ),
    ),
    2 => NULL,
    3 => NULL,
  ),
  5 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be "1".',
      ),
    ),
    2 => 0,
    3 => NULL,
  ),
), $this->matrix(['required', 'requiredValue' => 1], [1, '1', true, 'x', null, 0]), 'v10 requiredValue number');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 1,
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be "1".',
      ),
    ),
    2 => '1',
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be "1".',
      ),
    ),
    2 => true,
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be "1".',
      ),
    ),
    2 => NULL,
    3 => NULL,
  ),
), $this->matrix(['required', 'requiredValue' => 1, 'strict' => true], [1, '1', true, null]), 'v10 requiredValue strict');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is needed ().',
      ),
    ),
    2 => NULL,
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is needed ().',
      ),
    ),
    2 => '',
    3 => NULL,
  ),
), $this->matrix(['required', 'message' => '{attribute} is needed ({value}).'], [null, '']), 'v10 message');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A cannot be blank.',
      ),
    ),
    2 => 'none',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'x',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => NULL,
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
), $this->matrix(['required', 'isEmpty' => fn ($v) => $v === 'none'], ['none', 'x', null, '']), 'v10 isEmpty');
    }
}

#[Scenario]
final class CV11Boolean extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v11_boolean();
        Model::record('done', 1);
    }

    public function check_y2_v11_boolean()
    {
        $values = ['1', '0', 1, 0, true, false, 'yes', 'true', 2, 1.0, '', null, []];
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '1',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '0',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 1,
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 0,
    3 => NULL,
  ),
  4 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => true,
    3 => NULL,
  ),
  5 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => false,
    3 => NULL,
  ),
  6 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "1" or "0".',
      ),
    ),
    2 => 'yes',
    3 => NULL,
  ),
  7 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "1" or "0".',
      ),
    ),
    2 => 'true',
    3 => NULL,
  ),
  8 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "1" or "0".',
      ),
    ),
    2 => 2,
    3 => NULL,
  ),
  9 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 1.0,
    3 => NULL,
  ),
  10 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  11 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => NULL,
    3 => NULL,
  ),
  12 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
    ),
    3 => NULL,
  ),
), $this->matrix(['boolean'], $values), 'v11 boolean');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '1',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '0',
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "1" or "0".',
      ),
    ),
    2 => 1,
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "1" or "0".',
      ),
    ),
    2 => 0,
    3 => NULL,
  ),
  4 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "1" or "0".',
      ),
    ),
    2 => true,
    3 => NULL,
  ),
  5 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "1" or "0".',
      ),
    ),
    2 => false,
    3 => NULL,
  ),
  6 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "1" or "0".',
      ),
    ),
    2 => 'yes',
    3 => NULL,
  ),
  7 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "1" or "0".',
      ),
    ),
    2 => 'true',
    3 => NULL,
  ),
  8 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "1" or "0".',
      ),
    ),
    2 => 2,
    3 => NULL,
  ),
  9 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "1" or "0".',
      ),
    ),
    2 => 1.0,
    3 => NULL,
  ),
  10 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  11 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => NULL,
    3 => NULL,
  ),
  12 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
    ),
    3 => NULL,
  ),
), $this->matrix(['boolean', 'strict' => true], $values), 'v11 boolean strict');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'yes',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'no',
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "yes" or "no".',
      ),
    ),
    2 => '1',
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "yes" or "no".',
      ),
    ),
    2 => 'maybe',
    3 => NULL,
  ),
), $this->matrix(['boolean', 'trueValue' => 'yes', 'falseValue' => 'no'], ['yes', 'no', '1', 'maybe']), 'v11 boolean values');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => true,
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => false,
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "true" or "false".',
      ),
    ),
    2 => 1,
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be either "true" or "false".',
      ),
    ),
    2 => '1',
    3 => NULL,
  ),
), $this->matrix(['boolean', 'trueValue' => true, 'falseValue' => false, 'strict' => true], [true, false, 1, '1']), 'v11 boolean bool values');
    }
}

#[Scenario]
final class CV12String extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v12_string();
        Model::record('done', 1);
    }

    public function check_y2_v12_string()
    {
        $values = ['abc', '', 'a', 'é', 'éé', 5, 5.5, true, null, [], ['a'], str_repeat('x', 1001)];
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'abc',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'a',
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'é',
    3 => NULL,
  ),
  4 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'éé',
    3 => NULL,
  ),
  5 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a string.',
      ),
    ),
    2 => 5,
    3 => NULL,
  ),
  6 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a string.',
      ),
    ),
    2 => 5.5,
    3 => NULL,
  ),
  7 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a string.',
      ),
    ),
    2 => true,
    3 => NULL,
  ),
  8 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => NULL,
    3 => NULL,
  ),
  9 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a string.',
      ),
    ),
    2 => 
    array (
    ),
    3 => NULL,
  ),
  10 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a string.',
      ),
    ),
    2 => 
    array (
      0 => 'a',
    ),
    3 => NULL,
  ),
  11 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
    3 => NULL,
  ),
), $this->matrix(['string'], $values), 'v12 string');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'a',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'é',
    3 => NULL,
  ),
), $this->matrix(['string', 'min' => 1], ['', 'a', 'é']), 'v12 string min1');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A should contain at least 2 characters.',
      ),
    ),
    2 => 'a',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'ab',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'abc',
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A should contain at most 3 characters.',
      ),
    ),
    2 => 'abcd',
    3 => NULL,
  ),
  4 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'ééé',
    3 => NULL,
  ),
  5 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A should contain at most 3 characters.',
      ),
    ),
    2 => 'éééé',
    3 => NULL,
  ),
), $this->matrix(['string', 'min' => 2, 'max' => 3], ['a', 'ab', 'abc', 'abcd', 'ééé', 'éééé']), 'v12 string min max');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A should contain at most 1 character.',
      ),
    ),
    2 => 'ab',
    3 => NULL,
  ),
), $this->matrix(['string', 'max' => 1], ['ab']), 'v12 string max1');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A should contain 3 characters.',
      ),
    ),
    2 => 'ab',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'abc',
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A should contain 3 characters.',
      ),
    ),
    2 => 'abcd',
    3 => NULL,
  ),
), $this->matrix(['string', 'length' => 3], ['ab', 'abc', 'abcd']), 'v12 string length');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A should contain 1 character.',
      ),
    ),
    2 => 'ab',
    3 => NULL,
  ),
), $this->matrix(['string', 'length' => 1], ['ab']), 'v12 string length 1');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A should contain at least 2 characters.',
      ),
    ),
    2 => 'a',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A should contain at most 3 characters.',
      ),
    ),
    2 => 'abcd',
    3 => NULL,
  ),
), $this->matrix(['string', 'length' => [2, 3]], ['a', 'abcd']), 'v12 string length array');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'short 2',
      ),
    ),
    2 => 'a',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'long 3',
      ),
    ),
    2 => 'abcd',
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'not text',
      ),
    ),
    2 => 7,
    3 => NULL,
  ),
), $this->matrix(['string', 'min' => 2, 'max' => 3, 'tooShort' => 'short {min}', 'tooLong' => 'long {max}', 'message' => 'not text'], ['a', 'abcd', 7]), 'v12 string messages');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 5,
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 5.5,
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => true,
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a string.',
      ),
    ),
    2 => 
    array (
    ),
    3 => NULL,
  ),
), $this->matrix(['string', 'strict' => false], [5, 5.5, true, []]), 'v12 string strict off');
    }
}

#[Scenario]
final class CV13Numbers extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v13_numbers();
        Model::record('done', 1);
    }

    public function check_y2_v13_numbers()
    {
        $values = ['12', ' 12 ', '1e2', '1.5', '-0', '+5', '', 5, 5.0, 1.5, true, false, [], '0x1A', '1,5', '.5', '5.', 'abc', '1 2', "12\n", '٣', 1e25, '0012', -3, null];
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '12',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => ' 12 ',
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => '1e2',
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => '1.5',
    3 => NULL,
  ),
  4 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '-0',
    3 => NULL,
  ),
  5 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '+5',
    3 => NULL,
  ),
  6 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  7 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 5,
    3 => NULL,
  ),
  8 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 5.0,
    3 => NULL,
  ),
  9 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => 1.5,
    3 => NULL,
  ),
  10 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => true,
    3 => NULL,
  ),
  11 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => false,
    3 => NULL,
  ),
  12 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
    ),
    3 => NULL,
  ),
  13 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => '0x1A',
    3 => NULL,
  ),
  14 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => '1,5',
    3 => NULL,
  ),
  15 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => '.5',
    3 => NULL,
  ),
  16 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => '5.',
    3 => NULL,
  ),
  17 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => 'abc',
    3 => NULL,
  ),
  18 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => '1 2',
    3 => NULL,
  ),
  19 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => '12
',
    3 => NULL,
  ),
  20 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => '٣',
    3 => NULL,
  ),
  21 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => 1.0E+25,
    3 => NULL,
  ),
  22 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '0012',
    3 => NULL,
  ),
  23 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => -3,
    3 => NULL,
  ),
  24 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => NULL,
    3 => NULL,
  ),
), $this->matrix(['integer'], $values), 'v13 integer');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '12',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a number.',
      ),
    ),
    2 => ' 12 ',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '1e2',
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '1.5',
    3 => NULL,
  ),
  4 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '-0',
    3 => NULL,
  ),
  5 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '+5',
    3 => NULL,
  ),
  6 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  7 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 5,
    3 => NULL,
  ),
  8 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 5.0,
    3 => NULL,
  ),
  9 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 1.5,
    3 => NULL,
  ),
  10 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a number.',
      ),
    ),
    2 => true,
    3 => NULL,
  ),
  11 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a number.',
      ),
    ),
    2 => false,
    3 => NULL,
  ),
  12 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
    ),
    3 => NULL,
  ),
  13 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a number.',
      ),
    ),
    2 => '0x1A',
    3 => NULL,
  ),
  14 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a number.',
      ),
    ),
    2 => '1,5',
    3 => NULL,
  ),
  15 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '.5',
    3 => NULL,
  ),
  16 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a number.',
      ),
    ),
    2 => '5.',
    3 => NULL,
  ),
  17 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a number.',
      ),
    ),
    2 => 'abc',
    3 => NULL,
  ),
  18 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a number.',
      ),
    ),
    2 => '1 2',
    3 => NULL,
  ),
  19 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a number.',
      ),
    ),
    2 => '12
',
    3 => NULL,
  ),
  20 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a number.',
      ),
    ),
    2 => '٣',
    3 => NULL,
  ),
  21 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 1.0E+25,
    3 => NULL,
  ),
  22 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '0012',
    3 => NULL,
  ),
  23 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => -3,
    3 => NULL,
  ),
  24 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => NULL,
    3 => NULL,
  ),
), $this->matrix(['number'], $values), 'v13 number');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '1.5',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a number.',
      ),
    ),
    2 => 'x',
    3 => NULL,
  ),
), $this->matrix(['double'], ['1.5', 'x']), 'v13 double');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be no less than 2.',
      ),
    ),
    2 => 1,
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 2,
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 5,
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be no greater than 5.',
      ),
    ),
    2 => 6,
    3 => NULL,
  ),
  4 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '3',
    3 => NULL,
  ),
  5 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
        1 => 'A must be no greater than 5.',
      ),
    ),
    2 => 'x',
    3 => NULL,
  ),
  6 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
        1 => 'A must be no less than 2.',
      ),
    ),
    2 => '1x',
    3 => NULL,
  ),
  7 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
        1 => 'A must be no greater than 5.',
      ),
    ),
    2 => '7.5',
    3 => NULL,
  ),
), $this->matrix(['integer', 'min' => 2, 'max' => 5], [1, 2, 5, 6, '3', 'x', '1x', '7.5']), 'v13 integer min max');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'small 2',
      ),
    ),
    2 => 1,
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'big 5',
      ),
    ),
    2 => 6,
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'not int',
        1 => 'big 5',
      ),
    ),
    2 => 'x',
    3 => NULL,
  ),
), $this->matrix(['integer', 'min' => 2, 'max' => 5, 'tooSmall' => 'small {min}', 'tooBig' => 'big {max}', 'message' => 'not int'], [1, 6, 'x']), 'v13 integer messages');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be no less than 0.5.',
      ),
    ),
    2 => 0.4,
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be no greater than 1.5.',
      ),
    ),
    2 => 1.6,
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '0.5',
    3 => NULL,
  ),
), $this->matrix(['number', 'min' => 0.5, 'max' => 1.5], [0.4, 1.6, '0.5']), 'v13 number min float');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '1',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => '1.5',
    3 => NULL,
  ),
), $this->matrix(['number', 'integerOnly' => true], ['1', '1.5']), 'v13 number integerOnly');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
      0 => 1,
      1 => 2,
    ),
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be a number.',
      ),
    ),
    2 => 
    array (
      0 => 1,
      1 => 'x',
    ),
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
    ),
    3 => NULL,
  ),
), $this->matrix(['number', 'allowArray' => true], [[1, 2], [1, 'x'], []]), 'v13 number allowArray');
    }
}

#[Scenario]
final class CV14Email extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v14_email();
        Model::record('done', 1);
    }

    public function check_y2_v14_email()
    {
        $values = ['a@b.c', 'a@b', 'a b@c.de', 'a..b@c.de', 'a@-b.com', '"a"@b.com', 'user+tag@example.co.uk', 'ü@example.com', 'a@b.c ', 'A@B.COM', 'Name <a@b.co>', '<a@b.co>', 'a@b.co>', 'a@[127.0.0.1]', 'a@b..co', '.a@b.co', 'a.@b.co', 'a@b.c-', str_repeat('a', 65) . '@b.co', str_repeat('a', 64) . '@b.co', 'a@' . str_repeat('b.', 130) . 'co', '', 5, null, [], 'a@b.co ', ' a@b.co', "a@b.co\n", 'a@1.2.3.4', 'a@münchen.de', 'a!#$%&\'*+/=?^_`{|}~-z@b.co'];
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'a@b.c',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a@b',
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a b@c.de',
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a..b@c.de',
    3 => NULL,
  ),
  4 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a@-b.com',
    3 => NULL,
  ),
  5 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => '"a"@b.com',
    3 => NULL,
  ),
  6 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'user+tag@example.co.uk',
    3 => NULL,
  ),
  7 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'ü@example.com',
    3 => NULL,
  ),
  8 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a@b.c ',
    3 => NULL,
  ),
  9 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'A@B.COM',
    3 => NULL,
  ),
  10 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'Name <a@b.co>',
    3 => NULL,
  ),
  11 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => '<a@b.co>',
    3 => NULL,
  ),
  12 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a@b.co>',
    3 => NULL,
  ),
  13 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a@[127.0.0.1]',
    3 => NULL,
  ),
  14 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a@b..co',
    3 => NULL,
  ),
  15 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => '.a@b.co',
    3 => NULL,
  ),
  16 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a.@b.co',
    3 => NULL,
  ),
  17 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a@b.c-',
    3 => NULL,
  ),
  18 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa@b.co',
    3 => NULL,
  ),
  19 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa@b.co',
    3 => NULL,
  ),
  20 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a@b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.b.co',
    3 => NULL,
  ),
  21 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  22 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 5,
    3 => NULL,
  ),
  23 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => NULL,
    3 => NULL,
  ),
  24 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
    ),
    3 => NULL,
  ),
  25 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a@b.co ',
    3 => NULL,
  ),
  26 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => ' a@b.co',
    3 => NULL,
  ),
  27 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a@b.co
',
    3 => NULL,
  ),
  28 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'a@1.2.3.4',
    3 => NULL,
  ),
  29 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'a@münchen.de',
    3 => NULL,
  ),
  30 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'a!#$%&\'*+/=?^_`{|}~-z@b.co',
    3 => NULL,
  ),
), $this->matrix(['email'], $values), 'v14 email');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'Name <a@b.co>',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '<a@b.co>',
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'N@me <a@b.co>',
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'a@b.co',
    3 => NULL,
  ),
  4 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '"Na me" <a@b.co>',
    3 => NULL,
  ),
  5 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is not a valid email address.',
      ),
    ),
    2 => 'x',
    3 => NULL,
  ),
), $this->matrix(['email', 'allowName' => true], ['Name <a@b.co>', '<a@b.co>', 'N@me <a@b.co>', 'a@b.co', '"Na me" <a@b.co>', 'x']), 'v14 email allowName');
    }
}

#[Scenario]
final class CV15InAndMatch extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v15_in_and_match();
        Model::record('done', 1);
    }

    public function check_y2_v15_in_and_match()
    {
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'a',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => 'c',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 1,
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '1',
    3 => NULL,
  ),
  4 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => true,
    3 => NULL,
  ),
  5 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => 0,
    3 => NULL,
  ),
  6 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => 'A',
    3 => NULL,
  ),
  7 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
    ),
    3 => NULL,
  ),
  8 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => 
    array (
      0 => 'a',
    ),
    3 => NULL,
  ),
), $this->matrix(['in', 'range' => ['a', 'b', 1, 2]], ['a', 'c', 1, '1', true, 0, 'A', [], ['a']]), 'v15 in');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'a',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 1,
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => '1',
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => true,
    3 => NULL,
  ),
), $this->matrix(['in', 'range' => ['a', 1], 'strict' => true], ['a', 1, '1', true]), 'v15 in strict');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => 'a',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'c',
    3 => NULL,
  ),
), $this->matrix(['in', 'range' => ['a', 'b'], 'not' => true], ['a', 'c']), 'v15 in not');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'a',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'z',
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => 'q',
    3 => NULL,
  ),
), $this->matrix(['in', 'range' => fn ($model, $attribute) => [$attribute, 'z']], ['a', 'z', 'q']), 'v15 in closure');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
      0 => 'a',
      1 => 'b',
    ),
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => 
    array (
      0 => 'a',
      1 => 'c',
    ),
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'a',
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
    ),
    3 => NULL,
  ),
), $this->matrix(['in', 'range' => ['a', 'b'], 'allowArray' => true], [['a', 'b'], ['a', 'c'], 'a', []]), 'v15 in allowArray');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'Bad A: q.',
      ),
    ),
    2 => 'q',
    3 => NULL,
  ),
), $this->matrix(['in', 'range' => ['a'], 'message' => 'Bad {attribute}: {value}.'], ['q']), 'v15 in message');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '12',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => 'a1',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 12,
    3 => NULL,
  ),
  4 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => 1.5,
    3 => NULL,
  ),
  5 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => 
    array (
      0 => '1',
    ),
    3 => NULL,
  ),
  6 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '12
',
    3 => NULL,
  ),
  7 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => NULL,
    3 => NULL,
  ),
  8 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => true,
    3 => NULL,
  ),
), $this->matrix(['match', 'pattern' => '/^\d+$/'], ['12', 'a1', '', 12, 1.5, ['1'], "12\n", null, true]), 'v15 match');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => 'abc',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'bcd',
    3 => NULL,
  ),
), $this->matrix(['match', 'pattern' => '/^a/', 'not' => true], ['abc', 'bcd']), 'v15 match not');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A!',
      ),
    ),
    2 => 'x',
    3 => NULL,
  ),
), $this->matrix(['match', 'pattern' => '/^a/', 'message' => '{attribute}!'], ['x']), 'v15 match message');
        $this->same('yii\\base\\InvalidConfigException: The "range" property must be set.', (function () { try { $this->outcome([['a', 'in']], ['a' => 'x']); return 'no error'; } catch (\Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } })(), 'v15 in without range');
    }
}

#[Scenario]
final class CV16Compare extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v16_compare();
        Model::record('done', 1);
    }

    public function check_y2_v16_compare()
    {
        $ops = ['==', '===', '!=', '!==', '>', '>=', '<', '<='];
        $out = [];
        foreach ($ops as $op) {
            $out[$op] = $this->matrix(['compare', 'compareValue' => '10', 'operator' => $op], ['10', 10, '9', 9, '11', 'abc', '', null, 10.0, '010']);
        }
        $this->same(array (
  '==' => 
  array (
    0 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '',
      3 => NULL,
    ),
    7 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => NULL,
      3 => NULL,
    ),
    8 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 10.0,
      3 => NULL,
    ),
    9 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '010',
      3 => NULL,
    ),
  ),
  '===' => 
  array (
    0 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '',
      3 => NULL,
    ),
    7 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => NULL,
      3 => NULL,
    ),
    8 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 10.0,
      3 => NULL,
    ),
    9 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => '010',
      3 => NULL,
    ),
  ),
  '!=' => 
  array (
    0 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '',
      3 => NULL,
    ),
    7 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => NULL,
      3 => NULL,
    ),
    8 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => 10.0,
      3 => NULL,
    ),
    9 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => '010',
      3 => NULL,
    ),
  ),
  '!==' => 
  array (
    0 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '',
      3 => NULL,
    ),
    7 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => NULL,
      3 => NULL,
    ),
    8 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => 10.0,
      3 => NULL,
    ),
    9 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '010',
      3 => NULL,
    ),
  ),
  '>' => 
  array (
    0 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '',
      3 => NULL,
    ),
    7 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => NULL,
      3 => NULL,
    ),
    8 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => 10.0,
      3 => NULL,
    ),
    9 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => '010',
      3 => NULL,
    ),
  ),
  '>=' => 
  array (
    0 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than or equal to "10".',
        ),
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than or equal to "10".',
        ),
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '',
      3 => NULL,
    ),
    7 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => NULL,
      3 => NULL,
    ),
    8 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 10.0,
      3 => NULL,
    ),
    9 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '010',
      3 => NULL,
    ),
  ),
  '<' => 
  array (
    0 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than "10".',
        ),
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than "10".',
        ),
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than "10".',
        ),
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than "10".',
        ),
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '',
      3 => NULL,
    ),
    7 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => NULL,
      3 => NULL,
    ),
    8 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than "10".',
        ),
      ),
      2 => 10.0,
      3 => NULL,
    ),
    9 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than "10".',
        ),
      ),
      2 => '010',
      3 => NULL,
    ),
  ),
  '<=' => 
  array (
    0 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than or equal to "10".',
        ),
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than or equal to "10".',
        ),
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '',
      3 => NULL,
    ),
    7 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => NULL,
      3 => NULL,
    ),
    8 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 10.0,
      3 => NULL,
    ),
    9 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '010',
      3 => NULL,
    ),
  ),
), $out, 'v16 compare string');
        $out = [];
        foreach ($ops as $op) {
            $out[$op] = $this->matrix(['compare', 'compareValue' => 10, 'operator' => $op, 'type' => 'number'], ['10', 10, '9', 9, '11', 'abc', '10.0', '1e1']);
        }
        $this->same(array (
  '==' => 
  array (
    0 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '10.0',
      3 => NULL,
    ),
    7 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '1e1',
      3 => NULL,
    ),
  ),
  '===' => 
  array (
    0 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be equal to "10".',
        ),
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '10.0',
      3 => NULL,
    ),
    7 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '1e1',
      3 => NULL,
    ),
  ),
  '!=' => 
  array (
    0 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => '10.0',
      3 => NULL,
    ),
    7 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => '1e1',
      3 => NULL,
    ),
  ),
  '!==' => 
  array (
    0 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => '10.0',
      3 => NULL,
    ),
    7 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must not be equal to "10".',
        ),
      ),
      2 => '1e1',
      3 => NULL,
    ),
  ),
  '>' => 
  array (
    0 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => '10.0',
      3 => NULL,
    ),
    7 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than "10".',
        ),
      ),
      2 => '1e1',
      3 => NULL,
    ),
  ),
  '>=' => 
  array (
    0 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than or equal to "10".',
        ),
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than or equal to "10".',
        ),
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be greater than or equal to "10".',
        ),
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '10.0',
      3 => NULL,
    ),
    7 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '1e1',
      3 => NULL,
    ),
  ),
  '<' => 
  array (
    0 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than "10".',
        ),
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than "10".',
        ),
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than "10".',
        ),
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than "10".',
        ),
      ),
      2 => '10.0',
      3 => NULL,
    ),
    7 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than "10".',
        ),
      ),
      2 => '1e1',
      3 => NULL,
    ),
  ),
  '<=' => 
  array (
    0 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '10',
      3 => NULL,
    ),
    1 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 10,
      3 => NULL,
    ),
    2 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '9',
      3 => NULL,
    ),
    3 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 9,
      3 => NULL,
    ),
    4 => 
    array (
      0 => false,
      1 => 
      array (
        'a' => 
        array (
          0 => 'A must be less than or equal to "10".',
        ),
      ),
      2 => '11',
      3 => NULL,
    ),
    5 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => 'abc',
      3 => NULL,
    ),
    6 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '10.0',
      3 => NULL,
    ),
    7 => 
    array (
      0 => true,
      1 => 
      array (
      ),
      2 => '1e1',
      3 => NULL,
    ),
  ),
), $out, 'v16 compare number');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'x',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be equal to "A Repeat".',
      ),
    ),
    2 => 'x',
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be equal to "B".',
      ),
    ),
    2 => 'x',
    3 => 'y',
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be greater than "B".',
      ),
    ),
    2 => 3,
    3 => 4,
  ),
), [$this->outcome([['a', 'compare']], ['a' => 'x', 'a_repeat' => 'x']), $this->outcome([['a', 'compare']], ['a' => 'x', 'a_repeat' => 'y']), $this->outcome([['a', 'compare', 'compareAttribute' => 'b']], ['a' => 'x', 'b' => 'y']), $this->outcome([['a', 'compare', 'compareAttribute' => 'b', 'operator' => '>']], ['a' => 3, 'b' => 4])], 'v16 compare attribute');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'q',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be equal to "q".',
      ),
    ),
    2 => 'r',
    3 => NULL,
  ),
), $this->matrix(['compare', 'compareValue' => fn () => 'q'], ['q', 'r']), 'v16 compare closure');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A vs q / q / q',
      ),
    ),
    2 => 'r',
    3 => NULL,
  ),
), $this->matrix(['compare', 'compareValue' => 'q', 'message' => '{attribute} vs {compareValue} / {compareValueOrAttribute} / {compareAttribute}'], ['r']), 'v16 compare message');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A is invalid.',
      ),
    ),
    2 => 
    array (
      0 => 'q',
    ),
    3 => NULL,
  ),
), $this->matrix(['compare', 'compareValue' => 'q'], [['q']]), 'v16 compare array');
        $this->same(array (
  0 => false,
  1 => 
  array (
    'b' => 
    array (
      0 => 'B must be an integer.',
    ),
    'a' => 
    array (
      0 => 'B is invalid.',
    ),
  ),
  2 => 'x',
  3 => 'z',
), $this->outcome([['b', 'integer'], ['a', 'compare', 'compareAttribute' => 'b', 'skipOnError' => false]], ['a' => 'x', 'b' => 'z']), 'v16 compare with error on the other');
    }
}

#[Scenario]
final class CV17DefaultTrimFilter extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v17_default_trim_filter();
        Model::record('done', 1);
    }

    public function check_y2_v17_default_trim_filter()
    {
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'd',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'd',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'x',
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 0,
    3 => NULL,
  ),
  4 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'd',
    3 => NULL,
  ),
  5 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '0',
    3 => NULL,
  ),
  6 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => false,
    3 => NULL,
  ),
), $this->matrix(['default', 'value' => 'd'], [null, '', 'x', 0, [], '0', false]), 'v17 default');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => NULL,
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => NULL,
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'x',
    3 => NULL,
  ),
), $this->matrix(['default'], [null, '', 'x']), 'v17 default null');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'a!',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'x',
    3 => NULL,
  ),
), $this->matrix(['default', 'value' => fn ($model, $attribute) => $attribute . '!'], [null, 'x']), 'v17 default closure');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'x',
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'x',
    3 => NULL,
  ),
  4 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '5',
    3 => NULL,
  ),
  5 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'é',
    3 => NULL,
  ),
  6 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
      0 => ' a ',
      1 => 'b ',
    ),
    3 => NULL,
  ),
  7 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  8 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '1',
    3 => NULL,
  ),
  9 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '0',
    3 => NULL,
  ),
  10 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '1.5',
    3 => NULL,
  ),
), $this->matrix(['trim'], [null, '', '  x ', "\t\n x\v\0", 5, 'é ', [' a ', 'b '], false, true, 0, 1.5]), 'v17 trim');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'a',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => ' a ',
    3 => NULL,
  ),
), $this->matrix(['trim', 'chars' => 'xy'], ['xxaxy', ' a ']), 'v17 trim chars');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
      0 => 'a',
      1 => '5',
      2 => '',
    ),
    3 => NULL,
  ),
), $this->matrix(['trim', 'skipOnArray' => false], [[' a ', 5, null]]), 'v17 trim skipOnArray off');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'ABC',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '5',
    3 => NULL,
  ),
), $this->matrix(['filter', 'filter' => fn ($v) => strtoupper((string) $v)], ['abc', null, '', 5]), 'v17 filter');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'abc',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
), $this->matrix(['filter', 'filter' => 'trim'], [' abc ', null]), 'v17 filter callable');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 
    array (
      0 => 'a',
    ),
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'f',
    3 => NULL,
  ),
), $this->matrix(['filter', 'filter' => fn ($v) => 'f', 'skipOnArray' => true], [['a'], 'a']), 'v17 filter skipOnArray');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => '',
    3 => NULL,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'f',
    3 => NULL,
  ),
), $this->matrix(['filter', 'filter' => fn ($v) => 'f', 'skipOnEmpty' => true], ['', 'a']), 'v17 filter skipOnEmpty');
        $this->same(array (
  0 => false,
  1 => 
  array (
    'a' => 
    array (
      0 => 'A should contain at least 3 characters.',
    ),
  ),
  2 => 'ab',
  3 => NULL,
), $this->outcome([['a', 'trim'], ['a', 'required'], ['a', 'string', 'min' => 3]], ['a' => '  ab ']), 'v17 order');
    }
}

#[Scenario]
final class CV18ScenariosAndSafeAttributes extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v18_scenarios_and_safe_attributes();
        Model::record('done', 1);
    }

    public function check_y2_v18_scenarios_and_safe_attributes()
    {
        $report = function (array $rules, ?string $scenario = null) {
            RuleForm::$rules = $rules;
            $form = new RuleForm();
            if ($scenario !== null) {
                $form->setScenario($scenario);
            }

            return [$form->scenarios(), $form->activeAttributes(), $form->safeAttributes(), $form->isAttributeSafe('a'), $form->isAttributeActive('b'), $form->isAttributeRequired('a'), $form->isAttributeRequired('b')];
        };
        $this->same(array (
  0 => 
  array (
    'default' => 
    array (
      0 => 'a',
      1 => 'b',
    ),
  ),
  1 => 
  array (
    0 => 'a',
    1 => 'b',
  ),
  2 => 
  array (
    0 => 'a',
    1 => 'b',
  ),
  3 => true,
  4 => true,
  5 => false,
  6 => false,
), $report([[['a', 'b'], 'safe']]), 'v18 plain');
        $this->same(array (
  0 => 
  array (
    'default' => 
    array (
      0 => 'a',
      1 => '!b',
    ),
  ),
  1 => 
  array (
    0 => 'a',
    1 => 'b',
  ),
  2 => 
  array (
    0 => 'a',
  ),
  3 => true,
  4 => true,
  5 => true,
  6 => true,
), $report([[['a', '!b'], 'required']]), 'v18 bang');
        $this->same(array (
  0 => 
  array (
    'default' => 
    array (
      0 => 'a',
      1 => '!a',
      2 => 'b',
    ),
  ),
  1 => 
  array (
    0 => 'a',
    1 => 'a',
    2 => 'b',
  ),
  2 => 
  array (
    0 => 'b',
  ),
  3 => false,
  4 => true,
  5 => true,
  6 => false,
), $report([['a', 'required'], ['!a', 'safe'], ['b', 'safe']]), 'v18 bang and safe');
        $this->same(array (
  0 => 
  array (
    'default' => 
    array (
      0 => 'b',
    ),
    'create' => 
    array (
      0 => 'a',
      1 => 'b',
    ),
  ),
  1 => 
  array (
    0 => 'b',
  ),
  2 => 
  array (
    0 => 'b',
  ),
  3 => false,
  4 => true,
  5 => false,
  6 => false,
), $report([['a', 'required', 'on' => 'create'], ['b', 'safe']]), 'v18 on');
        $this->same(array (
  0 => 
  array (
    'default' => 
    array (
    ),
    'create' => 
    array (
      0 => 'a',
      1 => 'b',
    ),
    'edit' => 
    array (
      0 => 'b',
    ),
  ),
  1 => 
  array (
    0 => 'a',
    1 => 'b',
  ),
  2 => 
  array (
    0 => 'a',
    1 => 'b',
  ),
  3 => true,
  4 => true,
  5 => true,
  6 => false,
), $report([['a', 'required', 'on' => 'create'], ['b', 'safe', 'on' => ['edit', 'create']]], 'create'), 'v18 on create');
        $this->same(array (
  0 => 
  array (
    'default' => 
    array (
      0 => 'a',
    ),
    'edit' => 
    array (
      0 => 'b',
    ),
  ),
  1 => 
  array (
    0 => 'b',
  ),
  2 => 
  array (
    0 => 'b',
  ),
  3 => false,
  4 => true,
  5 => false,
  6 => false,
), $report([['a', 'required', 'except' => 'edit'], ['b', 'safe', 'on' => 'edit']], 'edit'), 'v18 except');
        $this->same(array (
  0 => 
  array (
    'default' => 
    array (
      0 => 'b',
    ),
    'x' => 
    array (
      0 => 'a',
      1 => 'b',
    ),
    'y' => 
    array (
      0 => 'a',
      1 => 'b',
    ),
  ),
  1 => 
  array (
    0 => 'a',
    1 => 'b',
  ),
  2 => 
  array (
    0 => 'a',
    1 => 'b',
  ),
  3 => true,
  4 => true,
  5 => false,
  6 => false,
), $report([['a', 'required', 'on' => ['x', 'y'], 'except' => ['y']], ['b', 'safe']], 'y'), 'v18 on and except');
        $this->same(array (
  0 => 
  array (
    'default' => 
    array (
      0 => 'a',
      1 => 'b',
    ),
  ),
  1 => 
  array (
    0 => 'a',
    1 => 'b',
  ),
  2 => 
  array (
    0 => 'a',
    1 => 'b',
  ),
  3 => true,
  4 => true,
  5 => false,
  6 => true,
), $report([['a', 'required', 'when' => fn () => true], ['b', 'required']]), 'v18 when');
        $this->same(array (
  0 => 
  array (
    'default' => 
    array (
    ),
  ),
  1 => 
  array (
  ),
  2 => 
  array (
  ),
  3 => false,
  4 => false,
  5 => false,
  6 => false,
), $report([]), 'v18 no rules');
        $this->same('yii\\base\\InvalidArgumentException: Unknown scenario: nothing', (function () { try { RuleForm::$rules = [['a', 'safe']]; $f = new RuleForm(); $f->setScenario('nothing'); return [$f->activeAttributes(), $f->safeAttributes(), $f->validate()]; } catch (\Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } })(), 'v18 unknown scenario');
        RuleForm::$rules = [['a', 'safe'], ['!b', 'safe']];
        $form = new RuleForm();
        $this->same(array (
  0 => true,
  1 => 1,
  2 => NULL,
  3 => true,
  4 => 5,
  5 => false,
  6 => 5,
), [$form->load(['a' => 1, 'b' => 2], ''), $form->a, $form->b, $form->load(['RuleForm' => ['a' => 5]]), $form->a, $form->load(['Other' => ['a' => 6]]), $form->a], 'v18 load');
        $form->setAttributes(['a' => 7, 'b' => 8], false);
        $this->same(array (
  0 => 7,
  1 => 8,
), [$form->a, $form->b], 'v18 setAttributes unsafe');
        $this->same(array (
  0 => 
  array (
    'a' => 7,
    'b' => 8,
    'a_repeat' => NULL,
  ),
  1 => 
  array (
    'a' => 7,
  ),
  2 => 
  array (
    'b' => 8,
    'a_repeat' => NULL,
  ),
), [$form->getAttributes(), $form->getAttributes(['a']), $form->getAttributes(null, ['a'])], 'v18 getAttributes');
    }
}

#[Scenario]
final class CV19OptionsOfEveryRule extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v19_options_of_every_rule();
        Model::record('done', 1);
    }

    public function check_y2_v19_options_of_every_rule()
    {
        $this->same(array (
  0 => false,
  1 => 
  array (
    'a' => 
    array (
      0 => 'A must be an integer.',
    ),
  ),
  2 => 'x',
  3 => NULL,
), $this->outcome([['a', 'integer'], ['a', 'string', 'min' => 3]], ['a' => 'x']), 'v19 skipOnError');
        $this->same(array (
  0 => false,
  1 => 
  array (
    'a' => 
    array (
      0 => 'A must be an integer.',
      1 => 'A should contain at least 3 characters.',
    ),
  ),
  2 => 'x',
  3 => NULL,
), $this->outcome([['a', 'integer'], ['a', 'string', 'min' => 3, 'skipOnError' => false]], ['a' => 'x']), 'v19 skipOnError off');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => '',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => NULL,
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => 'x',
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 5,
    3 => NULL,
  ),
), $this->matrix(['integer', 'skipOnEmpty' => false], ['', null, 'x', 5]), 'v19 skipOnEmpty');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => 'x',
    3 => 1,
  ),
  1 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'x',
    3 => 2,
  ),
), [$this->outcome([['a', 'integer', 'when' => fn ($m, $attribute) => $m->b === 1]], ['a' => 'x', 'b' => 1]), $this->outcome([['a', 'integer', 'when' => fn ($m) => $m->b === 1]], ['a' => 'x', 'b' => 2])], 'v19 when');
        $this->same(array (
  0 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => 'x',
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => 'y',
    3 => NULL,
  ),
  2 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => '',
    3 => NULL,
  ),
  3 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => NULL,
    3 => NULL,
  ),
), $this->matrix(['integer', 'isEmpty' => fn ($v) => $v === 'x'], ['x', 'y', '', null]), 'v19 isEmpty');
        $this->same(array (
  0 => false,
  1 => 
  array (
    'a' => 
    array (
      0 => 'A cannot be blank.',
    ),
    'b' => 
    array (
      0 => 'B cannot be blank.',
    ),
  ),
  2 => NULL,
  3 => NULL,
), $this->outcome([[['a', 'b'], 'required']], []), 'v19 attributes of a rule');
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A cannot be blank.',
      ),
    ),
    2 => NULL,
    3 => NULL,
  ),
  1 => 
  array (
    0 => false,
    1 => 
    array (
      'b' => 
      array (
        0 => 'B cannot be blank.',
      ),
    ),
    2 => NULL,
    3 => NULL,
  ),
  2 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => NULL,
    3 => NULL,
  ),
  3 => 
  array (
    0 => true,
    1 => 
    array (
    ),
    2 => NULL,
    3 => NULL,
  ),
), [$this->outcome([[['a', 'b'], 'required']], [], ['a']), $this->outcome([[['a', 'b'], 'required']], [], 'b'), $this->outcome([[['a', 'b'], 'required']], [], ['nothing']), $this->outcome([[['a', 'b'], 'required']], [], [])], 'v19 validate names');
        $this->same(array (
  0 => true,
  1 => 
  array (
  ),
  2 => NULL,
  3 => NULL,
), $this->outcome([['a', 'required', 'on' => 'create'], ['b', 'required', 'on' => ['create', 'edit']]], [], ['a'], 'edit'), 'v19 validate names not active');
        $this->same(array (
  0 => 
  array (
    'b' => 
    array (
      0 => 'old',
    ),
    'a' => 
    array (
      0 => 'A cannot be blank.',
    ),
  ),
  1 => 
  array (
    'a' => 
    array (
      0 => 'A cannot be blank.',
    ),
  ),
), (function () { RuleForm::$rules = [['a', 'required']]; $f = new RuleForm(); $f->addError('b', 'old'); $f->validate(['a'], false); $first = $f->getErrors(); $f->validate(['a']); return [$first, $f->getErrors()]; })(), 'v19 clear errors');
        $this->same(array (
  0 => 
  array (
    0 => 
    array (
      0 => 'a',
      1 => 
      array (
        'p' => 1,
      ),
      2 => 'va',
      3 => true,
    ),
  ),
  1 => 
  array (
    'a' => 
    array (
      0 => 'inline',
    ),
    'b' => 
    array (
      0 => 'checkB:[{"q":2},"vb"]',
    ),
  ),
), (function () {
            $seen = [];
            RuleForm::$rules = [['a', function ($attribute, $params, $validator, $current) use (&$seen) { $seen[] = [$attribute, $params, $current, $validator instanceof \yii\validators\InlineValidator]; $this->addError($attribute, 'inline'); }, 'params' => ['p' => 1]], ['b', 'checkB', 'params' => ['q' => 2]]];
            $f = new RuleForm(['a' => 'va', 'b' => 'vb']);
            $f->validate();
            return [$seen, $f->getErrors()];
        })(), 'v19 inline');
        $this->same(array (
  0 => 'b',
), (function () { $seen = []; RuleForm::$rules = [['a', function ($attribute) use (&$seen) { $seen[] = $attribute; }], ['b', function ($attribute) use (&$seen) { $seen[] = $attribute; }, 'skipOnEmpty' => false]]; $f = new RuleForm(); $f->validate(); return $seen; })(), 'v19 inline skipOnEmpty');
    }
}

#[Scenario]
final class CV20UniqueAndExist extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v20_unique_and_exist();
        Model::record('done', 1);
    }

    public function check_y2_v20_unique_and_exist()
    {
        $this->course(5, 'Logic');
        $this->course(6, 'Sets');
        RuleCourse::$extra = [['title', 'unique']];
        $found = RuleCourse::findOne(['title' => 'Logic']);
        $this->same(array (
  0 => 
  array (
    'title' => 
    array (
      0 => 'Title "Logic" has already been taken.',
    ),
  ),
  1 => 
  array (
  ),
  2 => 
  array (
  ),
  3 => 
  array (
    'title' => 
    array (
      0 => 'Title "Sets" has already been taken.',
    ),
  ),
), [(function () { $m = new RuleCourse(['title' => 'Logic', 'seats' => 1]); $m->validate(['title']); return $m->getErrors(); })(), (function () { $m = new RuleCourse(['title' => 'New', 'seats' => 1]); $m->validate(['title']); return $m->getErrors(); })(), (function () use ($found) { $found->validate(['title']); return $found->getErrors(); })(), (function () use ($found) { $found->title = 'Sets'; $found->validate(['title']); return $found->getErrors(); })()], 'v20 unique');
        $this->same(array (
  0 => 
  array (
    'title' => 
    array (
      0 => 'Title "Logic" has already been taken.',
    ),
  ),
  1 => 
  array (
    'title' => 
    array (
      0 => 'Title "Logic" has already been taken.',
    ),
  ),
  2 => 
  array (
    'seats' => 
    array (
      0 => 'Seats "5" has already been taken.',
    ),
  ),
  3 => 
  array (
    'title' => 
    array (
      0 => 'The combination "Logic"-"5" of Title and Seats has already been taken.',
    ),
  ),
  4 => 
  array (
    'title' => 
    array (
      0 => 'm Logic',
    ),
  ),
  5 => 
  array (
    'title' => 
    array (
      0 => 'c "Logic"-"5" Title and Seats',
    ),
  ),
  6 => 
  array (
  ),
  7 => 
  array (
    'title' => 
    array (
      0 => 'Title "Logic" has already been taken.',
    ),
  ),
  8 => 
  array (
    'title' => 
    array (
      0 => 'gone: Title Logic',
    ),
  ),
), (function () {
            $out = [];
            foreach ([['title', 'unique'], ['title', 'unique', 'targetAttribute' => 'title'], ['seats', 'unique', 'targetClass' => Course::class, 'targetAttribute' => 'seats'], ['title', 'unique', 'targetClass' => Course::class, 'targetAttribute' => ['title', 'seats']], ['title', 'unique', 'targetClass' => Course::class, 'targetAttribute' => ['title', 'seats' => 'seats'], 'message' => 'm {value}'], ['title', 'unique', 'targetClass' => Course::class, 'targetAttribute' => ['title', 'seats'], 'comboNotUnique' => 'c {values} {attributes}'], ['title', 'unique', 'filter' => ['>', 'seats', 5]], ['title', 'unique', 'filter' => fn ($q) => $q->andWhere(['seats' => 5])], ['title', 'unique', 'message' => 'gone: {attribute} {value}']] as $rule) {
                $model = new RuleCourse(['title' => 'Logic', 'seats' => 5]);
                RuleCourse::$extra = [$rule];
                $model->validate(['title', 'seats']);
                $out[] = $model->getErrors();
            }
            return $out;
        })(), 'v20 unique options');
        $this->same(array (
  0 => 
  array (
  ),
  1 => 
  array (
    'seats' => 
    array (
      0 => 'Seats is invalid.',
    ),
  ),
  2 => 
  array (
  ),
  3 => 
  array (
    'title' => 
    array (
      0 => 'Title is invalid.',
    ),
  ),
  4 => 
  array (
    'title' => 
    array (
      0 => 'Title is invalid.',
    ),
  ),
  5 => 
  array (
  ),
), (function () {
            $out = [];
            foreach ([['seats', 'exist', 'targetClass' => Course::class, 'targetAttribute' => 'seats'], ['seats', 'exist', 'targetClass' => Course::class, 'targetAttribute' => 'id'], ['title', 'exist', 'targetClass' => Course::class, 'targetAttribute' => ['title' => 'title']], ['title', 'exist', 'targetClass' => Course::class, 'targetAttribute' => ['title', 'seats']], ['title', 'exist', 'targetClass' => Course::class, 'targetAttribute' => 'title', 'filter' => ['>', 'seats', 5]], ['title', 'exist', 'targetClass' => Course::class, 'targetAttribute' => 'title', 'message' => 'no {value}']] as $rule) {
                $model = new RuleCourse(['title' => 'Logic', 'seats' => 6]);
                RuleCourse::$extra = [$rule];
                $model->validate(['title', 'seats']);
                $out[] = $model->getErrors();
            }
            return $out;
        })(), 'v20 exist');
    }
}

#[Scenario]
final class CV21fUnknownOptionAndRule extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v21f_unknown_option_and_rule();
        Model::record('done', 1);
    }

    public function check_y2_v21f_unknown_option_and_rule()
    {
        $this->same(array (
  0 => 
  array (
    0 => false,
    1 => 
    array (
      'a' => 
      array (
        0 => 'A must be an integer.',
      ),
    ),
    2 => 'x',
    3 => NULL,
  ),
), $this->matrix(['integer', 'enableClientValidation' => false, 'whenClient' => 'function () { return true; }'], ['x']), 'v21f');
    }
}

#[Scenario]
final class CV21hUnknownOption extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_v21h_unknown_option();
        Model::record('done', 1);
    }

    public function check_y2_v21h_unknown_option()
    {
        $this->same('yii\\base\\UnknownPropertyException: Setting unknown property: yii\\validators\\NumberValidator::foo', (function () { try { $this->matrix(['integer', 'foo' => 1], ['x']); return 'no error'; } catch (\Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } })(), 'v21h');
    }
}

#[Scenario]
final class C01UpdateallUnchanged extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_01_updateall_unchanged();
        Model::record('done', 1);
    }

    /** Matched rows or changed rows: updateAll() with the values the row already has. */
    public function check_y2_01_updateall_unchanged()
    {
        $this->course(2);
        $this->same(0, Course::updateAll(['seats' => 2], ['id' => 1]), 'updateAll with the same value');
        $this->same(1, Course::updateAll(['seats' => 3], ['id' => 1]), 'updateAll with another value');
        $this->same(0, Course::updateAll(['seats' => 3], ['id' => 77]), 'updateAll without a row');
        $this->same(0, Course::updateAll(['enrolled' => 0], ['id' => 1]), 'updateAll writes the default again');
    }
}

#[Scenario]
final class C03UpdatecountersZeroAndNegative extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_03_updatecounters_zero_and_negative();
        Model::record('done', 1);
    }

    public function check_y2_03_updatecounters_zero_and_negative()
    {
        $course = $this->course(5, 'Logic', 2);
        $this->same(false, $course->updateCounters(['enrolled' => 0]), 'updateCounters by 0');
        $this->same(true, $course->updateCounters(['enrolled' => -1]), 'updateCounters by -1');
        $this->same([1, 1], [$course->enrolled, Course::findOne(1)->enrolled], 'the counter in memory and in the row');
        Course::deleteAll();
        $this->same([false, 1], [$course->updateCounters(['enrolled' => 1]), $course->enrolled], 'updateCounters of a deleted row');
    }
}

#[Scenario]
final class C06DeleteReturnValues extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_06_delete_return_values();
        Model::record('done', 1);
    }

    public function check_y2_06_delete_return_values()
    {
        $course = $this->course(5);
        $this->same(1, $course->delete(), 'delete');
        $this->same([true, null], [$course->isNewRecord, $course->getOldPrimaryKey()], 'after the delete the record is new');
        $this->same(0, $course->delete(), 'delete again');
        $this->same(0, (new Course())->delete(), 'delete of a new record');
        $this->same(2, (function () { $this->course(1, 'a'); $this->course(1, 'b'); return Course::deleteAll(['>', 'seats', 0]); })(), 'deleteAll');
        $this->same(0, Course::deleteAll(['id' => 99]), 'deleteAll without a row');
    }
}

#[Scenario]
final class C07OptimisticDeleteAndNoChange extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_07_optimistic_delete_and_no_change();
        Model::record('done', 1);
    }

    public function check_y2_07_optimistic_delete_and_no_change()
    {
        $this->course(5);
        [$one, $two] = [VersionedCourse::findOne(1), VersionedCourse::findOne(1)];
        $one->title = 'x';
        $one->save();
        $this->same(1, $one->version, 'version of the saved');
        $two->title = 'y';
        $two->title = 'Logic';
        $this->same(0, $two->update(), 'nothing changed (stale)');
        $this->same(0, $two->version, 'the stale copy keeps its version');
        $this->throws(StaleObjectException::class, fn () => $two->delete(), 'delete of the stale copy');
        $this->same(1, $one->delete(), 'delete of the current copy');
    }
}

#[Scenario]
final class C08OptimisticTypes extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_08_optimistic_types();
        Model::record('done', 1);
    }

    public function check_y2_08_optimistic_types()
    {
        $item = new VersionedItem(['name' => 'v']);
        $this->same(true, $item->save(false), 'insert');
        $this->same([null, 0], [$item->version, VersionedItem::findOne(1)->version], 'the version of a new record');
        $copy = VersionedItem::findOne(1);
        $copy->name = 'w';
        $this->same(1, $copy->update(), 'update');
        $this->same([1, 'integer'], [$copy->version, gettype($copy->version)], 'the version after update');
        $item->name = 'z';
        $this->throws(StaleObjectException::class, fn () => $item->save(false), 'a copy that was never loaded: version is null');
    }
}

#[Scenario]
final class C10EventsOfASave extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_10_events_of_a_save();
        Model::record('done', 1);
    }

    public function check_y2_10_events_of_a_save()
    {
        $course = new LoggedCourse(['title' => 'x', 'seats' => 1]);
        $course->save();
        $course->seats = 2;
        $course->save();
        $course->save();
        $course->delete();
        $this->same(['beforeValidate', 'afterValidate', 'beforeSave(insert)', 'beforeInsert', 'afterSave(insert) title,seats,id', 'afterInsert',
            'beforeValidate', 'afterValidate', 'beforeSave(update)', 'beforeUpdate', 'afterSave(update) seats', 'afterUpdate',
            'beforeValidate', 'afterValidate', 'beforeSave(update)', 'beforeUpdate', 'afterSave(update) ', 'afterUpdate',
            'beforeDelete', 'afterDelete'], LoggedCourse::$log, 'events');
    }
}

#[Scenario]
final class C17NestedInnerCommitOuterRollback extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_17_nested_inner_commit_outer_rollback();
        Model::record('done', 1);
    }

    public function check_y2_17_nested_inner_commit_outer_rollback()
    {
        $db = Yii::$app->db;
        $outer = $db->beginTransaction();
        $this->course(1, 'a');
        $inner = $db->beginTransaction();
        $this->course(1, 'b');
        $this->same([2, true], [$inner->level, $inner->isActive], 'level of the inner');
        $inner->commit();
        $this->same([1, true], [$outer->level, $outer->isActive], 'level after the inner commit');
        $outer->rollBack();
        $this->same([0, 0, false, null], [(int) Course::find()->count(), $outer->level, $outer->isActive, $db->getTransaction()], 'everything undone');
    }
}

#[Scenario]
final class C18RollbackInnerKeepsOuter extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_18_rollback_inner_keeps_outer();
        Model::record('done', 1);
    }

    public function check_y2_18_rollback_inner_keeps_outer()
    {
        $db = Yii::$app->db;
        $outer = $db->beginTransaction();
        $this->course(1, 'a');
        $inner = $db->beginTransaction();
        $this->course(1, 'b');
        $inner->rollBack();
        $this->same([1, true], [(int) Course::find()->count(), $outer->isActive], 'inner rolled back');
        $this->course(1, 'c');
        $outer->commit();
        $this->same(['a', 'c'], Course::find()->select('title')->orderBy('id')->column(), 'what stays');
    }
}

#[Scenario]
final class C24QueryAggregateTypes extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_24_query_aggregate_types();
        Model::record('done', 1);
    }

    public function check_y2_24_query_aggregate_types()
    {
        $this->course(4, 'a', 1);
        $this->course(8, 'b', 2);
        $q = (new Query())->from('course');
        $this->same(['integer', 2], [gettype($q->count()), $q->count()], 'count');
        $this->same(['string', '12'], [gettype($q->sum('seats')), $q->sum('seats')], 'sum');
        $this->same(['string', '6.0000'], [gettype($q->average('seats')), $q->average('seats')], 'average');
        $this->same([8, 4], [$q->max('seats'), $q->min('seats')], 'max and min');
        $this->same(['integer', 2], [gettype(Course::find()->count()), Course::find()->count()], 'ActiveQuery count');
        $this->same(['string', '0.00'], [gettype((new Query())->from('course')->max('price')), (new Query())->from('course')->max('price')], 'max of a decimal');
        $this->same(null, (new Query())->from('course')->where(['id' => 99])->sum('seats'), 'sum of nothing');
        $this->same(0, (int) (new Query())->from('course')->where(['id' => 99])->count(), 'count of nothing');
    }
}

#[Scenario]
final class C26RowTypesOfAQuery extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_26_row_types_of_a_query();
        Model::record('done', 1);
    }

    public function check_y2_26_row_types_of_a_query()
    {
        $this->item(['name' => 'x', 'qty' => 3, 'flag' => true, 'ratio' => 1.5, 'price' => '2.50', 'note' => 'n', 'born' => '2026-03-04', 'at' => '2026-03-04 05:06:07', 'big' => 9007199254740993]);
        $row = (new Query())->from('item')->one();
        $this->same(['id' => 1, 'name' => 'x', 'qty' => 3, 'stock' => 0, 'flag' => 1, 'ratio' => 1.5, 'price' => '2.50', 'note' => 'n', 'born' => '2026-03-04', 'at' => '2026-03-04 05:06:07', 'data' => null, 'big' => 9007199254740993, 'version' => 0], $row, 'row of a Query');
        $this->same(['id' => 1, 'name' => 'x'], (new Query())->select(['id', 'name'])->from('item')->createCommand()->queryOne(), 'queryOne');
        $this->same([['id' => 1]], Yii::$app->db->createCommand('SELECT id FROM item')->queryAll(), 'queryAll');
        $this->same([1], Yii::$app->db->createCommand('SELECT id FROM item')->queryColumn(), 'queryColumn');
        $this->same(false, Yii::$app->db->createCommand('SELECT id FROM item WHERE id = 9')->queryScalar(), 'queryScalar of nothing');
    }
}

#[Scenario]
final class C27ArAttributeTypes extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_27_ar_attribute_types();
        Model::record('done', 1);
    }

    public function check_y2_27_ar_attribute_types()
    {
        $this->item(['name' => 'x', 'qty' => 3, 'flag' => true, 'ratio' => 1.5, 'price' => '2.50', 'born' => '2026-03-04', 'at' => '2026-03-04 05:06:07', 'big' => 5, 'data' => '{"a":1}']);
        $item = Item::findOne(1);
        $this->same(['integer', 'integer', 'integer', 'double', 'string', 'string', 'string', 'integer'], [gettype($item->id), gettype($item->qty), gettype($item->flag), gettype($item->ratio), gettype($item->price), gettype($item->born), gettype($item->at), gettype($item->big)], 'types of an Item');
        $this->same(['string', '{"a":1}'], [gettype($item->data), $item->data], 'json');
        $this->same([null, null], [Item::findOne(1)->note, Item::find()->asArray()->one()['note']], 'null');
    }
}

#[Scenario]
final class C29StringTooLongAndNotNull extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_29_string_too_long_and_not_null();
        Model::record('done', 1);
    }

    public function check_y2_29_string_too_long_and_not_null()
    {
        $e = $this->throws(Exception::class, fn () => $this->item(['name' => str_repeat('x', 21)]), 'name longer than 20');
        $this->same(['22001', 1406], [$e->errorInfo[0] ?? null, $e->errorInfo[1] ?? null], 'data too long');
        $this->same(false, $e instanceof IntegrityException, 'not an integrity error');
        $e = $this->throws(Exception::class, fn () => Yii::$app->db->createCommand()->insert('course', ['title' => 'x'])->execute(), 'no value for a column without default');
        $this->same([false, 1364, 'HY000'], [$e instanceof IntegrityException, $e->errorInfo[1] ?? null, $e->errorInfo[0] ?? null], 'Field doesn\'t have a default value');
        $e = $this->throws(IntegrityException::class, fn () => Yii::$app->db->createCommand()->insert('course', ['title' => null, 'seats' => 1])->execute(), 'NULL into NOT NULL');
        $this->same([1048, '23000'], [$e->errorInfo[1] ?? null, $e->errorInfo[0] ?? null], 'Column cannot be null');
    }
}

#[Scenario]
final class C30DecimalFloatAndIntegerConversion extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_30_decimal_float_and_integer_conversion();
        Model::record('done', 1);
    }

    public function check_y2_30_decimal_float_and_integer_conversion()
    {
        $this->item(['name' => 'd', 'price' => '1.005', 'ratio' => 0.1 + 0.2, 'qty' => '7']);
        $item = Item::findOne(1);
        $this->same(['1.01', 0.3, 7], [$item->price, $item->ratio, $item->qty], 'rounded by the database');
        $this->throws(Exception::class, fn () => $this->item(['name' => 'e', 'qty' => 3000000000]), 'out of range integer');
        $this->same(0, (int) $this->item(['name' => 'f', 'qty' => 'abc'])->qty + (int) Item::findOne(['name' => 'f'])->qty, 'text into an integer is cast by Yii to 0');
        $this->throws(Exception::class, fn () => $this->item(['name' => 'g', 'born' => '2026-02-30']), 'impossible date');
    }
}

#[Scenario]
final class C36IsAttributeChangedAndDirty extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_36_is_attribute_changed_and_dirty();
        Model::record('done', 1);
    }

    public function check_y2_36_is_attribute_changed_and_dirty()
    {
        $course = $this->course(5, 'Logic');
        $found = Course::findOne(1);
        $found->seats = '5';
        $this->same([true, false, ['seats' => '5']], [$found->isAttributeChanged('seats'), $found->isAttributeChanged('seats', false), $found->getDirtyAttributes()], 'a string for an int');
        $found->seats = 5;
        $this->same([false, []], [$found->isAttributeChanged('seats'), $found->getDirtyAttributes()], 'the same value');
        $found->title = null;
        $this->same([true, ['title' => null]], [$found->isAttributeChanged('title'), $found->getDirtyAttributes()], 'null');
        $this->same([['id', 'title', 'seats', 'enrolled', 'price', 'version']], [$found->attributes()], 'attributes()');
        $this->same(['title' => 'Logic'], $found->getOldAttributes() ? ['title' => $found->getOldAttribute('title')] : [], 'old attribute');
        $found->markAttributeDirty('seats');
        $this->same(['title' => null, 'seats' => 5], $found->getDirtyAttributes(), 'marked dirty');
    }
}

#[Scenario]
final class C44ExceptionTextAndInfo extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_44_exception_text_and_info();
        Model::record('done', 1);
    }

    public function check_y2_44_exception_text_and_info()
    {
        (new Student(['email' => 'a@b.c']))->save();
        $e = $this->throws(IntegrityException::class, fn () => (new Student(['email' => 'a@b.c']))->save(false), 'duplicate');
        $this->same([true, true, true], [str_contains($e->getMessage(), 'Duplicate entry'), str_contains($e->getMessage(), 'The SQL being executed was'), $e->getPrevious() instanceof \PDOException], 'text of the message');
        $this->same(3, count($e->errorInfo), 'errorInfo has three parts');
        $this->same('Integrity constraint violation', $e->getName(), 'name of the exception');
        $this->same('Database Exception', (new Exception('x'))->getName(), 'name of the database exception');
    }
}

#[Scenario]
final class C45cCacheMultiSetAndAdd extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_45c_cache_multi_set_and_add();
        Model::record('done', 1);
    }

    public function check_y2_45c_cache_multi_set_and_add()
    {
        $cache = Yii::$app->cache;
        $this->same(array (
  0 => 
  array (
  ),
  1 => 
  array (
    'a' => 1,
    'b' => NULL,
    'c' => false,
    'd' => false,
  ),
  2 => 
  array (
    'a' => 1,
  ),
), [$cache->multiSet(['a' => 1, 'b' => null, 'c' => false]), $cache->multiGet(['a', 'b', 'c', 'd']), $cache->mget(['a'])], 'v45c set');
        $this->same(array (
  0 => 
  array (
    0 => 'a',
  ),
  1 => 
  array (
    'a' => 1,
    'e' => 5,
  ),
  2 => true,
  3 => NULL,
), [$cache->multiAdd(['a' => 9, 'e' => 5]), $cache->multiGet(['a', 'e']), $cache->exists('b'), $cache->get('b')], 'v45c add');
        $cache->multiSet(['t' => 1], 10);
        \TlaPhp\Php\Model::passTime(11);
        $cache->multiSet(['u' => 1]);
        \TlaPhp\Php\Model::passTime(1000);
        $this->same(array (
  't' => false,
  'u' => 1,
), $cache->multiGet(['t', 'u']), 'v45c expiry');
    }
}

#[Scenario]
final class C49MutexBasics extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_49_mutex_basics();
        Model::record('done', 1);
    }

    public function check_y2_49_mutex_basics()
    {
        $mutex = Yii::$app->mutex;
        $this->same([true, false, false, true, false, true], [$mutex->acquire('m'), $mutex->acquire('m'), $mutex->isAcquired('x'), $mutex->isAcquired('m'), $mutex->release('x'), $mutex->release('m')], 'mutex');
        $this->same([true, true, true, true], [$mutex->acquire('a'), $mutex->acquire('b'), $mutex->release('a'), $mutex->release('b')], 'names are independent');
        $this->same(false, $mutex->release('a'), 'release twice');
    }
}

#[Scenario]
final class C50MutexTwoHolders extends Yii2Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y2_50_mutex_two_holders();
        Model::record('done', 1);
    }

    public function check_y2_50_mutex_two_holders()
    {
        $one = Yii::$app->mutex;
        $two = $this->second();
        $this->same([true, false, false], [$one->acquire('m'), $two->acquire('m'), $two->release('m')], 'second one cannot take it, nor release it');
        $this->same([true, true], [$one->release('m'), $two->acquire('m')], 'after the release');
    }
}

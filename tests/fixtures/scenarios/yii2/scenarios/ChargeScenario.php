<?php

namespace Scenarios;

use app\jobs\ChargeJob;
use app\jobs\ChargeOnceJob;
use app\models\Course;
use app\models\Student;
use app\services\EnrollmentService;
use app\services\Gateway;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;
use Yii;

class Bank extends Gateway
{
    public function charge(string $key, string $amount): void
    {
        Model::step("the bank charges {$amount}");
        if (!in_array($key, Model::recorded('charges'), true)) {
            Model::record('charges', $key);
        }
    }
}

/** A worker can die at any step, and the queue gives the job to another one. */
#[Scenario(crashes: 1)]
class ChargeScenario
{
    public function boot(): void
    {
        new \yii\web\Application(require __DIR__ . '/../config/web.php');
        Yii::$app->set('gateway', Bank::class);
    }

    public function setUp(): void
    {
        (new Course(['title' => 'Logic', 'seats' => 1, 'price' => '80']))->save();
        (new Student(['email' => 'ana@example.com']))->save();
        (new EnrollmentService())->enroll(1, 1);
    }

    #[Process]
    public function pay(): void
    {
        Yii::$app->queue->push(new ChargeJob(['enrollmentId' => 1]));
    }

    #[Invariant]
    public function chargedOnce(): bool
    {
        return count(Model::recorded('charges')) <= 1;
    }
}

#[Scenario(crashes: 1)]
class ChargeOnceScenario extends ChargeScenario
{
    #[Process]
    public function pay(): void
    {
        Yii::$app->queue->push(new ChargeOnceJob(['enrollmentId' => 1]));
    }
}

<?php

namespace Scenarios;

use app\models\Course;
use app\models\Enrollment;
use app\models\Student;
use app\services\EnrollmentService;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

/** Two students, one seat. */
#[Scenario]
class EnrollScenario
{
    public function setUp(): void
    {
        (new Course(['title' => 'Logic', 'seats' => 1]))->save();
        (new Student(['email' => 'ana@example.com']))->save();
        (new Student(['email' => 'bob@example.com']))->save();
    }

    protected function enroll(EnrollmentService $service, int $student): void
    {
        $service->enroll(1, $student);
    }

    #[Process]
    public function ana(EnrollmentService $service): void
    {
        $this->enroll($service, 1);
    }

    #[Process]
    public function bob(EnrollmentService $service): void
    {
        $this->enroll($service, 2);
    }

    #[Invariant]
    public function noOneSitsOnTheFloor(): bool
    {
        return Enrollment::find()->count() <= Course::findOne(1)->seats;
    }
}

#[Scenario]
class EnrollLockedScenario extends EnrollScenario
{
    protected function enroll(EnrollmentService $service, int $student): void
    {
        $service->enrollLocked(1, $student);
    }
}

#[Scenario]
class EnrollVersionedScenario extends EnrollScenario
{
    protected function enroll(EnrollmentService $service, int $student): void
    {
        $service->enrollVersioned(1, $student);
    }
}

<?php

declare(strict_types=1);

namespace App\Scenario;

use App\Cases;
use Doctrine\ORM\EntityManagerInterface;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

/** Tells what a case of App\Cases gives. `record.php` runs the same cases with the real Doctrine. */
abstract class Answers
{
    const CASE = '';

    #[Process]
    public function answer(EntityManagerInterface $em): void
    {
        throw new \Error('RESULT ' . json_encode((new Cases($em))->run(static::CASE)));
    }
}

#[Scenario]
final class InsertsWithCascade extends Answers { const CASE = 'insertsWithCascade'; }
#[Scenario]
final class Updates extends Answers { const CASE = 'updates'; }
#[Scenario]
final class AListenerChangesTheNewValue extends Answers { const CASE = 'aListenerChangesTheNewValue'; }
#[Scenario]
final class AListenerChangesTheEntityBeforeTheUpdate extends Answers { const CASE = 'aListenerChangesTheEntityBeforeTheUpdate'; }
#[Scenario]
final class AListenerChangesTheEntityAfterTheUpdate extends Answers { const CASE = 'aListenerChangesTheEntityAfterTheUpdate'; }
#[Scenario]
final class FlushesInsideOfPostPersist extends Answers { const CASE = 'flushesInsideOfPostPersist'; }
#[Scenario]
final class FlushesInsideOfPostUpdate extends Answers { const CASE = 'flushesInsideOfPostUpdate'; }
#[Scenario]
final class OnFlushAddsAndRecomputes extends Answers { const CASE = 'onFlushAddsAndRecomputes'; }
#[Scenario]
final class OnFlushForgetsToRecompute extends Answers { const CASE = 'onFlushForgetsToRecompute'; }
#[Scenario]
final class RemovesWithOrphansAndSoftDeletion extends Answers { const CASE = 'removesWithOrphansAndSoftDeletion'; }
#[Scenario]
final class RemovesForReal extends Answers { const CASE = 'removesForReal'; }
#[Scenario]
final class RemovesWhatIsStillInACollection extends Answers { const CASE = 'removesWhatIsStillInACollection'; }
#[Scenario]
final class PersistsWhatWasRemoved extends Answers { const CASE = 'persistsWhatWasRemoved'; }
#[Scenario]
final class RemovesANewOne extends Answers { const CASE = 'removesANewOne'; }
#[Scenario]
final class DeletesInOrder extends Answers { const CASE = 'deletesInOrder'; }
#[Scenario]
final class InsertsACycle extends Answers { const CASE = 'insertsACycle'; }
#[Scenario]
final class InsertsInTheOrderOfTheKeys extends Answers { const CASE = 'insertsInTheOrderOfTheKeys'; }
#[Scenario]
final class ReplacesACollection extends Answers { const CASE = 'replacesACollection'; }
#[Scenario]
final class ChangesACollection extends Answers { const CASE = 'changesACollection'; }
#[Scenario]
final class DatesAreObjects extends Answers { const CASE = 'datesAreObjects'; }
#[Scenario]
final class ANewOneWithoutCascade extends Answers { const CASE = 'aNewOneWithoutCascade'; }
#[Scenario]
final class ANewOneInACollectionWithoutCascade extends Answers { const CASE = 'aNewOneInACollectionWithoutCascade'; }
#[Scenario]
final class ReadsWithAQuery extends Answers { const CASE = 'readsWithAQuery'; }
#[Scenario]
final class ReadsLazily extends Answers { const CASE = 'readsLazily'; }
#[Scenario]
final class Filters extends Answers { const CASE = 'filters'; }
#[Scenario]
final class AsksTheUnitOfWork extends Answers { const CASE = 'asksTheUnitOfWork'; }
#[Scenario]
final class Metadata extends Answers { const CASE = 'metadata'; }
#[Scenario]
final class NothingToWrite extends Answers { const CASE = 'nothingToWrite'; }
#[Scenario]
final class PostFlushWritesMore extends Answers { const CASE = 'postFlushWritesMore'; }
#[Scenario]
final class PrePersistSeesNoKey extends Answers { const CASE = 'prePersistSeesNoKey'; }
#[Scenario]
final class ClosesAfterAnError extends Answers { const CASE = 'closesAfterAnError'; }
#[Scenario]
final class GoldChangesTheDate extends Answers { const CASE = 'goldChangesTheDate'; }
#[Scenario]
final class QueriesInsideOfQueries extends Answers { const CASE = 'queriesInsideOfQueries'; }
#[Scenario]
final class ArraysOfResults extends Answers { const CASE = 'arraysOfResults'; }
#[Scenario]
final class ObjectsOfResults extends Answers { const CASE = 'objectsOfResults'; }
#[Scenario]
final class BuildsQueries extends Answers { const CASE = 'buildsQueries'; }
#[Scenario]
final class Criteria extends Answers { const CASE = 'criteria'; }
#[Scenario]
final class Pages extends Answers { const CASE = 'pages'; }
#[Scenario]
final class FindsByWhatAnotherEntityIs extends Answers { const CASE = 'findsByWhatAnotherEntityIs'; }

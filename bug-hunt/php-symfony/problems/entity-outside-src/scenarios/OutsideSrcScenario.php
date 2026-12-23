<?php
namespace Scen;

use Doctrine\ORM\EntityManagerInterface;
use TlaPhp\Php\Attribute\{Process, Scenario};

// The entity is found by PSR-4 (scenarios/), but only src/ is scanned for mapped classes:
// the failure is "Table 'thing' doesn't exist" in setUp(), not "Thing is not mapped".
#[Scenario]
final class OutsideSrcScenario
{
    public function setUp(EntityManagerInterface $em): void { $em->persist(new Thing()); $em->flush(); }

    #[Process]
    public function go(EntityManagerInterface $em): void { $em->find(Thing::class, 1); }
}

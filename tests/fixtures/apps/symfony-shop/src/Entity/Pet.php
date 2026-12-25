<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The rows of its classes are in one table, and there are none of this one. */
#[ORM\Entity, ORM\InheritanceType('SINGLE_TABLE'), ORM\DiscriminatorColumn(name: 'kind', type: 'string', length: 10), ORM\DiscriminatorMap(['cat' => Cat::class, 'dog' => Dog::class])]
abstract class Pet
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
    #[ORM\Column]
    public string $name;
}

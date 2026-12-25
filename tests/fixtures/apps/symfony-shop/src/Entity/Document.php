<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The rows of its classes are in one table for each: a scenario has to fill in all of them. */
#[ORM\Entity, ORM\Table(name: '`order`'), ORM\InheritanceType('JOINED'), ORM\DiscriminatorColumn(name: 'kind', type: 'string', length: 10), ORM\DiscriminatorMap(['document' => Document::class, 'invoice' => Invoice::class, 'credit' => Credit::class])]
class Document
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
    #[ORM\Version, ORM\Column(type: 'integer')]
    public int $version = 1;
    #[ORM\Column]
    public string $title;
}

<?php

namespace App\Listener;

use App\Entity\Purchase;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

final class MinimumFilter extends SQLFilter
{
    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        return $targetEntity->getName() === Purchase::class && $this->hasParameter('price') ? "{$targetTableAlias}.price >= " . $this->getParameter('price') : '';
    }
}

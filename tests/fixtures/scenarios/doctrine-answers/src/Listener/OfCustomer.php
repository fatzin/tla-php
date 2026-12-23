<?php

namespace App\Listener;

use App\Entity\Customer;
use App\Log;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;

final class OfCustomer
{
    public function postPersist(Customer $customer, PostPersistEventArgs $event): void { Log::add("listener postPersist {$customer->name} {$customer->id}"); }
    public function preUpdate(Customer $customer, PreUpdateEventArgs $event): void { Log::add("listener preUpdate {$customer->name}", $event->getEntityChangeSet()); Log::act('entity preUpdate', $event); }
}

<?php

namespace App\Listener;

use App\Entity\Customer;
use App\Entity\Tag;
use App\Log;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Events;

#[AsEntityListener(event: Events::postPersist, method: 'tagged', entity: Tag::class)]
#[AsEntityListener(event: Events::postPersist, entity: Customer::class)]
final class Attached
{
    public function tagged(Tag $tag, PostPersistEventArgs $event): void { Log::add("attached tag {$tag->name}"); }
    public function postPersist(Customer $customer, PostPersistEventArgs $event): void { Log::add("attached customer {$customer->name}"); }
}

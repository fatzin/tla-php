<?php

namespace App\Listener;

use App\Log;

final class Everything
{
    private function heard(string $event, object $args): void
    {
        Log::add("all {$event} {$args->getObject()->name}" . ($args->getObject()->id === null ? '' : ' ' . $args->getObject()->id));
        Log::act($event, $args);
    }
    public function prePersist($args): void { $this->heard('prePersist', $args); }
    public function postPersist($args): void { $this->heard('postPersist', $args); }
    public function preUpdate($args): void { $this->heard('preUpdate', $args); }
    public function postUpdate($args): void { $this->heard('postUpdate', $args); }
    public function preRemove($args): void { $this->heard('preRemove', $args); }
    public function postRemove($args): void { $this->heard('postRemove', $args); }
    public function postLoad($args): void { $this->heard('postLoad', $args); }
    public function preFlush($args): void { Log::add('all preFlush'); Log::act('preFlush', $args); }
    public function onFlush($args): void
    {
        $work = $args->getObjectManager()->getUnitOfWork();
        $names = function (array $entities): string { $all = array_map(fn ($entity) => $entity->name, array_values($entities)); sort($all); return implode(',', $all); };
        Log::add('all onFlush +' . $names($work->getScheduledEntityInsertions()) . ' ~' . $names($work->getScheduledEntityUpdates()) . ' -' . $names($work->getScheduledEntityDeletions()) . ' collections ' . count($work->getScheduledCollectionUpdates()) . '/' . count($work->getScheduledCollectionDeletions()));
        Log::act('onFlush', $args);
    }
    public function postFlush($args): void { Log::add('all postFlush'); Log::act('postFlush', $args); }
    public function onClear($args): void { Log::add('all onClear'); }
}

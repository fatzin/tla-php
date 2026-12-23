<?php
namespace App\EventListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
#[AsEventListener] final class Stamp { public function __invoke(ResponseEvent $e): void { $e->getResponse()->headers->set('X-App', 'yes'); } }

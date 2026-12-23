<?php
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
return static function (ContainerConfigurator $c): void {
    $s = $c->services()->defaults()->autowire()->autoconfigure();
    $s->load('App\\', '../src/')->exclude('../src/{Entity,Message,Kernel.php}');
    $s->set('app.tags', \Symfony\Component\Cache\Adapter\FilesystemTagAwareAdapter::class)->args(['', 0, '%kernel.cache_dir%/pools/app/tagged']);
};

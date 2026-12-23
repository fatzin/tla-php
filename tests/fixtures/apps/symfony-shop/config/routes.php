<?php
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
return static function (RoutingConfigurator $r): void {
    $r->import('../src/Controller/', 'attribute');
    $r->import('.', 'api_platform');
};

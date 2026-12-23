<?php

namespace Auction;

use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\TableGateway\TableGateway;
use Psr\Container\ContainerInterface;

return [
    'service_manager' => [
        'factories' => [
            Model\LotTable::class => function (ContainerInterface $container) {
                $prototype = new ResultSet();
                $prototype->setArrayObjectPrototype(new Model\Lot());

                return new Model\LotTable(new TableGateway('lots', $container->get(AdapterInterface::class), null, $prototype));
            },
            Service\BidService::class => Service\BidServiceFactory::class,
        ],
    ],
];

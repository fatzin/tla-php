<?php

namespace Auction\Service;

use Auction\Model\LotTable;
use Laminas\Db\Adapter\AdapterInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

class BidServiceFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null)
    {
        return new BidService($container->get(LotTable::class), $container->get(AdapterInterface::class));
    }
}

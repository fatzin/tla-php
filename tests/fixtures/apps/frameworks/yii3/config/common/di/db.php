<?php

declare(strict_types=1);

use Yiisoft\Cache\ArrayCache;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Mysql\Connection;
use Yiisoft\Db\Mysql\Driver;

return [ConnectionInterface::class => static fn () => new Connection(new Driver('mysql:host=db;dbname=app', 'app', 'app'), new SchemaCache(new ArrayCache()))];

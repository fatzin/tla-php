<?php

declare(strict_types=1);

use App\Shop\ReportCache;
use Yiisoft\Aliases\Aliases;

return [ReportCache::class => static fn (Aliases $aliases) => new ReportCache($aliases->get('@runtime/shop-report.json'))];

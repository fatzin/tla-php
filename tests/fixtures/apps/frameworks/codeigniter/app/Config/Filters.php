<?php

namespace Config;

use App\Filters\LoggedIn;
use CodeIgniter\Config\Filters as BaseFilters;
use CodeIgniter\Filters\CSRF;
use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\Filters\ForceHTTPS;
use CodeIgniter\Filters\InvalidChars;
use CodeIgniter\Filters\PageCache;
use CodeIgniter\Filters\PerformanceMetrics;
use CodeIgniter\Filters\SecureHeaders;

class Filters extends BaseFilters
{
    public array $aliases = [
        'csrf' => CSRF::class,
        'auth' => LoggedIn::class,
        'toolbar' => DebugToolbar::class,
        'invalidchars' => InvalidChars::class,
        'secureheaders' => SecureHeaders::class,
        'forcehttps' => ForceHTTPS::class,
        'pagecache' => PageCache::class,
        'performance' => PerformanceMetrics::class,
    ];
    public array $required = ['before' => ['forcehttps', 'pagecache'], 'after' => ['pagecache', 'performance', 'toolbar']];
    public array $globals = ['before' => ['invalidchars'], 'after' => []];
}

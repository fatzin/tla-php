<?php

declare(strict_types=1);

/*
 * Builds the web site into site/dist: the front page, the playground, docs/ and bug-hunt/. The Markdown stays the only source.
 *
 *   composer install
 *   composer install --working-dir=site
 *   npm install --prefix site
 *   npm run build --prefix site
 *   php -S localhost:8123 -t site/dist
 *
 * `npm run build` runs this file and then Tailwind, which writes assets/site.css from styles.css. It ends with 1 when a link leads nowhere.
 */

namespace TlaPhp\Site;

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/lib/Highlighter.php';
require __DIR__ . '/lib/Page.php';
require __DIR__ . '/lib/Playground.php';
require __DIR__ . '/lib/Site.php';

$problems = (new Site(dirname(__DIR__), __DIR__ . '/dist'))->build();
foreach ($problems as $problem) {
    fwrite(STDERR, "{$problem}\n");
}
exit($problems === [] ? 0 : 1);

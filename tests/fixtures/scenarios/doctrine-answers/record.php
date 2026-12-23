<?php

declare(strict_types=1);

// Runs the cases with the real Doctrine, in SQLite, and writes answers.json:
//   php record.php path/to/vendor/autoload.php
// The vendor directory needs doctrine/orm, doctrine/dbal, gedmo/doctrine-extensions and symfony/cache.

$loader = require $argv[1];
$loader->addPsr4('App\\', __DIR__ . '/src');

$answers = ['!doctrine/orm' => Composer\InstalledVersions::getPrettyVersion('doctrine/orm'), '!gedmo' => Composer\InstalledVersions::getPrettyVersion('gedmo/doctrine-extensions')];
foreach (App\Cases::names() as $case) {
    $config = Doctrine\ORM\ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/src/Entity'], true);
    $config->enableNativeLazyObjects(true);
    $config->setNamingStrategy(new Doctrine\ORM\Mapping\UnderscoreNamingStrategy(CASE_LOWER));
    $config->addFilter('softdeleteable', Gedmo\SoftDeleteable\Filter\SoftDeleteableFilter::class);
    $config->addFilter('minimum', App\Listener\MinimumFilter::class);
    // As DoctrineBundle and StofDoctrineExtensionsBundle do: by priority, those of the application before those of bundles.
    $events = new Doctrine\Common\EventManager();
    $events->addEventListener('prePersist', new class(new App\Listener\First()) { public function __construct(private object $first) {} public function prePersist($event): void { ($this->first)($event); } });
    $events->addEventListener(['prePersist', 'postPersist', 'preUpdate', 'postUpdate', 'preRemove', 'postRemove', 'postLoad', 'preFlush', 'onFlush', 'postFlush', 'onClear'], new App\Listener\Everything());
    $attached = new Doctrine\ORM\Tools\AttachEntityListenersListener();
    $attached->addEntityListener(App\Entity\Tag::class, App\Listener\Attached::class, 'postPersist', 'tagged');
    $attached->addEntityListener(App\Entity\Customer::class, App\Listener\Attached::class, 'postPersist', 'postPersist');
    $events->addEventListener('loadClassMetadata', $attached);
    foreach ([new Gedmo\Timestampable\TimestampableListener(), new Gedmo\SoftDeleteable\SoftDeleteableListener()] as $listener) {
        $events->addEventSubscriber($listener);
    }
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
    $connection->executeStatement('PRAGMA foreign_keys = ON');
    $em = new Doctrine\ORM\EntityManager($connection, $config, $events);
    (new Doctrine\ORM\Tools\SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
    $em->getFilters()->enable('softdeleteable');
    App\Log::$lines = [];
    $answers[$case] = (new App\Cases($em))->run($case);
}
file_put_contents($argv[2] ?? __DIR__ . '/answers.json', json_encode($answers, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

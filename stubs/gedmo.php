<?php

declare(strict_types=1);

// The extensions of Gedmo for Doctrine that most applications use: dates and users kept by the
// flush, and soft deletion. Parts follow their code: see THIRD-PARTY.md. This file is read, never executed.

namespace Gedmo {

/** Which extensions are on, as config/packages/stof_doctrine_extensions.yaml says. */
class ModelledExtensions
{
    private const MODELLED = ['timestampable' => Timestampable\TimestampableListener::class, 'blameable' => Blameable\BlameableListener::class, 'softdeleteable' => SoftDeleteable\SoftDeleteableListener::class];
    /** @return list<object> */
    public static function listeners(): array
    {
        if (\TlaPhp\version_of('gedmo/doctrine-extensions') === null && !\TlaPhp\file_has('composer.json', '~"(gedmo/doctrine-extensions|stof/doctrine-extensions-bundle)"~')) {
            return [];
        }
        foreach (['stof_doctrine_extensions', 'gedmo_doctrine_extensions'] as $file) {
            $config = \TlaPhp\yaml("config/packages/{$file}.yaml")['stof_doctrine_extensions'] ?? null;
            if ($config !== null) {
                break;
            }
        }
        if ($config === null) {
            \TlaPhp\note('Nothing in config/packages turns on the extensions of Gedmo that this project has: timestampable, blameable and softdeleteable are taken as on.');
            return [new Timestampable\TimestampableListener(), new Blameable\BlameableListener(), new SoftDeleteable\SoftDeleteableListener()];
        }
        $listeners = [];
        foreach (reset($config['orm']) ?: [] as $name => $isOn) {
            if ($isOn && isset(self::MODELLED[$name])) {
                $listeners[] = new (self::MODELLED[$name])();
            }
        }
        return $listeners;
    }
}

/** What Timestampable and Blameable have in common: fields that get a value when the entity is created, updated, or when another field changes. */
abstract class AbstractTrackingListener
{
    private array $configurations = [];
    public function getSubscribedEvents() { return ['prePersist', 'onFlush']; }
    /** The value of a field now. */
    abstract protected function getFieldValue($meta, $field, $eventAdapter);
    abstract protected function mark(): string;

    /** @return array<string, list<string|array>> fields by when they are written */
    private function of(string $class): array
    {
        if (!isset($this->configurations[$class])) {
            $found = [];
            foreach (\TlaPhp\properties($class) as $property => $info) {
                foreach ($info['attributes'] as [$name, $arguments]) {
                    if ($name === $this->mark()) {
                        $on = $arguments['on'] ?? $arguments[1] ?? 'update';
                        $found[$on][] = $on === 'change' ? ['field' => $property, 'trackedField' => $arguments['field'] ?? $arguments[2], 'value' => $arguments['value'] ?? $arguments[3] ?? null] : $property;
                    }
                }
            }
            $this->configurations[$class] = $found;
        }
        return $this->configurations[$class];
    }
    private function write(object $object, $meta, string $field, $manager): void
    {
        $value = $this->getFieldValue($meta, $field, null);
        if (is_object($value) && $meta->hasAssociation($field) && !$manager->contains($value)) {
            $manager->persist($value);
        }
        $meta->setFieldValue($object, $field, $value);
    }
    public function prePersist($args)
    {
        $manager = $args->getObjectManager();
        $object = $args->getObject();
        $config = $this->of($object::class);
        $meta = $config === [] ? null : $manager->getClassMetadata($object::class);
        foreach ([...$config['update'] ?? [], ...$config['create'] ?? []] as $field) {
            if ($meta->getFieldValue($object, $field) === null) {
                $this->write($object, $meta, $field, $manager);
            }
        }
    }
    public function onFlush($args)
    {
        $manager = $args->getObjectManager();
        $work = $manager->getUnitOfWork();
        foreach ([...$work->getScheduledEntityInsertions(), ...$work->getScheduledEntityUpdates()] as $object) {
            $config = $this->of($object::class);
            if ($config === []) {
                continue;
            }
            $meta = $manager->getClassMetadata($object::class);
            $changes = $work->getEntityChangeSet($object);
            $isNew = $work->isScheduledForInsert($object);
            $fields = [];
            foreach ($isNew ? $config['create'] ?? [] : [] as $field) {
                if (array_key_exists($field, $changes) && $changes[$field][1] === null) {
                    $fields[] = $field;
                }
            }
            foreach ($config['update'] ?? [] as $field) {
                // A value that the application gave stays.
                if (!isset($changes[$field]) || ($isNew && $changes[$field][1] === null)) {
                    $fields[] = $field;
                }
            }
            foreach ($isNew ? [] : $config['change'] ?? [] as $options) {
                if (isset($changes[$options['field']])) {
                    continue;
                }
                foreach ((array) $options['trackedField'] as $tracked) {
                    [$first, $inner] = explode('.', $tracked, 2) + [1 => null];
                    if (isset($changes[$tracked])) {
                        [$first, $inner] = [$tracked, null];
                    }
                    if (isset($changes[$first])) {
                        $value = $changes[$first][1];
                        if ($inner !== null) {
                            $manager->initializeObject($value);
                            $value = $manager->getClassMetadata($value::class)->getFieldValue($value, $inner);
                        }
                        if ($options['value'] === null || (!is_array($options['trackedField']) && in_array($value, (array) $options['value'], true))) {
                            $fields[] = $options['field'];
                        }
                    }
                }
            }
            foreach ($fields as $field) {
                $this->write($object, $meta, $field, $manager);
            }
            if ($fields !== []) {
                $work->recomputeSingleEntityChangeSet($meta, $object);
            }
        }
    }
}
}

namespace Gedmo\Timestampable {
class TimestampableListener extends \Gedmo\AbstractTrackingListener
{
    protected function mark(): string { return 'Gedmo\\Mapping\\Annotation\\Timestampable'; }
    protected function getFieldValue($meta, $field, $eventAdapter) { return self::now($meta->getTypeOfField($field)); }
    public static function now(?string $type): mixed
    {
        return match (true) {
            $type === 'integer' => time(),
            str_ends_with((string) $type, '_immutable') => new \DateTimeImmutable('now'),
            default => new \DateTime('now'),
        };
    }
}
}

namespace Gedmo\Blameable {
/** The user is whoever is logged in; nobody in a command or a worker. */
class BlameableListener extends \Gedmo\AbstractTrackingListener
{
    private mixed $user = null;
    public function setUserValue($user) { $this->user = $user; }
    protected function mark(): string { return 'Gedmo\\Mapping\\Annotation\\Blameable'; }
    protected function getFieldValue($meta, $field, $eventAdapter)
    {
        $actor = $this->user ?? (\TlaPhp\is_used('symfony.php') ? \TlaPhp\Php\Container::get()->make(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface::class)->getToken()?->getUser() : null);
        if ($meta->hasAssociation($field) || !is_object($actor)) {
            return $actor;
        }
        return method_exists($actor, 'getUserIdentifier') ? $actor->getUserIdentifier() : (string) $actor;
    }
}
}

namespace Gedmo\SoftDeleteable {
class SoftDeleteableListener
{
    const PRE_SOFT_DELETE = 'preSoftDelete';
    const POST_SOFT_DELETE = 'postSoftDelete';
    public function getSubscribedEvents() { return ['onFlush']; }
    /** @return array{softDeleteable?: bool, fieldName?: string, timeAware?: bool, hardDelete?: bool} */
    public function getConfiguration($objectManager, $class)
    {
        foreach (\TlaPhp\attributes($class) as [$name, $arguments]) {
            if ($name === 'Gedmo\\Mapping\\Annotation\\SoftDeleteable') {
                return ['softDeleteable' => true, 'fieldName' => $arguments['fieldName'] ?? $arguments[1] ?? 'deletedAt', 'timeAware' => $arguments['timeAware'] ?? $arguments[2] ?? false, 'hardDelete' => $arguments['hardDelete'] ?? $arguments[3] ?? true];
            }
        }
        return [];
    }
    /** What was to be deleted gets a date instead, in an update of its own. */
    public function onFlush($args)
    {
        $manager = $args->getObjectManager();
        $work = $manager->getUnitOfWork();
        $events = $manager->getEventManager();
        foreach ($work->getScheduledEntityDeletions() as $object) {
            $config = $this->getConfiguration($manager, $object::class);
            if ($config === []) {
                continue;
            }
            $meta = $manager->getClassMetadata($object::class);
            $field = $config['fieldName'];
            $old = $meta->getFieldValue($object, $field);
            $now = \Gedmo\Timestampable\TimestampableListener::now($meta->getTypeOfField($field));
            if ($config['hardDelete'] && $old instanceof \DateTimeInterface && $old <= $now) {
                continue;
            }
            if ($events->hasListeners(self::PRE_SOFT_DELETE)) {
                $events->dispatchEvent(self::PRE_SOFT_DELETE, new Event\PreSoftDeleteEventArgs($object, $manager));
            }
            $meta->setFieldValue($object, $field, $now);
            $manager->persist($object);
            $work->propertyChanged($object, $field, $old, $now);
            $work->scheduleExtraUpdate($object, [$field => [$old, $now]]);
            if ($events->hasListeners(self::POST_SOFT_DELETE)) {
                $events->dispatchEvent(self::POST_SOFT_DELETE, new Event\PostSoftDeleteEventArgs($object, $manager));
            }
        }
    }
}
}
namespace Gedmo\SoftDeleteable\Event {
class PreSoftDeleteEventArgs extends \Doctrine\Persistence\Event\LifecycleEventArgs {}
class PostSoftDeleteEventArgs extends \Doctrine\Persistence\Event\LifecycleEventArgs {}
}

namespace Gedmo\SoftDeleteable\Filter {
class SoftDeleteableFilter extends \Doctrine\ORM\Query\Filter\SQLFilter
{
    protected $disabled = [];
    public function addFilterConstraint(\Doctrine\ORM\Mapping\ClassMetadata $targetEntity, $targetTableAlias): string
    {
        $config = ($this->disabled[$targetEntity->getName()] ?? false) ? [] : (new \Gedmo\SoftDeleteable\SoftDeleteableListener())->getConfiguration(null, $targetEntity->getName());
        if ($config === []) {
            return '';
        }
        $column = "{$targetTableAlias}.{$targetEntity->getColumnName($config['fieldName'])}";
        return $config['timeAware'] ? "({$column} IS NULL OR {$column} > CURRENT_TIMESTAMP)" : "{$column} IS NULL";
    }
    public function disableForEntity($class) { $this->disabled[$class] = true; }
    public function enableForEntity($class) { $this->disabled[$class] = false; }
}
}

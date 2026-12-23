<?php

namespace App;

use App\Entity\Customer;
use App\Entity\Kind;
use App\Entity\Note;
use App\Entity\Purchase;
use App\Entity\Tag;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Order;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\Tools\Pagination\Paginator;

/** Small stories about the entity manager. Each gives what the listeners heard and what is in the database. */
final class Cases
{
    public function __construct(private EntityManagerInterface $em) {}

    /** @return list<string> */
    public static function names(): array { return array_values(array_filter(get_class_methods(self::class), fn ($name) => !in_array($name, ['__construct', 'names', 'run', 'rows', 'customer', 'three', 'dql'], true))); }

    public function run(string $case): array
    {
        Log::$lines = Log::$actions = [];
        try {
            $answer = $this->$case();
        } catch (\Throwable $error) {
            $answer = [$error::class, preg_replace('/ID \d+|0x\w+|@\d+/', '', $error->getMessage())];
        }
        return ['answer' => $answer, 'log' => Log::$lines, 'rows' => $this->rows()];
    }
    private function rows(): array
    {
        $rows = [];
        foreach (['customer' => 'id, name, kind, balance, friend_id, version', 'purchase' => 'id, name, customer_id, price', 'tag' => 'id, name', 'note' => 'id, name', 'customer_tag' => 'customer_id, tag_id'] as $table => $columns) {
            $rows[$table] = array_map(fn ($row) => implode('|', $row), $this->em->getConnection()->fetchAllNumeric("SELECT {$columns} FROM {$table} ORDER BY {$columns}"));
        }
        $rows['deleted'] = $this->em->getConnection()->fetchFirstColumn('SELECT name FROM purchase WHERE deleted_at IS NOT NULL ORDER BY name');
        $rows['updated'] = $this->em->getConnection()->fetchFirstColumn('SELECT name FROM customer WHERE updated_at IS NOT NULL ORDER BY name');
        $rows['gold'] = $this->em->getConnection()->fetchFirstColumn('SELECT name FROM customer WHERE gold_at IS NOT NULL ORDER BY name');
        return $rows;
    }
    /** One that is stored, with two purchases and a tag, in a manager that knows nothing. */
    private function customer(): int
    {
        $customer = new Customer('ana');
        $customer->balance = 10;
        $customer->buy('book', 5);
        $customer->buy('pen', 1);
        $customer->tags->add($tag = new Tag('old'));
        $this->em->persist($tag);
        $this->em->persist($customer);
        $this->em->flush();
        $this->em->clear();
        Log::$lines = [];
        return $customer->id;
    }

    private function insertsWithCascade(): mixed
    {
        $customer = new Customer('ana');
        $customer->buy('book', 5);
        $tag = new Tag('new');
        $customer->tags->add($tag);
        $this->em->persist($customer);
        $this->em->persist($tag);
        $before = $customer->id;
        $this->em->flush();
        return [$before, $customer->id, $customer->version, $customer->purchases::class === ArrayCollection::class, $this->em->contains($customer->purchases[0])];
    }
    private function updates(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        $customer->balance = 20;
        $customer->kind = Kind::Gold;
        $customer->since = new \DateTimeImmutable('2030-01-01');
        $this->em->flush();
        $this->em->flush();
        return $customer->version;
    }
    private function aListenerChangesTheNewValue(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        $customer->balance = -5;
        $this->em->flush();
        // The entity keeps what the application gave it; the row has the other.
        return $customer->balance;
    }
    private function aListenerChangesTheEntityBeforeTheUpdate(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        Log::$actions['entity preUpdate'] = function ($event): void { $event->getObject()->name .= '!'; };
        $customer->balance = 11;
        $this->em->flush();
        return $customer->name;
    }
    private function aListenerChangesTheEntityAfterTheUpdate(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        Log::$actions['postUpdate'] = function ($event): void { if ($event->getObject()->balance < 13) { $event->getObject()->balance++; } };
        $customer->balance = 11;
        $this->em->flush();
        $first = $this->em->getConnection()->fetchOne('SELECT balance FROM customer');
        $this->em->flush();
        return [(int) $first, $customer->balance];
    }
    private function flushesInsideOfPostPersist(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        Log::$actions['postPersist'] = function ($event): void {
            if ($event->getObject() instanceof Purchase) {
                $event->getObjectManager()->persist(new Note('about ' . $event->getObject()->name));
                $event->getObjectManager()->flush();
            }
        };
        $customer->balance = 3;
        $customer->buy('lamp', 7);
        $this->em->flush();
        return $customer->version;
    }
    private function flushesInsideOfPostUpdate(): mixed
    {
        $one = $this->em->find(Customer::class, $this->customer());
        $this->em->persist($two = new Customer('bia'));
        $this->em->flush();
        Log::$lines = [];
        $done = false;
        Log::$actions['postUpdate'] = function ($event) use (&$done): void {
            if (!$done) {
                $done = true;
                $event->getObjectManager()->persist(new Note('nested'));
                $event->getObjectManager()->flush();
            }
        };
        $one->balance = 1;
        $two->balance = 2;
        $this->em->flush();
        return [$one->version, $two->version];
    }
    private function onFlushAddsAndRecomputes(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        Log::$actions['onFlush'] = function ($event): void {
            $manager = $event->getObjectManager();
            $work = $manager->getUnitOfWork();
            foreach ($work->getScheduledEntityUpdates() as $entity) {
                if ($entity instanceof Customer) {
                    $entity->name = 'changed';
                    $work->recomputeSingleEntityChangeSet($manager->getClassMetadata(Customer::class), $entity);
                    $manager->persist($note = new Note('was ' . $work->getOriginalEntityData($entity)['name']));
                    $work->computeChangeSet($manager->getClassMetadata(Note::class), $note);
                    Log::add('set', $work->getEntityChangeSet($entity));
                }
            }
        };
        $customer->balance = 1;
        $this->em->flush();
        return null;
    }
    private function onFlushForgetsToRecompute(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        Log::$actions['onFlush'] = function ($event): void {
            foreach ($event->getObjectManager()->getUnitOfWork()->getScheduledEntityUpdates() as $entity) {
                $entity->since = new \DateTimeImmutable('2030-01-01');
            }
        };
        $customer->tags->add($tag = new Tag('more'));
        $this->em->persist($tag);
        $this->em->flush();
        $stored = $this->em->getConnection()->fetchOne('SELECT since FROM customer');
        return [$stored === null, $customer->version];
    }
    private function removesWithOrphansAndSoftDeletion(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        $purchase = $customer->purchases[0];
        $customer->purchases->removeElement($purchase);
        $this->em->flush();
        $in = $this->em->contains($purchase);
        $this->em->clear();
        $customer = $this->em->find(Customer::class, $customer->id);
        return [$in, $purchase->deletedAt !== null, count($customer->purchases), $this->em->find(Purchase::class, $purchase->id) === null, count($this->em->getRepository(Purchase::class)->findAll())];
    }
    private function removesForReal(): mixed
    {
        $this->customer();
        $tag = $this->em->getRepository(Tag::class)->findOneBy(['name' => 'old']);
        $customer = $this->em->getRepository(Customer::class)->findOneBy(['name' => 'ana']);
        $customer->tags->clear();
        $this->em->remove($tag);
        $this->em->flush();
        return [$tag->id, $this->em->contains($tag), count($customer->tags)];
    }
    private function removesWhatIsStillInACollection(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        $this->em->remove($customer->tags[0]);
        $this->em->flush();
        return count($customer->tags);
    }
    private function persistsWhatWasRemoved(): mixed
    {
        $this->customer();
        $tag = $this->em->getRepository(Tag::class)->findAll()[0];
        $this->em->remove($tag);
        $in = $this->em->contains($tag);
        $this->em->persist($tag);
        $this->em->flush();
        return [$in, $this->em->contains($tag)];
    }
    private function removesANewOne(): mixed
    {
        $tag = new Tag('never');
        $this->em->persist($tag);
        $this->em->remove($tag);
        $this->em->flush();
        return $this->em->contains($tag);
    }
    private function deletesInOrder(): mixed
    {
        $this->em->persist($first = new Customer('first'));
        $second = new Customer('second');
        $second->friend = $first;
        $this->em->persist($second);
        $this->em->flush();
        Log::$lines = [];
        $this->em->remove($first);
        $this->em->remove($second);
        $this->em->flush();
        return [$first->id, $second->id];
    }
    private function insertsACycle(): mixed
    {
        $one = new Customer('one');
        $two = new Customer('two');
        $one->friend = $two;
        $two->friend = $one;
        $this->em->persist($one);
        $this->em->persist($two);
        $this->em->flush();
        return [$one->id, $two->id];
    }
    private function insertsInTheOrderOfTheKeys(): mixed
    {
        $two = new Customer('two');
        $two->friend = new Customer('one');
        $this->em->persist($two);
        $this->em->persist($two->friend);
        $this->em->flush();
        return [$two->id, $two->friend->id];
    }
    private function replacesACollection(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        $this->em->persist($tag = new Tag('other'));
        $customer->tags = new ArrayCollection([$tag, $this->em->getRepository(Tag::class)->findOneBy(['name' => 'old'])]);
        $this->em->flush();
        return [count($customer->tags), $customer->version];
    }
    private function changesACollection(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        $this->em->persist($tag = new Tag('other'));
        $customer->tags->removeElement($customer->tags[0]);
        $customer->tags->add($tag);
        $this->em->flush();
        return $customer->version;
    }
    private function datesAreObjects(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        $customer->since = new \DateTimeImmutable('2030-01-01');
        $customer->until = new \DateTime('2030-01-01');
        $this->em->flush();
        $versions = [$customer->version];
        $customer->until->modify('+1 day');
        $this->em->flush();
        $versions[] = $customer->version;
        $customer->since = new \DateTimeImmutable('2030-01-01');
        $this->em->flush();
        $versions[] = $customer->version;
        $customer->since = $customer->since->modify('+1 day');
        $this->em->flush();
        return [...$versions, $customer->version];
    }
    private function aNewOneWithoutCascade(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        $customer->friend = new Customer('stranger');
        $this->em->flush();
        return null;
    }
    private function aNewOneInACollectionWithoutCascade(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        $customer->tags->add(new Tag('stranger'));
        $this->em->flush();
        return null;
    }
    private function readsWithAQuery(): mixed
    {
        $this->customer();
        $customers = $this->em->createQuery('SELECT c, p FROM ' . Customer::class . ' c JOIN c.purchases p ORDER BY p.id')->getResult();
        return [count($customers), count($customers[0]->purchases)];
    }
    private function readsLazily(): mixed
    {
        $this->customer();
        $purchase = $this->em->getRepository(Purchase::class)->findOneBy(['name' => 'pen']);
        $before = count(Log::$lines);
        $name = $purchase->customer->name;
        $this->em->refresh($purchase);
        return [$before, $name];
    }
    private function filters(): mixed
    {
        $id = $this->customer();
        $filters = $this->em->getFilters();
        $states = [$filters->isEnabled('minimum'), $filters->isEnabled('softdeleteable')];
        $filters->enable('minimum')->setParameter('price', 3);
        $names = fn (array $purchases) => array_map(fn ($purchase) => $purchase->name, $purchases);
        $found = [$names($this->em->getRepository(Purchase::class)->findAll()), $names($this->em->createQuery('SELECT p FROM ' . Purchase::class . ' p')->getResult()), $names($this->em->find(Customer::class, $id)->purchases->toArray()), $this->em->getRepository(Purchase::class)->count([])];
        $joined = $this->em->createQuery('SELECT c.name, p.name AS bought FROM ' . Customer::class . ' c LEFT JOIN c.purchases p')->getResult();
        $changed = $this->em->createQuery('UPDATE ' . Purchase::class . ' p SET p.price = p.price + 1')->execute();
        $filters->disable('minimum');
        return [$states, $found, $joined, $changed, count($this->em->getRepository(Purchase::class)->findAll())];
    }
    private function asksTheUnitOfWork(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        $work = $this->em->getUnitOfWork();
        $customer->balance = 99;
        $before = $work->getEntityChangeSet($customer);
        $work->computeChangeSets();
        $states = [$work->getEntityState($customer), $work->getEntityState(new Tag('x')), $work->isScheduledForUpdate($customer), $work->isInIdentityMap($customer), $work->getOriginalEntityData($customer)['balance'], $work->getEntityIdentifier($customer) === ['id' => $customer->id]];
        Log::add('set', $work->getEntityChangeSet($customer));
        $this->em->flush();
        return [$before, $states, $work->isScheduledForUpdate($customer), $work->getEntityChangeSet($customer)];
    }
    private function metadata(): mixed
    {
        $class = $this->em->getClassMetadata(Customer::class);
        $purchase = $this->em->getClassMetadata(Purchase::class);
        $names = [$class->getFieldNames(), $class->getAssociationNames()];
        array_walk($names, function (&$list): void { sort($list); });
        return [
            $class->getName() === $class->name, $class->getTableName(), $names, $class->getSingleIdentifierFieldName(), $class->getTypeOfField('since'), $class->getTypeOfField('kind'), $class->getColumnName('updatedAt'),
            $class->hasField('tags'), $class->hasAssociation('tags'), $class->isCollectionValuedAssociation('tags'), $class->isCollectionValuedAssociation('friend'), $class->getAssociationTargetClass('purchases') === Purchase::class,
            $purchase->isAssociationWithSingleJoinColumn('customer'), $purchase->getReflectionClass()->getShortName(), $class->getFieldValue(new Customer('zed'), 'name'), $class->getFieldValue(new Customer('zed'), 'kind'),
        ];
    }
    private function nothingToWrite(): mixed
    {
        $this->em->flush();
        return null;
    }
    private function postFlushWritesMore(): mixed
    {
        Log::$actions['postFlush'] = function ($event): void {
            Log::$actions = [];
            $event->getObjectManager()->persist(new Note('late'));
            $event->getObjectManager()->flush();
        };
        $this->em->persist(new Tag('one'));
        $this->em->flush();
        return null;
    }
    private function prePersistSeesNoKey(): mixed
    {
        Log::$actions['prePersist'] = function ($event): void {
            if ($event->getObject() instanceof Tag) {
                $event->getObjectManager()->persist(new Note('for ' . $event->getObject()->name));
            }
        };
        $this->em->persist(new Tag('one'));
        $this->em->flush();
        return null;
    }
    private function closesAfterAnError(): mixed
    {
        Log::$actions['postPersist'] = function (): void { throw new \DomainException('no'); };
        $this->em->persist(new Tag('one'));
        try {
            $this->em->flush();
        } catch (\DomainException) {
        }
        return [$this->em->isOpen(), $this->em->getConnection()->isTransactionActive()];
    }
    private function goldChangesTheDate(): mixed
    {
        $customer = $this->em->find(Customer::class, $this->customer());
        $before = $customer->goldAt;
        $customer->kind = Kind::Gold;
        $this->em->flush();
        return [$before, $customer->goldAt !== null];
    }
    /** Three customers: ana with two purchases and a tag, bia with one of 9 and ana as a friend, and eva with nothing. */
    private function three(): array
    {
        $ana = $this->em->getReference(Customer::class, $this->customer());
        $bia = new Customer('bia');
        $bia->kind = Kind::Gold;
        $bia->friend = $ana;
        $bia->buy('car', 9);
        $eva = new Customer('eva');
        $this->em->persist($bia);
        $this->em->persist($eva);
        $this->em->flush();
        $this->em->clear();
        Log::$lines = [];
        return [$ana->id, $bia->id, $eva->id];
    }
    private function dql(string $dql, array $parameters = []): array { return $this->em->createQuery(strtr($dql, ['Customer' => Customer::class, 'Purchase' => Purchase::class, 'Tag' => Tag::class]))->setParameters($parameters === [] ? new ArrayCollection() : new ArrayCollection(array_map(fn ($name) => new Parameter($name, $parameters[$name]), array_keys($parameters))))->getArrayResult(); }
    private function queriesInsideOfQueries(): mixed
    {
        [$ana] = $this->three();
        $tag = $this->em->getRepository(Tag::class)->findOneBy(['name' => 'old']);
        return [
            $this->dql('SELECT c.name FROM Customer c WHERE EXISTS (SELECT p.id FROM Purchase p WHERE p.customer = c AND p.price > :price) ORDER BY c.name', ['price' => 5]),
            $this->dql('SELECT c.name FROM Customer c WHERE c.id NOT IN (SELECT IDENTITY(p.customer) FROM Purchase p) ORDER BY c.name'),
            $this->dql('SELECT c.name, (SELECT MAX(p.price) FROM Purchase p WHERE p.customer = c.id) AS total FROM Customer c ORDER BY c.name'),
            $this->dql('SELECT c.name, IDENTITY(c.friend) AS friend FROM Customer c WHERE c.friend = :ana', ['ana' => $ana]),
            $this->dql('SELECT c.name FROM Customer c WHERE :tag MEMBER OF c.tags', ['tag' => $tag]),
            $this->dql('SELECT c.name FROM Customer c WHERE :tag NOT MEMBER OF c.tags ORDER BY c.name', ['tag' => $tag]),
            $this->dql('SELECT c.name, SIZE(c.purchases) AS many FROM Customer c WHERE SIZE(c.purchases) > 0 ORDER BY c.name'),
            $this->dql('SELECT c.name FROM Customer c WHERE c.tags IS EMPTY ORDER BY c.name'),
            $this->dql('SELECT c.name FROM Customer c WHERE c.friend IS NOT NULL OR c.kind = :kind ORDER BY c.name', ['kind' => Kind::Gold]),
            $this->dql('SELECT c.name, p.name AS bought FROM Customer c, Purchase p WHERE p.customer = c ORDER BY p.name'),
            $this->dql('SELECT c.name, p.name AS bought FROM Customer c LEFT JOIN Purchase p WITH p.customer = c AND p.price > 1 ORDER BY c.name'),
            $this->dql("SELECT c.name FROM Customer c WHERE c.name IN (:names) ORDER BY c.name", ['names' => ['ana', 'eva']]),
            $this->dql('SELECT c.kind, COUNT(c) AS many FROM Customer c GROUP BY c.kind HAVING COUNT(c) > 1'),
            $this->dql('SELECT COUNT(DISTINCT p.customer) AS many, MAX(p.price) AS most FROM Purchase p'),
            $this->dql("SELECT CASE WHEN c.balance > 5 THEN 'rich' ELSE 'poor' END AS how, COALESCE(IDENTITY(c.friend), 0) AS friend FROM Customer c ORDER BY c.name"),
        ];
    }
    private function arraysOfResults(): mixed
    {
        $this->three();
        $clean = function (array $rows) use (&$clean): array {
            foreach ($rows as $key => $value) {
                $rows[$key] = is_array($value) ? $clean($value) : Log::show($value);
            }
            is_string(array_key_first($rows)) && ksort($rows);
            return $rows;
        };
        return $clean([
            $this->dql('SELECT p FROM Purchase p ORDER BY p.id'),
            $this->dql('SELECT c, p FROM Customer c LEFT JOIN c.purchases p ORDER BY c.id, p.id'),
            $this->dql('SELECT p, c FROM Purchase p JOIN p.customer c ORDER BY p.id'),
            $this->dql('SELECT p, c.name AS who FROM Purchase p JOIN p.customer c WHERE p.price > 4 ORDER BY p.id'),
            $this->dql('SELECT c.id, c.kind, c.since FROM Customer c ORDER BY c.id'),
            $this->em->createQuery('SELECT p, c.balance FROM ' . Purchase::class . ' p JOIN p.customer c ORDER BY p.id')->getScalarResult(),
        ]);
    }
    private function objectsOfResults(): mixed
    {
        $this->three();
        $shown = fn (array $all) => array_map(fn ($one) => is_array($one) ? array_map(Log::show(...), $one) : Log::show($one), $all);
        $query = fn (string $dql) => $this->em->createQuery(strtr($dql, ['Customer' => Customer::class, 'Purchase' => Purchase::class, 'Tag' => Tag::class]));
        return [
            $shown($query('SELECT NEW Tag(c.name) FROM Customer c ORDER BY c.name')->getResult()),
            $shown($query('SELECT c, MIN(p.price) AS total FROM Customer c LEFT JOIN c.purchases p GROUP BY c ORDER BY c.name')->getResult()),
            $shown($query('SELECT c FROM Customer c INDEX BY c.name ORDER BY c.name')->getResult()),
            $shown($query('SELECT c.name, c.balance FROM Customer c INDEX BY c.id ORDER BY c.name')->getResult()),
            $query('SELECT c.name FROM Customer c ORDER BY c.name DESC')->getSingleColumnResult(),
            $query('SELECT COUNT(c.id) FROM Customer c')->getSingleScalarResult(),
            $query("SELECT c.id FROM Customer c WHERE c.name = 'nobody'")->getOneOrNullResult(),
            $query("SELECT c.name FROM Customer c WHERE c.name = 'ana'")->getOneOrNullResult(),
            $shown($query('SELECT DISTINCT c FROM Customer c JOIN c.purchases p')->getResult()),
            $shown($query('SELECT p FROM Purchase p ORDER BY p.price DESC')->setMaxResults(1)->setFirstResult(1)->getResult()),
        ];
    }
    private function buildsQueries(): mixed
    {
        [$ana] = $this->three();
        $names = fn ($builder) => array_map(fn ($one) => $one->name, $builder->getQuery()->getResult());
        $purchases = $this->em->getRepository(Purchase::class);
        $builder = $purchases->createQueryBuilder('p');
        $cheap = $purchases->createQueryBuilder('q')->select('q.id')->where('q.price < 5');
        $either = $builder->expr()->orX('p.price = 9', $builder->expr()->eq('p.name', ':name'));
        $either->add('p.price = 77');
        return [
            $names((clone $builder)->andWhere($either)->setParameter('name', 'pen')->orderBy('p.name', 'DESC')),
            $names((clone $builder)->andWhere($builder->expr()->in('p.id', $cheap->getDQL()))),
            $names((clone $builder)->andWhere('p.customer = :customer')->setParameter('customer', $this->em->getReference(Customer::class, $ana))->andWhere('p.price = 5 OR p.price = 9')),
            $names((clone $builder)->join('p.customer', 'c', 'WITH', 'c.name = :who')->setParameter('who', 'bia')),
            $names((clone $builder)->andWhere('p.price > 1')->andWhere($builder->expr()->andX())->orderBy('p.id')),
            (clone $builder)->select('COUNT(p.id)')->andWhere('p.name LIKE :like')->setParameter('like', '%a%')->getQuery()->getSingleScalarResult(),
            $builder->getRootAliases(), $builder->getAllAliases(), count($builder->getParameters()),
            (clone $builder)->update()->set('p.price', 'p.price + :more')->where('p.name = :name')->setParameter('more', 2)->setParameter('name', 'pen')->getQuery()->execute(),
            (clone $builder)->delete()->where('p.price > 8')->getQuery()->execute(),
        ];
    }
    private function criteria(): mixed
    {
        $this->three();
        $names = function (iterable $all): array { $names = []; foreach ($all as $one) { $names[] = $one->name; } return $names; };
        $expr = Criteria::expr();
        $repository = $this->em->getRepository(Purchase::class);
        $customer = $this->em->getRepository(Customer::class)->findOneBy(['name' => 'ana']);
        $criteria = Criteria::create()->where($expr->gte('price', 5))->orWhere($expr->eq('name', 'pen'))->orderBy(['price' => Order::Descending]);
        $customer->purchases->toArray();
        return [
            $names($repository->matching($criteria)),
            $names($repository->matching(Criteria::create()->where($expr->in('price', [1, 9]))->andWhere($expr->neq('name', 'car')))),
            $names($repository->matching(Criteria::create()->where($expr->isNull('deletedAt'))->orderBy(['name' => Order::Ascending])->setFirstResult(1)->setMaxResults(1))),
            $names($customer->purchases->matching($criteria)),
            $names($customer->purchases->matching(Criteria::create()->where($expr->contains('name', 'oo')))),
        ];
    }
    private function pages(): mixed
    {
        $this->three();
        $pages = new Paginator($this->em->createQuery('SELECT c, p FROM ' . Customer::class . ' c LEFT JOIN c.purchases p ORDER BY c.name')->setFirstResult(0)->setMaxResults(2));
        $names = [];
        foreach ($pages as $customer) {
            $names[] = $customer->name . ' ' . count($customer->purchases);
        }
        return [count($pages), $names];
    }
    private function findsByWhatAnotherEntityIs(): mixed
    {
        [$ana] = $this->three();
        $customer = $this->em->find(Customer::class, $ana);
        $purchases = $this->em->getRepository(Purchase::class);
        return [
            array_map(fn ($one) => $one->name, $purchases->findBy(['customer' => $customer], ['name' => 'DESC'])),
            $purchases->findOneBy(['customer' => $customer, 'price' => [1, 9]])->name,
            $purchases->count(['customer' => $customer]),
            $this->em->getRepository(Customer::class)->findOneBy(['friend' => $customer])->name,
            array_map(fn ($one) => $one->name, $this->em->getRepository(Customer::class)->createQueryBuilder('c')->orderBy('c.name', \SortDirection::Descending)->getQuery()->getResult()),
        ];
    }
}

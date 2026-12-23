# Symfony and Doctrine

This page is about calling a class of the application, with stand-ins for Symfony and Doctrine. To send requests to the whole application, with its real `vendor/`, API Platform included, see [Checking a route](../routes.md).

The model follows Symfony 8.2, Doctrine ORM 3.8 and DBAL 4. Older versions work as far as their methods are the same. Tables come from the mapping of the entities in `src/`, services from `config/services.yaml` and their attributes,
the queue from `config/packages/messenger.yaml`, and the values of `%env(...)%` from `.env`. Nothing of it has to be installed.

## A controller, a user, and a message

<!-- tla: exit 12 -->
```php
<?php

namespace App;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Core\User\UserInterface;
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Rows;

#[ORM\Entity]
class Customer implements UserInterface
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(unique: true)]
    public string $email = '';

    #[ORM\Column]
    public int $points = 0;

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function eraseCredentials(): void
    {
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }
}

#[ORM\Entity]
class Reward
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    public ?Customer $customer = null;
}

final class RewardController extends AbstractController
{
    public function claim(EntityManagerInterface $em): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_USER');
        $customer = $this->getUser();
        if ($customer->points < 100) {
            return $this->json(['error' => 'Not enough points'], 422);
        }
        $customer->points -= 100;
        $reward = new Reward();
        $reward->customer = $customer;
        $em->persist($reward);
        $em->flush();

        return $this->json(['id' => $reward->id], 201);
    }
}

#[Scenario]
final class RewardScenario
{
    private int|string $customer;

    public function setUp(): void
    {
        $this->customer = Rows::add(Customer::class, ['points' => 100]);
    }

    #[Process(times: 2)]
    public function claim(RewardController $controller, Security $security, EntityManagerInterface $em): void
    {
        $security->login($em->find(Customer::class, $this->customer));
        $controller->claim($em);
    }

    #[Invariant]
    public function getsOneReward(EntityManagerInterface $em): bool
    {
        return $em->getRepository(Reward::class)->count([]) <= 1;
    }
}
```

The points end at 0, and not at -100: both requests write the number that they computed. Look at what was given away, and not only at the balance.

`getUser()` was loaded before, so the fix locks it and reads it again:

<!-- tla: exit 0; replaces RewardController::claim -->
```php
public function claim(EntityManagerInterface $em): JsonResponse
{
    $this->denyAccessUnlessGranted('ROLE_USER');
    $customer = $this->getUser();

    return $em->wrapInTransaction(function () use ($em, $customer): JsonResponse {
        $em->refresh($customer, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
        if ($customer->points < 100) {
            return $this->json(['error' => 'Not enough points'], 422);
        }
        $customer->points -= 100;
        $reward = new Reward();
        $reward->customer = $customer;
        $em->persist($reward);
        $em->flush();

        return $this->json(['id' => $reward->id], 201);
    });
}
```

## What is modelled

- **Doctrine ORM**: the unit of work with its order of statements and its change sets, relations, cascades, inheritance, embeddables, lazy loading, DQL and the query builder, criteria,
  `Paginator`, filters, `#[ORM\Version]`, `LockMode`, custom types, listeners and subscribers (`prePersist`, `onFlush`, `postUpdate` ...), and Gedmo's Timestampable, SoftDeleteable and Blameable;
- **DBAL**: `executeStatement()`, `fetchAssociative()`, transactions and savepoints, the query builder;
- **Messenger**: transports, retries, `DispatchAfterCurrentBusStamp`, `doctrine_transaction`, failed messages;
- **the container**: autowiring, `bind`, aliases, decorators, `#[Autowire]`, `#[Target]`, `#[Required]`, tagged services, `%env(int:default:...)%`;
- **security**: `Security`, voters, the hierarchy of roles, `denyAccessUnlessGranted()`;
- **commands**: arguments and options, `SymfonyStyle` (it prints nothing, and questions get their default);
- `LockFactory`, `CacheInterface` and `CacheItemPoolInterface`, the event dispatcher, `ClockInterface`, `MockHttpClient`, `Uid`, `Request` and responses;
- **uploads**: `new UploadedFile('/tmp/x', 'photo.jpg', 'image/jpeg', null, true)` in `Request::create('/', 'POST', files: ['photo' => ...])`. A file is a name only, without content, and `move()` is a step.

The rate limiter runs its own code from `vendor/`, so that package has to be installed.

## Good to know

- **`$em->flush()` in two requests**: Doctrine writes the values it has, and the last one wins. It sees no conflict without `#[ORM\Version]` or a lock.
- **Lock as you load**: `$em->find(X::class, $id, LockMode::PESSIMISTIC_WRITE)`. `$em->lock($entity, ...)` locks the row, and leaves the old values in the entity.
- **After an exception in `flush()`** the entity manager is closed. A handler of Messenger gets a new one, a loop in a command does not.
- **Processors of API Platform** are classes with a method: call `process($data, new Post())` from the scenario. The entity that API Platform would load comes from `$em->find()`.
- **The validator** reads no constraints here, and finds nothing wrong, with a note. Give valid data. `#[UniqueEntity]` would not stop a race in any case.
- **An entity in a message** is a copy, as `serialize()` makes one: the handler has to load it again. Send its number instead.
- **A listener of Doctrine** cannot be the target of `tla new`: check the method that saves the entity, and the listener runs too.

## A bus that does nothing

Messages without a transport are handled at once, by the real handlers, and those with one by a worker. When they are not what you want to check:

```php
final class NoBus implements MessageBusInterface
{
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        return new Envelope($message, $stamps);
    }
}

#[Scenario]
#[Bind(MessageBusInterface::class, NoBus::class)]
```

To leave out a single handler, bind the service that it calls.

## An event of Stripe

`PaymentIntent::constructFrom(['id' => 'pi_1', 'metadata' => ['orderId' => $this->order]])` makes the object as the SDK would. Call the method behind the webhook with it, twice for an event that is
delivered twice, and with another event of the same order for two that arrive in the wrong order: Stripe promises neither.

## HTTP clients

```php
#[Bind(HttpClientInterface::class, new MockHttpClient([new MockResponse('{"id": "ch_1"}')]))]
```

or, to try answers and record what was sent, a class of your own that implements `HttpClientInterface`.

These are for a scenario of services. For requests, `$app->http(...)` in `boot()` says what another server answers.

## What is refused

Service factories and `calls:` in `services.yaml`, expressions (`@=`), the serializer, forms, Twig templates that decide something, SDKs such as those of AWS or Firebase:
bind a fake that extends your class around them.

Examples: [tests/fixtures/scenarios/symfony](../../tests/fixtures/scenarios/symfony) and [symfony-messenger](../../tests/fixtures/scenarios/symfony-messenger).

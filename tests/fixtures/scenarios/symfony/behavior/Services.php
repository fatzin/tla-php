<?php

namespace Behavior;

use App\EventListener\Moved;
use App\EventListener\Sorted;
use App\EventListener\Stopped;
use Symfony\Component\Cache\Exception\InvalidArgumentException as CacheException;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Lock\Exception\InvalidArgumentException as LockException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** Locks (with a store that expires them: Redis), the cache contracts, the dispatcher and HttpFoundation, as the real classes answer. */
#[Scenario]
class Services
{
    private function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    private function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }

    #[Process]
    public function run(LockFactory $locks, CacheInterface $cache, EventDispatcherInterface $events): void
    {
        // A lock that holds the name keeps it when it asks again, and says no to the others
        $a = $locks->createLock('k', 10);
        $b = $locks->createLock('k', 10);
        $this->same([true, true, false], [$a->acquire(), $a->acquire(), $b->acquire()], 'acquire');
        $this->same([true, false], [$a->isAcquired(), $b->isAcquired()], 'isAcquired');
        $a->release();
        $a->release();
        $locks->createLock('k', 10)->release();
        $this->same([false, true, true], [$a->isAcquired(), $b->acquire(), $b->isAcquired()], 'after the release');
        $b->release();
        $this->throws(LockConflictedException::class, fn () => $locks->createLock('never', 10)->refresh(), 'refresh() of a lock that is not held');
        $error = $this->throws(LockException::class, fn () => $locks->createLock('r', null)->refresh(), 'refresh() without a ttl');
        $this->same('You have to define an expiration duration.', $error->getMessage(), 'its message');
        $held = $locks->createLock('r', 10);
        $held->acquire();
        $held->refresh();
        $held->refresh(5);
        $held->release();
        $this->throws(LockConflictedException::class, fn () => $held->refresh(), 'refresh() after release()');
        $cache->get('report', fn () => 'cached');
        $same = $locks->createLock('report', 10);
        $same->acquire();
        $this->same('cached', $cache->get('report', fn () => 'again'), 'a lock and a cache item share nothing');
        $same->release();
        $first = $locks->createLock('e', 1);
        $second = $locks->createLock('e', 1);
        $first->acquire();
        $this->same(false, $second->acquire(), 'held');
        Model::passTime(2);
        $this->same([false, true, true], [$first->isAcquired(), $second->acquire(), $second->isAcquired()], 'a lock runs out after its ttl');
        $this->throws(LockConflictedException::class, fn () => $first->refresh(), 'and cannot be refreshed');
        $second->release();
        $waiting = $locks->createLock('w', 1, false);
        $waiter = $locks->createLock('w', 5, false);
        $waiting->acquire();
        $this->same([true, false, true], [$waiter->acquire(true), $waiting->isAcquired(), $waiter->isAcquired()], 'a blocking acquire waits for the end of the ttl');
        $waiter->release();

        // Keys of the cache, what is kept, and for how long
        foreach (['a:b', 'a/b', 'a@b', 'a{b}', 'a(b)', 'a\\b', ''] as $key) {
            $this->throws(CacheException::class, fn () => $cache->get($key, fn () => 1), "the key '{$key}'");
        }
        $this->same(1, $cache->get('a.b-c_1', fn () => 1), 'letters, digits, dots, dashes and underscores');
        $error = $this->throws(CacheException::class, fn () => $cache->hasItem('x:y'), 'hasItem() checks too');
        $this->same('Cache key "x:y" contains reserved characters "{}()/\@:".', $error->getMessage(), 'the message');
        $expires = [
            'after 0' => [fn (ItemInterface $item) => $item->expiresAfter(0), 2], 'after -5' => [fn (ItemInterface $item) => $item->expiresAfter(-5), 2], 'null' => [fn (ItemInterface $item) => $item->expiresAfter(null), 1],
            'interval' => [fn (ItemInterface $item) => $item->expiresAfter(new \DateInterval('PT1H')), 1], 'in the past' => [fn (ItemInterface $item) => $item->expiresAt(new \DateTimeImmutable('2020-01-01')), 2],
            'in the future' => [fn (ItemInterface $item) => $item->expiresAt(new \DateTimeImmutable('2030-01-01')), 1],
        ];
        foreach ($expires as $name => [$set, $calls]) {
            $computed = 0;
            $compute = function (ItemInterface $item) use (&$computed, $set) { $set($item); return ++$computed; };
            $cache->get("expires-{$name}", $compute);
            $cache->get("expires-{$name}", $compute);
            $this->same($calls, $computed, "expiry {$name}: computed");
        }
        $this->throws(CacheException::class, fn () => $cache->get('bad-expiry', function (ItemInterface $item) { $item->expiresAfter('a minute'); return 1; }), 'an expiry that is not one');
        foreach (['null' => null, 'false' => false, 'zero' => 0, 'empty' => '', 'array' => []] as $name => $value) {
            $computed = 0;
            $compute = function () use (&$computed, $value) { ++$computed; return $value; };
            $cache->get("kept-{$name}", $compute);
            $this->same([1, $value], [$computed, $cache->get("kept-{$name}", $compute)], "{$name} is a value");
        }
        $computed = 0;
        $compute = function () use (&$computed) { if (++$computed === 1) { throw new \DomainException('first'); } return 'ok'; };
        $this->throws(\DomainException::class, fn () => $cache->get('throws', $compute), 'the callback throws');
        $this->same(['ok', 2], [$cache->get('throws', $compute), $computed], 'nothing was kept');
        $cache->get('deleted', fn () => 'a');
        $this->same([true, true, 'b'], [$cache->delete('deleted'), $cache->delete('deleted'), $cache->get('deleted', fn () => 'b')], 'delete');
        $seen = [];
        $compute = function (ItemInterface $item) use (&$seen) { $seen[] = [$item->isHit(), $item->getKey()]; return count($seen); };
        $this->same([1, 1, 2, 2], [$cache->get('beta', $compute), $cache->get('beta', $compute, 0.0), $cache->get('beta', $compute, INF), $cache->get('beta', $compute)], 'beta');
        $this->same([[false, 'beta'], [true, 'beta']], $seen, 'a forced computation sees the old item');
        $this->throws(CacheException::class, fn () => $cache->get('beta', $compute, -1.0), 'a negative beta');
        $one = $cache->get('object', fn () => new \ArrayObject([1]));
        $two = $cache->get('object', fn () => new \ArrayObject([2]));
        $this->same([false, true], [$one === $two, $one == $two], 'what is kept is a copy, of the first value');
        $item = $cache->getItem('pool');
        $this->same([false, true], [$item->isHit(), $cache->save($item->set(5)->expiresAfter(100))], 'getItem() and save()');
        $hit = $cache->getItem('pool');
        $this->same([true, 5, true, true, false, null], [$hit->isHit(), $hit->get(), $cache->hasItem('pool'), $cache->deleteItem('pool'), $cache->hasItem('pool'), $cache->getItem('pool')->get()], 'the item');
        $computed = 0;
        $compute = function (ItemInterface $item) use (&$computed) { $item->expiresAfter(1); return ++$computed; };
        $cache->get('ttl', $compute);
        $cache->get('ttl', $compute);
        Model::passTime(2);
        $this->same([2, 2], [$cache->get('ttl', $compute), $computed], 'the ttl passes');

        // The dispatcher: services with a listener tag first, then subscribers; and what the tags say
        $events->dispatch(new Moved());
        $this->same(['listener', 'subscriber'], Model::recorded('moved'), 'listeners, then subscribers, at the same priority');
        $event = new Stopped();
        $this->same(true, $events->dispatch($event) === $event, 'the event comes back');
        $events->dispatch(new \stdClass(), 'custom.name');
        $events->dispatch(new Stopped(), 'custom.name');
        $this->same(['stops', 'named', 'named'], Model::recorded('stopped'), 'priorities, stopPropagation(), names');
        $events->dispatch(new Sorted());
        $this->same(['high', 'only name', 'middle', 'low'], Model::recorded('sorted'), 'the forms of getSubscribedEvents()');

        // HttpFoundation
        $request = Request::create('/x', 'POST', ['i' => '12', 'f' => '1.5', 'e' => '', 'w' => ' 7', 'b' => 'yes', 'z' => '0', 'h' => '0x1A', 'a' => ['1', '2']]);
        $this->same([12, 7, 5], [$request->request->getInt('i'), $request->request->getInt('w'), $request->request->getInt('missing', 5)], 'getInt');
        foreach (['f', 'e', 'h'] as $key) {
            $error = $this->throws(BadRequestException::class, fn () => $request->request->getInt($key), "getInt('{$key}')");
            $this->same("Input value \"{$key}\" cannot be converted to \"int\".", $error->getMessage(), 'its message');
        }
        $this->same([true, false, false, false, '12', ''], [$request->request->getBoolean('b'), $request->request->getBoolean('z'), $request->request->getBoolean('e'), $request->request->getBoolean('missing'), $request->request->getString('i'), $request->request->getString('missing')], 'getBoolean and getString');
        $error = $this->throws(BadRequestException::class, fn () => $request->request->get('a'), 'an array is not a scalar');
        $this->same('Input value "a" contains a non-scalar value.', $error->getMessage(), 'its message');
        $this->throws(BadRequestException::class, fn () => $request->request->getString('a'), 'getString() of an array');
        $this->same(['1', '2'], $request->request->all('a'), 'all() of it');
        $this->same(['page' => '2', 'sort' => 'name'], Request::create('/items?page=2&sort=name')->query->all(), 'the query of the URI');
        $this->same(['page' => '2', 'sort' => 'id'], Request::create('/items?page=2', 'GET', ['sort' => 'id'])->query->all(), 'merged with the parameters');
        $post = Request::create('/items?page=2', 'POST', ['name' => 'x']);
        $this->same([['page' => '2'], ['name' => 'x'], 'POST', true, 'application/x-www-form-urlencoded'], [$post->query->all(), $post->request->all(), $post->getMethod(), $post->isMethod('post'), $post->headers->get('Content-Type')], 'a POST');
        $json = fn (string $body) => Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        $this->same([['a' => 1], [], 3], [$json('{"a": 1}')->toArray(), $json('')->getPayload()->all(), $json('{"n": 3}')->getPayload()->getInt('n')], 'a JSON body');
        $error = $this->throws(JsonException::class, fn () => $json('{broken')->toArray(), 'invalid JSON');
        $this->same('Could not decode request body.', $error->getMessage(), 'its message');
        $this->throws(JsonException::class, fn () => $json('{broken')->getPayload(), 'invalid JSON as a payload');
        $error = $this->throws(JsonException::class, fn () => $json('')->toArray(), 'an empty body');
        $this->same('Request body is empty.', $error->getMessage(), 'its message');
        $error = $this->throws(JsonException::class, fn () => $json('5')->toArray(), 'a JSON scalar');
        $this->same('JSON content was expected to decode to an array, "int" returned.', $error->getMessage(), 'its message');
        $headers = Request::create('/x', 'GET', [], ['c' => 'v'], [], ['HTTP_X_FOO' => 'bar', 'CONTENT_TYPE' => 'text/plain']);
        $this->same(['bar', 'text/plain', ['bar'], true, 'dflt', 'v'], [$headers->headers->get('X-Foo'), $headers->headers->get('content-type'), $headers->headers->all('x-foo'), $headers->headers->has('X-FOO'), $headers->headers->get('x-none', 'dflt'), $headers->cookies->get('c')], 'headers');
        $response = new JsonResponse(['a' => 1, 'b' => [1, 2]], 201);
        $this->same(['application/json', '{"a":1,"b":[1,2]}', 201, '{}', '[]', '"\u003Cb\u003E\u0026"'], [$response->headers->get('Content-Type'), $response->getContent(), $response->getStatusCode(), (new JsonResponse(null))->getContent(), (new JsonResponse([]))->getContent(), (new JsonResponse('<b>&'))->getContent()], 'JsonResponse');
        $this->same([null, 202], [(new Response('x', 202))->headers->get('Content-Type'), (new Response('x', 202))->getStatusCode()], 'Response');
        $redirect = new RedirectResponse('/target', 301);
        $this->same([301, '/target', '/target'], [$redirect->getStatusCode(), $redirect->headers->get('Location'), $redirect->getTargetUrl()], 'RedirectResponse');
        $this->throws(\InvalidArgumentException::class, fn () => new RedirectResponse('/target', 200), 'a redirect with a status that is not');
        $this->same([['Retry-After' => 30], ['Retry-After' => 10], 404, 5], [(new TooManyRequestsHttpException(30, 'slow'))->getHeaders(), (new ServiceUnavailableHttpException(10))->getHeaders(), (new NotFoundHttpException())->getStatusCode(), (new NotFoundHttpException('m', null, 5))->getCode()], 'the exceptions of the kernel');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}

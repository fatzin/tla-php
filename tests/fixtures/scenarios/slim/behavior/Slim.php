<?php

declare(strict_types=1);

namespace Behavior;

use DI\Container;
use DI\ContainerBuilder;
use DI\Definition\Exception\InvalidDefinition;
use DI\DependencyException;
use DI\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Routing\RouteCollectorProxy;
use Slim\Routing\RouteContext;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

class Mailer { public function __construct(public string $from, public array $sent = []) {} }
class Welcome { public function __construct(public Mailer $mailer, public int $times = 1) {} }
interface Repository {}
class NeedsText { public function __construct(public string $text) {} }
class LoopOne { public function __construct(public LoopTwo $two) {} }
class LoopTwo { public function __construct(public LoopOne $one) {} }
class ShowController { public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface { $response->getBody()->write("show {$args['id']}"); return $response; } }

/** What Slim and PHP-DI document. */
#[Scenario]
class Slim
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
    public function run(): void
    {
        // Container
        $builder = new ContainerBuilder();
        $builder->addDefinitions(['mail.from' => 'shop@example.com', Mailer::class => fn (Container $c) => new Mailer($c->get('mail.from')), 'loud' => \DI\autowire(Welcome::class)->constructorParameter('times', 3), 'alias' => \DI\get(Welcome::class), 'tagline' => \DI\string('from {mail.from}')]);
        $container = $builder->build();
        $this->same(['shop@example.com', 1], [$container->get(Welcome::class)->mailer->from, $container->get(Welcome::class)->times], 'autowiring');
        $this->same([3, true], [$container->get('loud')->times, $container->get('alias') === $container->get(Welcome::class)], 'definitions');
        $this->same(true, $container->make(Welcome::class) !== $container->get(Welcome::class), 'make() is always new');
        $this->same('from shop@example.com', $container->get('tagline'), 'a string with entries in it');
        try {
            $container->get('nothing');
            throw new \Error('nothing was found');
        } catch (NotFoundException) {
        }

        // Routes and middleware
        $app = AppFactory::createFromContainer($container);
        $app->setBasePath('/api');
        $order = [];
        $mark = function (string $name) use (&$order) {
            return function (ServerRequestInterface $request, RequestHandlerInterface $handler) use ($name, &$order): ResponseInterface {
                $order[] = $name;

                return $handler->handle($request)->withHeader('X-Last', $name);
            };
        };
        $app->get('/hello/{name}[/{title}]', function (ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface {
            $response->getBody()->write(($args['title'] ?? 'dear') . " {$args['name']}");

            return $response;
        });
        $app->group('/things', function (RouteCollectorProxy $group) use ($mark) {
            $group->get('/{id:[0-9]+}', ShowController::class . ':show')->add($mark('route'))->setName('thing');
            $group->map(['PUT', 'PATCH'], '/{id}', [ShowController::class, 'show']);
        })->add($mark('group'));
        $app->get('/name', function ($request, $response) {
            $response->getBody()->write(RouteContext::fromRequest($request)->getRoute()->getPattern());

            return $response;
        });
        $app->get('/broken', fn () => throw new \RuntimeException('broken'));
        $app->add($mark('first added'));
        $app->add($mark('last added'));
        $requests = new ServerRequestFactory();
        $body = fn (string $method, string $path) => (string) $app->handle($requests->createServerRequest($method, "/api{$path}"))->getBody();
        $this->same(['dear Ana', 'queen Ana'], [$body('GET', '/hello/Ana'), $body('GET', '/hello/Ana/queen')], 'optional parts');
        $order = [];
        $response = $app->handle($requests->createServerRequest('GET', '/api/things/12'));
        $this->same(['show 12', 'last added'], [(string) $response->getBody(), $response->getHeaderLine('X-Last')], 'a method of a class');
        $this->same(['last added', 'first added', 'group', 'route'], $order, 'the last middleware is the outermost');
        $this->same('/name', $body('GET', '/name'), 'the route');
        try {
            $body('GET', '/things/abc');
            throw new \Error('nothing was thrown');
        } catch (HttpNotFoundException $error) {
            $this->same(404, $error->getCode(), 'patterns');
        } catch (\Slim\Exception\HttpMethodNotAllowedException $error) {
            // PUT and PATCH take any id.
            $this->same(405, $error->getCode(), 'patterns');
        }

        // Errors
        $app->addErrorMiddleware(false, false, false);
        $status = fn (string $method, string $path) => $app->handle($requests->createServerRequest($method, "/api{$path}"))->getStatusCode();
        $this->same([200, 404, 405, 500], [$status('GET', '/name'), $status('GET', '/none'), $status('POST', '/name'), $status('GET', '/broken')], 'the error middleware');

        // What FastRoute and the error handler of Slim answer
        $routes = AppFactory::createFromContainer($container);
        $text = fn (string $text) => function (ServerRequestInterface $request, ResponseInterface $response) use ($text): ResponseInterface {
            $response->getBody()->write($text);

            return $response;
        };
        $routes->get('/x', $text('x'));
        $routes->map(['PUT', 'PATCH'], '/y', $text('y'));
        $routes->get('/hello/{name}', fn ($request, $response, array $args) => $text($args['name'])($request, $response));
        $routes->get('/greeting', function ($request, $response) {
            $response->getBody()->write($this->get('mail.from'));

            return $response;
        });
        $routes->addErrorMiddleware(false, false, false);
        $send = fn (string $method, string $path, array $headers = []) => $routes->handle(array_reduce(array_keys($headers), fn ($request, $name) => $request->withHeader($name, $headers[$name]), $requests->createServerRequest($method, $path)));
        $head = $send('HEAD', '/x');
        $this->same([200, ''], [$head->getStatusCode(), (string) $head->getBody()], 'HEAD runs the GET route and sends no body');
        $this->same([405, 'GET'], [$send('POST', '/x')->getStatusCode(), $send('POST', '/x')->getHeaderLine('Allow')], '405 lists the methods of the route');
        $this->same([405, 'PUT, PATCH'], [$send('GET', '/y')->getStatusCode(), $send('GET', '/y')->getHeaderLine('Allow')], 'in the order they were given');
        $this->same([200, 'GET'], [$send('OPTIONS', '/x')->getStatusCode(), $send('OPTIONS', '/x')->getHeaderLine('Allow')], 'the error handler answers OPTIONS with 200');
        $this->same(['Ana B', 404], [(string) $send('GET', '/hello/Ana%20B')->getBody(), $send('GET', '/hello/a%2Fb')->getStatusCode()], 'the path is decoded before it is matched');
        $this->same('shop@example.com', (string) $send('GET', '/greeting')->getBody(), 'a closure of a route is bound to the container');
        $page = $send('GET', '/none');
        $this->same([404, 'text/html', true], [$page->getStatusCode(), $page->getHeaderLine('Content-Type'), str_contains((string) $page->getBody(), '<h1>404 Not Found</h1>')], 'the error page');
        $json = $send('GET', '/none', ['Accept' => 'application/json']);
        $this->same([404, 'application/json', ['message' => '404 Not Found']], [$json->getStatusCode(), $json->getHeaderLine('Content-Type'), json_decode((string) $json->getBody(), true)], 'the error as JSON');
        $context = AppFactory::createFromContainer($container);
        $context->get('/x', $text('x'));
        $seen = [];
        $see = function (ServerRequestInterface $request, RequestHandlerInterface $handler) use (&$seen): ResponseInterface {
            try {
                $seen[] = RouteContext::fromRequest($request)->getRoute()->getPattern();
            } catch (\RuntimeException $error) {
                $seen[] = $error->getMessage();
            }

            return $handler->handle($request);
        };
        $context->add($see);
        $context->addRoutingMiddleware();
        $context->add($see);
        $context->handle($requests->createServerRequest('GET', '/x'));
        $this->same(['Cannot create RouteContext before routing has been completed', '/x'], $seen, 'the route is known after the routing middleware, not before');

        $custom = AppFactory::createFromContainer($container);
        $custom->get('/boom', fn () => throw new \RuntimeException('boom'));
        $errors = $custom->addErrorMiddleware(false, false, false);
        $errors->setErrorHandler(HttpNotFoundException::class, function (ServerRequestInterface $request, \Throwable $error) use ($custom): ResponseInterface {
            $response = $custom->getResponseFactory()->createResponse(404);
            $response->getBody()->write('nothing at ' . $request->getUri()->getPath());

            return $response;
        });
        $errors->getDefaultErrorHandler()->forceContentType('application/json');
        $boom = $custom->handle($requests->createServerRequest('GET', '/boom'));
        $this->same([404, 'nothing at /missing'], [$custom->handle($requests->createServerRequest('GET', '/missing'))->getStatusCode(), (string) $custom->handle($requests->createServerRequest('GET', '/missing'))->getBody()], 'a handler for one kind of exception');
        $this->same([500, 'application/json', ['message' => 'Slim Application Error']], [$boom->getStatusCode(), $boom->getHeaderLine('Content-Type'), json_decode((string) $boom->getBody(), true)], 'the default handler, with its content type forced');

        $late = AppFactory::create();
        $late->get('/a', $text('a'));
        $late->handle($requests->createServerRequest('GET', '/a'));
        $late->get('/b', $text('b'));
        $this->throws(HttpNotFoundException::class, fn () => $late->handle($requests->createServerRequest('GET', '/b')), 'the routes are read when the first request comes');
        $clash = fn (string $first, string $second): \Closure => function () use ($first, $second, $text, $requests) {
            $routes = AppFactory::create();
            $routes->get($first, $text('1'));
            $routes->get($second, $text('2'));
            $routes->handle($requests->createServerRequest('GET', '/a/x'));
        };
        $this->same('Cannot register two routes matching "/a" for method "GET"', $this->throws(\FastRoute\BadRouteException::class, $clash('/a', '/a'), 'the same route twice')->getMessage(), 'the same route twice: message');
        $this->same('Static route "/a/x" is shadowed by previously defined variable route "/a/([^/]+)" for method "GET"', $this->throws(\FastRoute\BadRouteException::class, $clash('/a/{id}', '/a/x'), 'a route behind a pattern')->getMessage(), 'a route behind a pattern: message');
        $this->same('Cannot use the same placeholder "id" twice', $this->throws(\FastRoute\BadRouteException::class, $clash('/a/{id}/{id}', '/b'), 'a name twice')->getMessage(), 'a name twice: message');
        $files = AppFactory::create();
        $files->get('/files/{path:.+}', fn ($request, $response, array $args) => $text($args['path'])($request, $response));
        $this->same('a/b/c.txt', (string) $files->handle($requests->createServerRequest('GET', '/files/a/b/c.txt'))->getBody(), 'a pattern for a placeholder');

        // The messages, as slim/psr7 has them
        $streams = new StreamFactory();
        $stream = $streams->createStream('abc');
        $this->same([0, 'abc', 3, true, '', 'abc'], [$stream->tell(), $stream->getContents(), $stream->tell(), $stream->eof(), $stream->getContents(), (string) $stream], 'getContents reads to the end, __toString from the start');
        $stream = $streams->createStream();
        $this->same([5, '', 'hello'], [$stream->write('hello'), $stream->getContents(), (string) $stream], 'after a write there is nothing left to read');
        $stream->rewind();
        $this->same(['he', false, 'llo', false, '', true], [$stream->read(2), $stream->eof(), $stream->read(3), $stream->eof(), $stream->read(3), $stream->eof()], 'eof after a read that wanted more than was left');
        $stream->seek(1);
        $this->same([1, 'e', 2], [$stream->tell(), $stream->read(1), $stream->tell()], 'seek');
        $this->throws(\RuntimeException::class, fn () => $stream->seek(-1), 'before the start');
        $stream->close();
        $this->throws(\RuntimeException::class, fn () => $stream->getContents(), 'a closed stream');
        $response = (new ResponseFactory())->createResponse()->withHeader('X-A', ['a', ' b '])->withHeader('x-a', 'c')->withAddedHeader('X-A', 'd');
        $this->same([['X-A' => ['c', 'd']], 'c,d', true, [200, 'OK', 'Not Found', "I'm a teapot", '']], [$response->getHeaders(), $response->getHeaderLine('x-a'), $response->hasHeader('X-a'), [$response->getStatusCode(), $response->getReasonPhrase(), $response->withStatus(404)->getReasonPhrase(), $response->withStatus(418)->getReasonPhrase(), $response->withStatus(299)->getReasonPhrase()]], 'headers keep their first spelling; reason phrases');
        $this->throws(\InvalidArgumentException::class, fn () => $response->withHeader('X-N', []), 'an empty list of values');
        $this->throws(\InvalidArgumentException::class, fn () => $response->withStatus(600), 'a status that does not exist');
        $copy = $response->withStatus(201);
        $this->same([true, 200, true], [$copy !== $response, $response->getStatusCode(), $copy->getBody() === $response->getBody()], 'a copy shares the body');
        $get = $requests->createServerRequest('GET', '/a/b?x=1&y=a%20b#top');
        $this->same(['/a/b?x=1&y=a%20b', '/a/b', 'x=1&y=a%20b', 'top', ['Host' => ['']]], [$get->getRequestTarget(), $get->getUri()->getPath(), $get->getUri()->getQuery(), $get->getUri()->getFragment(), $get->getHeaders()], 'a request made from a URI');
        $uri = (new UriFactory())->createUri('http://u:p@Host.Example:81/p?a=b c#f g');
        $this->same(['http://u:p@host.example:81/p?a=b%20c#f%20g', 81, 'https://host.example/p?a=b%20c#f%20g'], [(string) $uri, $uri->getPort(), (string) $uri->withScheme('https')->withPort(443)->withUserInfo('')], 'a URI; a standard port is none');
        $post = $requests->createServerRequest('POST', '/');
        $post->getBody()->write('abc');
        $this->same([3, '', false], [$post->withAttribute('a', 1)->getBody()->tell(), $post->withAttribute('a', 1)->getBody()->getContents(), $post->withAttribute('a', 1)->getBody() === $post->getBody()], 'a copy of a request has a stream of its own, at the same place');

        // What PHP-DI throws
        $error = $this->throws(InvalidDefinition::class, fn () => $container->get(Repository::class), 'an interface nobody defined');
        $this->same(true, str_starts_with($error->getMessage(), 'Entry "Behavior\\Repository" cannot be resolved: the class is not instantiable'), 'an interface: message');
        $error = $this->throws(InvalidDefinition::class, fn () => $container->get(NeedsText::class), 'a parameter without a default');
        $this->same(true, str_starts_with($error->getMessage(), 'Entry "Behavior\\NeedsText" cannot be resolved: Parameter $text of __construct() has no value defined or guessable'), 'a parameter without a default: message');
        $error = $this->throws(DependencyException::class, fn () => $container->get(LoopOne::class), 'a loop');
        $this->same("Circular dependency detected while trying to resolve entry 'Behavior\\LoopOne': Dependencies: Behavior\\LoopOne -> Behavior\\LoopTwo -> Behavior\\LoopOne", $error->getMessage(), 'a loop: message');
        $this->throws(\Invoker\Exception\NotEnoughParametersException::class, fn () => $container->call(fn (Repository $repository) => 1), 'call() of a function that needs what nobody gives');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}

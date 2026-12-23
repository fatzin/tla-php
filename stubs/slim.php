<?php

declare(strict_types=1);

// Slim 4 and PHP-DI, as the interpreter of `tla php` runs them. They answer as the packages
// do, and parts follow their code: see THIRD-PARTY.md. What is not here is an error, never ignored. The database
// comes from PDO, Doctrine or Eloquent. This file is read, never executed.

namespace DI {
interface FactoryInterface {}
interface DefinitionHelper_ {}
class NotFoundException extends \Exception implements \Psr\Container\NotFoundExceptionInterface {}
class DependencyException extends \Exception implements \Psr\Container\ContainerExceptionInterface {}
class ModelledDefinition implements DefinitionHelper_
{
    const NOT_MODELLED = ['lazy', 'property'];
    private string $kind;
    private $value;
    private array $parameters = [];
    private array $calls = [];
    public function __construct(string $kind, mixed $value) { [$this->kind, $this->value] = [$kind, $value]; }
    public function constructor(...$parameters): static { $this->parameters = $parameters; return $this; }
    public function constructorParameter(string|int $parameter, mixed $value): static { $this->parameters[$parameter] = $value; return $this; }
    public function parameter(string $parameter, mixed $value): static { return $this->constructorParameter($parameter, $value); }
    public function method(string $method, ...$parameters): static { $this->calls[] = [$method, $parameters]; return $this; }
    public function resolve(Container $container, string $name): mixed
    {
        $read = fn (array $values) => array_map(fn ($value) => $value instanceof ModelledDefinition ? $value->resolve($container, $name) : $value, $values);
        if ($this->kind === 'get') {
            return $container->get($this->value);
        }
        if ($this->kind === 'value') {
            return $this->value;
        }
        if ($this->kind === 'string') {
            return preg_replace_callback('#\{([^{}]+)}#', function (array $matches) use ($container, $name) {
                try {
                    return $container->get($matches[1]);
                } catch (\Psr\Container\NotFoundExceptionInterface $error) {
                    throw new DependencyException("Error while parsing string expression for entry '{$name}': {$error->getMessage()}", 0, $error);
                }
            }, $this->value);
        }
        if ($this->kind === 'factory') {
            return $container->call($this->value, $read($this->parameters));
        }
        $class = $this->value ?? $name;
        $object = $this->kind === 'create' ? new $class(...$read($this->parameters)) : $container->build_($class, $read($this->parameters));
        foreach ($this->calls as [$method, $parameters]) {
            $object->{$method}(...$read($parameters));
        }
        return $object;
    }
}
function get(string $entryName) { return new ModelledDefinition('get', $entryName); }
function value(mixed $value) { return new ModelledDefinition('value', $value); }
function create(?string $className = null) { return new ModelledDefinition('create', $className); }
function autowire(?string $className = null) { return new ModelledDefinition('autowire', $className); }
function factory(callable|array|string $factory) { return new ModelledDefinition('factory', $factory); }
function string(string $expression) { return new ModelledDefinition('string', $expression); }

class ContainerBuilder
{
    const NOT_MODELLED = ['addDefinitions_', 'enableDefinitionCache', 'wrapContainer'];
    private array $definitions = [];
    public function __construct(string $containerClass = Container::class) {}
    public function addDefinitions(string|array ...$definitions): static { foreach ($definitions as $one) { $this->definitions = [...$this->definitions, ...(is_string($one) ? require $one : $one)]; } return $this; }
    public function useAutowiring(bool $bool): static { return $this; }
    public function useAttributes(bool $bool): static { return $bool ? \TlaPhp\unsupported('Attributes of PHP-DI are not modelled') : $this; }
    public function enableCompilation(string $directory): static { return $this; }
    public function build(): Container { return new Container($this->definitions); }
}
/** Services by their definitions, or by the types of their constructors. */
class Container implements \Psr\Container\ContainerInterface, FactoryInterface
{
    private array $definitions;
    private array $made = [];
    private array $building = [];
    public function __construct(array $definitions = [])
    {
        $this->definitions = $definitions;
        $this->made = [self::class => $this, \Psr\Container\ContainerInterface::class => $this, FactoryInterface::class => $this];
        \TlaPhp\Php\Container::get()->instance(\Psr\Container\ContainerInterface::class, $this);
    }
    public function set(string $name, mixed $value): void { unset($this->made[$name]); $this->definitions[$name] = $value; }
    public function has(string $id): bool { return isset($this->made[$id]) || array_key_exists($id, $this->definitions) || class_exists($id); }
    public function get(string $id): mixed
    {
        if (!array_key_exists($id, $this->made)) {
            $this->made[$id] = $this->make($id);
        }
        return $this->made[$id];
    }
    public function make(string $name, array $parameters = []): mixed
    {
        if ($parameters === [] && array_key_exists($name, $this->definitions)) {
            $definition = $this->definitions[$name];
            return match (true) {
                $definition instanceof ModelledDefinition => $definition->resolve($this, $name),
                $definition instanceof \Closure => $this->call($definition),
                default => $definition,
            };
        }
        if (!class_exists($name) && !interface_exists($name)) {
            throw new NotFoundException("No entry or class found for '{$name}'");
        }
        // What stands for a class of the frameworks, or what the scenario gives with #[Bind].
        if (\TlaPhp\is_stub($name) || \TlaPhp\Php\Container::get()->isGiven($name)) {
            return \TlaPhp\Php\Container::get()->make($name, $parameters);
        }
        if (interface_exists($name)) {
            throw new \DI\Definition\Exception\InvalidDefinition("Entry \"{$name}\" cannot be resolved: the class is not instantiable");
        }
        return $this->build_($name, $parameters);
    }
    public function build_(string $class, array $parameters): object
    {
        if (isset($this->building[$class])) {
            throw new DependencyException("Circular dependency detected while trying to resolve entry '{$class}': Dependencies: " . implode(' -> ', [...array_keys($this->building), $class]));
        }
        $this->building[$class] = true;
        try {
            return new $class(...(method_exists($class, '__construct') ? $this->arguments($class, '__construct', $parameters) : []));
        } catch (\DI\Definition\Exception\InvalidDefinition $error) {
            throw new \DI\Definition\Exception\InvalidDefinition("Entry \"{$class}\" cannot be resolved: {$error->getMessage()}");
        } finally {
            unset($this->building[$class]);
        }
    }
    public function arguments(string|object $target, ?string $method, array $parameters): array
    {
        $arguments = [];
        foreach (\TlaPhp\param_types($target, $method) as $position => $parameter) {
            $name = $parameter['name'];
            if (array_key_exists($name, $parameters)) {
                $arguments[] = $parameters[$name];
            } elseif (array_key_exists($position, $parameters)) {
                $arguments[] = $parameters[$position];
            } elseif ($parameter['class'] !== null && ($this->has($parameter['class']) || ($method === '__construct' && interface_exists($parameter['class']))) && !($parameter['hasDefault'] && !array_key_exists($parameter['class'], $this->definitions))) {
                $arguments[] = $this->get($parameter['class']);
            } elseif ($parameter['hasDefault']) {
                break;
            } elseif ($parameter['isNullable']) {
                $arguments[] = null;
            } elseif ($method === '__construct') {
                throw new \DI\Definition\Exception\InvalidDefinition("Parameter \${$name} of __construct() has no value defined or guessable");
            } else {
                throw new \Invoker\Exception\NotEnoughParametersException('Unable to invoke the callable because no value was given for parameter ' . ($position + 1) . " (\${$name})");
            }
        }
        return $arguments;
    }
    public function call($callable, array $parameters = []): mixed
    {
        if ($callable instanceof \Closure) {
            return $callable(...$this->arguments($callable, null, $parameters));
        }
        if (is_string($callable) && class_exists($callable)) {
            $callable = [$callable, '__invoke'];
        }
        if (!is_array($callable)) {
            \TlaPhp\unsupported('This callable is not modelled');
        }
        $object = is_string($callable[0]) ? $this->get($callable[0]) : $callable[0];
        return $object->{$callable[1]}(...$this->arguments($object::class, $callable[1], $parameters));
    }
}
}
namespace DI\Definition\Exception {
/** The message of PHP-DI goes on with a dump of the definition; it stops before it here. */
class InvalidDefinition extends \Exception implements \Psr\Container\ContainerExceptionInterface {}
}
namespace Invoker\Exception {
class InvocationException extends \Exception {}
class NotCallableException extends InvocationException {}
class NotEnoughParametersException extends InvocationException {}
}
namespace DI\Bridge\Slim {
class Bridge { public static function create($container = null): \Slim\App { $app = new \Slim\App(null, $container ?? new \DI\Container()); $app->byName_ = true; return $app; } }
}

namespace FastRoute { class BadRouteException extends \LogicException {} }

namespace Slim\Exception {
class HttpException extends \RuntimeException
{
    protected $request;
    protected string $title = '';
    protected string $description = '';
    public function __construct($request, string $message = '', int $code = 0, ?\Throwable $previous = null) { $this->request = $request; parent::__construct($message, $code, $previous); }
    public function getRequest() { return $this->request; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $title): static { $this->title = $title; return $this; }
    public function getDescription(): string { return $this->description; }
    public function setDescription(string $description): static { $this->description = $description; return $this; }
}
abstract class HttpSpecializedException extends HttpException
{
    public function __construct($request, ?string $message = null, ?\Throwable $previous = null)
    {
        if ($message !== null) {
            $this->message = $message;
        }
        parent::__construct($request, $this->message, $this->code, $previous);
    }
}
class HttpBadRequestException extends HttpSpecializedException { protected $code = 400; protected $message = 'Bad request.'; protected string $title = '400 Bad Request'; protected string $description = 'The server cannot or will not process the request due to an apparent client error.'; }
class HttpUnauthorizedException extends HttpSpecializedException { protected $code = 401; protected $message = 'Unauthorized.'; protected string $title = '401 Unauthorized'; protected string $description = 'The request requires valid user authentication.'; }
class HttpForbiddenException extends HttpSpecializedException { protected $code = 403; protected $message = 'Forbidden.'; protected string $title = '403 Forbidden'; protected string $description = 'You are not permitted to perform the requested operation.'; }
class HttpNotFoundException extends HttpSpecializedException { protected $code = 404; protected $message = 'Not found.'; protected string $title = '404 Not Found'; protected string $description = 'The requested resource could not be found. Please verify the URI and try again.'; }
class HttpMethodNotAllowedException extends HttpSpecializedException
{
    protected array $allowedMethods = [];
    protected $code = 405;
    protected $message = 'Method not allowed.';
    protected string $title = '405 Method Not Allowed';
    protected string $description = 'The request method is not supported for the requested resource.';
    public function getAllowedMethods(): array { return $this->allowedMethods; }
    public function setAllowedMethods(array $methods): static { $this->allowedMethods = $methods; $this->message = 'Method not allowed. Must be one of: ' . implode(', ', $methods); return $this; }
}
class HttpGoneException extends HttpSpecializedException { protected $code = 410; protected $message = 'Gone.'; protected string $title = '410 Gone'; protected string $description = 'The target resource is no longer available at the origin server.'; }
class HttpTooManyRequestsException extends HttpSpecializedException { protected $code = 429; protected $message = 'Too many requests.'; protected string $title = '429 Too Many Requests'; protected string $description = 'The client application has surpassed its rate limit, or number of requests they can send in a given period of time.'; }
class HttpInternalServerErrorException extends HttpSpecializedException { protected $code = 500; protected $message = 'Internal server error.'; protected string $title = '500 Internal Server Error'; protected string $description = 'Unexpected condition encountered preventing server from fulfilling request.'; }
class HttpNotImplementedException extends HttpSpecializedException { protected $code = 501; protected $message = 'Not implemented.'; protected string $title = '501 Not Implemented'; protected string $description = 'The server does not support the functionality required to fulfill the request.'; }
}

namespace Slim\Interfaces {
interface RouteCollectorProxyInterface { const MODELLED_BY = \Slim\Routing\RouteCollectorProxy::class; }
interface RouteInterface {}
interface ErrorHandlerInterface {}
interface ErrorRendererInterface {}
}

namespace Slim\Routing {
class Route implements \Slim\Interfaces\RouteInterface
{
    public array $methods;
    public string $pattern;
    public $callable;
    public array $middleware = [];
    public array $groups;
    private array $arguments = [];
    private ?string $name = null;
    public function __construct(array $methods, string $pattern, $callable, array $groups) { [$this->methods, $this->pattern, $this->callable, $this->groups] = [$methods, $pattern, $callable, $groups]; }
    public function add($middleware): static { $this->middleware[] = $middleware; return $this; }
    public function addMiddleware($middleware): static { return $this->add($middleware); }
    public function setName(string $name): static { $this->name = $name; return $this; }
    public function getName(): ?string { return $this->name; }
    public function getMethods(): array { return $this->methods; }
    public function getPattern(): string { return $this->pattern; }
    public function getArgument(string $name, ?string $default = null): ?string { return $this->arguments[$name] ?? $default; }
    public function getArguments(): array { return $this->arguments; }
    public function setArguments(array $arguments, bool $includeInSavedArguments = true): static { $this->arguments = $arguments; return $this; }
}
/** The route parser and dispatcher of FastRoute (group count based) as Slim 4 uses them: routes are looked up in the order they were added. */
class Dispatcher
{
    const FOUND = 1;
    const NOT_FOUND = 0;
    const METHOD_NOT_ALLOWED = 2;
    const VARIABLE = '\{ \s* ([a-zA-Z_][a-zA-Z0-9_-]*) \s* (?: : \s* ([^{}]*(?:\{(?-1)\}[^{}]*)*) )? \}';
    /** @var array<string, array<string, Route>> */
    private array $static = [];
    /** @var array<string, array<string, array{string, list<string>, Route}>> */
    private array $variable = [];
    public function __construct(array $routes, string $base)
    {
        foreach ($routes as $route) {
            foreach ($route->methods as $method) {
                foreach (self::parse($base . $route->pattern) as $parts) {
                    $this->add($method, $parts, $route);
                }
            }
        }
    }
    /** Each way a pattern with optional parts can be written: a list of text and [name, regex]. */
    private static function parse(string $pattern): array
    {
        $closed = rtrim($pattern, ']');
        $segments = preg_split('~' . self::VARIABLE . '(*SKIP)(*F) | \[~x', $closed);
        if (strlen($pattern) - strlen($closed) !== count($segments) - 1) {
            throw new \FastRoute\BadRouteException(preg_match('~' . self::VARIABLE . '(*SKIP)(*F) | \]~x', $closed) === 1 ? 'Optional segments can only occur at the end of a route' : "Number of opening '[' and closing ']' does not match");
        }
        $ways = [];
        $current = '';
        foreach ($segments as $n => $segment) {
            if ($segment === '' && $n !== 0) {
                throw new \FastRoute\BadRouteException('Empty optional part');
            }
            $current .= $segment;
            $ways[] = self::placeholders($current);
        }
        return $ways;
    }
    private static function placeholders(string $route): array
    {
        if (preg_match_all('~' . self::VARIABLE . '~x', $route, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === 0) {
            return [$route];
        }
        $offset = 0;
        $parts = [];
        foreach ($matches as $set) {
            if ($set[0][1] > $offset) {
                $parts[] = substr($route, $offset, $set[0][1] - $offset);
            }
            $parts[] = [$set[1][0], isset($set[2]) ? trim($set[2][0]) : '[^/]+'];
            $offset = $set[0][1] + strlen($set[0][0]);
        }
        if ($offset !== strlen($route)) {
            $parts[] = substr($route, $offset);
        }
        return $parts;
    }
    private function add(string $method, array $parts, Route $route): void
    {
        if (count($parts) === 1 && is_string($parts[0])) {
            if (isset($this->static[$method][$parts[0]])) {
                throw new \FastRoute\BadRouteException("Cannot register two routes matching \"{$parts[0]}\" for method \"{$method}\"");
            }
            foreach (array_keys($this->variable[$method] ?? []) as $regex) {
                if (preg_match("~^{$regex}$~", $parts[0]) === 1) {
                    throw new \FastRoute\BadRouteException("Static route \"{$parts[0]}\" is shadowed by previously defined variable route \"{$regex}\" for method \"{$method}\"");
                }
            }
            $this->static[$method][$parts[0]] = $route;
            return;
        }
        $regex = '';
        $names = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                $regex .= preg_quote($part, '~');
                continue;
            }
            if (in_array($part[0], $names, true)) {
                throw new \FastRoute\BadRouteException("Cannot use the same placeholder \"{$part[0]}\" twice");
            }
            $names[] = $part[0];
            $regex .= "({$part[1]})";
        }
        if (isset($this->variable[$method][$regex])) {
            throw new \FastRoute\BadRouteException("Cannot register two routes matching \"{$regex}\" for method \"{$method}\"");
        }
        $this->variable[$method][$regex] = [$regex, $names, $route];
    }
    private function lookup(string $method, string $uri): ?array
    {
        if (isset($this->static[$method][$uri])) {
            return [$this->static[$method][$uri], []];
        }
        foreach ($this->variable[$method] ?? [] as [$regex, $names, $route]) {
            if (preg_match("~^{$regex}$~", $uri, $matches) === 1) {
                $arguments = [];
                foreach ($names as $at => $name) {
                    $arguments[$name] = $matches[$at + 1];
                }
                return [$route, $arguments];
            }
        }
        return null;
    }
    /** HEAD falls back to GET, and `*` is tried last. @return array{int, ?Route, array} */
    public function dispatch(string $method, string $uri): array
    {
        $found = $this->lookup($method, $uri) ?? ($method === 'HEAD' ? $this->lookup('GET', $uri) : null) ?? $this->lookup('*', $uri);
        if ($found !== null) {
            return [self::FOUND, $found[0], $found[1]];
        }
        $allowed = $this->allowed($uri);
        return [$allowed === [] ? self::NOT_FOUND : self::METHOD_NOT_ALLOWED, null, $allowed];
    }
    /** The methods that have a route for this uri, plain routes first. */
    public function allowed(string $uri): array
    {
        $methods = [];
        foreach ($this->static as $method => $routes) {
            if (isset($routes[$uri])) {
                $methods[$method] = true;
            }
        }
        foreach (array_keys($this->variable) as $method) {
            if ($this->lookup($method, $uri) !== null) {
                $methods[$method] = true;
            }
        }
        return array_keys($methods);
    }
}
class RoutingResults
{
    const NOT_FOUND = 0;
    const FOUND = 1;
    const METHOD_NOT_ALLOWED = 2;
    private array $result;
    private string $uri;
    private string $method;
    public function __construct(string $method, string $uri, array $result) { [$this->method, $this->uri, $this->result] = [$method, $uri, $result]; }
    public function getMethod(): string { return $this->method; }
    public function getUri(): string { return $this->uri; }
    public function getRouteStatus(): int { return $this->result[0]; }
    public function getRouteArguments(bool $urlDecode = true): array { return $this->result[0] === self::FOUND ? $this->result[2] : []; }
    public function getAllowedMethods(): array { return $this->result[0] === self::FOUND ? [] : $this->result[2]; }
}
class RouteParser
{
    const NOT_MODELLED = ['urlFor', 'relativeUrlFor', 'fullUrlFor', 'urlFromRoute', 'relativeUrlFromRoute', 'fullUrlFromRoute'];
}
class RouteCollectorProxy implements \Slim\Interfaces\RouteCollectorProxyInterface
{
    const NOT_MODELLED = ['redirect'];
    protected \Slim\App $app_;
    protected string $prefix_ = '';
    protected array $groups_ = [];
    public function __construct($app, string $prefix = '', array $groups = []) { [$this->app_, $this->prefix_, $this->groups_] = [$app, $prefix, $groups]; }
    public function getContainer(): ?\Psr\Container\ContainerInterface { return $this->app_->container_; }
    public function map(array $methods, string $pattern, $callable): Route { return $this->app_->routes_[] = new Route(array_map(strtoupper(...), $methods), $this->prefix_ . $pattern, $callable, $this->groups_); }
    public function get(string $pattern, $callable): Route { return $this->map(['GET'], $pattern, $callable); }
    public function post(string $pattern, $callable): Route { return $this->map(['POST'], $pattern, $callable); }
    public function put(string $pattern, $callable): Route { return $this->map(['PUT'], $pattern, $callable); }
    public function patch(string $pattern, $callable): Route { return $this->map(['PATCH'], $pattern, $callable); }
    public function delete(string $pattern, $callable): Route { return $this->map(['DELETE'], $pattern, $callable); }
    public function options(string $pattern, $callable): Route { return $this->map(['OPTIONS'], $pattern, $callable); }
    public function any(string $pattern, $callable): Route { return $this->map(['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], $pattern, $callable); }
    public function group(string $pattern, $callable): RouteGroup
    {
        $group = new RouteGroup();
        $proxy = new RouteCollectorProxy($this->app_, $this->prefix_ . $pattern, [...$this->groups_, $group]);
        $this->app_->callable_($callable)($proxy);
        return $group;
    }
}
class RouteGroup { public array $middleware = []; public function add($middleware): static { $this->middleware[] = $middleware; return $this; } public function addMiddleware($middleware): static { return $this->add($middleware); } }
/** What the routing middleware (or, at the end of the stack, the route runner) found. */
class RouteContext
{
    const ROUTE = '__route__';
    const ROUTE_PARSER = '__routeParser__';
    const ROUTING_RESULTS = '__routingResults__';
    const BASE_PATH = '__basePath__';
    private $route;
    private $routeParser;
    private $routingResults;
    private $basePath;
    private function __construct($route, $routeParser, $routingResults, $basePath) { [$this->route, $this->routeParser, $this->routingResults, $this->basePath] = [$route, $routeParser, $routingResults, $basePath]; }
    public static function fromRequest($serverRequest): static
    {
        $parser = $serverRequest->getAttribute(self::ROUTE_PARSER);
        $results = $serverRequest->getAttribute(self::ROUTING_RESULTS);
        if ($parser === null || $results === null) {
            throw new \RuntimeException('Cannot create RouteContext before routing has been completed');
        }
        return new static($serverRequest->getAttribute(self::ROUTE), $parser, $results, $serverRequest->getAttribute(self::BASE_PATH));
    }
    public function getRoute() { return $this->route; }
    public function getRouteParser() { return $this->routeParser; }
    public function getRoutingResults() { return $this->routingResults; }
    public function getBasePath(): string { return $this->basePath ?? throw new \RuntimeException('No base path defined.'); }
}
}

namespace Slim {

class ModelledHandler implements \Psr\Http\Server\RequestHandlerInterface { private \Closure $do; public function __construct(\Closure $do) { $this->do = $do; } public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface { return ($this->do)($request); } public function __invoke($request) { return $this->handle($request); } }

class App extends Routing\RouteCollectorProxy implements \Psr\Http\Server\RequestHandlerInterface
{
    const NOT_MODELLED = ['redirect', 'getRouteResolver', 'getMiddlewareDispatcher', 'getCallableResolver'];
    public $container_;
    public array $routes_ = [];
    public bool $byName_ = false;
    private array $middleware = [];
    private string $base = '';
    /** As in Slim, the routes are read once, when the first request is routed. */
    private ?Routing\Dispatcher $dispatcher_ = null;
    public function __construct($responseFactory = null, $container = null) { $this->container_ = $container; parent::__construct($this); }
    public function setBasePath(string $basePath): static { $this->base = $basePath; return $this; }
    public function getBasePath(): string { return $this->base; }
    public function getResponseFactory() { return new Psr7\Factory\ResponseFactory(); }
    public function add($middleware): static { $this->middleware[] = $middleware; return $this; }
    public function addMiddleware($middleware): static { return $this->add($middleware); }
    public function addBodyParsingMiddleware(array $bodyParsers = [])
    {
        $middleware = new Middleware\BodyParsingMiddleware($bodyParsers);
        $this->add($middleware);
        return $middleware;
    }
    public function addRoutingMiddleware()
    {
        $middleware = new Middleware\RoutingMiddleware($this);
        $this->add($middleware);
        return $middleware;
    }
    public function addErrorMiddleware(bool $displayErrorDetails, bool $logErrors, bool $logErrorDetails, $logger = null)
    {
        $middleware = new Middleware\ErrorMiddleware($this, $displayErrorDetails, $logErrors, $logErrorDetails, $logger);
        $this->add($middleware);
        return $middleware;
    }
    public function run($request = null): void { \TlaPhp\unsupported('run() reads the request of the web server: scenarios call handle() with one'); }

    /** What a route or middleware names: a closure (which Slim binds to the container), a class, `Class:method`, [class, method]. */
    public function callable_(mixed $given): mixed
    {
        if ($given instanceof \Closure) {
            return $this->container_ === null ? $given : $given->bindTo($this->container_);
        }
        if (is_object($given) && !is_array($given)) {
            return $given;
        }
        if (is_array($given)) {
            return [is_string($given[0]) ? $this->make_($given[0]) : $given[0], $given[1]];
        }
        [$class, $method] = explode(':', str_replace('::', ':', $given), 2) + [1 => null];
        $object = $this->make_($class);
        return $method === null ? $object : [$object, $method];
    }
    private function make_(string $class): object { return $this->container_ !== null && $this->container_->has($class) ? $this->container_->get($class) : ($this->container_ !== null ? new $class($this->container_) : new $class()); }

    public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
    {
        $response = $this->through($this->middleware, fn ($request) => $this->run_($request))->handle($request);
        return strtoupper($request->getMethod()) === 'HEAD' ? $response->withBody(new \Psr\Http\Message\ModelledStream()) : $response;
    }
    /** The middleware added last is the outermost. */
    private function through(array $middleware, \Closure $do): ModelledHandler
    {
        $handler = new ModelledHandler($do);
        foreach ($middleware as $one) {
            $next = $handler;
            $handler = new ModelledHandler(function ($request) use ($one, $next) {
                $one = $this->callable_($one);
                if ($one instanceof \Psr\Http\Server\MiddlewareInterface) {
                    return $one->process($request, $next);
                }
                return is_array($one) ? $one[0]->{$one[1]}($request, $next) : $one($request, $next);
            });
        }
        return $handler;
    }
    /** What the routing middleware does; the route runner at the end of the stack does it when nobody did. */
    public function perform_($request)
    {
        $request = $request->withAttribute(Routing\RouteContext::ROUTE_PARSER, new Routing\RouteParser());
        $uri = rawurldecode($request->getUri()->getPath());
        $uri = $uri === '' || $uri[0] !== '/' ? '/' . $uri : $uri;
        $this->dispatcher_ ??= new Routing\Dispatcher($this->routes_, $this->base);
        $result = $this->dispatcher_->dispatch($request->getMethod(), $uri);
        $request = $request->withAttribute(Routing\RouteContext::ROUTING_RESULTS, new Routing\RoutingResults($request->getMethod(), $uri, $result));
        return match ($result[0]) {
            Routing\RoutingResults::FOUND => $request->withAttribute(Routing\RouteContext::ROUTE, $result[1]->setArguments($result[2])),
            Routing\RoutingResults::NOT_FOUND => throw new Exception\HttpNotFoundException($request),
            default => throw (new Exception\HttpMethodNotAllowedException($request))->setAllowedMethods($result[2]),
        };
    }
    private function run_($request)
    {
        if ($request->getAttribute(Routing\RouteContext::ROUTING_RESULTS) === null) {
            $request = $this->perform_($request);
        }
        $request = $request->withAttribute(Routing\RouteContext::BASE_PATH, $this->base);
        $route = $request->getAttribute(Routing\RouteContext::ROUTE);
        $arguments = $route->getArguments();
        foreach ($arguments as $name => $value) {
            $request = $this->byName_ ? $request->withAttribute($name, $value) : $request;
        }
        $middleware = $route->middleware;
        foreach (array_reverse($route->groups) as $group) {
            $middleware = [...$middleware, ...$group->middleware];
        }
        return $this->through($middleware, function ($request) use ($route, $arguments) {
            $callable = $this->callable_($route->callable);
            $response = new Psr7\Response();
            if ($this->byName_) {
                $given = ['request' => $request, 'response' => $response, ...$arguments, ...$request->getAttributes()];
                return $this->container_->call($callable instanceof \Closure || is_array($callable) ? $callable : [$callable, '__invoke'], $given);
            }
            return is_array($callable) ? $callable[0]->{$callable[1]}($request, $response, $arguments) : $callable($request, $response, $arguments);
        })->handle($request);
    }
}
}
namespace Slim\Middleware {
/** Reads the body into the parsed body when the request has none; JSON and forms. XML is not modelled. */
class BodyParsingMiddleware implements \Psr\Http\Server\MiddlewareInterface
{
    protected array $bodyParsers = [];
    public function __construct(array $bodyParsers = [])
    {
        $this->bodyParsers['application/json'] = static function ($input) {
            $result = json_decode($input, true);
            return is_array($result) ? $result : null;
        };
        $this->bodyParsers['application/x-www-form-urlencoded'] = static function ($input) {
            $beforeNulByte = strstr($input, "\0", true);
            parse_str($beforeNulByte !== false ? $beforeNulByte : $input, $data);
            return $data;
        };
        $this->bodyParsers['application/xml'] = $this->bodyParsers['text/xml'] = static function ($input) {
            \TlaPhp\unsupported('XML bodies are not modelled');
        };
        foreach ($bodyParsers as $mediaType => $parser) {
            $this->registerBodyParser($mediaType, $parser);
        }
    }
    public function process(\Psr\Http\Message\ServerRequestInterface $request, \Psr\Http\Server\RequestHandlerInterface $handler): \Psr\Http\Message\ResponseInterface
    {
        $parsedBody = $request->getParsedBody();
        if (empty($parsedBody)) {
            $request = $request->withParsedBody($this->parseBody($request));
        }
        return $handler->handle($request);
    }
    public function registerBodyParser(string $mediaType, callable $callable): static { $this->bodyParsers[$mediaType] = $callable; return $this; }
    public function hasBodyParser(string $mediaType): bool { return isset($this->bodyParsers[$mediaType]); }
    public function getBodyParser(string $mediaType): callable { return $this->bodyParsers[$mediaType] ?? throw new \RuntimeException('No parser for type ' . $mediaType); }
    protected function parseBody(\Psr\Http\Message\ServerRequestInterface $request)
    {
        $contentType = $request->getHeader('Content-Type')[0] ?? null;
        $mediaType = is_string($contentType) && trim($contentType) !== '' ? strtolower(trim(explode(';', $contentType)[0])) : null;
        if ($mediaType === null) {
            return null;
        }
        if (!isset($this->bodyParsers[$mediaType])) {
            $parts = explode('+', $mediaType);
            if (count($parts) >= 2) {
                $mediaType = 'application/' . $parts[count($parts) - 1];
            }
        }
        if (!isset($this->bodyParsers[$mediaType])) {
            return null;
        }
        $parsed = $this->bodyParsers[$mediaType]((string) $request->getBody());
        if ($parsed !== null && !is_object($parsed) && !is_array($parsed)) {
            throw new \RuntimeException('Request body media type parser return value must be an array, an object, or null');
        }
        return $parsed;
    }
}
class RoutingMiddleware implements \Psr\Http\Server\MiddlewareInterface
{
    private \Slim\App $app;
    public function __construct(\Slim\App $app) { $this->app = $app; }
    public function process(\Psr\Http\Message\ServerRequestInterface $request, \Psr\Http\Server\RequestHandlerInterface $handler): \Psr\Http\Message\ResponseInterface { return $handler->handle($this->performRouting($request)); }
    public function performRouting(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ServerRequestInterface { return $this->app->perform_($request); }
}
class ErrorMiddleware implements \Psr\Http\Server\MiddlewareInterface
{
    private \Slim\App $app;
    private bool $display;
    private bool $log;
    private bool $logDetails;
    private $logger;
    private array $handlers = [];
    private array $subClassHandlers = [];
    private $defaultErrorHandler = null;
    public function __construct(\Slim\App $app, bool $displayErrorDetails, bool $logErrors, bool $logErrorDetails, $logger = null) { [$this->app, $this->display, $this->log, $this->logDetails, $this->logger] = [$app, $displayErrorDetails, $logErrors, $logErrorDetails, $logger]; }
    public function process(\Psr\Http\Message\ServerRequestInterface $request, \Psr\Http\Server\RequestHandlerInterface $handler): \Psr\Http\Message\ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (\Throwable $error) {
            return $this->handleException($request, $error);
        }
    }
    public function handleException(\Psr\Http\Message\ServerRequestInterface $request, \Throwable $exception): \Psr\Http\Message\ResponseInterface
    {
        if ($exception instanceof \Slim\Exception\HttpException) {
            $request = $exception->getRequest();
        }
        $handler = $this->getErrorHandler($exception::class);
        return $handler($request, $exception, $this->display, $this->log, $this->logDetails);
    }
    public function getErrorHandler(string $type)
    {
        if (isset($this->handlers[$type])) {
            return $this->app->callable_($this->handlers[$type]);
        }
        if (isset($this->subClassHandlers[$type])) {
            return $this->app->callable_($this->subClassHandlers[$type]);
        }
        foreach ($this->subClassHandlers as $class => $handler) {
            if (is_subclass_of($type, $class)) {
                return $this->app->callable_($handler);
            }
        }
        return $this->getDefaultErrorHandler();
    }
    public function getDefaultErrorHandler()
    {
        $this->defaultErrorHandler ??= new \Slim\Handlers\ErrorHandler($this->app, $this->logger);
        return $this->app->callable_($this->defaultErrorHandler);
    }
    public function setDefaultErrorHandler($handler): static { $this->defaultErrorHandler = $handler; return $this; }
    public function setErrorHandler($typeOrTypes, $handler, bool $handleSubclasses = false): static
    {
        foreach (is_array($typeOrTypes) ? $typeOrTypes : [$typeOrTypes] as $type) {
            if ($handleSubclasses) {
                $this->subClassHandlers[$type] = $handler;
            } else {
                $this->handlers[$type] = $handler;
            }
        }
        return $this;
    }
}
}
namespace Slim\Handlers {
/** Slim's own answer to an error: status, `Content-type` by the `Accept` header, `Allow`, and a page. The details of an error (files, lines, traces) are not modelled. */
class ErrorHandler implements \Slim\Interfaces\ErrorHandlerInterface
{
    protected string $defaultErrorRendererContentType = 'text/html';
    protected $defaultErrorRenderer = \Slim\Error\Renderers\HtmlErrorRenderer::class;
    protected $logErrorRenderer = \Slim\Error\Renderers\PlainTextErrorRenderer::class;
    protected array $errorRenderers = [
        'application/json' => \Slim\Error\Renderers\JsonErrorRenderer::class,
        'application/xml' => \Slim\Error\Renderers\XmlErrorRenderer::class,
        'text/xml' => \Slim\Error\Renderers\XmlErrorRenderer::class,
        'text/html' => \Slim\Error\Renderers\HtmlErrorRenderer::class,
        'text/plain' => \Slim\Error\Renderers\PlainTextErrorRenderer::class,
    ];
    protected bool $displayErrorDetails = false;
    protected ?string $contentType = null;
    protected bool $isContentTypeForced = false;
    protected ?string $method = null;
    protected $exception;
    protected int $statusCode;
    private \Slim\App $app;
    private $logger;
    public function __construct(\Slim\App $app, $logger = null) { [$this->app, $this->logger] = [$app, $logger]; }
    public function __invoke(\Psr\Http\Message\ServerRequestInterface $request, \Throwable $exception, bool $displayErrorDetails, bool $logErrors, bool $logErrorDetails): \Psr\Http\Message\ResponseInterface
    {
        $this->displayErrorDetails = $displayErrorDetails;
        $this->exception = $exception;
        $this->method = $request->getMethod();
        $this->statusCode = $this->method === 'OPTIONS' ? 200 : ($exception instanceof \Slim\Exception\HttpException ? $exception->getCode() : 500);
        if (!$this->isContentTypeForced) {
            $this->contentType = $this->determineContentType($request);
        }
        if ($logErrors && $this->logger !== null) {
            $error = ($this->app->callable_($this->logErrorRenderer))($exception, $logErrorDetails);
            if ($this->logErrorRenderer === \Slim\Error\Renderers\PlainTextErrorRenderer::class && !$displayErrorDetails) {
                $error .= "\nTips: To display error details in HTTP response set \"displayErrorDetails\" to true in the ErrorHandler constructor.";
            }
            $this->logger->error($error);
        }
        return $this->respond();
    }
    public function forceContentType(?string $contentType): void { $this->isContentTypeForced = $contentType !== null; $this->contentType = $contentType; }
    protected function determineContentType(\Psr\Http\Message\ServerRequestInterface $request): ?string
    {
        $acceptHeader = $request->getHeaderLine('Accept');
        $selected = array_intersect(explode(',', $acceptHeader), array_keys($this->errorRenderers));
        $count = count($selected);
        if ($count) {
            $current = current($selected);
            if ($current === 'text/plain' && $count > 1) {
                $next = next($selected);
                if (is_string($next)) {
                    return $next;
                }
            }
            if (is_string($current)) {
                return $current;
            }
        }
        if (preg_match('/\+(json|xml)/', $acceptHeader, $matches)) {
            $mediaType = 'application/' . $matches[1];
            if (array_key_exists($mediaType, $this->errorRenderers)) {
                return $mediaType;
            }
        }
        return null;
    }
    public function registerErrorRenderer(string $contentType, $errorRenderer): void { $this->errorRenderers[$contentType] = $errorRenderer; }
    public function setDefaultErrorRenderer(string $contentType, $errorRenderer): void { $this->defaultErrorRendererContentType = $contentType; $this->defaultErrorRenderer = $errorRenderer; }
    public function setLogErrorRenderer($logErrorRenderer): void { $this->logErrorRenderer = $logErrorRenderer; }
    protected function respond(): \Psr\Http\Message\ResponseInterface
    {
        $response = new \Slim\Psr7\Response($this->statusCode);
        $known = $this->contentType !== null && array_key_exists($this->contentType, $this->errorRenderers);
        $response = $response->withHeader('Content-type', $known ? $this->contentType : $this->defaultErrorRendererContentType);
        if ($this->exception instanceof \Slim\Exception\HttpMethodNotAllowedException) {
            $response = $response->withHeader('Allow', implode(', ', $this->exception->getAllowedMethods()));
        }
        $renderer = $this->app->callable_($known ? $this->errorRenderers[$this->contentType] : $this->defaultErrorRenderer);
        $body = $renderer($this->exception, $this->displayErrorDetails);
        if ($body !== false) {
            $response->getBody()->write($body);
        }
        return $response;
    }
}
}
namespace Slim\Error {
abstract class AbstractErrorRenderer implements \Slim\Interfaces\ErrorRendererInterface
{
    protected string $defaultErrorTitle = 'Slim Application Error';
    protected string $defaultErrorDescription = 'A website error has occurred. Sorry for the temporary inconvenience.';
    protected function getErrorTitle(\Throwable $exception): string { return $exception instanceof \Slim\Exception\HttpException ? $exception->getTitle() : $this->defaultErrorTitle; }
    protected function getErrorDescription(\Throwable $exception): string { return $exception instanceof \Slim\Exception\HttpException ? $exception->getDescription() : $this->defaultErrorDescription; }
    protected function details_(): never { \TlaPhp\unsupported('The details of an error (file, line, trace) are not modelled: use displayErrorDetails false'); }
}
}
namespace Slim\Error\Renderers {
class JsonErrorRenderer extends \Slim\Error\AbstractErrorRenderer
{
    public function __invoke(\Throwable $exception, bool $displayErrorDetails): string
    {
        $displayErrorDetails && $this->details_();
        return (string) json_encode(['message' => $this->getErrorTitle($exception)], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
}
class PlainTextErrorRenderer extends \Slim\Error\AbstractErrorRenderer
{
    public function __invoke(\Throwable $exception, bool $displayErrorDetails): string
    {
        $displayErrorDetails && $this->details_();
        return "{$this->getErrorTitle($exception)}\n";
    }
}
class XmlErrorRenderer extends \Slim\Error\AbstractErrorRenderer
{
    public function __invoke(\Throwable $exception, bool $displayErrorDetails): string { \TlaPhp\unsupported('XML error pages are not modelled'); }
}
class HtmlErrorRenderer extends \Slim\Error\AbstractErrorRenderer
{
    public function __invoke(\Throwable $exception, bool $displayErrorDetails): string
    {
        $displayErrorDetails && $this->details_();
        return $this->renderHtmlBody($this->getErrorTitle($exception), '<p>' . $this->escapeHtml($this->getErrorDescription($exception)) . '</p>');
    }
    private function escapeHtml(string $text): string { return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    public function renderHtmlBody(string $title = '', string $html = ''): string
    {
        $title = $this->escapeHtml($title);
        return sprintf(
            '<!doctype html><html lang="en">    <head>        <meta charset="utf-8">        <meta name="viewport" content="width=device-width, initial-scale=1">        <title>%s</title>        <style>            body{margin:0;padding:30px;font:12px/1.5 Helvetica,Arial,Verdana,sans-serif}            h1{margin:0;font-size:48px;font-weight:normal;line-height:48px}            strong{display:inline-block;width:65px}        </style>    </head>    <body>        <h1>%s</h1>        <div>%s</div>        <a href="#" onclick="window.history.go(-1)">Go Back</a>    </body></html>',
            $title,
            $title,
            $html
        );
    }
}
}
namespace Slim\Factory {
class AppFactory
{
    private static $container = null;
    public static function setContainer($container): void { self::$container = $container; }
    public static function create($responseFactory = null, $container = null): \Slim\App { return new \Slim\App($responseFactory, $container ?? self::$container); }
    public static function createFromContainer($container): \Slim\App { return new \Slim\App(null, $container); }
}
}

namespace Slim\Psr7\Interfaces { interface HeadersInterface {} }
namespace Slim\Psr7 {
class Headers extends \Psr\Http\Message\ModelledHeaders implements Interfaces\HeadersInterface {}
class Uri extends \Psr\Http\Message\ModelledUri {}
class Request extends \Psr\Http\Message\ModelledRequest {}
class Response extends \Psr\Http\Message\ModelledResponse {}
}
namespace Slim\Psr7\Factory {
class ServerRequestFactory extends \Psr\Http\Message\ModelledServerRequestFactory {}
class RequestFactory extends \Psr\Http\Message\ModelledRequestFactory {}
class ResponseFactory extends \Psr\Http\Message\ModelledResponseFactory {}
class StreamFactory extends \Psr\Http\Message\ModelledStreamFactory {}
class UriFactory extends \Psr\Http\Message\ModelledUriFactory {}
}

<?php

declare(strict_types=1);

namespace Shop;

use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\TableGateway\TableGateway;
use Laminas\Http\Response;
use Laminas\Json\Exception\ExceptionInterface as JsonException;
use Laminas\Mvc\MvcEvent;
use Laminas\View\Model\JsonModel;

class Module
{
    public function getConfig(): array
    {
        return include __DIR__ . '/../config/module.config.php';
    }

    /** Functions are here and not in the configuration, which Laminas keeps in a file. */
    public function getControllerConfig(): array
    {
        return ['factories' => [
            ProductsController::class => static fn ($container) => new ProductsController(new TableGateway('products', $container->get(AdapterInterface::class))),
            TakeController::class => static fn ($container) => new TakeController($container->get(AdapterInterface::class)),
        ]];
    }

    public function getServiceConfig(): array
    {
        return ['factories' => [
            Session::class => static fn () => new Session(),
            ReportCache::class => static fn () => new ReportCache('data/cache/shop'),
            UsersTable::class => static fn ($container) => new UsersTable($container->get(AdapterInterface::class)),
            OrdersTable::class => static fn ($container) => new OrdersTable($container->get(AdapterInterface::class), $container->get(ReportCache::class)),
        ]];
    }

    public function onBootstrap(MvcEvent $event): void
    {
        $events = $event->getApplication()->getEventManager();
        $events->attach(MvcEvent::EVENT_ROUTE, $this->guard(...), -100);
        $events->attach(MvcEvent::EVENT_DISPATCH_ERROR, $this->tellInJson(...), 100);
    }

    /** What a route says that it needs: a user, or the token of the form. */
    public function guard(MvcEvent $event): ?Response
    {
        $match = $event->getRouteMatch();
        $response = $event->getResponse();
        if ($match === null || !$match->getParam('has_token') && !$match->getParam('needs_user')) {
            return null;
        }
        $session = $event->getApplication()->getServiceManager()->get(Session::class);
        $request = $event->getRequest();
        if ($request->isPost() && !hash_equals($session->getToken(), (string) $request->getPost('token'))) {
            $response->setStatusCode(Response::STATUS_CODE_403);
            $response->setContent('The form is too old');
            return $response;
        }
        if ($match->getParam('needs_user') && $session->get('user') === null) {
            $session->flash('Log in first');
            $response->getHeaders()->addHeaderLine('Location', $event->getRouter()->assemble([], ['name' => 'login', 'query' => ['back' => $request->getUri()->getPath()]]));
            $response->setStatusCode(Response::STATUS_CODE_302);
            return $response;
        }
        return null;
    }

    /** An error is JSON for who asks for JSON. */
    public function tellInJson(MvcEvent $event): void
    {
        $accept = $event->getRequest()->getHeader('Accept');
        if ($accept === false || !$accept->hasMediaType('application/json') || $accept->hasMediaType('text/html')) {
            return;
        }
        $error = $event->getParam('exception');
        $event->getResponse()->setStatusCode($error instanceof JsonException ? 400 : ($error === null ? 404 : 500));
        $model = new JsonModel(['error' => $error instanceof JsonException ? 'This is no JSON' : $event->getError()]);
        $model->setTerminal(true);
        $event->setResult($model);
        $event->setViewModel($model);
        $event->stopPropagation();
    }
}

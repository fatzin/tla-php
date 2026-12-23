<?php

namespace Behavior;

use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** Request, response, the response trait and a controller. One scenario for each, as the real CodeIgniter 4.7.7 answers it (all of them also run there). */
abstract class HttpCheck
{
    protected function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    protected function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}

#[Scenario]
final class RequestInputs extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        $request = service('request');
        $request->setGlobal('post', ['a' => '1', 'b' => '', 'list' => ['x', 'y'], 'zero' => '0']);
        $request->setGlobal('get', ['q' => 'search', 'a' => 'fromget']);
        $this->same('1', $request->getPost('a'), 'a post value');
        $this->same(null, $request->getPost('missing'), 'a missing one is null');
        $this->same('', $request->getPost('b'), 'empty text stays');
        $this->same(['x', 'y'], $request->getPost('list'), 'an array');
        $this->same(['a' => '1', 'b' => '', 'list' => ['x', 'y'], 'zero' => '0'], $request->getPost(), 'all of them');
        $this->same(['a' => '1', 'missing' => null], $request->getPost(['a', 'missing']), 'a list of names');
        $this->same('search', $request->getGet('q'), 'a get value');
        $this->same('1', $request->getPostGet('a'), 'post before get');
        $this->same('search', $request->getPostGet('q'), 'get when post has none');
        $this->same(null, $request->getVar('a'), 'getVar reads $_REQUEST (and the body), not what setGlobal(post) gave');
        $this->same('0', $request->getPost('zero'), 'the text 0');
        $this->same('GET', strtoupper($request->getMethod()), 'method');
        $this->same(true, $request->getMethod() === 'GET', 'the method as it is written');
        Model::record('done');
    }
}

#[Scenario]
final class RequestJson extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        $request = service('request');
        $request->setBody('{"a":1,"b":{"c":[1,2]}}');
        $this->same(1, $request->getJsonVar('a'), 'getJsonVar');
        $this->same(null, $request->getJsonVar('zzz'), 'a missing json variable');
        $this->same(['a' => 1, 'b' => ['c' => [1, 2]]], $request->getJSON(true), 'getJSON as an array');
        $this->same('{"a":1,"b":{"c":[1,2]}}', json_encode($request->getJSON()), 'getJSON as an object');
        $this->same(null, $request->getVar('a'), 'getVar does not read a json body unless the Content-Type says json');
        $this->same(['c' => [1, 2]], $request->getJsonVar('b', true), 'nested, as an array');
        Model::record('done');
    }
}

#[Scenario]
final class JsonObjectProperty extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        $object = json_decode('{"a":1,"b":{"c":[1,2]}}');
        $this->same(1, $object->a, 'a property of a decoded object');
        $this->same([1, 2], $object->b->c, 'a nested one');
        Model::record('done');
    }
}

#[Scenario]
final class RequestBody extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        $request = service('request');
        $request->setBody('{"a":1}');
        $this->same('{"a":1}', $request->getBody(), 'getBody');
        Model::record('done');
    }
}

#[Scenario]
final class RequestInvalidJson extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        $request = service('request');
        $request->setBody('{not json');
        $this->throws(\CodeIgniter\HTTP\Exceptions\HTTPException::class, fn () => $request->getJSON(), 'invalid json');
        Model::record('done');
    }
}

#[Scenario]
final class ResponseBasic extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        $response = service('response');
        $this->same(200, $response->getStatusCode(), 'default status');
        $response->setStatusCode(404);
        $this->same(404, $response->getStatusCode(), 'status');
        $this->same('{"a":1}', service('response')->setJSON(['a' => 1])->getJSON(), 'json');
        $this->same('abc', service('response')->setBody('abc')->getBody(), 'body');
        $this->throws(\CodeIgniter\HTTP\Exceptions\HTTPException::class, fn () => service('response')->setStatusCode(999), 'a status that does not exist');
        Model::record('done');
    }
}

#[Scenario]
final class ResponseReason extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        $response = service('response');
        $response->setStatusCode(404);
        $this->same('Not Found', $response->getReasonPhrase(), 'reason');
        Model::record('done');
    }
}

#[Scenario]
final class ResponseHeader extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        $this->same('application/json; charset=UTF-8', service('response')->setJSON([])->getHeaderLine('Content-Type'), 'content type');
        Model::record('done');
    }
}

#[Scenario]
final class ResponseTrait extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        $responder = new \App\Controllers\Responder();
        $responder->initController(service('request'), service('response'), service('logger'));
        $out = fn ($response) => [$response->getStatusCode(), $response->getBody()];
        $this->same([200, '{"a":1}'], $out($responder->call('respond', ['a' => 1])), 'respond');
        $this->same([201, '{"a":1}'], $out($responder->call('respondCreated', ['a' => 1])), 'respondCreated');
        $this->same([200, '{"a":1}'], $out($responder->call('respondUpdated', ['a' => 1])), 'respondUpdated');
        $this->same([200, '{"a":1}'], $out($responder->call('respondDeleted', ['a' => 1])), 'respondDeleted');
        $this->same([404, '{"status":404,"error":404,"messages":{"error":"Not Found"}}'], $out($responder->call('failNotFound')), 'failNotFound');
        $this->same([409, '{"status":409,"error":409,"messages":{"error":"Sold out"}}'], $out($responder->call('failResourceExists', 'Sold out')), 'failResourceExists');
        $this->same([400, '{"status":400,"error":400,"messages":{"error":"Bad"}}'], $out($responder->call('failValidationErrors', 'Bad')), 'failValidationErrors with text');
        $this->same([400, '{"status":400,"error":400,"messages":{"a":"Bad"}}'], $out($responder->call('failValidationErrors', ['a' => 'Bad'])), 'failValidationErrors with a list');
        $this->same([500, '{"status":500,"error":500,"messages":{"error":"Internal Server Error"}}'], $out($responder->call('failServerError')), 'failServerError');
        $this->same([204, null], $out($responder->call('respondNoContent')), 'respondNoContent has no body');
        Model::record('done');
    }
}

#[Scenario]
final class ResponseTraitNull extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        $responder = new \App\Controllers\Responder();
        $responder->initController(service('request'), service('response'), service('logger'));
        $out = fn ($response) => [$response->getStatusCode(), $response->getBody()];
        $this->same([404, null], $out($responder->call('respond', null)), 'respond(null) with no status');
        $this->same([200, null], $out($responder->call('respond', null, 200)), 'respond(null, 200)');
        $this->same([200, '[]'], $out($responder->call('respond', [])), 'respond([])');
        $this->same([200, '"text"'], $out($responder->call('respond', 'text')), 'respond of text');
        Model::record('done');
    }
}

#[Scenario]
final class ControllerWithoutInit extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        // a controller made by hand: the router calls initController(), the constructor does not set the request
        $this->throws(\Error::class, fn () => (new \App\Controllers\Responder())->call('respond', ['a' => 1]), 'respond() on a controller that was not initialised: there is no response object');
        $this->throws(\Error::class, fn () => (new \App\Controllers\Tickets())->create(), 'create() on a controller that was not initialised: there is no request');
        Model::record('done');
    }
}

#[Scenario]
final class ControllerFlow extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $shows = model('ShowModel');
        $tickets = model('TicketModel');
        $controller = new \App\Controllers\Tickets();
        $controller->initController(service('request'), service('response'), service('logger'));
        $shows->insert(['title' => 'S', 'seats_left' => 1]);
        service('request')->setGlobal('post', ['show' => '1', 'email' => 'A@B.C', 'quantity' => '0']);
        $r = $controller->create();
        $this->same([400, '{"status":400,"error":400,"messages":{"error":"Bad quantity"}}'], [$r->getStatusCode(), $r->getBody()], 'quantity 0');
        service('request')->setGlobal('post', ['show' => '1', 'email' => 'A@B.C', 'quantity' => '1']);
        $r = $controller->create();
        $this->same([201, '{"total":1}'], [$r->getStatusCode(), $r->getBody()], 'sold');
        $this->same('a@b.c', $tickets->find(1)->email, 'the setter lowercased it');
        $r = $controller->create();
        $this->same([409, '{"status":409,"error":409,"messages":{"error":"Sold out"}}'], [$r->getStatusCode(), $r->getBody()], 'sold out');
        $this->same('0', $shows->find(1)['seats_left'], 'no seat left');
        $this->same(1, $db->table('tickets')->countAll(), 'one ticket');
        Model::record('done');
    }
}

#[Scenario]
final class EscAndHelpers extends HttpCheck
{
    #[Process]
    public function run(): void
    {
        $this->same('&lt;b&gt;&quot;x&quot; &amp; &#039;y&#039;&lt;/b&gt;', esc('<b>"x" & \'y\'</b>'), 'esc');
        $this->same(['&lt;a&gt;'], esc(['<a>']), 'esc of an array');
        $this->same(5, esc(5), 'esc of a number');
        Model::record('done');
    }
}

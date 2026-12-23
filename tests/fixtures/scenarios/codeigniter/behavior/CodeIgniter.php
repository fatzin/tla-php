<?php

namespace Behavior;

use App\Controllers\Tickets;
use App\Entities\Ticket;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\Exceptions\DataException;
use CodeIgniter\Database\RawSql;
use CodeIgniter\I18n\Time;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** What CodeIgniter documents, statement by statement. */
#[Scenario]
class CodeIgniter
{
    private function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    private function throws(string $class, \Closure $do, string $what): void
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return;
        }
        throw new \Error("{$what}: nothing was thrown");
    }

    /** As the router makes it: a controller gets its request and response from initController(), not from the constructor. */
    private function controller(): Tickets
    {
        $controller = new Tickets();
        $controller->initController(service('request'), service('response'), service('logger'));

        return $controller;
    }

    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $shows = model('ShowModel');
        $tickets = model('TicketModel');

        // Model
        $this->same(1, $shows->insert(['title' => 'Hamlet', 'seats_left' => 5, 'unknown' => 'x']), 'insert returns the id');
        $show = $shows->find(1);
        $this->same(['id' => '1', 'title' => 'Hamlet', 'seats_left' => '5', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00', 'deleted_at' => null], $show, 'numbers are strings');
        $this->same(true, $shows->update(1, ['seats_left' => 4]), 'update');
        $shows->save(['id' => 1, 'title' => 'Macbeth']);
        $shows->save(['title' => 'Othello', 'seats_left' => 0]);
        $this->same(['Macbeth', 'Othello'], $shows->findColumn('title'), 'save updates or inserts');
        $this->same(['Macbeth'], array_column($shows->withSeats(1)->orderBy('title', 'DESC')->findAll(), 'title'), 'a scope of the model');
        $this->same('Othello', $shows->where('seats_left', 0)->first()['title'], 'first');
        $this->same(null, $shows->find(99), 'not found');
        $shows->delete(2);
        $this->same([1, 2], [$shows->countAllResults(), $shows->withDeleted()->countAllResults()], 'soft deletes');
        $this->same('Othello', $shows->onlyDeleted()->first()['title'], 'only deleted');
        $this->same(1, count($shows->findAll()), 'back to the living');
        $this->throws(DataException::class, fn () => $shows->insert(['unknown' => 1]), 'nothing allowed is left');
        $this->throws(DatabaseException::class, fn () => $shows->set('title', 'x')->update(), 'an update of everything');
        $shows->builder()->resetQuery();

        // Entities
        $id = $tickets->insert(new Ticket(['show_id' => 1, 'email' => 'ANA@Example.com', 'quantity' => 2, 'extras' => ['vip' => true]]));
        $ticket = $tickets->find($id);
        $this->same(['ana@example.com', 2, ['vip' => true]], [$ticket->email, $ticket->quantity, $ticket->extras], 'setter and casts');
        $this->same(false, $ticket->hasChanged(), 'as read');
        $ticket->quantity = 3;
        $this->same(['quantity' => 3], $ticket->toRawArray(true), 'only what changed');
        $tickets->save($ticket);
        $this->same('3', $db->table('tickets')->where('id', $id)->get()->getRow()->quantity, 'saved');
        $this->same('object', gettype($tickets->asObject()->find($id)), 'asObject');
        $this->same('3', $tickets->asArray()->find($id)['quantity'], 'asArray');

        // Query builder
        $builder = $db->table('shows s')->select('s.title, COUNT(t.id) AS sold')->join('tickets t', 't.show_id = s.id', 'left')->groupBy('s.id')->orderBy('s.title');
        $this->same([['title' => 'Macbeth', 'sold' => '1'], ['title' => 'Othello', 'sold' => '0']], $builder->get()->getResultArray(), 'join');
        $this->same(1, $db->table('shows')->groupStart()->where('seats_left >', 3)->orWhere('title', 'Nothing')->groupEnd()->where('deleted_at', null)->countAllResults(), 'groups');
        $this->same(2, $db->table('shows')->where('title', 'Nothing')->orLike('title', 'th')->orWhereIn('id', [99])->countAllResults(), 'or like');
        $db->table('shows')->where('id', 1)->increment('seats_left', 3);
        $db->table('shows')->where('id', 1)->set('seats_left', new RawSql('seats_left - 1'))->update();
        $this->same('6', $db->query('SELECT seats_left FROM shows WHERE id = ?', [1])->getRow()->seats_left, 'expressions');
        $this->same('Macbeth', $db->query('SELECT title FROM shows WHERE id = :id: AND seats_left > :n:', ['id' => 1, 'n' => 0])->getRowArray()['title'], 'named binds');
        $this->same(2, $db->query('SELECT id FROM shows WHERE id IN ?', [[1, 2]])->getNumRows(), 'list of binds');
        $this->same(2, $db->table('redeemed_vouchers')->insertBatch([['code' => 'A', 'email' => 'a'], ['code' => 'B', 'email' => 'b']]), 'insertBatch');

        // Errors: thrown outside a transaction, noted inside
        $this->throws(DatabaseException::class, fn () => $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'c']), 'unique');
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'C', 'email' => 'c']);
        $this->same(false, $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'c']), 'false inside a transaction');
        $this->same(1062, $db->error()['code'], 'error()');
        $this->same([false, false], [$db->transComplete(), $db->transStatus()], 'transComplete');
        $this->same(2, $db->table('redeemed_vouchers')->countAll(), 'rolled back');
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'C', 'email' => 'c']);
        $this->same(false, $db->transComplete(), 'strict mode fails the next group too');
        $db->resetTransStatus();
        $this->throws(DatabaseException::class, function () use ($db) {
            $db->transException(true)->transStart();
            $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'c']);
        }, 'transException');
        $db->transException(false);
        $db->resetTransStatus();
        $db->transBegin();
        $db->transBegin();
        $db->table('redeemed_vouchers')->insert(['code' => 'D', 'email' => 'd']);
        $db->transCommit();
        $db->transRollback();
        $this->same(2, $db->table('redeemed_vouchers')->countAll(), 'an inner commit commits nothing');

        // Controller, cache, time
        service('request')->setGlobal('post', ['show' => '1', 'email' => 'bob@example.com', 'quantity' => '9']);
        $this->same(400, $this->controller()->create()->getStatusCode(), 'validation');
        service('request')->setGlobal('post', ['show' => '1', 'email' => 'bob@example.com', 'quantity' => '2']);
        $response = $this->controller()->create();
        $this->same([201, '{"total":2}'], [$response->getStatusCode(), $response->getJSON()], 'created');
        $calls = 0;
        $compute = function () use (&$calls) { return ++$calls; };
        $this->same([1, 1], [cache()->remember('n', 60, $compute), cache()->remember('n', 60, $compute)], 'cache');
        $this->same('2026-01-02 00:00:00', (string) Time::now()->addDays(1), 'time');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}

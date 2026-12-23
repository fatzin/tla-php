<?php

namespace Behavior;

use App\Entities\Note;
use App\Entities\Ticket;
use App\Models\NoteModel;
use CodeIgniter\Database\Exceptions\DataException;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\I18n\Time;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** find(), save(), soft deletes, timestamps, entities and casts, callbacks. One scenario for each, as the real CodeIgniter 4.7.7 answers it (all of them also run there). */
abstract class ModelsCheck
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
final class FindShapes extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $slugs = model('SlugModel');
        // find() with null, with nothing, with lists; first(), findAll(), findColumn() on an empty table
        $this->same(null, $slugs->find(1), 'find on an empty table');
        $this->same([], $slugs->find([1, 2]), 'find a list on an empty table');
        $this->same([], $slugs->findAll(), 'findAll on an empty table');
        $this->same(null, $slugs->first(), 'first on an empty table');
        $this->same([], $slugs->findColumn('slug'), 'findColumn on an empty table');
        $this->same(0, $slugs->countAllResults(), 'countAllResults on an empty table');
        $this->same(0, $slugs->countAll(), 'countAll on an empty table');
        $slugs->insert(['slug' => 'a']);
        $slugs->insert(['slug' => 'b']);
        $this->same(['id' => '1', 'slug' => 'a', 'hits' => '0'], $slugs->find(1), 'find');
        $this->same(2, count($slugs->find()), 'find() without id is all');
        $this->same(2, count($slugs->find([1, 2])), 'find a list');
        $this->same(null, $slugs->find(0), 'find(0)');
        $this->same(null, $slugs->find('abc'), 'find of a text');
        $this->same(['a', 'b'], $slugs->findColumn('slug'), 'findColumn');
        $this->same('b', $slugs->orderBy('slug', 'DESC')->first()['slug'], 'first with an order');
        $this->same('a', $slugs->first()['slug'], 'first without an order is the lowest key');
        $this->same(['b'], array_column($slugs->findAll(1, 1), 'slug'), 'findAll with limit and offset');
        $this->same(2, count($slugs->findAll(0)), 'findAll(0) is everything');
        Model::record('done');
    }
}

#[Scenario]
final class FindEmptyList extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $slugs = model('SlugModel');
        // find([]): a list of no keys
        $slugs->insert(['slug' => 'a']);
        $this->throws(DatabaseException::class, fn () => $slugs->find([]), 'find([]) is an SQL error');
        Model::record('done');
    }
}

#[Scenario]
final class FindTypes extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $notes = model('NoteModel');
        // what a row looks like: strings, nulls, objects, entities
        $notes->insert(['body' => 'hello', 'score' => 3, 'price' => 9.5, 'flag' => true, 'meta' => json_encode(['a' => 1])]);
        $row = $notes->find(1);
        $this->same(['id', 'body', 'score', 'price', 'flag', 'meta', 'created_at', 'updated_at', 'deleted_at'], array_keys($row), 'columns, in the order of the table');
        $this->same(['1', 'hello', '3', '9.50', '1', '{"a": 1}'], [$row['id'], $row['body'], $row['score'], $row['price'], $row['flag'], $row['meta']], 'values as text');
        $this->same(null, $row['deleted_at'], 'null stays null');
        $object = $notes->asObject()->find(1);
        $this->same('stdClass', $object::class, 'asObject is a stdClass');
        $this->same('hello', $object->body, 'property');
        $many = $notes->asObject()->findAll();
        $this->same(true, is_array($many) && $many[0] instanceof \stdClass, 'findAll asObject');
        $note = $notes->asObject(Note::class)->find(1);
        $this->same(Note::class, $note::class, 'asObject of an entity class');
        $this->same([3, 9.5, true, ['a' => 1]], [$note->score, $note->price, $note->flag, $note->meta], 'casts of the entity');
        $this->same('HELLO', $note->body, 'getter of the entity');
        $this->same(false, $note->hasChanged(), 'as read');
        Model::record('done');
    }
}

#[Scenario]
final class SoftDelete extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $notes = model('NoteModel');
        // soft deletes: what delete() writes, what finds them, deleting twice, purge
        $notes->insert(['body' => 'one']);
        $notes->insert(['body' => 'two']);
        Model::passTime(60);
        $notes->delete(1);
        $row = $notes->withDeleted()->find(1);
        $this->same('2026-01-01 00:01:00', $row['deleted_at'], 'deleted_at');
        $this->same('2026-01-01 00:01:00', $row['updated_at'], 'updated_at is touched too');
        $this->same(null, $notes->find(1), 'find does not see it');
        $this->same(1, count($notes->findAll()), 'findAll does not see it');
        $this->same(1, $notes->countAllResults(), 'count does not see it');
        $this->same(2, $notes->withDeleted()->countAllResults(), 'withDeleted sees both');
        $this->same(['one'], array_column($notes->onlyDeleted()->findAll(), 'body'), 'onlyDeleted');
        Model::passTime(60);
        $notes->delete(1);
        $this->same(0, $notes->affectedRows(), 'deleting again touches nothing');
        $this->same('2026-01-01 00:01:00', $notes->withDeleted()->find(1)['deleted_at'], 'deleting again: deleted_at stays');
        $notes->delete(1, true);
        $this->same(null, $notes->withDeleted()->find(1), 'purge removes it for good');
        $notes->delete(2);
        $this->same(null, $notes->find(2), 'soft deleted');
        $this->same(true, $notes->update(2, ['body' => 'again']), 'update of a soft-deleted row works');
        $this->same('again', $notes->withDeleted()->find(2)['body'], 'and writes it');
        $db->table('notes')->where('id', 2)->update(['deleted_at' => null]);
        $this->same('again', $notes->find(2)['body'], 'undeleted by the builder');
        Model::record('done');
    }
}

#[Scenario]
final class Timestamps extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $notes = model('NoteModel');
        // created_at / updated_at on insert, update, save and with values given by hand; dates in updateBatch-free paths
        $notes->insert(['body' => 'one']);
        $row = $notes->find(1);
        $this->same(['2026-01-01 00:00:00', '2026-01-01 00:00:00'], [$row['created_at'], $row['updated_at']], 'insert sets both');
        Model::passTime(3600);
        $notes->update(1, ['score' => 5]);
        $row = $notes->find(1);
        $this->same(['2026-01-01 00:00:00', '2026-01-01 01:00:00'], [$row['created_at'], $row['updated_at']], 'update touches updated_at');
        Model::passTime(3600);
        $notes->update(1, ['score' => 5]);
        $this->same('2026-01-01 02:00:00', $notes->find(1)['updated_at'], 'update with the same value touches it too');
        $notes->insert(['body' => 'two', 'created_at' => '2020-02-02 02:02:02']);
        $this->same('2026-01-01 02:00:00', $notes->find(2)['created_at'], 'created_at is not an allowed field');
        $db->table('notes')->where('id', 1)->update(['score' => 9]);
        $this->same('2026-01-01 02:00:00', $notes->find(1)['updated_at'], 'the builder does not touch updated_at');
        $notes->set('score', 11)->where('id', 1)->update();
        $this->same(['2026-01-01 02:00:00', '11'], [$notes->find(1)['updated_at'], $notes->find(1)['score']], 'Model update with set()');
        $this->same('2026-01-01 02:00:00', $notes->builder()->where('id', 2)->get()->getRowArray()['updated_at'], 'builder of the model');
        Model::record('done');
    }
}

#[Scenario]
final class Save extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $shows = model('ShowModel');
        $tickets = model('TicketModel');
        $slugs = model('SlugModel');
        // save(): insert or update by the key; what it returns; and nothing-to-do
        $this->same(true, $slugs->save(['slug' => 'a']), 'save of a new row returns true');
        $this->same(1, $slugs->getInsertID(), 'insert id');
        $this->same(true, $slugs->save(['id' => 1, 'hits' => 4]), 'save with the key updates');
        $this->same('4', $slugs->find(1)['hits'], 'updated');
        $this->same(true, $slugs->save(['id' => 99, 'slug' => 'ghost']), 'save with a key that is not there');
        $this->same(1, $slugs->countAllResults(), 'it did not insert');
        $this->same(true, $slugs->save([]), 'save of an empty array does nothing and is true');
        $ticket = new Ticket(['show_id' => 1, 'email' => 'a@b.c', 'quantity' => 1]);
        $shows->insert(['title' => 'S', 'seats_left' => 1]);
        $this->same(true, $tickets->save($ticket), 'save of a new entity');
        $this->same(0, $ticket->id, 'the entity has no id afterwards (its cast makes the missing one 0)');
        $this->same(1, $tickets->getInsertID(), 'the model knows it');
        $this->same(true, $ticket->hasChanged(), 'the entity is still dirty after save');
        Model::record('done');
    }
}

#[Scenario]
final class EntitySaveUnchanged extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $shows = model('ShowModel');
        $tickets = model('TicketModel');
        // saving an entity that did not change; what is written when something did
        $shows->insert(['title' => 'S', 'seats_left' => 1]);
        $id = $tickets->insert(new Ticket(['show_id' => 1, 'email' => 'a@b.c', 'quantity' => 1, 'extras' => ['x' => 1]]));
        $ticket = $tickets->find($id);
        $this->same(false, $ticket->hasChanged(), 'as read');
        $this->throws(DataException::class, fn () => $tickets->save($ticket), 'save of an unchanged entity');
        $ticket->quantity = '1';
        $this->same(false, $ticket->hasChanged('quantity'), 'the same text is not a change');
        $ticket->quantity = 1;
        $this->same(true, $ticket->hasChanged('quantity'), 'the integer 1 is a change from the text 1 that was read');
        $ticket->quantity = 2;
        $this->same(['quantity'], array_keys($ticket->toRawArray(true)), 'only quantity is dirty');
        $ticket->extras = ['x' => 2];
        $this->same(['quantity', 'extras'], array_keys($ticket->toRawArray(true)), 'a new array is dirty');
        $this->same('{"x":2}', $ticket->toRawArray()['extras'], 'json in the raw array');
        $this->same(true, $tickets->save($ticket), 'save');
        $read = $tickets->asArray()->find($id);
        $this->same(['2', ['x' => 2]], [$read['quantity'], json_decode($read['extras'], true)], 'written');
        $this->same(true, $ticket->hasChanged(), 'the entity is not synced by save()');
        $this->same(true, $ticket->syncOriginal()->hasChanged() === false, 'syncOriginal');
        Model::record('done');
    }
}

#[Scenario]
final class EntityCasts extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        // casts of the entity on the way in and out
        $note = new Note();
        $note->score = '12';
        $note->flag = 'yes';
        $note->price = '3.50';
        $note->meta = ['a' => [1, 2]];
        $this->same([12, true, 3.5, ['a' => [1, 2]]], [$note->score, $note->flag, $note->price, $note->meta], 'values read through the casts');
        $this->same(['score' => '12', 'flag' => 'yes', 'price' => '3.50'], array_diff_key(array_intersect_key($note->toRawArray(), ['score' => 1, 'flag' => 1, 'price' => 1]), []), 'raw values are what was given (or its cast)');
        $this->same('{"a":[1,2]}', $note->toRawArray()['meta'], 'json is stored as text');
        $note->price = null;
        $this->same(null, $note->price, 'a nullable cast keeps null');
        $note->price = '3.50';
        $note->flag = '0';
        $this->same(false, $note->flag, 'text 0 is false');
        $note->flag = 0;
        $this->same(false, $note->flag, 'number 0 is false');
        $this->same(0, $note->id, 'an unset attribute with an integer cast is 0');
        $this->same(null, $note->meta2 ?? null, 'an unknown attribute');
        $this->same(false, isset($note->id), 'isset of an unset attribute');
        $this->same(true, isset($note->score), 'isset of a set one');
        $note->score = null;
        $this->same([0, false], [$note->score, isset($note->score)], 'a cast of null to int is 0, and isset says no');
        unset($note->score);
        $this->same(false, isset($note->score), 'unset');
        $this->same(['body' => ''], ['body' => $note->body], 'the getter runs for an unset attribute');
        $note->body = '  hi  ';
        $this->same(['hi', 'HI'], [$note->toRawArray()['body'], $note->body], 'setter stores, getter reads');
        Model::record('done');
    }
}

#[Scenario]
final class EntityToarray extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $notes = model('NoteModel');
        // toArray / toRawArray / fill / dates
        $note = new Note(['body' => 'xyz', 'score' => '5', 'flag' => 1, 'bogus' => 'y']);
        $this->same(['body', 'score', 'flag', 'bogus'], array_keys($note->toArray()), 'fill keeps unknown keys');
        $this->same(['body' => 'XYZ', 'score' => 5, 'flag' => true, 'bogus' => 'y'], $note->toArray(), 'toArray casts');
        $this->same(['body' => 'xyz', 'score' => '5', 'flag' => 1, 'bogus' => 'y'], $note->toRawArray(), 'toRawArray does not');
        $notes->insert($note);
        $read = $notes->asObject(Note::class)->find(1);
        $this->same('2026-01-01 00:00:00', (string) $read->created_at, 'date as Time');
        $this->same(Time::class, $read->created_at::class, 'class of a date');
        $this->same(true, $read->deleted_at === null, 'null date');
        $this->same(true, $read->toArray()['created_at'] instanceof Time, 'toArray: dates are Time');
        $read->created_at = '2030-05-05 05:05:05';
        $this->same(true, $read->toRawArray()['created_at'] instanceof Time, 'a date given as text is held as a Time');
        $this->same(true, $read->hasChanged('created_at'), 'it changed');
        $this->same(['body', 'score', 'price', 'flag', 'meta'], array_slice(array_keys($notes->find(1)), 1, 5), 'sanity');
        Model::record('done');
    }
}

#[Scenario]
final class ModelCasts extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        // casts declared on the Model (CodeIgniter 4.5+): on read and on write
        $casts = model('CastModel');
        $id = $casts->insert(['body' => 'c', 'score' => '7', 'price' => '2.5', 'flag' => true, 'meta' => ['k' => 'v']]);
        $this->same(1, $id, 'insert with a cast array');
        $row = $casts->find(1);
        $this->same([1, 7, 2.5, true, ['k' => 'v']], [$row['id'], $row['score'], $row['price'], $row['flag'], $row['meta']], 'casted on read');
        $this->same('{"k": "v"}', $db->table('notes')->get()->getRowArray()['meta'], 'json in the table');
        $this->same('1', $db->table('notes')->get()->getRowArray()['flag'], 'bool in the table');
        $casts->update(1, ['flag' => false, 'meta' => null]);
        $row = $casts->find(1);
        $this->same([false, null], [$row['flag'], $row['meta']], 'updated');
        Model::record('done');
    }
}

#[Scenario]
final class EventsUpdateDeleteFind extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $notes = model('NoteModel');
        NoteModel::$log = [];
        $notes->insert(['body' => 'abc']);
        NoteModel::$log = [];
        $notes->update(1, ['score' => 2]);
        $this->same(['beforeUpdate data=array(score,updated_at) id=array(0)', 'afterUpdate data=array(score,updated_at) id=array(0) result=true'], NoteModel::$log, 'update');
        NoteModel::$log = [];
        $notes->delete(1);
        $this->same(['beforeDelete id=array(0) purge=false', 'afterDelete data=null id=array(0) purge=false result=true'], NoteModel::$log, 'delete');
        NoteModel::$log = [];
        $notes->withDeleted()->find(1);
        $this->same(['beforeFind id=1 method=find singleton=true', 'afterFind id=1 method=find singleton=true'], NoteModel::$log, 'find');
        NoteModel::$log = [];
        $notes->findAll();
        $this->same(['beforeFind limit=0 method=findAll offset=0 singleton=false', 'afterFind limit=0 method=findAll offset=0 singleton=false'], NoteModel::$log, 'findAll');
        NoteModel::$log = [];
        $notes->first();
        $this->same(['beforeFind method=first singleton=true', 'afterFind method=first singleton=true'], NoteModel::$log, 'first');
        NoteModel::$log = [];
        $notes->countAllResults();
        $this->same([], NoteModel::$log, 'countAllResults fires nothing');
        Model::record('done');
    }
}

#[Scenario]
final class ModelStateIsOneCall extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $shows = model('ShowModel');
        $tickets = model('TicketModel');
        // asArray(), asObject(), withDeleted(), onlyDeleted() and where() are for the next call only
        $shows->insert(['title' => 'S', 'seats_left' => 1]);
        $id = $tickets->insert(new Ticket(['show_id' => 1, 'email' => 'a@b.c', 'quantity' => 1]));
        $this->same('array', gettype($tickets->asArray()->find($id)), 'asArray');
        $this->same(Ticket::class, $tickets->find($id)::class, 'the next call is an entity again');
        $shows->delete(1);
        $this->same(1, count($shows->withDeleted()->findAll()), 'withDeleted');
        $this->same(0, count($shows->findAll()), 'the next call does not see it');
        $this->same(1, count($shows->onlyDeleted()->findAll()), 'onlyDeleted');
        $this->same(0, count($shows->findAll()), 'again not');
        $this->same(1, $shows->withDeleted()->countAllResults(), 'withDeleted count');
        $this->same(0, $shows->countAllResults(), 'then not');
        Model::record('done');
    }
}

#[Scenario]
final class UpdateSameSecond extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $notes = model('NoteModel');
        // an update that writes the same values, with timestamps that did not move: nothing changed, so no row is reported
        $notes->insert(['body' => 'abc']);
        $this->same(true, $notes->update(1, ['score' => 0]), 'update');
        $this->same(0, $notes->affectedRows(), 'no row changed: updated_at is the same second');
        Model::passTime(1);
        $this->same(true, $notes->update(1, ['score' => 0]), 'update a second later');
        $this->same(1, $notes->affectedRows(), 'now updated_at changed');
        Model::record('done');
    }
}

#[Scenario]
final class CallbacksChangeData extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $stamp = model('StampModel');
        $this->same(1, $stamp->insert(['body' => 'abc']), 'insert');
        $this->same('42', $db->table('notes')->get()->getRowArray()['score'], 'beforeInsert changed the data');
        $this->same('ABC', $stamp->find(1)['body'], 'afterFind changed the row');
        $this->same(['ABC'], array_column($stamp->findAll(), 'body'), 'afterFind of findAll');
        $this->same('ABC', $stamp->first()['body'], 'afterFind of first');
        \App\Models\StampModel::$forget = true;
        $this->throws(\Throwable::class, fn () => $stamp->insert(['body' => 'def']), 'a callback that does not return the data');
        \App\Models\StampModel::$forget = false;
        Model::record('done');
    }
}

#[Scenario]
final class ModelSetAndFlags extends ModelsCheck
{
    #[Process]
    public function run(): void
    {
        $shows = model('ShowModel');
        $notes = model('NoteModel');
        NoteModel::$log = [];
        // set() waits for insert()/update(): fields are protected, timestamps added, the where of the model counts; flags are for one call
        $this->same(1, $notes->set('body', 'abc')->set('score', 4)->insert(), 'set() then insert()');
        $this->same(['abc', '4', '2026-01-01 00:00:00'], [$notes->find(1)['body'], $notes->find(1)['score'], $notes->find(1)['created_at']], 'written, with the timestamps');
        $shows->insert(['title' => 'S', 'seats_left' => 4]);
        Model::passTime(5);
        $this->same(true, $shows->where('id', 1)->set('seats_left', 'seats_left + 1', false)->update(), 'an expression');
        $row = $shows->find(1);
        $this->same(['5', '2026-01-01 00:00:05'], [$row['seats_left'], $row['updated_at']], 'it counted and touched updated_at');
        $this->same(false, $notes->where('id', 1)->set('score', 'score + 1', false)->update(), 'the rules see the text of the expression, not its value');
        $this->same(true, $notes->where('id', 1)->set(['score' => 9, 'bogus' => 1])->update(), 'a field that is not allowed is dropped');
        $this->same('9', $notes->find(1)['score'], 'the rest was written');
        $this->throws(DataException::class, fn () => $notes->where('id', 1)->set('bogus', 1)->update(), 'only fields that are not allowed');
        $this->same(1, $notes->set('body', 'def')->insert(['score' => 1]) - 1, 'set() and the array of insert() are put together');
        $this->same(['def', '1'], [$notes->find(2)['body'], $notes->find(2)['score']], 'both are there');
        NoteModel::$log = [];
        $notes->allowCallbacks(false)->insert(['body' => 'ghi']);
        $notes->insert(['body' => 'jkl']);
        $this->same(['beforeInsert data=array(body,created_at,updated_at)', 'afterInsert data=array(body,created_at,updated_at) id=4 result=true'], NoteModel::$log, 'allowCallbacks(false) is for one call only');
        $this->same(true, $notes->protect(false)->where('id', 1)->set('deleted_at', null)->update(), 'protect(false) stays off');
        $this->throws(DatabaseException::class, fn () => $notes->insert(['body' => 'mno', 'bogus' => 1]), 'so an unknown column reaches the database');
        Model::record('done');
    }
}

<?php

namespace Behavior;

use App\Entities\Note;
use App\Models\NoteModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** The rules of a model: the errors, what is written, what the callbacks see. One scenario for each, as the real CodeIgniter 4.7.7 answers it (all of them also run there). */
abstract class ValidationCheck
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
final class Validation extends ValidationCheck
{
    #[Process]
    public function run(): void
    {
        $notes = model('NoteModel');
        // Model validation: a failing insert returns false and writes nothing
        $this->same(false, $notes->insert(['body' => 'x']), 'too short');
        $this->same(['body' => 'The body field must be at least 3 characters in length.'], $notes->errors(), 'errors()');
        $this->same(0, $notes->countAllResults(), 'nothing was written');
        $this->same(false, $notes->insert(['score' => 1]), 'missing field');
        $this->same(['body' => 'Body missing'], $notes->errors(), 'custom message');
        $this->same(false, $notes->insert(['body' => 'valid', 'score' => -1]), 'score not natural');
        $this->same(1, count($notes->errors()), 'one error');
        $this->same(1, $notes->insert(['body' => 'valid', 'score' => 1]), 'valid');
        $this->same([], $notes->errors(), 'errors are cleared by a valid insert');
        $this->same(false, $notes->update(1, ['body' => 'no']), 'update is validated too');
        $this->same(true, $notes->update(1, ['score' => 2]), 'a partial update validates only the fields it has');
        $this->same(true, $notes->validate(['body' => 'abc']), 'validate');
        $this->same(false, $notes->validate(['body' => 'a']), 'validate fails');
        $this->same(2, $notes->skipValidation(true)->insert(['body' => 'x']), 'skipValidation');
        $this->same(3, $notes->insert(['body' => 'y']), 'skipValidation stays on');
        Model::record('done');
    }
}

#[Scenario]
final class ValidationSaveEntity extends ValidationCheck
{
    #[Process]
    public function run(): void
    {
        $notes = model('NoteModel');
        // validation on save() and on an entity
        $note = new Note(['body' => 'a']);
        $this->same(false, $notes->save($note), 'save of an invalid entity');
        $this->same(0, $notes->countAllResults(), 'nothing written');
        $note->body = 'long enough';
        $this->same(true, $notes->save($note), 'save of a valid entity');
        $this->same(1, $notes->countAllResults(), 'written');
        $this->same(false, $notes->insert(['bogus' => 1]), 'the rules fail first when only an unknown field is given');
        Model::record('done');
    }
}

#[Scenario]
final class EventsInsert extends ValidationCheck
{
    #[Process]
    public function run(): void
    {
        $notes = model('NoteModel');
        NoteModel::$log = [];
        // callbacks of the model: the order and the data they get, for insert
        $notes->insert(['body' => 'abc', 'score' => 2, 'bogus' => 'x']);
        $this->same(['beforeInsert data=array(body,score,created_at,updated_at)', 'afterInsert data=array(body,score,created_at,updated_at) id=1 result=true'], NoteModel::$log, 'insert');
        NoteModel::$log = [];
        $notes->save(['body' => 'def']);
        $this->same(['beforeInsert data=array(body,created_at,updated_at)', 'afterInsert data=array(body,created_at,updated_at) id=2 result=true'], NoteModel::$log, 'save of a new row');
        NoteModel::$log = [];
        $notes->allowCallbacks(false)->insert(['body' => 'ghi']);
        $this->same([], NoteModel::$log, 'allowCallbacks(false)');
        NoteModel::$log = [];
        $this->same(false, $notes->insert(['body' => 'x']), 'invalid');
        $this->same([], NoteModel::$log, 'no callback runs when the validation fails');
        Model::record('done');
    }
}

#[Scenario]
final class UniqueRule extends ValidationCheck
{
    #[Process]
    public function run(): void
    {
        $unique = model('UniqueSlugModel');
        $this->same(1, $unique->insert(['slug' => 'a']), 'insert');
        $this->same(false, $unique->insert(['slug' => 'a']), 'is_unique refuses a duplicate');
        $this->same(['slug' => 'The slug field must contain a unique value.'], $unique->errors(), 'the message');
        $this->same(1, $unique->countAllResults(), 'one row');
        $this->same(false, $unique->update(1, ['slug' => 'a']), 'the same value for the same row fails: {id} is not filled by update($id)');
        $this->throws(\CodeIgniter\Exceptions\LogicException::class, fn () => $unique->update(1, ['id' => 1, 'slug' => 'a']), 'with the id in the data the placeholder needs a rule for id');
        $this->same(2, $unique->insert(['slug' => 'b']), 'another');
        $this->same(false, $unique->update(2, ['slug' => 'a']), 'a duplicate on update');
        $this->same(false, $unique->insert(['slug' => '']), 'required');
        Model::record('done');
    }
}

#[Scenario]
final class ValidationRules extends ValidationCheck
{
    #[Process]
    public function run(): void
    {
        $rules = model('RuleModel');
        $rules->cleanRules(false);
        $good = ['email' => 'a@b.co', 'age' => '30', 'kind' => 'b', 'nick' => 'abc', 'pass' => 'x', 'again' => 'x', 'other' => 'y', 'ratio' => '1.5', 'n' => '5', 'tag' => 'a-b'];
        $this->same(true, $rules->validate($good), 'a row that passes');
        $this->same([], $rules->errors(), 'without errors');
        $this->same(true, $rules->validate([]), 'an empty row passes at once (nothing to validate)');
        $bad = $rules->validate(['email' => 'nope', 'age' => '12', 'code' => 'ab', 'kind' => 'z', 'nick' => 'x', 'pass' => '', 'again' => 'q', 'other' => '', 'ratio' => 'abc', 'n' => '0', 'tag' => 'A1']);
        $this->same(false, $bad, 'a row that fails everywhere');
        $this->same([
            'email' => 'The email field must contain a valid email address.',
            'age' => 'The age field must contain a number greater than 17.',
            'code' => 'The code field must be exactly 3,5 characters in length.',
            'kind' => 'The kind field must be one of: a, b,c.',
            'nick' => 'The nick field must be at least 2 characters in length.',
            'pass' => 'The pass field is required.',
            'again' => 'The again field does not match the pass field.',
            'other' => 'The other field must differ from the pass field.',
            'ratio' => 'The ratio field must contain a decimal number.',
            'n' => 'The n field must only contain digits and must be greater than zero.',
            'tag' => 'The Tag field is not in the correct format.',
        ], $rules->errors(), 'the first failing rule of each field, with the label and the parameter');
        $this->same(false, $rules->validate(['tag' => 5] + $good), 'a number is not a string');
        $this->same(['tag' => 'Tag is Tag: 5'], $rules->errors(), 'a custom message with {field} and {value}');
        $this->same(false, $rules->validate(['email' => null, 'pass' => null] + $good), 'null is not there');
        $this->same(['email' => 'The email field is required.', 'pass' => 'The pass field is required.'], array_intersect_key($rules->errors(), ['email' => 1, 'pass' => 1]), 'required comes first');
        $this->same(true, $rules->validate(['code' => 'abc'] + $good), 'if_exist: present, 3 characters');
        $this->same(false, $rules->validate(['code' => 'ab12'] + $good), 'if_exist: present, 4 characters: not 3 or 5');
        $this->same(false, $rules->validate(['code' => 'a b'] + $good), 'alpha_numeric refuses a space');
        $this->same(true, $rules->validate(['age' => ''] + $good), 'permit_empty lets an empty text pass the other rules');
        $this->same(false, $rules->validate(['age' => '0'] + $good), 'but 0 is a value');
        $this->same(false, $rules->validate(['email' => str_repeat('a', 250) . '@b.co'] + $good), 'an email that is too long');
        $rules->cleanRules(true);
        $this->same(true, $rules->validate(['nick' => 'ab']), 'with cleanRules(true) only the rules of the fields that are there count');
        Model::record('done');
    }
}

#[Scenario]
final class ValidationSaveUpdate extends ValidationCheck
{
    #[Process]
    public function run(): void
    {
        // the same rules on insert (all of them), on update (those of the fields that are given), and with the value of a placeholder
        $rules = model('RuleModel');
        $this->same(false, $rules->insert(['slug' => 'a']), 'insert checks every rule: email, pass... are missing');
        $this->same(true, isset($rules->errors()['email']), 'email is required');
        $this->same(true, $rules->update(1, ['hits' => 'x']), 'update checks only the fields it has: none of the rules is about hits');
        $unique = model('UniqueSlugModel');
        $unique->insert(['slug' => 'a']);
        $unique->insert(['slug' => 'b']);
        $this->same(false, $unique->update(2, ['slug' => 'a']), 'update to a taken value');
        $this->same(['slug' => 'The slug field must contain a unique value.'], $unique->errors(), 'and the message');
        $this->same(true, $unique->update(2, ['slug' => 'c']), 'update to a free value');
        $this->throws(DatabaseException::class, fn () => $unique->skipValidation(true)->update(2, ['slug' => 'a']), 'skipValidation lets the database say no');
        Model::record('done');
    }
}

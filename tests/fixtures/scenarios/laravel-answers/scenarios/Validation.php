<?php

namespace Scenarios;

use App\Probe\H;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

// Each check runs in Laravel too; what it answers there is in answers.json.

#[Scenario]
final class ValidationChecks
{
    #[Process]
    public function run(): void
    {
        $answers = [];
        foreach (['v01_rules', 'v02_messages', 'v04_date_garbage', 'v05_date_day_first', 'v06_date_of_a_number', 'v07_in_with_an_array', 'v08_regex_with_an_array', 'v100_rule_alpha', 'v101_rule_alpha_dash', 'v102_rule_alpha_num', 'v103_rule_digits_3', 'v104_rule_url', 'v105_rule_required_if_y_1', 'v106_rule_accepted', 'v107_rule_present', 'v108_rule_filled', 'v109_rule_same_y', 'v110_rule_date_format_Y_m_d', 'v111_rule_json', 'v112_rule_ip', 'v113_rule_timezone', 'v114_rule_different_y', 'v115_rule_starts_with_a', 'v116_rule_lowercase', 'v117_rule_prohibited', 'v118_rule_integer_multiple_of_3', 'v119_rule_decimal_2', 'v120_rule_regex___a_i', 'v121_rule_required_without_y', 'v122_rule_nullable_date_after_2026', 'v123_rule_ascii'] as $check) {
            $answers[$check] = $this->{$check}();
        }
        H::answer($answers);
    }

    private function v01_rules(): array
    {
        $r = [];
        $run = function (mixed $value, string $rules) {
            return \Illuminate\Support\Facades\Validator::make(['x' => $value], ['x' => $rules])->fails();
        };
        $r['fails: string of null'] = $run(null, 'string');
        $r['fails: integer of null'] = $run(null, 'integer');
        $r['fails: max of null'] = $run(null, 'max:3');
        $r['fails: nullable string null'] = $run(null, 'nullable|string');
        $r['fails: required of spaces'] = $run('  ', 'required');
        $r['fails: required of 0'] = $run(0, 'required');
        $r['fails: required of false'] = $run(false, 'required');
        $r['fails: required of empty array'] = $run([], 'required');
        $r['fails: required of \'0\''] = $run('0', 'required');
        $r['fails: integer \'1.0\''] = $run('1.0', 'integer');
        $r['fails: integer \' 1\''] = $run(' 1', 'integer');
        $r['fails: integer true'] = $run(true, 'integer');
        $r['fails: integer \'1e3\''] = $run('1e3', 'integer');
        $r['fails: numeric \'1e3\''] = $run('1e3', 'numeric');
        $r['fails: numeric \' 1\''] = $run(' 1', 'numeric');
        $r['fails: numeric \'0x1A\''] = $run('0x1A', 'numeric');
        $r['fails: string of 5'] = $run(5, 'string');
        $r['fails: array of string'] = $run('a', 'array');
        $r['fails: boolean \'true\''] = $run('true', 'boolean');
        $r['fails: boolean \'on\''] = $run('on', 'boolean');
        $r['fails: boolean true'] = $run(true, 'boolean');
        $r['fails: boolean \'0\''] = $run('0', 'boolean');
        $r['fails: email \'a@b\''] = $run('a@b', 'email');
        $r['fails: email \'a@b.c\''] = $run('a@b.c', 'email');
        $r['fails: email \'user@localhost\''] = $run('user@localhost', 'email');
        $r['fails: email \'a b@c.com\''] = $run('a b@c.com', 'email');
        $r['fails: email unicode local part'] = $run('é@c.com', 'email');
        $r['fails: email trailing space'] = $run('a@b.com ', 'email');
        $r['fails: email \'a@b..com\''] = $run('a@b..com', 'email');
        $r['fails: date \'2026-02-30\''] = $run('2026-02-30', 'date');
        $r['fails: date \'tomorrow\''] = $run('tomorrow', 'date');
        $r['fails: min:3 string \'ab\''] = $run('ab', 'min:3');
        $r['fails: min:3 numeric \'10\''] = $run('10', 'min:3');
        $r['fails: min:3 integer 10'] = $run(10, 'integer|min:3');
        $r['fails: max:3 integer 10'] = $run(10, 'integer|max:3');
        $r['fails: max:3 \'10\' with numeric'] = $run('10', 'numeric|max:3');
        $r['fails: size:2 array of 2'] = $run([1, 2], 'size:2');
        $r['fails: between:1,3 \'abcd\''] = $run('abcd', 'between:1,3');
        $r['fails: between:1,3 numeric 2.5'] = $run(2.5, 'numeric|between:1,3');
        $r['fails: min:2 unicode \'éé\''] = $run('éé', 'min:2');
        $r['fails: max:1 unicode \'é\''] = $run('é', 'max:1');
        $r['fails: in:a,b \'a\''] = $run('a', 'in:a,b');
        $r['fails: in:1,2 int 1'] = $run(1, 'in:1,2');
        $r['fails: not_in:a \'a\''] = $run('a', 'not_in:a');
        $r['fails: in:a,b \'\''] = $run('', 'in:a,b');
        $r['fails: regex digits \'123\''] = $run('123', 'regex:/^\\d+$/');
        $r['fails: regex on int'] = $run(123, 'regex:/^\\d+$/');
        $r['fails: uuid'] = $run('550e8400-e29b-41d4-a716-446655440000', 'uuid');
        $r['fails: uuid with newline'] = $run('550e8400-e29b-41d4-a716-446655440000' . "\n" . '', 'uuid');
        $r['fails: uuid nil'] = $run('00000000-0000-0000-0000-000000000000', 'uuid');
        $r['fails: gt:5 int 6'] = $run(6, 'integer|gt:5');
        $r['fails: gte:5 int 5'] = $run(5, 'integer|gte:5');
        $r['fails: lt:5 string \'abc\''] = $run('abc', 'lt:5');

        return $r;
    }

    private function v02_messages(): array
    {
        $r = [];
        $v = fn (array $data, array $rules) => \Illuminate\Support\Facades\Validator::make($data, $rules)->errors()->first('x');
        $r['required'] = $v([], ['x' => 'required']);
        $r['integer'] = $v(['x' => 'a'], ['x' => 'integer']);
        $r['min string'] = $v(['x' => 'a'], ['x' => 'min:3']);
        $r['max string'] = $v(['x' => 'abcd'], ['x' => 'max:3']);
        $r['email'] = $v(['x' => 'a'], ['x' => 'email']);
        $r['in'] = $v(['x' => 'c'], ['x' => 'in:a,b']);
        $r['string'] = $v(['x' => 1], ['x' => 'string']);
        $r['between'] = $v(['x' => 9], ['x' => 'integer|between:1,3']);
        $r['unique'] = $v(['x' => 'a'], ['x' => 'unique:items,name']);
        $r['has and all'] = H::t(function () {
            $e = \Illuminate\Support\Facades\Validator::make(['x' => 'a', 'y' => 'b'], ['x' => 'integer', 'y' => 'integer'])->errors();

            return [$e->has('x'), $e->has('z'), count($e->all()), array_keys($e->toArray())];
        });

        return $r;
    }

    private function v04_date_garbage(): array
    {
        return ['fails: date garbage' => \Illuminate\Support\Facades\Validator::make(['x' => 'garbage'], ['x' => 'date'])->fails()];
    }

    private function v05_date_day_first(): array
    {
        return ['fails: date 13/13/2026' => \Illuminate\Support\Facades\Validator::make(['x' => '13/13/2026'], ['x' => 'date'])->fails()];
    }

    private function v06_date_of_a_number(): array
    {
        return ['fails: date 5' => \Illuminate\Support\Facades\Validator::make(['x' => 5], ['x' => 'date'])->fails()];
    }

    private function v07_in_with_an_array(): array
    {
        return ['fails: in:a,b array' => \Illuminate\Support\Facades\Validator::make(['x' => ['a']], ['x' => 'in:a,b'])->fails()];
    }

    private function v08_regex_with_an_array(): array
    {
        return ['fails: regex on array' => \Illuminate\Support\Facades\Validator::make(['x' => [1]], ['x' => 'regex:/^\\d+$/'])->fails()];
    }

    private function v100_rule_alpha(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'alpha'])->fails();

        return ['fails for abc, 12' => [$run('abc'), $run('12')]];
    }

    private function v101_rule_alpha_dash(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'alpha_dash'])->fails();

        return ['fails for a-b_1, a b' => [$run('a-b_1'), $run('a b')]];
    }

    private function v102_rule_alpha_num(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'alpha_num'])->fails();

        return ['fails for abc1, a b' => [$run('abc1'), $run('a b')]];
    }

    private function v103_rule_digits_3(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'digits:3'])->fails();

        return ['fails for 123, 12a' => [$run('123'), $run('12a')]];
    }

    private function v104_rule_url(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'url'])->fails();

        return ['fails for http://a.b, a.b' => [$run('http://a.b'), $run('a.b')]];
    }

    private function v105_rule_required_if_y_1(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'required_if:y,1'])->fails();

        return ['fails for , x' => [$run(''), $run('x')]];
    }

    private function v106_rule_accepted(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'accepted'])->fails();

        return ['fails for yes, no' => [$run('yes'), $run('no')]];
    }

    private function v107_rule_present(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'present'])->fails();

        return ['fails for None, x' => [$run(null), $run('x')]];
    }

    private function v108_rule_filled(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'filled'])->fails();

        return ['fails for , x' => [$run(''), $run('x')]];
    }

    private function v109_rule_same_y(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'same:y'])->fails();

        return ['fails for a, b' => [$run('a'), $run('b')]];
    }

    private function v110_rule_date_format_Y_m_d(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'date_format:Y-m-d'])->fails();

        return ['fails for 2026-01-01, 01/01/2026' => [$run('2026-01-01'), $run('01/01/2026')]];
    }

    private function v111_rule_json(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'json'])->fails();

        return ['fails for {"a":1}, {a:1}' => [$run('{"a":1}'), $run('{a:1}')]];
    }

    private function v112_rule_ip(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'ip'])->fails();

        return ['fails for 127.0.0.1, 999.1.1.1' => [$run('127.0.0.1'), $run('999.1.1.1')]];
    }

    private function v113_rule_timezone(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'timezone'])->fails();

        return ['fails for UTC, Mars/Base' => [$run('UTC'), $run('Mars/Base')]];
    }

    private function v114_rule_different_y(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'different:y'])->fails();

        return ['fails for a, b' => [$run('a'), $run('b')]];
    }

    private function v115_rule_starts_with_a(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'starts_with:a'])->fails();

        return ['fails for abc, bcd' => [$run('abc'), $run('bcd')]];
    }

    private function v116_rule_lowercase(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'lowercase'])->fails();

        return ['fails for abc, Abc' => [$run('abc'), $run('Abc')]];
    }

    private function v117_rule_prohibited(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'prohibited'])->fails();

        return ['fails for x, ' => [$run('x'), $run('')]];
    }

    private function v118_rule_integer_multiple_of_3(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'integer|multiple_of:3'])->fails();

        return ['fails for 6, 7' => [$run(6), $run(7)]];
    }

    private function v119_rule_decimal_2(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'decimal:2'])->fails();

        return ['fails for 1.50, 1.5' => [$run('1.50'), $run('1.5')]];
    }

    private function v120_rule_regex___a_i(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'regex:/^a/i'])->fails();

        return ['fails for Abc, bc' => [$run('Abc'), $run('bc')]];
    }

    private function v121_rule_required_without_y(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'required_without:y'])->fails();

        return ['fails for , x' => [$run(''), $run('x')]];
    }

    private function v122_rule_nullable_date_after_2026(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'nullable|date|after:2026-01-01'])->fails();

        return ['fails for 2026-01-02, 2025-12-31' => [$run('2026-01-02'), $run('2025-12-31')]];
    }

    private function v123_rule_ascii(): array
    {
        $run = fn (mixed $value) => \Illuminate\Support\Facades\Validator::make(['x' => $value, 'y' => '1'], ['x' => 'ascii'])->fails();

        return ['fails for abc, é' => [$run('abc'), $run('é')]];
    }
}

<?php

namespace Scenarios;

use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

// Faker is not installed with the Laravel that answered the other checks. What is expected here is what its documentation says, and what its source does:
// unique() keeps what it gave, up to 10000 tries (OverflowException); optional() gives the default or a value; a formatter keeps to its range.
// The values themselves are random in Faker, so only their shape is checked.

#[Scenario]
final class FakerUnique
{
    #[Process]
    public function run(): void
    {
        H::answer([
            'the overflow of a small range' => H::t(function () { $faker = fake(); $faker->unique(true); for ($i = 0; $i < 4; $i++) { $faker->unique()->numberBetween(1, 3); } }),
            'unique can be reset' => H::t(function () { $faker = fake(); for ($i = 0; $i < 4; $i++) { $faker->unique(true)->numberBetween(1, 3); } return 'ok'; }),
            'a range that is big enough gives all of it' => H::t(function () { $faker = fake(); $faker->unique(true); $seen = []; for ($i = 0; $i < 3; $i++) { $seen[] = $faker->unique()->numberBetween(1, 3); } sort($seen); return $seen; }),
            'the message' => H::m(function () { $faker = fake(); $faker->unique(true); for ($i = 0; $i < 4; $i++) { $faker->unique()->numberBetween(1, 3); } }),
            'two formatters do not share what they gave' => H::t(function () { $faker = fake(); $faker->unique(true); $faker->unique()->numberBetween(1, 1); return $faker->unique()->randomElement([1]); }),
        ]);
    }
}

#[Scenario]
final class FakerShapes
{
    #[Process]
    public function run(): void
    {
        $faker = fake();
        $ok = static function (callable $test): bool { for ($i = 0; $i < 25; $i++) { if (!$test()) { return false; } } return true; };
        H::answer([
            'numberBetween stays inside' => $ok(fn () => ($n = $faker->numberBetween(3, 5)) >= 3 && $n <= 5 && is_int($n)),
            'randomNumber digits' => $ok(fn () => ($n = $faker->randomNumber(3, true)) >= 100 && $n <= 999),
            'randomFloat decimals' => $ok(fn () => ($n = $faker->randomFloat(2, 1, 2)) >= 1 && $n <= 2 && round($n, 2) === $n),
            'boolean' => $ok(fn () => is_bool($faker->boolean())),
            'randomElement' => $ok(fn () => in_array($faker->randomElement(['a', 'b']), ['a', 'b'], true)),
            'randomElements gives a list' => $ok(fn () => count($faker->randomElements(['a', 'b', 'c'], 2)) === 2),
            'randomElements asks too much' => H::t(fn () => $faker->randomElements(['a'], 2)),
            'bothify' => $ok(fn () => preg_match('/^[a-z]{2}-\d{2}$/', $faker->bothify('??-##')) === 1),
            'email' => $ok(fn () => filter_var($faker->email(), FILTER_VALIDATE_EMAIL) !== false && filter_var($faker->safeEmail(), FILTER_VALIDATE_EMAIL) !== false),
            'safe email domain' => $ok(fn () => preg_match('/@example\.(org|com|net)$/', $faker->safeEmail()) === 1),
            'uuid' => $ok(fn () => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}$/', $faker->uuid()) === 1),
            'words' => $ok(fn () => count($faker->words(4)) === 4 && is_string($faker->words(2, true))),
            'sentence ends with a dot' => $ok(fn () => str_ends_with($faker->sentence(), '.')),
            'text is not longer than asked' => $ok(fn () => strlen($faker->text(50)) <= 50),
            'a date between' => $ok(fn () => $faker->dateTimeBetween('-1 year', 'now') instanceof \DateTimeInterface),
            'date format' => $ok(fn () => preg_match('/^\d{4}-\d{2}-\d{2}$/', $faker->date()) === 1),
        ]);
    }
}

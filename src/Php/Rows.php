<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/**
 * Rows for the `setUp()` of a scenario, written straight into its database: no listener, callback or model event runs.
 *
 *     $customer = Rows::add(Customer::class, ['name' => 'Ana']);
 *     Rows::add('coupons', ['code' => 'WELCOME', 'customer_id' => $customer]);
 *
 * Only what matters to the scenario is given. What the table does not let be empty is filled in: a text with the name of its column, a number with 0, a
 * date with now, an enum with its first case, and a foreign key with the first row of the other table, which is added when there is none.
 *
 * This class is only here for editors and analysers. The one that runs is in stubs/php.php, as there is a database only inside of a scenario.
 */
final class Rows
{
    /**
     * @param string $table a table, or the class of a Doctrine entity, an Eloquent model or an ActiveRecord
     * @param array<string, mixed> $values by column, or by property of the entity
     * @return int|string|null its number, or null in a table without one
     */
    public static function add(string $table, array $values = []): int|string|null
    {
        throw new \LogicException('Rows::add() works in a scenario, which `tla php` runs.');
    }

    /**
     * @param array<string, mixed> $values
     * @return list<int|string|null>
     */
    public static function addMany(int $count, string $table, array $values = []): array
    {
        throw new \LogicException('Rows::addMany() works in a scenario, which `tla php` runs.');
    }
}

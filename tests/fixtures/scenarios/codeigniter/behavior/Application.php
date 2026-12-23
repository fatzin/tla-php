<?php

namespace Behavior;

use CodeIgniter\I18n\Time;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** Time, services, and the fixture application. One scenario for each, as the real CodeIgniter 4.7.7 answers it (all of them also run there). */
abstract class ApplicationCheck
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
final class TimeArith extends ApplicationCheck
{
    #[Process]
    public function run(): void
    {
        $now = Time::now();
        $later = $now->addDays(1);
        $this->same(['2026-01-01 00:00:00', '2026-01-02 00:00:00'], [(string) $now, (string) $later], 'addDays returns a new object');
        $this->same(true, $now !== $later, 'not the same object');
        $this->same('2026-01-01 01:30:00', (string) Time::now()->addHours(1)->addMinutes(30), 'hours and minutes');
        $this->same('2025-12-31 23:59:00', (string) Time::now()->subMinutes(1), 'subMinutes');
        $this->same(1767225600, Time::now()->getTimestamp(), 'getTimestamp');
        $this->same('1970-01-01 00:00:00', (string) Time::createFromTimestamp(0), 'createFromTimestamp');
        $this->same(true, Time::now()->isBefore(Time::now()->addSeconds(1)), 'isBefore');
        $this->same(true, Time::parse('2026-03-01')->isAfter(Time::now()), 'isAfter');
        $this->same('2026-03-01', Time::parse('2026-03-01 10:00:00')->toDateString(), 'parse and toDateString');
        $this->same('2026-03-01 00:00:00', (string) Time::parse('2026-03-01'), 'parse of a date has midnight');
        Model::record('done');
    }
}

#[Scenario]
final class TimeMonths extends ApplicationCheck
{
    #[Process]
    public function run(): void
    {
        $this->same('2026-02-01', Time::now()->addMonths(1)->toDateString(), 'addMonths');
        Model::record('done');
    }
}

#[Scenario]
final class TimeMisc extends ApplicationCheck
{
    #[Process]
    public function run(): void
    {
        $this->same('2026-01-01', Time::now()->toDateString(), 'toDateString');
        $this->same('2026-01-01 00:00:00', Time::now()->toDateTimeString(), 'toDateTimeString');
        Model::record('done');
    }
}

#[Scenario]
final class TimeZone extends ApplicationCheck
{
    #[Process]
    public function run(): void
    {
        $this->same('2026-01-01 09:00:00', (string) Time::now()->setTimezone('Asia/Tokyo'), 'setTimezone moves the clock face');
        Model::record('done');
    }
}

#[Scenario]
final class TimeEquals extends ApplicationCheck
{
    #[Process]
    public function run(): void
    {
        $this->same(true, Time::now()->equals(Time::now()), 'equals');
        Model::record('done');
    }
}

#[Scenario]
final class TimeGetday extends ApplicationCheck
{
    #[Process]
    public function run(): void
    {
        $this->same(1, (int) Time::now()->getDay(), 'getDay');
        Model::record('done');
    }
}

#[Scenario]
final class TimeGarbage extends ApplicationCheck
{
    #[Process]
    public function run(): void
    {
        $this->throws(\Exception::class, fn () => Time::parse('not a time at all'), 'garbage');
        Model::record('done');
    }
}

#[Scenario]
final class ConfigModelsServices extends ApplicationCheck
{
    #[Process]
    public function run(): void
    {
        $shows = model('ShowModel');
        $this->same(4, config('Tickets')->maxPerOrder, 'config');
        $this->same(true, config('Tickets') === config('Tickets'), 'config is shared');
        $this->same(true, model('ShowModel') === model('ShowModel'), 'model is shared');
        $this->same(true, service('request') === service('request'), 'service is shared');
        $this->same(true, service('ticketOffice') === service('ticketOffice'), 'the application service is shared');
        $this->same(true, service('ticketOffice', false) !== service('ticketOffice'), 'false asks for a new one');
        $this->same(true, db_connect() === db_connect(), 'the connection is shared');
        $this->same(true, db_connect() === $shows->db(), 'and the model has it');
        Model::record('done');
    }
}

#[Scenario]
final class TicketOffice extends ApplicationCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $shows = model('ShowModel');
        $office = service('ticketOffice');
        $shows->insert(['title' => 'S', 'seats_left' => 3]);
        $this->same(true, $office->sell(1, 'A@B.C', 2), 'sell');
        $this->same('1', $shows->find(1)['seats_left'], 'one left');
        $this->same(false, $office->sell(1, 'a@b.c', 2), 'too many');
        $this->same(['1', 1], [$shows->find(1)['seats_left'], $db->table('tickets')->countAll()], 'nothing changed');
        $this->same(true, $db->transStatus(), 'status is fine');
        $this->same(true, $office->sellAtomically(1, 'a@b.c', 1), 'sellAtomically takes the last one');
        $this->same(false, $office->sellAtomically(1, 'a@b.c', 1), 'and refuses the next');
        $this->same(['0', 2], [$shows->find(1)['seats_left'], $db->table('tickets')->countAll()], 'the numbers');
        $this->same(false, $db->transStatus() === false, 'a manual rollback does not spoil the status');
        Model::record('done');
    }
}

#[Scenario]
final class VoucherOffice extends ApplicationCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $office = service('ticketOffice');
        $this->same(true, $office->redeem('X', 'a'), 'first redeem');
        $this->same(true, $office->redeem('X', 'b'), 'the second one also says true (the failure is not looked at)');
        $this->same(1, $db->table('redeemed_vouchers')->countAll(), 'one row');
        $this->same(false, $db->transStatus(), 'but the connection remembers the failure');
        $db->resetTransStatus();
        $this->same(true, $office->redeemChecked('Y', 'a'), 'checked: first');
        $this->same(false, $office->redeemChecked('Y', 'b'), 'checked: second');
        $this->same(false, $db->transStatus(), 'the status stays false');
        $this->same(false, $office->redeemChecked('Z', 'c'), 'strict mode spoils the next group');
        $this->same(2, $db->table('redeemed_vouchers')->countAll(), 'Z was not written');
        Model::record('done');
    }
}

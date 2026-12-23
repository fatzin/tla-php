<?php
date_default_timezone_set('Europe/Paris');
$d = new DateTimeImmutable('2024-01-31 10:20:30.123456');
echo $d->setISODate(2024, 9, 3)->format('c u'), ' ', $d->getMicrosecond(), ' ', $d->add(new DateInterval('P1M'))->format('Y-m-d'), "\n";
var_dump($d, new DateTime('2024-07-01 00:00', new DateTimeZone('+02:00')), new DateTimeZone('America/New_York'));
var_dump(new DateInterval('P1Y2M3DT4H5M6S'), $d->diff(new DateTime('2024-03-01')), DateInterval::createFromDateString('3 weekdays'));
echo $d->add(DateInterval::createFromDateString('3 weekdays'))->format('D Y-m-d'), ' ', $d->sub(DateInterval::createFromDateString('1 day'))->format('D Y-m-d'), "\n";
class Day extends DateTimeImmutable { public $note = 'n'; private $kept = [1]; protected $p = 2; }
$day = new Day('2020-02-29'); echo $text = serialize($day), "\n"; $again = unserialize($text); var_dump($again == $day, $again);
echo serialize(new DateTimeZone('UTC')), serialize(new DateInterval('PT1H')), "\n";
foreach ([0, 1, 2, 3] as $options) {
    foreach (new DatePeriod(new DateTime('2020-01-01'), new DateInterval('P1D'), new DateTime('2020-01-03'), $options) as $key => $one) echo $key, $one->format(' md, ');
    foreach ($p = new DatePeriod(new DateTimeImmutable('2020-01-01'), new DateInterval('P1D'), 2, $options) as $key => $one) echo $key, $one->format(' md, ');
    echo $p->recurrences, var_export($p->getRecurrences(), true), "\n";
}
foreach (new DatePeriod($d, new DateInterval('PT12H'), 1) as $one) echo $one::class, $one->format(' c'), "\n";
DateTime::createFromFormat('Y-m-d', '2020-02-31'); var_dump(DateTime::getLastErrors()); DateTime::createFromFormat('Y-m-d', 'x'); print_r(date_get_last_errors());
$z = new DateTimeZone('America/Sao_Paulo'); echo $z->getOffset($d), ' ', count($z->getTransitions(1500000000, 1600000000)), ' ', count(DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, 'BR')), ' ', $z->getLocation()['country_code'], "\n";
echo date_create('nonsense') === false ? 'false' : 'date', date_diff(date_create('2020-01-01'), date_create('2020-03-01'))->format(' %a %R %m %%'), "\n";
foreach (['nonsense', '2020-13-45'] as $bad) try { new DateTime($bad); } catch (Exception $e) { echo $e::class, ': ', $e->getMessage(), "\n"; }
try { new DateTimeZone('Mars'); } catch (Exception $e) { echo $e::class, ': ', $e->getMessage(), "\n"; }
try { (new DateTime('2020-01-01'))->modify('bogus'); } catch (Exception $e) { echo $e::class, ': ', $e->getMessage(), "\n"; }
$m = new DateTime('2020-01-01'); $n = $m->modify('+1 day'); var_dump($m === $n, $m > new DateTimeImmutable('2020-01-01'), max($m, new DateTime('2021-01-01'))->format('Y'));
var_dump(json_encode(['at' => new DateTime('2020-01-01 UTC'), 'i' => new DateInterval('P1D')]), DateTime::__set_state(['date' => '2020-01-01 00:00:00.000000', 'timezone_type' => 3, 'timezone' => 'UTC'])->format('c'));

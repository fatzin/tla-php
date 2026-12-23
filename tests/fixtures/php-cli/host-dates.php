<?php

date_default_timezone_set('Europe/Paris');

class Day extends DateTimeImmutable
{
    public int $visits = 3;
    protected array $guests = ['Ana'];
}
class Forgetful extends DateTime
{
    public function __construct() {}
}
function tell(callable $do): void
{
    try {
        var_dump($do());
    } catch (Throwable $error) {
        echo get_class($error), ': ', $error->getMessage(), "\n";
    }
}

$first = new Day('2024-01-31 10:00');
$second = $first->modify('+1 month');
$second->visits = 5;
var_dump($first, $second, $first < $second, $first == $second, $second->diff($first)->days);
var_dump(unserialize(serialize($second)), (array) $first, get_object_vars($first));
echo json_encode($first), "\n";
var_export(new DateTimeZone('+02:00'));

$interval = new DateInterval('P1DT3H');
$interval->d++;
$interval->h += 2;
var_dump($interval, isset($interval->y), isset($interval->unknown), empty($interval->m));
echo $interval->format('%d %h %a'), "\n";
tell(fn () => $interval == new DateInterval('P1D'));

$period = new DatePeriod($first, $interval, 2);
foreach ($period as $index => $date) {
    echo $index, ' ', get_class($date), ' ', $date->format(DATE_ATOM), "\n";
}
tell(function () use ($period) { $period->start = 1; });
tell(function () use ($period) { unset($period->end); });
tell(fn () => new DateTime('no date'));
tell(fn () => new DateTimeZone('Nowhere/City'));
tell(fn () => (new Forgetful())->format('c'));
tell(fn () => date_diff(new DateTime(), new Forgetful()));
tell(fn () => new DateTimeZone('UTC') == new DateTimeZone('+01:00'));
tell(fn () => $first->format([]));
tell(fn () => date_create('nonsense'));

$date = date_create('2020-02-29 12:00:00');
var_dump(date_add($date, $interval) === $date, date_format($date, 'D, d M Y'));
echo date('Y-m-d', 86400), ' ', mktime(0, 0, 0, 1, 1, 2000), ' ', idate('y', 0), "\n";
print_r(date_parse('2006-12-12 10:00:00.5 +1 week'));
print_r(array_slice(timezone_transitions_get(new DateTimeZone('Europe/Paris'), 1700000000, 1720000000), 0, 2));
print_r(date_sun_info(1165906222, 31.7667, 35.2333));
echo (new DateTime('2024-05-01', new DateTimeZone('America/New_York')))->getOffset(), "\n";
throw new DateRangeException('It ends here');

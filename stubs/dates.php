<?php

// The dates of PHP. The host works them out, with the clock and the time zone of the model.

namespace TlaPhp\Php {

/** What DateTime and DateTimeImmutable share: all but whether a change makes another one. */
trait Moment
{
    /** The moment, as text the host can read. */
    protected string $iso_;

    public function __construct(string $datetime = 'now', ?\DateTimeZone $timezone = null)
    {
        $this->iso_ = \TlaPhp\date('parse', '', $datetime, $timezone?->getName());
    }
    public static function createFromFormat(string $format, string $datetime, ?\DateTimeZone $timezone = null): static|false
    {
        $iso = \TlaPhp\date('from_format', '', $format, $datetime, $timezone?->getName());
        return $iso === false ? false : static::at_($iso);
    }
    public static function createFromInterface(\DateTimeInterface $object): static { return static::at_($object->iso_()); }
    public static function createFromTimestamp(int|float $timestamp): static { return static::at_(\TlaPhp\date('from_timestamp', '', $timestamp)); }
    public static function getLastErrors(): array|false { return \TlaPhp\date('last_errors', ''); }
    protected static function at_(string $iso): static
    {
        $date = \TlaPhp\construct(static::class, null);
        \TlaPhp\write_property($date, 'iso_', $iso);
        return $date;
    }
    public function iso_(): string
    {
        if (!isset($this->iso_)) {
            throw new \DateObjectError('Object of type ' . static::class . (static::class === self::class ? '' : ' (inheriting ' . self::class . ')') . ' has not been correctly initialized by calling parent::__construct() in its constructor');
        }
        return $this->iso_;
    }
    public function format(string $format): string { return \TlaPhp\date('format', $this->iso_(), $format); }
    public function getTimestamp(): int { return \TlaPhp\date('timestamp', $this->iso_()); }
    public function getMicrosecond(): int { return (int) \TlaPhp\date('format', $this->iso_(), 'u'); }
    public function getOffset(): int { return (int) \TlaPhp\date('format', $this->iso_(), 'Z'); }
    public function getTimezone(): \DateTimeZone|false { return new \DateTimeZone(\TlaPhp\date('format', $this->iso_(), 'e')); }
    public function diff(\DateTimeInterface $targetObject, bool $absolute = false): \DateInterval
    {
        $interval = \TlaPhp\construct('DateInterval', null);
        foreach (\TlaPhp\date('diff', $this->iso_(), $targetObject->iso_()) as $part => $value) {
            \TlaPhp\write_property($interval, $part, $absolute && $part === 'invert' ? 0 : $value);
        }
        return $interval;
    }
    public function modify(string $modifier): static|false
    {
        try {
            $iso = \TlaPhp\date('modify', $this->iso_(), $modifier);
        } catch (\DateMalformedStringException $error) {
            throw new \DateMalformedStringException(str_replace('DateTimeImmutable::', self::class . '::', $error->getMessage()));
        }
        return $iso === false ? throw new \DateMalformedStringException(self::class . '::modify(): Failed to parse time string (' . $modifier . ') at position 0 (' . $modifier[0] . '): The timezone could not be found in the database') : $this->to_($iso);
    }
    public function setTimestamp(int $timestamp): static { return $this->to_(\TlaPhp\date('set_timestamp', $this->iso_(), $timestamp)); }
    public function setMicrosecond(int $microsecond): static
    {
        if ($microsecond < 0 || $microsecond > 999999) {
            throw new \DateRangeError(self::class . "::setMicrosecond(): Argument #1 (\$microsecond) must be between 0 and 999999, {$microsecond} given");
        }
        return $this->to_(\TlaPhp\date('set_microsecond', $this->iso_(), $microsecond));
    }
    public function setDate(int $year, int $month, int $day): static { return $this->to_(\TlaPhp\date('set_date', $this->iso_(), $year, $month, $day)); }
    public function setISODate(int $year, int $week, int $dayOfWeek = 1): static { return $this->to_(\TlaPhp\date('set_iso_date', $this->iso_(), $year, $week, $dayOfWeek)); }
    public function setTime(int $hour, int $minute, int $second = 0, int $microsecond = 0): static { return $this->to_(\TlaPhp\date('set_time', $this->iso_(), $hour, $minute, $second, $microsecond)); }
    public function setTimezone(\DateTimeZone $timezone): static { return $this->to_(\TlaPhp\date('set_timezone', $this->iso_(), $timezone->getName())); }
    public function add(\DateInterval $interval): static { return $this->to_(\TlaPhp\date('add_interval', $this->iso_(), $interval->parts_())); }
    public function sub(\DateInterval $interval): static { return $this->to_(\TlaPhp\date('sub_interval', $this->iso_(), $interval->parts_())); }

    private function parts_(): array
    {
        $zone = $this->getTimezone();
        return ['date' => $this->format('Y-m-d H:i:s.u'), 'timezone_type' => $zone->type_(), 'timezone' => $zone->getName()];
    }
    public function dump_(): array { return isset($this->iso_) ? $this->parts_() : []; }
    public function __serialize(): array { return $this->parts_() + get_mangled_object_vars($this); }
    public function __unserialize(array $data): void
    {
        $this->read_($data);
        \TlaPhp\Php\restore_properties($this, array_diff_key($data, ['date' => 0, 'timezone_type' => 0, 'timezone' => 0]));
    }
    private function read_(array $data): void
    {
        if (!is_string($data['date'] ?? null) || !is_int($data['timezone_type'] ?? null) || !is_string($data['timezone'] ?? null)) {
            throw new \Error('Invalid serialization data for ' . self::class . ' object');
        }
        $this->iso_ = \TlaPhp\date('parse', '', $data['date'], $data['timezone']);
    }
    public function __wakeup(): void {}
    public static function __set_state(array $array): static
    {
        $date = \TlaPhp\construct(static::class, null);
        $date->read_($array);
        return $date;
    }
}
}

namespace {

interface DateTimeInterface
{
    const ATOM = 'Y-m-d\TH:i:sP';
    const COOKIE = 'l, d-M-Y H:i:s T';
    const ISO8601 = 'Y-m-d\TH:i:sO';
    const ISO8601_EXPANDED = 'X-m-d\TH:i:sP';
    const RFC822 = 'D, d M y H:i:s O';
    const RFC850 = 'l, d-M-y H:i:s T';
    const RFC1036 = 'D, d M y H:i:s O';
    const RFC1123 = 'D, d M Y H:i:s O';
    const RFC7231 = 'D, d M Y H:i:s \G\M\T';
    const RFC2822 = 'D, d M Y H:i:s O';
    const RFC3339 = 'Y-m-d\TH:i:sP';
    const RFC3339_EXTENDED = 'Y-m-d\TH:i:s.vP';
    const RSS = 'D, d M Y H:i:s O';
    const W3C = 'Y-m-d\TH:i:sP';

    public function format(string $format): string;
    public function getTimezone(): DateTimeZone|false;
    public function getOffset(): int;
    public function getTimestamp(): int;
    public function getMicrosecond(): int;
    public function diff(DateTimeInterface $targetObject, bool $absolute = false): DateInterval;
    public function __wakeup(): void;
    public function __serialize(): array;
    public function __unserialize(array $data): void;
}

class DateTimeImmutable implements DateTimeInterface
{
    use \TlaPhp\Php\Moment;

    public static function createFromMutable(DateTime $object): static { return static::at_($object->iso_()); }
    protected function to_(string $iso): static
    {
        $copy = clone $this;
        $copy->iso_ = $iso;
        return $copy;
    }
}
class DateTime implements DateTimeInterface
{
    use \TlaPhp\Php\Moment;

    public static function createFromImmutable(DateTimeImmutable $object): static { return static::at_($object->iso_()); }
    protected function to_(string $iso): static
    {
        $this->iso_ = $iso;
        return $this;
    }
}

class DateTimeZone
{
    const AFRICA = 1;
    const AMERICA = 2;
    const ANTARCTICA = 4;
    const ARCTIC = 8;
    const ASIA = 16;
    const ATLANTIC = 32;
    const AUSTRALIA = 64;
    const EUROPE = 128;
    const INDIAN = 256;
    const PACIFIC = 512;
    const UTC = 1024;
    const ALL = 2047;
    const ALL_WITH_BC = 4095;
    const PER_COUNTRY = 4096;

    private string $name;

    public function __construct(string $timezone) { $this->name = \TlaPhp\date('zone', '', $timezone); }
    public function getName(): string { return $this->name; }
    public function getOffset(DateTimeInterface $datetime): int { return \TlaPhp\date('zone_offset', $datetime->iso_(), $this->name); }
    public function getTransitions(int $timestampBegin = PHP_INT_MIN, int $timestampEnd = 2147483647): array|false { return \TlaPhp\date('zone_transitions', '', $this->name, $timestampBegin, $timestampEnd); }
    public function getLocation(): array|false { return \TlaPhp\date('zone_location', '', $this->name); }
    public static function listAbbreviations(): array { return \TlaPhp\date('zone_abbreviations', ''); }
    public static function listIdentifiers(int $timezoneGroup = DateTimeZone::ALL, ?string $countryCode = null): array { return \TlaPhp\date('zone_names', '', $timezoneGroup, $countryCode); }
    public function type_(): int { return \TlaPhp\date('zone_type', '', $this->name); }
    public function dump_(): array { return ['timezone_type' => $this->type_(), 'timezone' => $this->name]; }
    public function __serialize(): array { return $this->dump_(); }
    public function __unserialize(array $data): void { $this->name = is_int($data['timezone_type'] ?? null) && is_string($data['timezone'] ?? null) ? \TlaPhp\date('zone', '', $data['timezone']) : throw new Error('Invalid serialization data for DateTimeZone object'); }
    public function __wakeup(): void {}
    public static function __set_state(array $array): DateTimeZone { return is_int($array['timezone_type'] ?? null) && is_string($array['timezone'] ?? null) ? new DateTimeZone($array['timezone']) : throw new Error('Invalid serialization data for DateTimeZone object'); }
}

class DateInterval
{
    public $y = 0;
    public $m = 0;
    public $d = 0;
    public $h = 0;
    public $i = 0;
    public $s = 0;
    public $f = 0.0;
    public $invert = 0;
    public $days = false;
    public $from_string = false;
    private ?string $text_ = null;

    public function __construct(string $duration)
    {
        foreach (\TlaPhp\date('parse_interval', '', $duration) as $part => $value) {
            $this->{$part} = $value;
        }
    }
    public static function createFromDateString(string $datetime): DateInterval
    {
        $interval = \TlaPhp\construct('DateInterval', null);
        foreach (\TlaPhp\date('interval_from_string', '', $datetime) as $part => $value) {
            $interval->{$part} = $value;
        }
        [$interval->from_string, $interval->text_] = [true, $datetime];
        return $interval;
    }
    public function format(string $format): string { return \TlaPhp\date('format_interval', '', $format, $this->parts_()); }
    public function parts_(): array { return ['y' => $this->y, 'm' => $this->m, 'd' => $this->d, 'h' => $this->h, 'i' => $this->i, 's' => $this->s, 'f' => $this->f, 'invert' => $this->invert, 'days' => $this->days, 'text' => $this->text_]; }
    private function all_(): array
    {
        $all = [];
        foreach (['y', 'm', 'd', 'h', 'i', 's', 'f', 'invert', 'days', 'from_string'] as $name) {
            $all[$name] = $this->{$name};
        }
        return $all;
    }
    public function dump_(): array { return $this->text_ === null ? $this->all_() : ['from_string' => true, 'date_string' => $this->text_]; }
    public function __serialize(): array { return $this->dump_() + get_mangled_object_vars($this); }
    public function __unserialize(array $data): void
    {
        if (isset($data['date_string'])) {
            $made = self::createFromDateString($data['date_string']);
            $data = $made->all_() + array_diff_key($data, ['date_string' => 0]);
            $this->text_ = $made->text_;
        }
        \TlaPhp\Php\restore_properties($this, $data);
    }
    public function __wakeup(): void {}
    public static function __set_state(array $array): DateInterval
    {
        $interval = \TlaPhp\construct('DateInterval', null);
        $interval->__unserialize($array);
        return $interval;
    }
}

class DatePeriod implements IteratorAggregate
{
    const EXCLUDE_START_DATE = 1;
    const INCLUDE_END_DATE = 2;

    public ?DateTimeInterface $start = null;
    public ?DateTimeInterface $current = null;
    public ?DateTimeInterface $end = null;
    public ?DateInterval $interval = null;
    public int $recurrences = 1;
    public bool $include_start_date = true;
    public bool $include_end_date = false;

    public function __construct($start, $interval = null, $end = null, $options = null)
    {
        if (is_string($start)) {
            $this->read_($start, $interval ?? 0);
            return;
        }
        if (!$start instanceof DateTimeInterface || !$interval instanceof DateInterval || (!is_int($end) && !$end instanceof DateTimeInterface)) {
            throw new TypeError('DatePeriod::__construct() accepts (DateTimeInterface, DateInterval, int [, int]), or (DateTimeInterface, DateInterval, DateTime [, int]), or (string [, int]) as arguments');
        }
        $this->fill_($start, $interval, $end, $options ?? 0);
    }
    private function fill_(DateTimeInterface $start, DateInterval $interval, int|DateTimeInterface $end, int $options, string $method = '__construct'): void
    {
        if (is_int($end) && $end < 1) {
            throw PHP_VERSION_ID < 80300 ? new Exception("DatePeriod::{$method}(): Recurrence count must be greater than 0") : new DateMalformedPeriodStringException("DatePeriod::{$method}(): Recurrence count must be greater or equal to 1 and lower than " . PHP_INT_MAX);
        }
        $this->start = clone $start;
        $this->interval = clone $interval;
        $this->end = is_int($end) ? null : clone $end;
        $this->include_start_date = ($options & 1) === 0;
        $this->include_end_date = ($options & 2) !== 0;
        $this->recurrences = (is_int($end) ? $end : 0) + (int) $this->include_start_date + (int) $this->include_end_date;
    }
    private function read_(string $text, int $options): void
    {
        $parts = explode('/', $text);
        $count = preg_match('/^R(\d+)$/', $parts[0], $match) === 1 ? (int) $match[1] : null;
        if ($count === null || count($parts) < 3) {
            throw new (PHP_VERSION_ID < 80300 ? 'Exception' : 'DateMalformedPeriodStringException')("DatePeriod::__construct(): Unknown or bad format ({$text})");
        }
        $this->fill_(new DateTime($parts[1]), new DateInterval($parts[2]), isset($parts[3]) ? new DateTime($parts[3]) : $count, $options);
    }
    public static function createFromISO8601String(string $specification, int $options = 0): static
    {
        $period = \TlaPhp\construct(static::class, null);
        $period->read_($specification, $options);
        return $period;
    }
    public function getStartDate(): DateTimeInterface { return clone $this->start; }
    public function getEndDate(): ?DateTimeInterface { return $this->end === null ? null : clone $this->end; }
    public function getDateInterval(): DateInterval { return clone $this->interval; }
    public function getRecurrences(): ?int
    {
        $given = $this->recurrences - (int) $this->include_start_date - (int) $this->include_end_date;
        return $given === 0 ? null : $given;
    }
    public function getIterator(): Iterator
    {
        $at = clone $this->start;
        for ($index = $key = 0; ; $index++) {
            $isIn = $this->end === null ? $index < $this->recurrences + (int) !$this->include_start_date : ($this->include_end_date ? $at <= $this->end : $at < $this->end);
            if (!$isIn) {
                break;
            }
            if ($index > 0 || $this->include_start_date) {
                yield $key++ => clone $at;
            }
            $at = (clone $at)->add($this->interval);
        }
    }
    public function __serialize(): array { return get_object_vars($this); }
    public function __unserialize(array $data): void { \TlaPhp\Php\restore_properties($this, $data); }
    public function __wakeup(): void {}
    public static function __set_state(array $array): DatePeriod
    {
        $period = \TlaPhp\construct('DatePeriod', null);
        $period->__unserialize($array);
        return $period;
    }
}
}

<?php

declare(strict_types=1);

// Carbon, as the interpreter of `tla php` runs it. Parts follow its code: see THIRD-PARTY.md. This file is read, never executed.

namespace Carbon;

interface CarbonInterface extends \DateTimeInterface, \JsonSerializable, \Stringable
{
    const NO_ZERO_DIFF = 01;
    const JUST_NOW = 02;
    const ONE_DAY_WORDS = 04;
    const TWO_DAY_WORDS = 010;
    const SEQUENTIAL_PARTS_ONLY = 020;
    const ROUND = 040;
    const FLOOR = 0100;
    const CEIL = 0200;
    const DIFF_RELATIVE_AUTO = 0;
    const DIFF_RELATIVE_TO_NOW = 1;
    const DIFF_RELATIVE_TO_OTHER = 2;
    const DIFF_ABSOLUTE = 3;
}

trait ModelledCarbon
{
    /** What Carbon::setTestNow() says the time is: a text of the form Y-m-d H:i:s.u and its zone, or null. */
    private static ?array $testNow = null;
    public static function setTestNow($testNow = null): void
    {
        self::$testNow = $testNow === null ? null : (function ($date) { $date = $date instanceof \DateTimeInterface ? $date : new static($date); return [$date->format('Y-m-d H:i:s.u'), $date->getTimezone()->getName()]; })($testNow);
    }
    public static function hasTestNow(): bool { return self::$testNow !== null; }
    public static function getTestNow($timezone = null): ?static { return self::$testNow === null ? null : new static(self::$testNow[0], $timezone ?? self::$testNow[1]); }
    public static function withTestNow($testNow, $callback)
    {
        $before = self::$testNow;
        static::setTestNow($testNow);
        try {
            return $callback();
        } finally {
            self::$testNow = $before;
        }
    }
    /** A time as text, in the world of a test: relative to the time that is set, when it says relative things. */
    private static function mocked_($time, $zone): ?string
    {
        if (self::$testNow === null || $time instanceof \DateTimeInterface || is_int($time) || is_float($time)) {
            return null;
        }
        $time = $time ?? 'now';
        if (is_string($time) && preg_match('/^@|^\d{4}-\d{2}-\d{2}$|^\d{4}-\d{2}-\d{2}[ T][\d:.]+(Z|[+-]\d{2}:?\d{2})?$/', trim($time)) === 1) {
            return null;
        }
        if (is_string($time) && preg_match('/\b(now|today|tomorrow|yesterday|midnight|noon|next|last|ago|first|day|week|month|year|hour|minute|second|monday|tuesday|wednesday|thursday|friday|saturday|sunday)\b|^[+-]\s*\d/i', $time) !== 1) {
            return null;
        }
        $base = new \DateTime(self::$testNow[0], new \DateTimeZone($zone?->getName() ?? self::$testNow[1]));
        if (strtolower(trim($time)) !== 'now') {
            $base = $base->modify($time);
        }

        return $base->format('Y-m-d H:i:s.u');
    }

    public function __construct($time = null, $timezone = null)
    {
        $zone = self::zone_($timezone);
        if (($mocked = self::mocked_($time, $zone)) !== null) {
            [$time, $zone] = [$mocked, $zone ?? new \DateTimeZone(self::$testNow[1])];
        }
        if ($time instanceof \DateTimeInterface) {
            [$time, $zone] = [$time->format('Y-m-d H:i:s.u'), $zone ?? $time->getTimezone()];
        } elseif (is_int($time) || is_float($time) || (is_string($time) && is_numeric($time) && preg_match('/^\d{1,14}$/', $time) !== 1)) {
            $time = "@{$time}";
        }
        try {
            parent::__construct($time ?? 'now', $zone);
        } catch (\Exception $exception) {
            throw new Exceptions\InvalidFormatException($exception->getMessage(), 0, $exception);
        }
    }
    private static function zone_($timezone): ?\DateTimeZone
    {
        if ($timezone === null || $timezone instanceof \DateTimeZone) {
            return $timezone;
        }
        try {
            return new \DateTimeZone(is_int($timezone) ? sprintf('%+03d:00', $timezone) : $timezone);
        } catch (\Exception $exception) {
            throw new Exceptions\InvalidTimeZoneException("Unknown or bad timezone ({$timezone})", 0, $exception);
        }
    }

    public static function now($timezone = null): static { return new static('now', $timezone); }
    public static function today($timezone = null): static { return new static('today', $timezone); }
    public static function tomorrow($timezone = null): static { return new static('tomorrow', $timezone); }
    public static function yesterday($timezone = null): static { return new static('yesterday', $timezone); }
    public static function parse($time = null, $timezone = null): static { return $time instanceof \DateTimeInterface && $timezone === null ? static::at_($time->iso_()) : new static($time, $timezone); }
    public static function make($time, $timezone = null): ?static { return $time === null ? null : static::parse($time, $timezone); }
    public static function instance(\DateTimeInterface $date): static { return static::at_($date->iso_()); }
    public static function create($year = 0, $month = 1, $day = 1, $hour = 0, $minute = 0, $second = 0, $timezone = null): static
    {
        $now = static::now($timezone);
        return $now->setDate((int) ($year ?? $now->year), (int) ($month ?? $now->month), (int) ($day ?? $now->day))->setTime((int) ($hour ?? $now->hour), (int) ($minute ?? $now->minute), (int) ($second ?? $now->second));
    }
    public static function createFromDate($year = null, $month = null, $day = null, $timezone = null): static { return static::create($year, $month, $day, null, null, null, $timezone); }
    public static function createMidnightDate($year = null, $month = null, $day = null, $timezone = null): static { return static::create($year, $month, $day, 0, 0, 0, $timezone); }
    public static function createFromFormat($format, $time, $timezone = null): static
    {
        $date = parent::createFromFormat($format, $time, self::zone_($timezone));
        return $date === false ? throw new Exceptions\InvalidFormatException('Not enough data available to satisfy format') : $date;
    }
    public static function createFromTimestamp(int|float|string $timestamp, $timezone = null): static { $date = static::at_(\TlaPhp\date('from_timestamp', '', $timestamp + 0)); return $timezone === null ? $date : $date->setTimezone($timezone); }
    public static function createFromTimestampMs($timestamp, $timezone = null): static { return static::createFromTimestamp($timestamp / 1000, $timezone); }
    public static function createFromTimestampUTC($timestamp): static { return static::createFromTimestamp($timestamp); }

    public function setTimezone($timezone): static { return parent::setTimezone(self::zone_($timezone)); }
    public function timezone($timezone): static { return $this->setTimezone($timezone); }
    public function tz($timezone = null) { return $timezone === null ? $this->timezoneName : $this->setTimezone($timezone); }
    public function utc(): static { return $this->setTimezone('UTC'); }
    public function shiftTimezone($timezone): static { return $this->to_((new static($this->format('Y-m-d H:i:s.u'), $timezone))->iso_()); }
    public function __toString(): string { return $this->format('Y-m-d H:i:s'); }
    public function jsonSerialize(): mixed { return $this->toISOString(); }
    public function toDateString(): string { return $this->format('Y-m-d'); }
    public function toTimeString(): string { return $this->format('H:i:s'); }
    public function toDateTimeString(): string { return $this->format('Y-m-d H:i:s'); }
    public function toIso8601String(): string { return $this->format('Y-m-d\TH:i:sP'); }
    public function toISOString(): string { return $this->copy()->setTimezone('UTC')->format('Y-m-d\TH:i:s.u\Z'); }
    public function toJSON(): string { return $this->toISOString(); }
    public function toIso8601ZuluString(): string { return $this->copy()->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'); }
    public function toDayDateTimeString(): string { return $this->format('D, M j, Y g:i A'); }
    public function toFormattedDateString(): string { return $this->format('M j, Y'); }
    public function toRfc3339String(): string { return $this->format('Y-m-d\TH:i:sP'); }
    public function toAtomString(): string { return $this->format('Y-m-d\TH:i:sP'); }
    public function toDateTimeImmutable(): \DateTimeImmutable { return \DateTimeImmutable::createFromInterface($this); }
    public function toImmutable(): CarbonImmutable { return CarbonImmutable::instance($this); }
    public function toMutable(): Carbon { return Carbon::instance($this); }
    public function getPreciseTimestamp($precision = 6): float { return round((float) $this->format('Uu') / 10 ** (6 - $precision)); }
    public function getTimestampMs(): int { return (int) $this->getPreciseTimestamp(3); }
    public function copy(): static { return clone $this; }

    /** In English, as Carbon says it: the first part that is not zero, or the first parts, of the years, months, weeks, days, hours, minutes and seconds between. */
    public function diffForHumans($other = null, $syntax = null, $short = false, $parts = 1, $options = null): string
    {
        $join = false;
        $skip = [];
        if (is_array($other)) {
            $given = $other;
            [$other, $syntax, $short, $parts, $options, $join] = [$given['other'] ?? null, $given['syntax'] ?? null, $given['short'] ?? false, $given['parts'] ?? 1, $given['options'] ?? null, $given['join'] ?? false];
            $skip = (array) ($given['skip'] ?? []);
        }
        if ($syntax === true) {
            $syntax = CarbonInterface::DIFF_ABSOLUTE;
        }
        $options ??= 0;
        $isNow = $other === null;
        $reference = $isNow ? static::now($this->getTimezone()) : static::instance($other);
        $syntax = $syntax === null || $syntax === false ? CarbonInterface::DIFF_RELATIVE_AUTO : $syntax;
        $isPast = $this <= $reference;
        $interval = $this->diff($reference, true);
        $units = [['y', 'year'], ['m', 'month'], ['w', 'week'], ['d', 'day'], ['h', 'hour'], ['i', 'minute'], ['s', 'second']];
        $values = ['y' => $interval->y, 'm' => $interval->m, 'w' => intdiv($interval->d, 7), 'd' => $interval->d % 7, 'h' => $interval->h, 'i' => $interval->i, 's' => $interval->s];
        $found = [];
        $lastAt = null;
        foreach ($units as $at => [$key, $name]) {
            if ($values[$key] > 0 && !in_array($name, $skip, true) && !in_array($name . 's', $skip, true)) {
                if (($options & CarbonInterface::SEQUENTIAL_PARTS_ONLY) !== 0 && $lastAt !== null && $at !== $lastAt + 1) {
                    break;
                }
                $found[] = [$values[$key], $name];
                $lastAt = $at;
                if (count($found) >= $parts) {
                    break;
                }
            }
        }
        $words = [];
        $short = $short === true;
        $names = $short ? ['year' => ['yr', 'yrs'], 'month' => ['mo', 'mos'], 'week' => ['w', 'w'], 'day' => ['d', 'd'], 'hour' => ['h', 'h'], 'minute' => ['m', 'm'], 'second' => ['s', 's']] : [];
        if ($found === []) {
            if (($options & CarbonInterface::JUST_NOW) !== 0 && $syntax !== CarbonInterface::DIFF_ABSOLUTE) {
                return 'just now';
            }
            $found = [[($options & CarbonInterface::NO_ZERO_DIFF) !== 0 ? 1 : 0, 'second']];
        }
        if ($syntax !== CarbonInterface::DIFF_ABSOLUTE && $isNow && count($found) === 1) {
            if (($options & CarbonInterface::TWO_DAY_WORDS) !== 0 && $found[0][1] === 'day' && $found[0][0] === 2 && $this->diff($reference, true)->d === 2) {
                return $isPast ? 'before yesterday' : 'after tomorrow';
            }
            if (($options & CarbonInterface::ONE_DAY_WORDS) !== 0 && $found[0][1] === 'day' && $found[0][0] === 1) {
                return $isPast ? 'yesterday' : 'tomorrow';
            }
        }
        foreach ($found as [$count, $name]) {
            $words[] = $short ? $count . ($count === 1 ? $names[$name][0] : $names[$name][1]) : $count . ' ' . $name . ($count === 1 ? '' : 's');
        }
        if ($join === true && count($words) > 1) {
            $last = array_pop($words);
            $text = implode(', ', $words) . ' and ' . $last;
        } else {
            $text = implode(is_string($join) ? $join : ' ', $words);
        }
        if ($syntax === CarbonInterface::DIFF_ABSOLUTE) {
            return $text;
        }
        $relativeToNow = $syntax === CarbonInterface::DIFF_RELATIVE_TO_NOW || ($syntax === CarbonInterface::DIFF_RELATIVE_AUTO && $isNow);

        return $relativeToNow ? ($isPast ? "{$text} ago" : "{$text} from now") : ($isPast ? "{$text} before" : "{$text} after");
    }
    public function from($other = null, $syntax = null, $short = false, $parts = 1, $options = null): string { return $this->diffForHumans($other, $syntax, $short, $parts, $options); }
    public function ago($syntax = null, $short = false, $parts = 1, $options = null): string { return $this->diffForHumans(null, $syntax, $short, $parts, $options); }
    public function fromNow($syntax = null, $short = false, $parts = 1, $options = null): string { return $this->diffForHumans(null, $syntax, $short, $parts, $options); }
    public function locale($locale = null) { return $locale === null ? 'en' : ($locale === 'en' || str_starts_with((string) $locale, 'en_') ? $this : \TlaPhp\unsupported("The language {$locale} of Carbon is not modelled: dates are in English")); }
    public function translatedFormat(string $format, $locale = null): string { return $this->format($format); }
    private static function ordinal_(int $number): string { return $number . (($number % 100 >= 11 && $number % 100 <= 13) ? 'th' : [1 => 'st', 2 => 'nd', 3 => 'rd'][$number % 10] ?? 'th'); }
    /** The week of the year as people count it in the United States: it begins on Sunday, and week 1 has the first of January. */
    private function usWeek_(): int
    {
        $sunday = $this->copy()->modify('-' . (int) $this->format('w') . ' days');
        if ((int) $sunday->copy()->modify('+6 days')->format('Y') > (int) $this->format('Y')) {
            return 1;
        }
        $jan1 = (int) (new \DateTime($this->format('Y') . '-01-01'))->format('w');

        return intdiv((int) $this->format('z') + $jan1, 7) + 1;
    }
    /** In English, with the tokens of Moment.js. */
    public function isoFormat($format = null): string
    {
        $formats = ['LTS' => 'h:mm:ss A', 'LT' => 'h:mm A', 'LLLL' => 'dddd, MMMM D, YYYY h:mm A', 'LLL' => 'MMMM D, YYYY h:mm A', 'LL' => 'MMMM D, YYYY', 'L' => 'MM/DD/YYYY', 'llll' => 'ddd, MMM D, YYYY h:mm A', 'lll' => 'MMM D, YYYY h:mm A', 'll' => 'MMM D, YYYY', 'l' => 'M/D/YYYY'];
        $format ??= 'YYYY-MM-DD\THH:mm:ssZ';
        $tokens = '/\[((?:[^\]]|\]\])*)\]|LTS|LT|LLLL|LLL|LL|L|llll|lll|ll|l|DDDD|DDDo|DDD|DD|Do|D|dddd|ddd|dd|do|d|Eo|E|eo|e|MMMM|MMM|MM|Mo|M|Qo|Q|WW|Wo|W|ww|wo|w|YYYY|YY|Y|yyyy|yyy|yy|yo|y|gggg|GGGG|gg|GG|HH|H|hh|h|kk|k|mm|m|ss|s|S{4,9}|SSS|SS|S|A|a|ZZ|Z|zz|z|X|x|NNNNN|NNNN|NNN|NN|N/';
        $format = preg_replace_callback($tokens, fn ($m) => isset($formats[$m[0]]) ? $formats[$m[0]] : $m[0], $format);
        $day = (int) $this->format('w');

        return preg_replace_callback($tokens, function ($match) use ($day) {
            if (isset($match[1]) && $match[0][0] === '[') {
                return $match[1];
            }

            return match ($match[0]) {
                'DDDD' => str_pad((string) ((int) $this->format('z') + 1), 3, '0', STR_PAD_LEFT),
                'DDDo' => self::ordinal_((int) $this->format('z') + 1),
                'DDD' => (string) ((int) $this->format('z') + 1),
                'DD' => $this->format('d'),
                'Do' => self::ordinal_((int) $this->format('j')),
                'D' => $this->format('j'),
                'dddd' => $this->format('l'),
                'ddd' => $this->format('D'),
                'dd' => substr($this->format('D'), 0, 2),
                'd', 'e' => (string) $day,
                'E' => $this->format('N'),
                'MMMM' => $this->format('F'),
                'MMM' => $this->format('M'),
                'MM' => $this->format('m'),
                'Mo' => self::ordinal_((int) $this->format('n')),
                'M' => $this->format('n'),
                'Qo' => self::ordinal_(intdiv((int) $this->format('n') + 2, 3)),
                'Q' => (string) intdiv((int) $this->format('n') + 2, 3),
                'WW' => $this->format('W'),
                'Wo' => self::ordinal_((int) $this->format('W')),
                'W' => (string) (int) $this->format('W'),
                'ww' => str_pad((string) $this->usWeek_(), 2, '0', STR_PAD_LEFT),
                'wo' => self::ordinal_($this->usWeek_()),
                'w' => (string) $this->usWeek_(),
                'YYYY' => $this->format('Y'),
                'YY' => $this->format('y'),
                'gggg' => $this->format('Y'),
                'GGGG' => $this->format('o'),
                'HH' => $this->format('H'),
                'H' => $this->format('G'),
                'hh' => $this->format('h'),
                'h' => $this->format('g'),
                'kk' => str_pad((string) ((int) $this->format('G') === 0 ? 24 : (int) $this->format('G')), 2, '0', STR_PAD_LEFT),
                'k' => (string) ((int) $this->format('G') === 0 ? 24 : (int) $this->format('G')),
                'mm' => $this->format('i'),
                'm' => (string) (int) $this->format('i'),
                'ss' => $this->format('s'),
                's' => (string) (int) $this->format('s'),
                'SSS' => $this->format('v'),
                'SS' => substr($this->format('v'), 0, 2),
                'S' => substr($this->format('v'), 0, 1),
                'A' => $this->format('A'),
                'a' => $this->format('a'),
                'ZZ' => str_replace(':', '', $this->format('P')),
                'Z' => $this->format('P'),
                'z' => $this->format('T'),
                'X' => $this->format('U'),
                'x' => $this->format('U') . $this->format('v'),
                'NN', 'N' => 'AD',
                default => \TlaPhp\unsupported("The token {$match[0]} of isoFormat() is not modelled"),
            };
        }, $format);
    }
    public function clone(): static { return clone $this; }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'year' => (int) $this->format('Y'),
            'month' => (int) $this->format('n'),
            'day' => (int) $this->format('j'),
            'hour' => (int) $this->format('G'),
            'minute' => (int) $this->format('i'),
            'second' => (int) $this->format('s'),
            'timestamp' => $this->getTimestamp(),
            'milli', 'millisecond' => (int) $this->format('v'),
            'micro', 'microsecond' => (int) $this->format('u'),
            'timezoneName', 'tzName' => $this->getTimezone()->getName(),
            'timezone', 'tz' => $this->getTimezone(),
            'offset' => $this->getOffset(),
            'quarter' => intdiv((int) $this->format('n') + 2, 3),
            'shortMonthName', 'shortEnglishMonth' => $this->format('M'),
            'shortDayName', 'shortEnglishDayOfWeek' => $this->format('D'),
            'weekOfYear', 'isoWeek' => (int) $this->format('W'),
            'dayOfWeekIso' => (int) $this->format('N'),
            'englishDayOfWeek', 'dayName' => $this->format('l'),
            'englishMonth', 'monthName' => $this->format('F'),
            'dayOfWeek' => (int) $this->format('w'),
            'dayOfYear' => (int) $this->format('z') + 1,
            'daysInMonth' => (int) $this->format('t'),
            default => \TlaPhp\unsupported("Carbon's \${$name} is not modelled"),
        };
    }
    public function __isset(string $name): bool { return in_array($name, ['year', 'month', 'day', 'hour', 'minute', 'second', 'timestamp', 'dayOfWeek', 'dayOfYear', 'daysInMonth'], true); }

    public function __call(string $name, array $arguments): mixed
    {
        if (preg_match('/^(add|sub)(Second|Minute|Hour|Day|Week|Month|Year|Weekday|Quarter|Decade)s?$/', $name, $match) === 1) {
            $amount = $arguments[0] ?? 1;
            return !is_numeric($amount) || (float) $amount === 0.0 ? $this : $this->move_(($match[1] === 'add' ? 1 : -1) * $amount, strtolower($match[2]));
        }
        if (preg_match('/^(add|sub)(Month|Year|Quarter)s?(NoOverflow|WithoutOverflow)$/', $name, $match) === 1) {
            $amount = ($match[1] === 'add' ? 1 : -1) * ($arguments[0] ?? 1) * ($match[2] === 'Quarter' ? 3 : 1);
            $day = (int) $this->format('j');
            $moved = $this->modify('first day of this month')->modify("{$amount} " . ($match[2] === 'Year' ? 'years' : 'months'));
            return $moved->setDate((int) $moved->format('Y'), (int) $moved->format('n'), min($day, (int) $moved->format('t')));
        }
        if (preg_match('/^diffIn(Microsecond|Millisecond|Second|Minute|Hour|Day|Week|Month|Quarter|Year)s$/', $name, $match) === 1) {
            return (float) $this->diffIn_($match[1], isset($arguments[0]) ? static::parse($arguments[0]) : static::now($this->getTimezone()), (bool) ($arguments[1] ?? false));
        }        \TlaPhp\unsupported("Carbon's {$name}() is not modelled");
    }

    private function move_(int|float|string $amount, string $unit): static
    {
        [$amount, $unit] = match ($unit) {
            'quarter' => [$amount * 3, 'month'],
            'decade' => [$amount * 10, 'year'],
            default => [$amount + 0, $unit],
        };
        $whole = (int) $amount;
        if ((float) $whole === (float) $amount) {
            return $this->modify("{$whole} {$unit}s");
        }
        $seconds = ['second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800][$unit] ?? \TlaPhp\unsupported("A part of a {$unit} is not modelled");
        $rest = (int) round(($amount - $whole) * $seconds * 1_000_000);
        return $this->modify("{$whole} {$unit}s")->modify("{$rest} microseconds");
    }
    /** How long it is from this date to that one, as Carbon 3 says it: with a sign, and with what is over as a fraction. */
    private function diffIn_(string $unit, $other, bool $isAbsolute): int|float
    {
        if (in_array($unit, ['Day', 'Week', 'Month', 'Quarter', 'Year'], true) && $this->timezoneName !== $other->timezoneName) {
            return $this->copy()->utc()->diffIn_($unit, $other->copy()->utc(), $isAbsolute);
        }
        $micros = ($other->getTimestamp() - $this->getTimestamp()) * 1_000_000 + $other->micro - $this->micro;
        $sign = $isAbsolute || $micros >= 0 ? 1 : -1;
        if (in_array($unit, ['Month', 'Quarter', 'Year'], true)) {
            [$start, $end] = $micros >= 0 ? [$this, $other] : [$other, $this];
            $diff = $start->diff($end);
            // The months are counted by their numbers, one less when the day of the month was not reached.
            $count = $unit === 'Year' ? $diff->y : ($end->year - $start->year) * 12 + $end->month - $start->month;
            $count -= $unit !== 'Year' && $count > 0 && $start->format('dHisu') > $end->format('dHisu') ? 1 : 0;
            $adding = $unit === 'Year' ? 'addYears' : 'addMonths';
            $floor = $start->copy()->{$adding}($count);
            if ($floor < $end) {
                $before = $floor->diffIn_('Day', $end, true);
                $count += $before / ($before + $end->diffIn_('Day', $start->copy()->{$adding}($count + 1), true));
            }
            return $sign * ($unit === 'Quarter' ? $count / 3 : $count);
        }
        if (($unit === 'Day' || $unit === 'Week') && $this->offset !== $other->offset) {
            \TlaPhp\unsupported('The days between two dates with a change of the clock between them are not modelled');
        }
        return $sign * abs($micros) / ['Microsecond' => 1, 'Millisecond' => 1000, 'Second' => 1_000_000, 'Minute' => 60_000_000, 'Hour' => 3_600_000_000, 'Day' => 86_400_000_000, 'Week' => 604_800_000_000][$unit];
    }

    public function add($unit, $value = 1): static
    {
        return $unit instanceof \DateInterval ? $this->to_(\TlaPhp\date('add_interval', $this->iso_, $unit->parts_())) : (is_string($unit) ? $this->modify("+{$unit}") : $this->modify("{$unit} {$value}"));
    }
    public function sub($unit, $value = 1): static
    {
        return $unit instanceof \DateInterval ? $this->to_(\TlaPhp\date('sub_interval', $this->iso_, $unit->parts_())) : (is_string($unit) ? $this->modify("-{$unit}") : $this->modify("-{$unit} {$value}"));
    }
    public function startOfDay(): static { return $this->setTime(0, 0); }
    public function endOfDay(): static { return $this->setTime(23, 59, 59, 999999); }
    public function startOfHour(): static { return $this->setTime((int) $this->format('G'), 0); }
    public function startOfMinute(): static { return $this->setTime((int) $this->format('G'), (int) $this->format('i')); }
    public function startOfMonth(): static { return $this->modify('first day of this month')->setTime(0, 0); }
    public function endOfMonth(): static { return $this->modify('last day of this month')->setTime(23, 59, 59, 999999); }
    public function endOfHour(): static { return $this->setTime((int) $this->format('G'), 59, 59, 999999); }
    public function endOfMinute(): static { return $this->setTime((int) $this->format('G'), (int) $this->format('i'), 59, 999999); }
    public function startOfSecond(): static { return $this->setTime((int) $this->format('G'), (int) $this->format('i'), (int) $this->format('s')); }
    public function startOfQuarter(): static { return $this->setDate((int) $this->format('Y'), $this->quarter * 3 - 2, 1)->setTime(0, 0); }
    public function endOfYear(): static { return $this->setDate((int) $this->format('Y'), 12, 31)->setTime(23, 59, 59, 999999); }
    public function endOfWeek(): static { return $this->modify('+' . (7 - (int) $this->format('N')) . ' days')->setTime(23, 59, 59, 999999); }
    public function setTimeFromTimeString(string $time): static { $parts = explode(':', $time); return $this->setTime((int) $parts[0], (int) ($parts[1] ?? 0), (int) ($parts[2] ?? 0)); }
    public function setTimeFrom($date): static { $date = static::parse($date); return $this->setTime($date->hour, $date->minute, $date->second, $date->micro); }
    public function startOfYear(): static { return $this->setDate((int) $this->format('Y'), 1, 1)->setTime(0, 0); }
    public function startOfWeek(): static { return $this->modify('-' . ((int) $this->format('N') - 1) . ' days')->setTime(0, 0); }
    public function isPast(): bool { return $this < static::now(); }
    public function isFuture(): bool { return $this > static::now(); }
    public function isToday(): bool { return $this->toDateString() === static::now($this->getTimezone())->toDateString(); }
    public function isYesterday(): bool { return $this->toDateString() === static::yesterday($this->getTimezone())->toDateString(); }
    public function isTomorrow(): bool { return $this->toDateString() === static::tomorrow($this->getTimezone())->toDateString(); }
    public function isSameDay($date): bool { return $this->toDateString() === static::parse($date)->toDateString(); }
    public function isWeekend(): bool { return (int) $this->format('N') >= 6; }
    public function isWeekday(): bool { return !$this->isWeekend(); }
    public function eq($date): bool { return $this == static::parse($date); }
    public function equalTo($date): bool { return $this->eq($date); }
    public function ne($date): bool { return !$this->eq($date); }
    public function gt($date): bool { return $this > static::parse($date); }
    public function greaterThan($date): bool { return $this->gt($date); }
    public function isAfter($date): bool { return $this->gt($date); }
    public function gte($date): bool { return $this >= static::parse($date); }
    public function greaterThanOrEqualTo($date): bool { return $this->gte($date); }
    public function lt($date): bool { return $this < static::parse($date); }
    public function lessThan($date): bool { return $this->lt($date); }
    public function isBefore($date): bool { return $this->lt($date); }
    public function lte($date): bool { return $this <= static::parse($date); }
    public function lessThanOrEqualTo($date): bool { return $this->lte($date); }
    public function between($from, $to, $equal = true): bool { return $equal ? $this->gte($from) && $this->lte($to) : $this->gt($from) && $this->lt($to); }
    public function min($date = null): static { $other = static::parse($date); return $this < $other ? $this : $other; }
    public function max($date = null): static { $other = static::parse($date); return $this > $other ? $this : $other; }
}

class Carbon extends \DateTime implements CarbonInterface
{
    use ModelledCarbon;
}

class CarbonImmutable extends \DateTimeImmutable implements CarbonInterface
{
    use ModelledCarbon;
}

namespace Carbon\Exceptions;

class InvalidFormatException extends \InvalidArgumentException {}
class InvalidTimeZoneException extends \InvalidArgumentException {}

<?php

/*
 * The classes of the intl extension that format and compare. Each keeps what it was told, and the class of PHP does the
 * work for every call: the answers are of the ICU of the PHP that runs `tla php`.
 */

namespace TlaPhp\Php {

/** An object of intl: its arguments, and what was set since. */
trait IntlObject
{
    private array $made_;
    private array $set_ = [];
    private int $errorCode_ = 0;
    private string $errorMessage_ = 'U_ZERO_ERROR';

    private function ask_(string $method, array $arguments = []): mixed
    {
        [$answer, $this->errorCode_, $this->errorMessage_] = \TlaPhp\intl(self::class . '::' . $method, $arguments, $this->made_, $this->set_);
        return $answer;
    }
    private function tell_(string $method, mixed ...$arguments): mixed
    {
        $answer = $this->ask_($method, $arguments);
        if ($answer !== false) {
            $this->set_[] = [$method, $arguments];
        }
        return $answer;
    }
    public function getErrorCode(): int { return $this->errorCode_; }
    public function getErrorMessage(): string { return $this->errorMessage_; }
}
}

namespace {

use TlaPhp\Php\IntlObject;

class IntlException extends Exception {}

class Locale
{
    const ACTUAL_LOCALE = 0, VALID_LOCALE = 1, DEFAULT_LOCALE = NULL, LANG_TAG = 'language', EXTLANG_TAG = 'extlang', SCRIPT_TAG = 'script', REGION_TAG = 'region', VARIANT_TAG = 'variant';
    const GRANDFATHERED_LANG_TAG = 'grandfathered', PRIVATE_TAG = 'private';
    private static ?string $default_ = null;
    public static function getDefault(): string { return self::$default_ ?? 'en_US_POSIX'; }
    public static function setDefault(string $locale): true { self::$default_ = \TlaPhp\intl('Locale::canonicalize', [$locale])[0] ?? $locale; return true; }
    public static function getPrimaryLanguage(string $locale): ?string { return \TlaPhp\intl('Locale::getPrimaryLanguage', [$locale])[0]; }
    public static function getScript(string $locale): ?string { return \TlaPhp\intl('Locale::getScript', [$locale])[0]; }
    public static function getRegion(string $locale): ?string { return \TlaPhp\intl('Locale::getRegion', [$locale])[0]; }
    public static function getKeywords(string $locale): array|false|null { return \TlaPhp\intl('Locale::getKeywords', [$locale])[0]; }
    public static function getDisplayScript(string $locale, ?string $displayLocale = null): string|false { return \TlaPhp\intl('Locale::getDisplayScript', [$locale, $displayLocale ?? self::getDefault()])[0]; }
    public static function getDisplayRegion(string $locale, ?string $displayLocale = null): string|false { return \TlaPhp\intl('Locale::getDisplayRegion', [$locale, $displayLocale ?? self::getDefault()])[0]; }
    public static function getDisplayName(string $locale, ?string $displayLocale = null): string|false { return \TlaPhp\intl('Locale::getDisplayName', [$locale, $displayLocale ?? self::getDefault()])[0]; }
    public static function getDisplayLanguage(string $locale, ?string $displayLocale = null): string|false { return \TlaPhp\intl('Locale::getDisplayLanguage', [$locale, $displayLocale ?? self::getDefault()])[0]; }
    public static function getDisplayVariant(string $locale, ?string $displayLocale = null): string|false { return \TlaPhp\intl('Locale::getDisplayVariant', [$locale, $displayLocale ?? self::getDefault()])[0]; }
    public static function composeLocale(array $subtags): string|false { return \TlaPhp\intl('Locale::composeLocale', [$subtags])[0]; }
    public static function parseLocale(string $locale): ?array { return \TlaPhp\intl('Locale::parseLocale', [$locale])[0]; }
    public static function getAllVariants(string $locale): ?array { return \TlaPhp\intl('Locale::getAllVariants', [$locale])[0]; }
    public static function filterMatches(string $languageTag, string $locale, bool $canonicalize = false): ?bool { return \TlaPhp\intl('Locale::filterMatches', [$languageTag, $locale, $canonicalize])[0]; }
    public static function lookup(array $languageTag, string $locale, bool $canonicalize = false, ?string $defaultLocale = null): ?string { return \TlaPhp\intl('Locale::lookup', [$languageTag, $locale, $canonicalize, $defaultLocale ?? self::getDefault()])[0]; }
    public static function canonicalize(string $locale): ?string { return \TlaPhp\intl('Locale::canonicalize', [$locale])[0]; }
    public static function acceptFromHttp(string $header): string|false { return \TlaPhp\intl('Locale::acceptFromHttp', [$header])[0]; }
    public static function isRightToLeft(string $locale): bool { return \TlaPhp\intl('Locale::isRightToLeft', [$locale])[0]; }
    public static function addLikelySubtags(string $locale): string|false { return \TlaPhp\intl('Locale::addLikelySubtags', [$locale])[0]; }
    public static function minimizeSubtags(string $locale): string|false { return \TlaPhp\intl('Locale::minimizeSubtags', [$locale])[0]; }
}

class NumberFormatter
{
    use IntlObject;
    const PATTERN_DECIMAL = 0, DECIMAL = 1, DECIMAL_COMPACT_SHORT = 14, DECIMAL_COMPACT_LONG = 15, CURRENCY = 2, PERCENT = 3, SCIENTIFIC = 4, SPELLOUT = 5;
    const ORDINAL = 6, DURATION = 7, PATTERN_RULEBASED = 9, IGNORE = 0, CURRENCY_ISO = 10, CURRENCY_PLURAL = 11, CURRENCY_ACCOUNTING = 12, CASH_CURRENCY = 13;
    const CURRENCY_STANDARD = 16, DEFAULT_STYLE = 1, ROUND_CEILING = 0, ROUND_FLOOR = 1, ROUND_DOWN = 2, ROUND_UP = 3, ROUND_TOWARD_ZERO = 2, ROUND_AWAY_FROM_ZERO = 3;
    const ROUND_HALFEVEN = 4, ROUND_HALFODD = 8, ROUND_HALFDOWN = 5, ROUND_HALFUP = 6, PAD_BEFORE_PREFIX = 0, PAD_AFTER_PREFIX = 1, PAD_BEFORE_SUFFIX = 2, PAD_AFTER_SUFFIX = 3;
    const PARSE_INT_ONLY = 0, GROUPING_USED = 1, DECIMAL_ALWAYS_SHOWN = 2, MAX_INTEGER_DIGITS = 3, MIN_INTEGER_DIGITS = 4, INTEGER_DIGITS = 5, MAX_FRACTION_DIGITS = 6, MIN_FRACTION_DIGITS = 7;
    const FRACTION_DIGITS = 8, MULTIPLIER = 9, GROUPING_SIZE = 10, ROUNDING_MODE = 11, ROUNDING_INCREMENT = 12, FORMAT_WIDTH = 13, PADDING_POSITION = 14, SECONDARY_GROUPING_SIZE = 15;
    const SIGNIFICANT_DIGITS_USED = 16, MIN_SIGNIFICANT_DIGITS = 17, MAX_SIGNIFICANT_DIGITS = 18, LENIENT_PARSE = 19, POSITIVE_PREFIX = 0, POSITIVE_SUFFIX = 1, NEGATIVE_PREFIX = 2, NEGATIVE_SUFFIX = 3;
    const PADDING_CHARACTER = 4, CURRENCY_CODE = 5, DEFAULT_RULESET = 6, PUBLIC_RULESETS = 7, DECIMAL_SEPARATOR_SYMBOL = 0, GROUPING_SEPARATOR_SYMBOL = 1, PATTERN_SEPARATOR_SYMBOL = 2, PERCENT_SYMBOL = 3;
    const ZERO_DIGIT_SYMBOL = 4, DIGIT_SYMBOL = 5, MINUS_SIGN_SYMBOL = 6, PLUS_SIGN_SYMBOL = 7, CURRENCY_SYMBOL = 8, INTL_CURRENCY_SYMBOL = 9, MONETARY_SEPARATOR_SYMBOL = 10, EXPONENTIAL_SYMBOL = 11;
    const PERMILL_SYMBOL = 12, PAD_ESCAPE_SYMBOL = 13, INFINITY_SYMBOL = 14, NAN_SYMBOL = 15, SIGNIFICANT_DIGIT_SYMBOL = 16, MONETARY_GROUPING_SEPARATOR_SYMBOL = 17, TYPE_DEFAULT = 0, TYPE_INT32 = 1;
    const TYPE_INT64 = 2, TYPE_DOUBLE = 3, TYPE_CURRENCY = 4;
    public function __construct(string $locale, int $style, ?string $pattern = null)
    {
        $this->made_ = [$locale === '' ? Locale::getDefault() : $locale, $style, $pattern];
        $this->ask_('getLocale');
    }
    public static function create(string $locale, int $style, ?string $pattern = null): ?NumberFormatter { return new static($locale, $style, $pattern); }
    public function format(int|float $num, int $type = self::TYPE_DEFAULT): string|false { return $this->ask_('format', [$num, $type]); }
    public function parse(string $string, int $type = self::TYPE_DOUBLE, &$offset = null): int|float|false
    {
        [$answer, $offset] = $this->ask_('parse', [$string, $type, $offset]);
        return $answer;
    }
    public function formatCurrency(float $amount, string $currency): string|false { return $this->ask_('formatCurrency', [$amount, $currency]); }
    public function parseCurrency(string $string, &$currency, &$offset = null): float|false
    {
        [$answer, $currency, $offset] = $this->ask_('parseCurrency', [$string, null, $offset]);
        return $answer;
    }
    public function setAttribute(int $attribute, int|float $value): bool { return $this->tell_('setAttribute', $attribute, $value); }
    public function getAttribute(int $attribute): int|float|false { return $this->ask_('getAttribute', [$attribute]); }
    public function setTextAttribute(int $attribute, string $value): bool { return $this->tell_('setTextAttribute', $attribute, $value); }
    public function getTextAttribute(int $attribute): string|false { return $this->ask_('getTextAttribute', [$attribute]); }
    public function setSymbol(int $symbol, string $value): bool { return $this->tell_('setSymbol', $symbol, $value); }
    public function getSymbol(int $symbol): string|false { return $this->ask_('getSymbol', [$symbol]); }
    public function setPattern(string $pattern): bool { return $this->tell_('setPattern', $pattern); }
    public function getPattern(): string|false { return $this->ask_('getPattern'); }
    public function getLocale(int $type = 0): string|false { return $this->ask_('getLocale', [$type]); }
}

class IntlDateFormatter
{
    use IntlObject;
    const FULL = 0, LONG = 1, MEDIUM = 2, SHORT = 3, NONE = -1, RELATIVE_FULL = 128, RELATIVE_LONG = 129, RELATIVE_MEDIUM = 130;
    const RELATIVE_SHORT = 131, PATTERN = -2, GREGORIAN = 1, TRADITIONAL = 0;
    public function __construct(?string $locale, int $dateType = self::FULL, int $timeType = self::FULL, $timezone = null, $calendar = null, ?string $pattern = null)
    {
        $this->made_ = [$locale === null || $locale === '' ? Locale::getDefault() : $locale, $dateType, $timeType, self::zone_($timezone), self::calendar_($calendar), $pattern];
        $this->ask_('getPattern');
    }
    public static function create(?string $locale, int $dateType = self::FULL, int $timeType = self::FULL, $timezone = null, $calendar = null, ?string $pattern = null): ?IntlDateFormatter { return new static($locale, $dateType, $timeType, $timezone, $calendar, $pattern); }
    private static function zone_(mixed $zone): string
    {
        $name = $zone instanceof DateTimeZone ? $zone->getName() : ($zone ?? date_default_timezone_get());
        // ICU writes what PHP calls +02:00 in another way.
        return preg_match('/^[+-]\d\d:\d\d$/', $name) === 1 ? "GMT{$name}" : $name;
    }
    private static function calendar_(mixed $calendar): ?int { return is_object($calendar) ? \TlaPhp\unsupported('An IntlCalendar is not modelled') : $calendar; }
    public function format($datetime): string|false { return $this->ask_('format', [$datetime instanceof DateTimeInterface ? (float) $datetime->format('U.v') : $datetime]); }
    public static function formatObject($datetime, $format = null, ?string $locale = null): string|false
    {
        $format ??= [self::MEDIUM, self::MEDIUM];
        $made = is_string($format) ? new self($locale, self::FULL, self::FULL, $datetime->getTimezone(), null, $format) : new self($locale, ...(is_array($format) ? $format : [$format, $format]), timezone: $datetime->getTimezone());
        return $made->format($datetime);
    }
    public function parse(string $string, &$offset = null): int|float|false
    {
        [$answer, $offset] = $this->ask_('parse', [$string, $offset]);
        return $answer;
    }
    public function localtime(string $string, &$offset = null): array|false
    {
        [$answer, $offset] = $this->ask_('localtime', [$string, $offset]);
        return $answer;
    }
    public function getDateType(): int|false { return $this->made_[1]; }
    public function getTimeType(): int|false { return $this->made_[2]; }
    public function getCalendar(): int|false { return $this->ask_('getCalendar'); }
    public function setCalendar($calendar): bool { return $this->tell_('setCalendar', self::calendar_($calendar)); }
    public function getTimeZoneId(): string|false { return $this->ask_('getTimeZoneId'); }
    public function setTimeZone($timezone): bool { return $this->tell_('setTimeZone', self::zone_($timezone)); }
    public function setPattern(string $pattern): bool { return $this->tell_('setPattern', $pattern); }
    public function getPattern(): string|false { return $this->ask_('getPattern'); }
    public function getLocale(int $type = 0): string|false { return $this->ask_('getLocale', [$type]); }
    public function setLenient(bool $lenient): void { $this->tell_('setLenient', $lenient); }
    public function isLenient(): bool { return $this->ask_('isLenient'); }
}

class MessageFormatter
{
    use IntlObject;
    public function __construct(string $locale, string $pattern)
    {
        $this->made_ = [$locale === '' ? Locale::getDefault() : $locale, $pattern];
        $this->ask_('getPattern');
    }
    public static function create(string $locale, string $pattern): ?MessageFormatter { return new static($locale, $pattern); }
    public function format(array $values): string|false { return $this->ask_('format', [array_map(fn ($value) => $value instanceof DateTimeInterface ? (float) $value->format('U.v') : (is_object($value) ? (string) $value : $value), $values)]); }
    public static function formatMessage(string $locale, string $pattern, array $values): string|false { return (new self($locale, $pattern))->format($values); }
    public function parse(string $string): array|false { return $this->ask_('parse', [$string]); }
    public static function parseMessage(string $locale, string $pattern, string $message): array|false { return (new self($locale, $pattern))->parse($message); }
    public function setPattern(string $pattern): bool { return $this->tell_('setPattern', $pattern); }
    public function getPattern(): string|false { return $this->ask_('getPattern'); }
    public function getLocale(): string { return $this->ask_('getLocale'); }
}

class Collator
{
    use IntlObject;
    const DEFAULT_VALUE = -1, PRIMARY = 0, SECONDARY = 1, TERTIARY = 2, DEFAULT_STRENGTH = 2, QUATERNARY = 3, IDENTICAL = 15, OFF = 16;
    const ON = 17, SHIFTED = 20, NON_IGNORABLE = 21, LOWER_FIRST = 24, UPPER_FIRST = 25, FRENCH_COLLATION = 0, ALTERNATE_HANDLING = 1, CASE_FIRST = 2;
    const CASE_LEVEL = 3, NORMALIZATION_MODE = 4, STRENGTH = 5, HIRAGANA_QUATERNARY_MODE = 6, NUMERIC_COLLATION = 7, SORT_REGULAR = 0, SORT_STRING = 1, SORT_NUMERIC = 2;
    public function __construct(string $locale) { $this->made_ = [$locale === '' ? Locale::getDefault() : $locale]; $this->ask_('getStrength'); }
    public static function create(string $locale): ?Collator { return new static($locale); }
    public function compare(string $string1, string $string2): int|false { return $this->ask_('compare', [$string1, $string2]); }
    public function sort(array &$array, int $flags = self::SORT_REGULAR): bool { [$answer, $array] = $this->ask_('sort', [$array, $flags]); return $answer; }
    public function asort(array &$array, int $flags = self::SORT_REGULAR): bool { [$answer, $array] = $this->ask_('asort', [$array, $flags]); return $answer; }
    public function sortWithSortKeys(array &$array): bool { [$answer, $array] = $this->ask_('sortWithSortKeys', [$array]); return $answer; }
    public function getAttribute(int $attribute): int|false { return $this->ask_('getAttribute', [$attribute]); }
    public function setAttribute(int $attribute, int $value): bool { return $this->tell_('setAttribute', $attribute, $value); }
    public function getStrength(): int { return $this->ask_('getStrength'); }
    public function setStrength(int $strength): true { return $this->tell_('setStrength', $strength); }
    public function getLocale(int $type): string|false { return $this->ask_('getLocale', [$type]); }
    public function getSortKey(string $string): string|false { return $this->ask_('getSortKey', [$string]); }
}

class Transliterator
{
    const FORWARD = 0, REVERSE = 1;
    public readonly string $id;
    private int $direction_ = self::FORWARD;
    private ?string $rules_ = null;
    final private function __construct() {}
    public static function create(string $id, int $direction = self::FORWARD): ?Transliterator { return self::make_($id, null, $direction); }
    public static function createFromRules(string $rules, int $direction = self::FORWARD): ?Transliterator { return self::make_(null, $rules, $direction); }
    private static function make_(?string $id, ?string $rules, int $direction): ?Transliterator
    {
        $known = \TlaPhp\intl('Transliterator::id', [$id, $rules, $direction])[0];
        if ($known === null) {
            return null;
        }
        $made = new self();
        [$made->id, $made->rules_, $made->direction_] = [$known, $rules, $direction];
        return $made;
    }
    public function transliterate(string $string, int $start = 0, int $end = -1): string|false { return \TlaPhp\intl('Transliterator::transliterate', [$string, $start, $end], [$this->rules_ === null ? $this->id : null, $this->rules_, $this->direction_])[0]; }
    public static function listIDs(): array|false { return \TlaPhp\intl('Transliterator::listIDs', [])[0]; }
}

function locale_get_default(): string { return Locale::getDefault(); }
function locale_set_default(string $locale): true { return Locale::setDefault($locale); }
function numfmt_create(string $locale, int $style, ?string $pattern = null): ?NumberFormatter { return new NumberFormatter($locale, $style, $pattern); }
function numfmt_format(NumberFormatter $formatter, int|float $num, int $type = NumberFormatter::TYPE_DEFAULT): string|false { return $formatter->format($num, $type); }
function numfmt_format_currency(NumberFormatter $formatter, float $amount, string $currency): string|false { return $formatter->formatCurrency($amount, $currency); }
function datefmt_create(?string $locale, int $dateType = 0, int $timeType = 0, $timezone = null, $calendar = null, ?string $pattern = null): ?IntlDateFormatter { return new IntlDateFormatter($locale, $dateType, $timeType, $timezone, $calendar, $pattern); }
function datefmt_format(IntlDateFormatter $formatter, $datetime): string|false { return $formatter->format($datetime); }
function msgfmt_format_message(string $locale, string $pattern, array $values): string|false { return MessageFormatter::formatMessage($locale, $pattern, $values); }
function transliterator_create(string $id, int $direction = 0): ?Transliterator { return Transliterator::create($id, $direction); }
function transliterator_transliterate(Transliterator|string $transliterator, string $string, int $start = 0, int $end = -1): string|false { return (is_string($transliterator) ? Transliterator::create($transliterator) : $transliterator)->transliterate($string, $start, $end); }
function intl_is_failure(int $errorCode): bool { return $errorCode > 0; }
function intl_error_name(int $errorCode): string { return \TlaPhp\intl('error_name', [$errorCode])[0]; }
}

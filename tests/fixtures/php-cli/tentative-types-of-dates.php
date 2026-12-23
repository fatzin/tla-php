<?php

// Classes of PHP that only have suggested return types.

class A extends DateTime { function modify(string $m) { return false; } }
class B extends DateTimeZone { static function listIdentifiers(int $timezoneGroup = DateTimeZone::ALL, ?string $countryCode = null): string { return ''; } }
class C extends DateTime { #[ReturnTypeWillChange] function getTimezone() { return 1; } }
var_dump((new A)->modify('x'), B::listIdentifiers(), (new C)->getTimezone());

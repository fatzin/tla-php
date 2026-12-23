<?php

declare(strict_types=1);

namespace Queries;

/** parse_str(), and the names of UTC, which depend on how a date was written. */

class Query
{
    public array $all = [];
    public function read(string $text): array
    {
        parse_str($text, $this->all);
        return $this->all;
    }
}

function show(mixed ...$values): void
{
    echo json_encode($values), "\n";
}

function main(): void
{
    parse_str('a=1&b[]=2&b[]=3&c[x][y]=z&d.e=5&f+g=h%20i&a=9', $q); show($q);
    parse_str('', $r); show($r);
    show((new Query())->read('k=v&l'));
    $d = new \DateTimeImmutable('2024-01-01 10:00:00'); show($d->getTimezone()->getName(), $d->format('e T P O'));
    $d = new \DateTimeImmutable('2024-01-01 10:00:00+00:00'); show($d->getTimezone()->getName(), $d->format('e T P O'));
    $d = new \DateTimeImmutable('2024-01-01 10:00:00 UTC'); show($d->getTimezone()->getName(), $d->format('e T P O'));
    $d = new \DateTimeImmutable('2024-01-01T10:00:00Z'); show($d->getTimezone()->getName(), $d->format('e T P O'));
    $d = new \DateTimeImmutable('@86400'); show($d->getTimezone()->getName(), $d->format('e T P O'));
    $d = (new \DateTimeImmutable('2024-01-01 10:00:00'))->setTimestamp(86400); show($d->getTimezone()->getName());
    $d = \DateTimeImmutable::createFromInterface(new \DateTime('2024-01-01 10:00:00', new \DateTimeZone('UTC'))); show($d->getTimezone()->getName(), $d->format('e T'));
    $d = \DateTimeImmutable::createFromFormat('U', '86400'); show($d->getTimezone()->getName(), $d->format('e T'));
    $d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2024-01-01 00:00:00'); show($d->getTimezone()->getName(), $d->format('e T'));
    $d = \DateTimeImmutable::createFromFormat(DATE_ATOM, '2024-01-01T00:00:00+00:00'); show($d->getTimezone()->getName(), $d->format('e T'));
    $d = \DateTimeImmutable::createFromMutable(new \DateTime('2024-01-01 10:00:00')); show($d->getTimezone()->getName(), $d == new \DateTimeImmutable('2024-01-01 10:00:00+00:00'));
    $d = $d->modify('+1 day'); show($d->getTimezone()->getName()); $d = $d->add(new \DateInterval('P1D')); show($d->getTimezone()->getName());
    show((new \DateTimeZone('utc'))->getName(), (new \DateTimeZone('+00:00'))->getName(), (new \DateTimeZone('Z'))->getName());
    $d = (new \DateTimeImmutable('2024-01-01 10:00:00'))->setTimezone(new \DateTimeZone('+00:00')); show($d->getTimezone()->getName(), $d->format('e T P'));
}

<?php

declare(strict_types=1);

// Dates with a time zone: the interpreter keeps them as text and has to give what PHP gives.

function show(DateTimeInterface $date): void
{
    echo $date->format('Y-m-d H:i:s.u P e T'), ' ', $date->getTimestamp(), ' ', $date->getTimezone()->getName(), ' ', $date->getOffset(), "\n";
}

function main(): void
{
    $paris = new DateTimeZone('Europe/Paris');
    $summer = new DateTimeImmutable('2026-03-28 12:00', $paris);
    show($summer);
    show($summer->modify('+1 day'));
    show($summer->modify('+24 hours'));
    show($summer->add(new DateInterval('P1DT1H')));
    show($summer->setTimezone(new DateTimeZone('UTC')));
    show($summer->setTimezone(new DateTimeZone('+05:30')));
    show($summer->setTimestamp(0));
    show($summer->setDate(2026, 7, 1)->setTime(2, 30));
    // The hour that comes twice, told apart by the moment.
    $twice = new DateTimeImmutable('2026-10-25 00:30:00', new DateTimeZone('UTC'));
    show($twice->setTimezone($paris));
    show($twice->modify('+1 hour')->setTimezone($paris));
    show($twice->setTimezone($paris)->modify('+1 hour'));
    show(new DateTimeImmutable('2026-01-01T10:00:00+02:00', $paris));
    show(new DateTimeImmutable('2026-01-01T10:00:00Z'));
    show(new DateTimeImmutable('2026-01-01 10:00 America/Sao_Paulo'));
    show(new DateTimeImmutable('@86400'));
    show(DateTimeImmutable::createFromFormat('Y-m-d H:i', '2026-02-03 04:05', $paris));
    show(DateTimeImmutable::createFromFormat('!Y-m-d', '2026-02-03'));
    $mutable = new DateTime('2026-05-06 07:08:09.123456', new DateTimeZone('America/Sao_Paulo'));
    $mutable->setTimezone($paris);
    show($mutable);
    echo json_encode([$mutable == new DateTimeImmutable('2026-05-06 12:08:09.123456', $paris), $summer < $mutable]), "\n";
    echo $summer->diff($summer->modify('+2 days'))->format('%R %a %d %h'), "\n";
    try {
        new DateTimeZone('Nowhere/City');
    } catch (Exception $error) {
        echo $error::class, ': ', $error->getMessage(), "\n";
    }
}

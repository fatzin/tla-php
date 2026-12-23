<?php
date_default_timezone_set('America/Sao_Paulo'); echo date_default_timezone_get(), date(' c T', 0), ' ', mktime(1,2,3,4,5,2020), ' ', idate('H', 3600), ' ', getdate(0)['hours'], ' ', localtime(0)[2], ' ', gmdate('H', 0), "\n";
$d = new DateTime('2020-01-02 03:04'); echo $d->format('c e'), ' ', $d->getTimestamp(), ' ', strtotime('2020-01-02'), "\n"; echo (new DateTime('@5'))->format('c'), DateTime::createFromFormat('Y-m-d H:i', '2021-01-01 10:00')->format('c'), "\n";

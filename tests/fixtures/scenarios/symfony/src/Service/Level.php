<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

/** Lets an entity say in which transaction its callbacks run. */
final class Level
{
    public static ?Connection $db = null;
}

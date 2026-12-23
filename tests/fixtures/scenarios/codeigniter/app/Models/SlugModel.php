<?php

namespace App\Models;

use CodeIgniter\Model;

/** A unique key and a counter; no timestamps, no soft deletes. */
class SlugModel extends Model
{
    protected $table = 'slugs';
    protected $allowedFields = ['slug', 'hits'];
}

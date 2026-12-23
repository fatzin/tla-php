<?php

namespace App\Models;

use CodeIgniter\Model;

/** The same table as SlugModel, with the rule is_unique (a query before the write). */
class UniqueSlugModel extends Model
{
    protected $table = 'slugs';
    protected $allowedFields = ['slug', 'hits'];
    protected $validationRules = ['slug' => 'required|is_unique[slugs.slug,id,{id}]'];
}

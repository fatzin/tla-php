<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LooseCounter extends Model
{
    public $timestamps = false;

    protected $table = 'loose_counters';

    protected $guarded = [];
}

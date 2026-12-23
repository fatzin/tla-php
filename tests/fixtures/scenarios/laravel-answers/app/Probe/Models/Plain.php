<?php

namespace App\Probe\Models;

use Illuminate\Database\Eloquent\Model;

class Plain extends Model
{
    protected $table = 'items';

    protected $fillable = ['name', 'qty'];
}

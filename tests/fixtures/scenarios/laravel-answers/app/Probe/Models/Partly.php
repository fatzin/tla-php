<?php

namespace App\Probe\Models;

use Illuminate\Database\Eloquent\Model;

/** A guarded list, and not the guarded star. */
class Partly extends Model
{
    protected $table = 'items';

    protected $guarded = ['qty'];
}

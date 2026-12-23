<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    protected $guarded = [];

    protected $touches = ['show'];

    public function show()
    {
        return $this->belongsTo(Show::class);
    }
}

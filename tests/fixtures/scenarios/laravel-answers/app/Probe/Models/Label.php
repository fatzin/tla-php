<?php

namespace App\Probe\Models;

use Illuminate\Database\Eloquent\Model;

class Label extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function items()
    {
        return $this->belongsToMany(Item::class)->withPivot('rank');
    }
}

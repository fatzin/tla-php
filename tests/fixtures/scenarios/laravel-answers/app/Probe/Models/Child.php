<?php

namespace App\Probe\Models;

use Illuminate\Database\Eloquent\Model;

class Child extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $touches = ['item'];

    public function item()
    {
        return $this->belongsTo(Item::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Show extends Model
{
    protected $guarded = [];

    /** Names that the stand-in of Eloquent uses for itself must stay free for the application. */
    public function scopeRows($query, string $title)
    {
        return $query->where('title', $title);
    }

    public function fire(): string
    {
        return "{$this->title} is over";
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }
}

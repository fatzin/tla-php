<?php

namespace App\Probe\Models;

use Illuminate\Database\Eloquent\Model;
use TlaPhp\Php\Model as World;

class Item extends Model
{
    protected $guarded = [];

    protected $casts = ['meta' => 'array', 'active' => 'boolean', 'price' => 'decimal:2', 'qty' => 'integer', 'seen_at' => 'datetime'];

    protected static function booted(): void
    {
        foreach (['retrieved', 'creating', 'created', 'updating', 'updated', 'saving', 'saved', 'deleting', 'deleted'] as $event) {
            static::$event(function (Item $item) use ($event) {
                World::record('ev', $event . ':' . $item->name);
            });
        }
    }

    public function children()
    {
        return $this->hasMany(Child::class);
    }

    public function labels()
    {
        return $this->belongsToMany(Label::class)->withPivot('rank');
    }
}

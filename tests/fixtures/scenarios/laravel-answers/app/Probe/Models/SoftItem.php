<?php

namespace App\Probe\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use TlaPhp\Php\Model as World;

class SoftItem extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected static function booted(): void
    {
        foreach (['creating', 'created', 'updating', 'updated', 'saving', 'saved', 'deleting', 'deleted', 'restoring', 'restored'] as $event) {
            static::$event(function (SoftItem $item) use ($event) {
                World::record('ev', $event . ':' . $item->name);
            });
        }
    }
}

<?php

namespace App\Probe\Models;

use Illuminate\Database\Eloquent\Model;
use TlaPhp\Php\Model as World;

/** Listeners that stop the operation, and the order in which the others hear about it. */
class Haltable extends Model
{
    protected $table = 'items';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saving(function (Haltable $item) {
            World::record('ev', 'saving:' . $item->name);

            return $item->name === 'nosave' ? false : null;
        });
        static::creating(function (Haltable $item) {
            World::record('ev', 'creating:' . $item->name);

            return $item->name === 'nocreate' ? false : null;
        });
        static::updating(function (Haltable $item) {
            World::record('ev', 'updating:' . $item->name);

            return $item->name === 'noupdate' ? false : null;
        });
        static::deleting(function (Haltable $item) {
            World::record('ev', 'deleting:' . $item->name);

            return $item->name === 'nodelete' ? false : null;
        });
        static::saved(function (Haltable $item) {
            World::record('ev', 'saved:' . $item->name);
        });
        static::created(function (Haltable $item) {
            World::record('ev', 'created:' . $item->name);

            return false;
        });
        static::deleted(function (Haltable $item) {
            World::record('ev', 'deleted:' . $item->name);
        });
    }
}

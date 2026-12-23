<?php

namespace App\Probe\Models;

use App\Probe\Observers\AfterCommitInterface;
use App\Probe\Observers\AfterCommitProperty;
use App\Probe\Observers\Immediate;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;

#[ObservedBy([Immediate::class, AfterCommitProperty::class, AfterCommitInterface::class])]
class Observed extends Model
{
    protected $table = 'items';

    protected $guarded = [];
}

<?php
namespace App\Models;
use Illuminate\Database\Eloquent\{Model, SoftDeletes};
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};
class Order extends Model
{
    use SoftDeletes;
    protected $guarded = [];
    protected $attributes = ['status' => 'new'];
    protected function casts(): array { return ['paid_at' => 'datetime', 'total' => 'decimal:2']; }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function lines(): HasMany { return $this->hasMany(Line::class); }
}

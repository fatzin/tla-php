<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
class Product extends Model
{
    protected $guarded = [];
    protected $casts = ['price' => 'decimal:2'];
    protected function name(): Attribute { return Attribute::make(get: fn (string $value) => ucfirst($value), set: fn (string $value) => strtolower($value)); }
    public function lines(): HasMany { return $this->hasMany(Line::class); }
}

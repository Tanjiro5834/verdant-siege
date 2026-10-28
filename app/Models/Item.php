<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Item extends Model
{
    protected $fillable = [
        'item_key', 'item_type', 'name', 'description', 'emoji',
        'coin_price', 'gem_price', 'is_available', 'is_limited',
    ];

    protected function casts(): array{
        return ['is_available' => 'boolean', 'is_limited' => 'boolean'];
    }
}

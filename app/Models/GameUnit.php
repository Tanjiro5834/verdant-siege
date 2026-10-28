<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GameUnit extends Model
{
    public $timestamps = false;
    protected $fillable = ['unit_key', 'side', 'row_pos', 'col_pos', 'hp', 'max_hp', 'is_alive', 'placed_at_turn'];

    protected function casts(): array{
        return ['is_alive' => 'boolean'];
    }

    public function game(): BelongsTo{
        return $this->belongsTo(Game::class);
    }
}

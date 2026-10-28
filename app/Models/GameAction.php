<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GameAction extends Model
{
    public $timestamps = false;   // created_at is set by the DB (useCurrent)

    protected $fillable = ['turn_number', 'action_type', 'actor_side', 'payload'];

    protected function casts(): array{
        return ['payload' => 'array', 'created_at' => 'datetime'];
    }

    public function game(): BelongsTo{
        return $this->belongsTo(Game::class);
    }
}

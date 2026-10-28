<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MatchHistory extends Model
{
    protected $table = 'match_history';
    public $timestamps = false;

    protected $fillable = ['game_id', 'user_id', 'opponent_id', 'side', 'result', 'elo_change', 'elo_after', 'duration_secs'];

    protected function casts(): array {
        return ['played_at' => 'datetime'];
    }

    public function game(): BelongsTo     { return $this->belongsTo(Game::class); }
    public function user(): BelongsTo     { return $this->belongsTo(User::class); }
    public function opponent(): BelongsTo { return $this->belongsTo(User::class, 'opponent_id'); }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Game extends Model
{
    protected $fillable = ['mode', 'status', 'plant_player_id', 'zombie_player_id', 'map', 'max_waves'];

    protected function casts(): array{
        return ['started_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    protected static function booted(): void{
        static::creating(fn (Game $game) => $game->match_uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string{
        return 'match_uuid';   // /games/{uuid} instead of /games/{id}
    }

    public function plantPlayer(): BelongsTo  { return $this->belongsTo(User::class, 'plant_player_id'); }
    public function zombiePlayer(): BelongsTo { return $this->belongsTo(User::class, 'zombie_player_id'); }
    public function units(): HasMany          { return $this->hasMany(GameUnit::class); }
    public function actions(): HasMany        { return $this->hasMany(GameAction::class); }
    public function history(): HasMany        { return $this->hasMany(MatchHistory::class); }
}

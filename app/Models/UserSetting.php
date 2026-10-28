<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UserSetting extends Model
{
    protected $primaryKey = 'user_id';
    public $incrementing = false;

    protected $fillable = ['sound_enabled', 'music_enabled', 'effects_enabled', 'language'];

    protected function casts(): array{
        return [
            'sound_enabled' => 'boolean',
            'music_enabled' => 'boolean',
            'effects_enabled' => 'boolean'
        ];
    }

    public function user(): BelongsTo{
        return $this->belongsTo(User::class);
    }
}

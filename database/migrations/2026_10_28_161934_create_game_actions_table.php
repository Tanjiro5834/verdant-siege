<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('game_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('turn_number');
            $table->enum('action_type', [
                'place_unit', 'remove_unit', 'attack', 'zombie_move',
                'wave_start', 'base_damage', 'end_turn', 'surrender',
            ]);
            $table->enum('actor_side', ['plants', 'zombies']);
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->useCurrent();   // append-only, no updated_at

            $table->index(['game_id', 'turn_number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('game_actions');
    }
};

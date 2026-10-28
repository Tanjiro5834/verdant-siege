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
        Schema::create('games', function (Blueprint $table) {
            $table->id();
            $table->uuid('match_uuid')->unique();
            $table->enum('mode', ['casual', 'ranked', 'ai'])->default('casual');
            $table->enum('status', ['waiting', 'active', 'completed', 'abandoned'])->default('waiting')->index();

            // NULL = AI
            $table->foreignId('plant_player_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('zombie_player_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('winner_side', ['plants', 'zombies', 'draw'])->nullable();

            $table->string('map', 50)->default('sunflower_fields');
            $table->unsignedTinyInteger('max_waves')->default(5);
            $table->unsignedTinyInteger('current_wave')->default(1);
            $table->enum('current_turn', ['plants', 'zombies'])->default('plants');
            $table->unsignedInteger('turn_number')->default(1);

            $table->smallInteger('initial_sun')->default(150);
            $table->smallInteger('initial_brain')->default(5);

            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('duration_secs')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('games');
    }
};

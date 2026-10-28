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
        Schema::create('match_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opponent_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('side', ['plants', 'zombies']);
            $table->enum('result', ['win', 'loss', 'draw']);
            $table->smallInteger('elo_change');   // signed: +18 / -12
            $table->unsignedInteger('elo_after');
            $table->unsignedInteger('duration_secs')->nullable();
            $table->timestamp('played_at')->useCurrent();

            $table->index(['user_id', 'played_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('match_history');
    }
};

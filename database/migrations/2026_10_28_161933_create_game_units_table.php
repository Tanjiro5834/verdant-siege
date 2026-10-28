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
        Schema::create('game_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->string('unit_key', 50);
            $table->enum('side', ['plants', 'zombies']);
            $table->unsignedTinyInteger('row_pos');   // 0-4
            $table->unsignedTinyInteger('col_pos');   // 0-8
            $table->smallInteger('hp');
            $table->smallInteger('max_hp');
            $table->boolean('is_alive')->default(true);
            $table->unsignedInteger('placed_at_turn')->default(1);

            $table->unique(['game_id', 'row_pos', 'col_pos']);   // one unit per cell
            $table->index(['game_id', 'is_alive']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('game_units');
    }
};

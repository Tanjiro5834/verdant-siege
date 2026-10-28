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
       Schema::create('leaderboard_snapshot', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('rank_position')->index();
            $table->string('username', 50);
            $table->unsignedInteger('elo_rating');
            $table->unsignedInteger('wins');
            $table->unsignedInteger('losses');
            $table->decimal('win_rate', 5, 2);
            $table->timestamp('snapshot_at')->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('leaderboard_snapshot');
    }
};

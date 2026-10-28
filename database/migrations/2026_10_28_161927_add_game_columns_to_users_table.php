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
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 50)->nullable()->unique();
            $table->text('bio')->nullable();
            $table->string('avatar_url')->nullable();
            $table->string('favorite_unit', 50)->nullable();

            // Ranked stats
            $table->unsignedInteger('elo_rating')->default(1200)->index();
            $table->unsignedInteger('total_matches')->default(0);
            $table->unsignedInteger('wins')->default(0);
            $table->unsignedInteger('losses')->default(0);
            $table->unsignedInteger('draws')->default(0);
            $table->smallInteger('current_streak')->default(0);
            $table->smallInteger('best_streak')->default(0);

            // Economy
            $table->unsignedInteger('coins')->default(500);
            $table->unsignedInteger('gems')->default(0);
            $table->unsignedInteger('total_coins_earned')->default(0);
            $table->unsignedInteger('total_gems_earned')->default(0);

            // Account status
            $table->boolean('is_active')->default(true)->index();
            $table->boolean('is_banned')->default(false);
            $table->text('ban_reason')->nullable();
            $table->timestamp('ban_expires_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_ip', 45)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'username', 'bio', 'avatar_url', 'favorite_unit',
                'elo_rating', 'total_matches', 'wins', 'losses', 'draws',
                'current_streak', 'best_streak', 'coins', 'gems',
                'total_coins_earned', 'total_gems_earned', 'is_active',
                'is_banned', 'ban_reason', 'ban_expires_at', 'last_login_at', 'last_ip',
            ]);
        });
    }
};

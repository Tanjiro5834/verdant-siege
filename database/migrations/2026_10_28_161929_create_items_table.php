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
        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->string('item_key', 80)->unique();
            $table->enum('item_type', ['skin', 'boost', 'consumable', 'cosmetic', 'battle_pass'])->index();
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->string('emoji', 10)->nullable();
            $table->unsignedInteger('coin_price')->default(0);
            $table->unsignedInteger('gem_price')->default(0);
            $table->boolean('is_available')->default(true)->index();
            $table->boolean('is_limited')->default(false);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('items');
    }
};

<?php

namespace Database\Seeders;

use App\Models\Item;  
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class ItemSeeder extends Seeder{
    public function run(): void{
        $items = [
            ['item_key' => 'boost_xp_2x',          'item_type' => 'boost',       'name' => 'XP Boost 2×',      'emoji' => '🚀', 'coin_price' => 500,  'gem_price' => 0,   'description' => '1 hour XP multiplier'],
            ['item_key' => 'skin_zombie_classic',  'item_type' => 'skin',        'name' => 'Zombie Skin',      'emoji' => '🧟', 'coin_price' => 1200, 'gem_price' => 0,   'description' => 'Classic zombie avatar frame'],
            ['item_key' => 'consumable_sun_500',   'item_type' => 'consumable',  'name' => 'Sun Pack',         'emoji' => '☀️', 'coin_price' => 300,  'gem_price' => 0,   'description' => '+500 in-game suns at match start'],
            ['item_key' => 'battle_pass_s4',       'item_type' => 'battle_pass', 'name' => 'Battle Pass S4',   'emoji' => '🌿', 'coin_price' => 2500, 'gem_price' => 0,   'description' => 'Season 4 battle pass with 50 tiers'],
            ['item_key' => 'skin_plant_gold',      'item_type' => 'cosmetic',    'name' => 'Gold Plant Frame', 'emoji' => '🌻', 'coin_price' => 0,    'gem_price' => 150, 'description' => 'Premium gold border for plant units'],
            ['item_key' => 'skin_zombie_cone',     'item_type' => 'skin',        'name' => 'Cone Head Pack',   'emoji' => '🎃', 'coin_price' => 800,  'gem_price' => 0,   'description' => 'Cone zombie skin variants'],
            ['item_key' => 'boost_brain_2x',       'item_type' => 'boost',       'name' => 'Brain Boost 2×',   'emoji' => '💀', 'coin_price' => 500,  'gem_price' => 0,   'description' => '1 hour Brain regen multiplier'],
            ['item_key' => 'cosmetic_board_night', 'item_type' => 'cosmetic',    'name' => 'Night Board Skin', 'emoji' => '🌙', 'coin_price' => 0,    'gem_price' => 200, 'description' => 'Dark graveyard board theme'],
        ];

        foreach ($items as $item) {
            Item::updateOrCreate(['item_key' => $item['item_key']], $item);
        }
    }
}

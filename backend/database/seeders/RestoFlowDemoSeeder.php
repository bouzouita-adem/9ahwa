<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RestoFlowDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('Local only');
        }
        $demoPassword = env('RESTOFLOW_DEMO_PASSWORD');
        if ($demoPassword !== null && (! is_string($demoPassword) || strlen($demoPassword) < 16 || strlen($demoPassword) > 128)) {
            throw new \RuntimeException('The local demo password must contain between 16 and 128 bytes.');
        }

        DB::transaction(function () use ($demoPassword) {
            foreach (['moka' => 'Moka Café', 'roma' => 'Roma Pizza'] as $slug => $name) {
                $id = DB::table('restaurants')->where('slug', $slug)->value('id');
                if (! $id) {
                    $id = DB::table('restaurants')->insertGetId([
                        'slug' => $slug, 'name' => $name, 'sync_uuid' => (string) Str::uuid(),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $cat = DB::table('menu_categories')->insertGetId(['restaurant_id' => $id, 'name' => $slug === 'moka' ? 'Café & gourmandises' : 'Pizzas']);
                    foreach ($slug === 'moka' ? ['Espresso' => 3000, 'Cappuccino' => 6500, 'Croissant' => 3000] : ['Margherita' => 18000, 'Quatre fromages' => 24000] as $p => $price) {
                        DB::table('menu_products')->insert([
                            'restaurant_id' => $id, 'category_id' => $cat, 'name' => $p,
                            'price_millimes' => $price, 'sync_uuid' => (string) Str::uuid(),
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                    for ($i = 1; $i <= 3; $i++) {
                        DB::table('dining_tables')->insert(['restaurant_id' => $id, 'name' => 'Table '.$i, 'qr_token' => Str::random(48), 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
                if (! DB::table('cash_drawers')->where('restaurant_id', $id)->exists()) {
                    DB::table('cash_drawers')->insert(['restaurant_id' => $id, 'name' => 'Caisse principale', 'is_default' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
                }
                $this->account($slug.'@restoflow.test', $name, 'owner', $id, $demoPassword);
            }
            $this->account('admin@restoflow.test', 'Super Admin', 'super_admin', null, $demoPassword);
        });
    }

    private function account(string $email, string $name, string $role, ?int $id, ?string $demoPassword): void
    {
        if (DB::table('users')->where('email', $email)->exists()) {
            $this->command->info("Existing account: $email (password unchanged)");

            return;
        }
        $password = $demoPassword ?? Str::random(40);
        DB::table('users')->insert(['email' => $email, 'name' => $name, 'role' => $role, 'restaurant_id' => $id, 'password' => Hash::make($password), 'created_at' => now(), 'updated_at' => now()]);
        $this->command->info("Created local demo account: $email");
    }
}

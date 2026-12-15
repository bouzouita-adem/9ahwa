<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

final class Pack11ReleaseDemoSeeder extends Seeder
{
    public function run(): void
    {
        $this->assertIsolatedEmptyDatabase();

        $password = getenv('RESTOFLOW_PACK11_DEMO_PASSWORD');
        if (! is_string($password) || strlen($password) < 16 || strlen($password) > 128) {
            throw new RuntimeException('A private demo password of 16 to 128 bytes is required.');
        }

        $lite = config('edition.mode') === 'lite';
        $domain = $lite ? 'lite.test' : 'pack11.test';

        try {
            DB::transaction(function () use ($password, $lite, $domain): void {
                $this->createTenant(
                    $lite ? 'lite-demo-bistro' : 'pack11-demo-bistro',
                    $lite ? 'Bistro Démo Lite' : 'Pack 11 Demo Bistro',
                    'owner@'.$domain,
                    $password,
                    true,
                );

                $this->createTenant(
                    $lite ? 'lite-isolation-cafe' : 'pack11-isolation-cafe',
                    $lite ? 'Café Démo Isolation' : 'Pack 11 Isolation Cafe',
                    'isolation-owner@'.$domain,
                    $password,
                    false,
                );

                if (! $lite) {
                    $this->createUser('admin@pack11.test', 'Pack 11 Demo Admin', 'super_admin', null, $password);
                }
            });
        } finally {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($password);
            }
        }
    }

    private function assertIsolatedEmptyDatabase(): void
    {
        if (! app()->environment('local', 'testing') || config('database.default') !== 'sqlite') {
            throw new RuntimeException('Pack 11 demo fixtures require local/testing SQLite.');
        }

        if (getenv('RESTOFLOW_MYSQL_INTEGRATION') !== '0'
            || getenv('DB_URL')
            || getenv('DATABASE_URL')
            || getenv('DB_SOCKET')) {
            throw new RuntimeException('Database override or MariaDB integration flag detected.');
        }

        $expectedName = config('edition.mode') === 'lite'
            ? '/^RestoFlow-Lite-Demo-[a-f0-9]{32}\.sqlite$/i'
            : '/^RestoFlow-Pack11-E2E-[a-f0-9]{32}\.sqlite$/i';
        $connection = DB::connection();
        $database = (string) $connection->getDatabaseName();
        $resolvedDatabase = realpath($database);
        $resolvedTemporaryRoot = realpath(sys_get_temp_dir());

        if ($connection->getDriverName() !== 'sqlite'
            || $database === ':memory:'
            || config('database.connections.sqlite.url')
            || $resolvedDatabase === false
            || $resolvedTemporaryRoot === false
            || ! $this->sameFilesystemPath($database, $resolvedDatabase)
            || ! $this->sameFilesystemPath($resolvedTemporaryRoot, dirname($resolvedDatabase))
            || preg_match($expectedName, basename($resolvedDatabase)) !== 1
            || strcasecmp(basename($resolvedDatabase), 'restoflow_v3.sqlite') === 0) {
            throw new RuntimeException('Effective SQLite demo target is not the required fresh temporary file.');
        }

        foreach ([
            'restaurants' => ['name', 'slug', 'pack05_financial_active'],
            'users' => ['name', 'email', 'password', 'restaurant_id', 'role', 'is_active'],
            'menu_categories' => ['restaurant_id', 'name'],
            'menu_products' => ['restaurant_id', 'category_id', 'name', 'price_millimes', 'station'],
            'menu_product_option_groups' => ['restaurant_id', 'product_id', 'selection_mode', 'min_selections', 'max_selections'],
            'menu_product_options' => ['restaurant_id', 'product_id', 'group_id', 'price_delta_millimes', 'available'],
            'dining_tables' => ['restaurant_id', 'name', 'qr_token'],
            'cash_drawers' => ['restaurant_id', 'name', 'is_default', 'active'],
        ] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('The migrated demo schema is incomplete.');
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException('The migrated demo schema is incomplete.');
                }
            }
        }

        if (DB::table('restaurants')->exists() || DB::table('users')->exists()) {
            throw new RuntimeException('The demo database is not empty; refusing to add fixture records.');
        }
    }

    private function sameFilesystemPath(string $left, string $right): bool
    {
        $left = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $left);
        $right = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $right);

        return PHP_OS_FAMILY === 'Windows'
            ? strcasecmp($left, $right) === 0
            : hash_equals($left, $right);
    }

    private function createTenant(
        string $slug,
        string $name,
        string $ownerEmail,
        string $password,
        bool $withStaff,
    ): void {
        $now = now();
        $restaurantId = (int) DB::table('restaurants')->insertGetId([
            'name' => $name,
            'slug' => $slug,
            'pack05_financial_active' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->createUser($ownerEmail, $name.' Owner', 'owner', $restaurantId, $password);

        if ($withStaff) {
            $lite = config('edition.mode') === 'lite';
            $accounts = $lite ? [
                'waiter@lite.test' => ['Serveur démo', 'waiter'],
                'cashier@lite.test' => ['Caissier démo', 'cashier'],
            ] : [
                'waiter@pack11.test' => ['Demo Waiter', 'waiter'],
                'cashier@pack11.test' => ['Demo Cashier', 'cashier'],
                'kitchen@pack11.test' => ['Demo Kitchen', 'kitchen'],
                'bar@pack11.test' => ['Demo Bar', 'bar'],
            ];
            foreach ($accounts as $email => [$staffName, $role]) {
                $this->createUser($email, $staffName, $role, $restaurantId, $password);
            }

            if ($lite) {
                foreach (['kitchen' => 'Cuisine', 'bar' => 'Bar', 'receipt' => 'Ticket caisse'] as $station => $label) {
                    $printerId = DB::table('restaurant_printers')->insertGetId([
                        'restaurant_id' => $restaurantId, 'name' => $label,
                        'station' => $station, 'adapter' => 'simulated',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    DB::table('printer_routes')->insert([
                        'restaurant_id' => $restaurantId, 'scope_key' => 'restaurant',
                        'match_key' => 'station:'.$station, 'selector_type' => 'station',
                        'station' => $station, 'printer_id' => $printerId,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }

        $categoryId = (int) DB::table('menu_categories')->insertGetId([
            'restaurant_id' => $restaurantId,
            'name' => 'Demo Menu',
        ]);

        foreach ([
            ['Demo Espresso', 4000, 'bar', 'Oat milk', 1000],
            ['Demo Flatbread', 18000, 'kitchen', 'Extra cheese', 2500],
        ] as [$productName, $price, $station, $optionName, $optionPrice]) {
            $productId = (int) DB::table('menu_products')->insertGetId([
                'restaurant_id' => $restaurantId,
                'category_id' => $categoryId,
                'name' => $productName,
                'price_millimes' => $price,
                'station' => $station,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $groupId = (int) DB::table('menu_product_option_groups')->insertGetId([
                'restaurant_id' => $restaurantId,
                'product_id' => $productId,
                'name' => 'Optional extra',
                'selection_mode' => 'single',
                'min_selections' => 0,
                'max_selections' => 1,
                'sort_order' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('menu_product_options')->insert([
                'restaurant_id' => $restaurantId,
                'product_id' => $productId,
                'group_id' => $groupId,
                'name' => $optionName,
                'price_delta_millimes' => $optionPrice,
                'available' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach (['Source table', 'Destination table', 'Occupied table'] as $tableName) {
            DB::table('dining_tables')->insert([
                'restaurant_id' => $restaurantId,
                'name' => $tableName,
                'qr_token' => Str::random(48),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('cash_drawers')->insert([
            'restaurant_id' => $restaurantId,
            'name' => 'Demo drawer',
            'is_default' => true,
            'active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function createUser(string $email, string $name, string $role, ?int $restaurantId, string $password): void
    {
        $now = now();
        DB::table('users')->insert([
            'name' => $name,
            'email' => $email,
            'email_verified_at' => $now,
            'password' => Hash::make($password),
            'remember_token' => null,
            'restaurant_id' => $restaurantId,
            'role' => $role,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}

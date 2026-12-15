<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\CashLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

final class InstallLiteCommand extends Command
{
    protected $signature = 'lite:install
        {restaurant : Restaurant name}
        {owner : Owner name}
        {email : Owner email address}
        {--expected-database= : Canonical absolute path of the migrated Lite SQLite file}';

    protected $description = 'Create the first owner and drawer in an empty standalone Lite installation';

    public function handle(): int
    {
        if (config('edition.mode') !== 'lite' || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.url') || ! config('app.key')) {
            $this->error('Select Lite with a dedicated SQLite file and configure the application key first.');

            return self::FAILURE;
        }

        $expected = (string) $this->option('expected-database');
        $effective = (string) DB::connection('sqlite')->getDatabaseName();
        $canonical = realpath($effective);
        if (! $canonical || ! is_file($canonical) || ! $this->samePath($expected, $canonical)
            || ! $this->samePath($effective, $canonical)
            || preg_match('/^RestoFlow-Lite-[a-z0-9_-]+\.sqlite$/i', basename($canonical)) !== 1) {
            $this->error('The active SQLite file must exactly match --expected-database and the RestoFlow-Lite filename pattern.');

            return self::FAILURE;
        }

        if (! Schema::hasTable('restaurants') || ! Schema::hasTable('users') || ! Schema::hasTable('cash_drawers')) {
            $this->error('Apply the forward migrations to the verified Lite database first.');

            return self::FAILURE;
        }
        if (DB::table('restaurants')->exists() || DB::table('users')->exists()) {
            $this->error('The Lite database already contains a restaurant or user.');

            return self::FAILURE;
        }

        $identity = Validator::make([
            'restaurant' => trim((string) $this->argument('restaurant')),
            'owner' => trim((string) $this->argument('owner')),
            'email' => mb_strtolower(trim((string) $this->argument('email'))),
        ], ['restaurant' => 'required|string|max:100', 'owner' => 'required|string|max:100', 'email' => 'required|email|max:255']);
        if ($identity->fails() || ! $this->input->isInteractive()) {
            $this->error('Supply valid installation details and run in an interactive terminal.');

            return self::FAILURE;
        }
        $password = $this->secret('Choose the owner password (12 or more characters)', false);
        $confirmation = $this->secret('Confirm the owner password', false);
        if (! is_string($password) || ! is_string($confirmation) || ! hash_equals($password, $confirmation)
            || mb_strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
            $this->error('Passwords must match and fit the 12-character minimum and 72-byte maximum.');

            return self::FAILURE;
        }
        $identity = $identity->validated();
        $passwordHash = Hash::make($password);
        unset($password, $confirmation);

        try {
            DB::transaction(function () use ($identity, $passwordHash): void {
                if (DB::table('restaurants')->exists() || DB::table('users')->exists()) {
                    throw new RuntimeException('The Lite database was already initialized.');
                }

                $restaurant = DB::table('restaurants')->insertGetId([
                    'name' => $identity['restaurant'], 'slug' => 'lite-local', 'active' => true,
                    'pack05_financial_active' => false, 'created_at' => now(), 'updated_at' => now(),
                ]);
                (new User)->forceFill([
                    'name' => $identity['owner'], 'email' => $identity['email'], 'password' => $passwordHash,
                    'restaurant_id' => $restaurant, 'role' => 'owner', 'is_active' => true,
                ])->save();
                CashLedger::ensureDefaultDrawer($restaurant);
            });
        } catch (RuntimeException) {
            $this->error('Initialization could not be completed. Check the selected Lite database before retrying.');

            return self::FAILURE;
        }

        $this->info('Lite installation initialized with an owner and a default cash drawer.');

        return self::SUCCESS;
    }

    private function samePath(string $left, string $right): bool
    {
        $left = str_replace('\\', '/', $left);
        $right = str_replace('\\', '/', $right);

        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($left, $right) === 0 : $left === $right;
    }
}

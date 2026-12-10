<?php

namespace Tests\Unit;

use LogicException;
use Tests\TestCase;

final class Pack10MigrationRollbackSafetyTest extends TestCase
{
    public function test_table_session_operation_history_migration_is_forward_only(): void
    {
        $migration = require database_path('migrations/2026_12_10_050000_add_table_session_mutations.php');

        $this->expectException(LogicException::class);
        $migration->down();
    }

    public function test_zone_product_price_migration_is_forward_only(): void
    {
        $migration = require database_path('migrations/2026_12_10_060000_add_zone_product_prices.php');

        $this->expectException(LogicException::class);
        $migration->down();
    }
}

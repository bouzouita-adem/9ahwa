<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\MariaDbTestPrivilegePolicy;

class MariaDbTestPrivilegePolicyTest extends TestCase
{
    public function test_allows_only_target_schema_dml_and_trigger_privileges(): void
    {
        $grant = 'GRANT SELECT, INSERT, UPDATE, DELETE, TRIGGER ON `restoflow_v3_integration_test`.* TO `rf_test`@`127.0.0.1`';

        $this->assertTrue(MariaDbTestPrivilegePolicy::isAllowed($grant));
        $this->assertTrue(MariaDbTestPrivilegePolicy::isSchemaGrant($grant));
    }

    public function test_allows_non_privileged_global_usage(): void
    {
        $this->assertTrue(MariaDbTestPrivilegePolicy::isAllowed('GRANT USAGE ON *.* TO `rf_test`@`127.0.0.1`'));
        $this->assertFalse(MariaDbTestPrivilegePolicy::isSchemaGrant('GRANT USAGE ON *.* TO `rf_test`@`127.0.0.1`'));
    }

    public function test_rejects_global_privileges_and_other_schemas(): void
    {
        $this->assertFalse(MariaDbTestPrivilegePolicy::isAllowed('GRANT SELECT ON *.* TO `rf_test`@`127.0.0.1`'));
        $this->assertFalse(MariaDbTestPrivilegePolicy::isAllowed('GRANT DELETE ON `restoflow_v3`.* TO `rf_test`@`127.0.0.1`'));
    }

    public function test_rejects_privileges_inherited_from_public(): void
    {
        // MariaDB SHOW GRANTS FOR an account includes privileges inherited from PUBLIC.
        $this->assertFalse(MariaDbTestPrivilegePolicy::isAllowed(
            'GRANT SELECT ON `test`.* TO `rf_test`@`127.0.0.1`'
        ));
        $this->assertFalse(MariaDbTestPrivilegePolicy::isAllowed(
            'GRANT SELECT ON `test\_%`.* TO `rf_test`@`127.0.0.1`'
        ));
        $this->assertFalse(MariaDbTestPrivilegePolicy::isAllowed(
            'GRANT CREATE USER ON *.* TO `rf_test`@`127.0.0.1`'
        ));
    }

    public function test_rejects_destructive_schema_privileges_and_grant_option(): void
    {
        $this->assertFalse(MariaDbTestPrivilegePolicy::isAllowed('GRANT ALL PRIVILEGES ON `restoflow_v3_integration_test`.* TO `rf_test`@`127.0.0.1`'));
        $this->assertFalse(MariaDbTestPrivilegePolicy::isAllowed('GRANT SELECT ON `restoflow_v3_integration_test`.* TO `rf_test`@`127.0.0.1` WITH GRANT OPTION'));
    }

    public function test_rejects_role_grants(): void
    {
        $this->assertFalse(MariaDbTestPrivilegePolicy::isAllowed("GRANT `test_role` TO `rf_test`@`127.0.0.1`"));
    }
}

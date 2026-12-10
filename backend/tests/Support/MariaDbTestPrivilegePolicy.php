<?php

namespace Tests\Support;

final class MariaDbTestPrivilegePolicy
{
    public const SCHEMA = 'restoflow_v3_integration_test';

    public static function isAllowed(string $grant): bool
    {
        $grant = preg_replace('/\s+/', ' ', trim($grant)) ?? '';
        if (stripos($grant, 'GRANT OPTION') !== false) {
            return false;
        }

        // MariaDB exposes a non-privileged global USAGE grant for every account.
        if (preg_match('/^GRANT USAGE ON \*\.\*/i', $grant) === 1) {
            return true;
        }

        if (!preg_match(self::schemaGrantPattern(), $grant, $matches)) {
            return false;
        }

        $privileges = array_map('trim', explode(',', strtoupper($matches[1])));
        $allowed = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRIGGER', 'USAGE'];

        return $privileges !== [''] && array_diff($privileges, $allowed) === [];
    }

    public static function isSchemaGrant(string $grant): bool
    {
        $grant = preg_replace('/\s+/', ' ', trim($grant)) ?? '';

        return preg_match(self::schemaGrantPattern(), $grant) === 1;
    }

    private static function schemaGrantPattern(): string
    {
        return '/^GRANT\s+(.+?)\s+ON\s+`?'.preg_quote(self::SCHEMA, '/').'`?\.\*/i';
    }
}

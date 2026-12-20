<?php

namespace Tests\Feature;

use App\Services\Tenant\AppObjectNames;
use Tests\TestCase;

class AppObjectNamesTest extends TestCase
{
    private function names(): AppObjectNames
    {
        return new AppObjectNames;
    }

    public function test_returns_legacy_columns_name_when_app_db_disabled(): void
    {
        config()->set('tenant.app_db_enabled', false);

        $this->assertSame('system_columns', $this->names()->columns(7));
    }

    public function test_returns_per_app_columns_name_when_app_db_enabled(): void
    {
        config()->set('tenant.app_db_enabled', true);
        config()->set('tenant.app_table_prefix', 'system_');

        $this->assertSame('system_7_columns', $this->names()->columns(7));
    }

    public function test_respects_custom_prefix(): void
    {
        config()->set('tenant.app_db_enabled', true);
        config()->set('tenant.app_table_prefix', 'app_');

        $this->assertSame('app_12_columns', $this->names()->columns(12));
    }

    public function test_requires_app_id_when_enabled(): void
    {
        config()->set('tenant.app_db_enabled', true);

        $this->expectException(\InvalidArgumentException::class);
        $this->names()->columns(0);
    }
}

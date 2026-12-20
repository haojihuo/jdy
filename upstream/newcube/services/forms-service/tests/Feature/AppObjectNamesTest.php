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

    public function test_returns_legacy_names_when_app_db_disabled(): void
    {
        config()->set('tenant.app_db_enabled', false);

        $names = $this->names();

        $this->assertSame('form_designer_definitions', $names->formDefinitions(7));
        $this->assertSame('form_instances_index', $names->formInstancesIndex(7));
        $this->assertSame('system_columns', $names->columns(7));
        $this->assertSame('form_designer_schemas', $names->mongoFormSchemas(7));
        $this->assertSame('form_instances', $names->mongoFormInstances(7));
        $this->assertSame('form_instance_lines', $names->mongoFormInstanceLines(7));
    }

    public function test_returns_per_app_names_when_app_db_enabled(): void
    {
        config()->set('tenant.app_db_enabled', true);
        config()->set('tenant.app_table_prefix', 'system_');

        $names = $this->names();

        $this->assertSame('system_7_form_definitions', $names->formDefinitions(7));
        $this->assertSame('system_7_form_instances_index', $names->formInstancesIndex(7));
        $this->assertSame('system_7_columns', $names->columns(7));
        $this->assertSame('system_7_form_schemas', $names->mongoFormSchemas(7));
        $this->assertSame('system_7_form_instances', $names->mongoFormInstances(7));
        $this->assertSame('system_7_form_instance_lines', $names->mongoFormInstanceLines(7));
    }

    public function test_respects_custom_prefix(): void
    {
        config()->set('tenant.app_db_enabled', true);
        config()->set('tenant.app_table_prefix', 'app_');

        $this->assertSame('app_12_form_definitions', $this->names()->formDefinitions(12));
    }

    public function test_requires_app_id_when_enabled(): void
    {
        config()->set('tenant.app_db_enabled', true);

        $this->expectException(\InvalidArgumentException::class);
        $this->names()->formDefinitions(0);
    }
}

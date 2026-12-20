<?php

namespace Tests\Unit;

use App\Services\Tenant\AppObjectNames;
use Tests\TestCase;

class AppObjectNamesTest extends TestCase
{
    public function test_print_templates_per_app_when_enabled(): void
    {
        config(['tenant.app_db_enabled' => true, 'tenant.app_table_prefix' => 'system_']);
        $names = new AppObjectNames;

        $this->assertSame('system_9_print_templates', $names->printTemplates(9));
        $this->assertSame('system_9_print_templates', $names->mongoPrintTemplates(9));
    }

    public function test_print_templates_legacy_when_disabled(): void
    {
        config(['tenant.app_db_enabled' => false]);
        $names = new AppObjectNames;

        $this->assertSame('print_templates', $names->printTemplates(9));
        $this->assertSame('print_templates', $names->mongoPrintTemplates(9));
    }
}

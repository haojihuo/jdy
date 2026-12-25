<?php

namespace Jdy2\TenantKit\Store;

/**
 * 三套表命名并存（study/05 §1.2，R2）：
 *   - forms / company（栏目）：TENANT_APP_DB_ENABLED 未开 → 旧单表 form_designer_definitions、system_columns；
 *   - print：开了 → system_<app>_print_templates（MySQL + 同名 Mongo 集合）；
 *   - workflow：恒分表 system_<app>_approval_flows。
 * 这里按「与各服务 .env 一致」的两个开关拼表名；沙箱与生产必须同配置（同一台机器同一套服务，天然满足）。
 */
final class TableNames
{
    public function __construct(
        public readonly bool $formsPerApp = false,
        public readonly bool $printPerApp = true,
        public readonly string $appPrefix = 'system_',
    ) {}

    public function columns(int $app): string
    {
        return $this->formsPerApp ? $this->appPrefix.$app.'_columns' : 'system_columns';
    }

    public function definitions(int $app): string
    {
        return $this->formsPerApp ? $this->appPrefix.$app.'_form_definitions' : 'form_designer_definitions';
    }

    public function schemaCollection(int $app): string
    {
        return $this->formsPerApp ? $this->appPrefix.$app.'_form_schemas' : 'form_designer_schemas';
    }

    public function instancesIndex(int $app): string
    {
        return $this->formsPerApp ? $this->appPrefix.$app.'_form_instances_index' : 'form_instances_index';
    }

    public function printTemplates(int $app): string
    {
        return $this->printPerApp ? $this->appPrefix.$app.'_print_templates' : 'print_templates';
    }

    public function approvalFlows(int $app): string
    {
        return $this->appPrefix.$app.'_approval_flows';
    }
}

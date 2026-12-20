<?php

namespace App\Domain\Generation\Blueprint;

/**
 * 蓝图：跨阶段累积的生成结果，最终由网关翻译成租户库里的真实对象。
 *
 * 蓝图内部一律用「稳定业务 key」互相引用（如 frm_customer），而不是数据库 ID ——
 * 因为 system_app_id / column_id / definition_id 都是服务端在导入时才生成的。
 * 导入阶段再把 key 映射成真实 ID，这也是跨表单关联必须两趟处理的根因。
 */
class Blueprint
{
    public function __construct(private array $data = []) {}

    public static function fromArray(?array $data): self
    {
        return new self($data ?? []);
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->data, $key, $default);
    }

    public function with(string $key, mixed $value): self
    {
        $clone = new self($this->data);
        data_set($clone->data, $key, $value);

        return $clone;
    }

    public function withMerge(array $values): self
    {
        $clone = new self($this->data);

        foreach ($values as $key => $value) {
            data_set($clone->data, $key, $value);
        }

        return $clone;
    }

    // ---------- 应用与业务域 ----------

    public function appName(): string
    {
        return (string) $this->get('app.name', '未命名应用');
    }

    public function domain(): ?string
    {
        $domain = $this->get('domain');

        return is_string($domain) && $domain !== '' ? $domain : null;
    }

    // ---------- 需求确认（clarify） ----------

    /** @return array<int, array> */
    public function questions(): array
    {
        return $this->arrayOf('questions');
    }

    /** @return array<int, array> */
    public function modules(): array
    {
        return $this->arrayOf('modules');
    }

    public function answers(): array
    {
        $answers = $this->get('answers');

        return is_array($answers) ? $answers : [];
    }

    /** 用户勾选后保留下来的模块 key */
    public function selectedModuleKeys(): array
    {
        $selected = [];

        foreach ($this->modules() as $module) {
            $key = $module['key'] ?? null;

            if (is_string($key) && $key !== '' && ($module['selected'] ?? true)) {
                $selected[] = $key;
            }
        }

        return $selected;
    }

    // ---------- 目录树（outline） ----------

    /** @return array<int, array> 扁平栏目列表，用 parent_key 表达层级 */
    public function columns(): array
    {
        return $this->arrayOf('columns');
    }

    /** 只返回承载表单的栏目（form / flow_form），即需要生成字段的节点 */
    public function formColumns(): array
    {
        return array_values(array_filter(
            $this->columns(),
            fn (array $c): bool => in_array($c['node_type'] ?? '', ['form', 'flow_form'], true),
        ));
    }

    /**
     * 这个 key 是不是一张表单。
     *
     * 比「不是分组」严格：目录里还有仪表盘和聚合页，它们也不是分组，但同样没有
     * 字段 —— 拿它们当打印模板或数据流的数据源，导进去就是一张空页面。
     */
    public function isFormColumn(string $key): bool
    {
        $column = $this->findColumn($key);

        return $column !== null && in_array($column['node_type'] ?? '', ['form', 'flow_form'], true);
    }

    /** 需要挂审批流的栏目 */
    public function flowFormColumns(): array
    {
        return array_values(array_filter(
            $this->columns(),
            fn (array $c): bool => ($c['node_type'] ?? '') === 'flow_form',
        ));
    }

    public function findColumn(string $key): ?array
    {
        foreach ($this->columns() as $column) {
            if (($column['key'] ?? null) === $key) {
                return $column;
            }
        }

        return null;
    }

    /** @return array<string, array> key => column */
    public function columnsByKey(): array
    {
        $map = [];

        foreach ($this->columns() as $column) {
            $key = $column['key'] ?? null;

            if (is_string($key) && $key !== '') {
                $map[$key] = $column;
            }
        }

        return $map;
    }

    // ---------- 表单字段（fields） ----------

    /** @return array<string, array> columnKey => { title, fields[] } */
    public function forms(): array
    {
        $forms = $this->get('forms');

        return is_array($forms) ? $forms : [];
    }

    public function form(string $columnKey): ?array
    {
        $form = $this->get('forms.'.$columnKey);

        return is_array($form) ? $form : null;
    }

    /**
     * 指定表单的扁平字段数组。
     *
     * 键名是 fieldSchema 而不是 fields —— 蓝图里每张表单存的就是平台那套
     * {formSchema, fieldSchema, runtimeState} 三段结构，导入时原样落库。
     *
     * @return array<int, array>
     */
    public function fields(string $columnKey): array
    {
        $fields = $this->get('forms.'.$columnKey.'.fieldSchema');

        return is_array($fields) ? array_values($fields) : [];
    }

    // ---------- 产物（artifacts） ----------

    /** @return array<int, array> */
    public function printTemplates(): array
    {
        return $this->arrayOf('print_templates');
    }

    /** @return array<int, array> */
    public function approvalFlows(): array
    {
        return $this->arrayOf('approval_flows');
    }

    /** @return array<int, array> */
    public function dataFlows(): array
    {
        return $this->arrayOf('data_flows');
    }

    /** @return array<int, array> */
    public function dashboards(): array
    {
        return $this->arrayOf('dashboards');
    }

    /** @return array<int, array> */
    public function aggregatePages(): array
    {
        return $this->arrayOf('aggregate_pages');
    }

    // ---------- 校验（precheck） ----------

    public function precheckPassed(): bool
    {
        return (bool) $this->get('precheck.passed', false);
    }

    /** @return array<int, array> */
    public function precheckIssues(): array
    {
        return $this->arrayOf('precheck.issues');
    }

    private function arrayOf(string $key): array
    {
        $value = $this->get($key);

        return is_array($value) ? array_values($value) : [];
    }
}

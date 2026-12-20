<?php

namespace App\Tasks;

use Jdy2\TenantKit\Diff\DiffBuilder;
use Jdy2\TenantKit\Lint\Linter;
use Jdy2\TenantKit\Support\Ids;

/**
 * delegation_snapshot（P5 §3.5 提交审核）：沙箱导出 = 提交包 → 与基线包算两方差异 → lint。
 * payload: {origin_company_id, sandbox_company_id, system_ids[], reference_only_system_ids[], base_package{path,hash}}
 * 只读：沙箱库读、生产库读（删除字段的数据条数）。
 */
final class DelegationSnapshotHandler extends BaseHandler implements WritesCompany
{
    /** 只读：不加企业锁 */
    public function writeCompanyId(array $payload): int
    {
        return 0;
    }

    public function validate(array $p): array
    {
        return [
            'origin_company_id' => $this->requireInt($p, 'origin_company_id'),
            'sandbox_company_id' => $this->requireInt($p, 'sandbox_company_id'),
            'system_ids' => $this->ids($p['system_ids'] ?? []),
            'reference_only_system_ids' => $this->ids($p['reference_only_system_ids'] ?? []),
            'base_package' => $this->requirePackage($p, 'base_package'),
            'submission_id' => (int) ($p['submission_id'] ?? 0),
        ];
    }

    public function handle(TaskContext $ctx): array
    {
        $p = $ctx->task->payload;
        $origin = (int) $p['origin_company_id'];
        $sandbox = (int) $p['sandbox_company_id'];
        $base = $this->load($p['base_package']);

        $ctx->progress(10, '导出沙箱当前结构');
        // 范围 = 委托系统 + 只读引用系统 + 伙伴在沙箱新建的系统（id ≥ 10 亿）
        $newApps = array_map('intval', array_column($this->tenants->db($sandbox)->select('SELECT id FROM system_apps WHERE id >= ?', [Ids::NEW_OBJECT_FLOOR]), 'id'));
        $apps = array_values(array_unique(array_merge($p['system_ids'], $p['reference_only_system_ids'], $newApps)));
        // W1：沙箱里复制过的 oss 图片换回生产 id；sandbox_company_id 记进包头，发布时据此把沙箱里新传的图片复制进生产
        $target = $this->sandboxReader($sandbox)->read($apps, ['company' => 'sandbox', 'sandbox_company_id' => $sandbox, 'submission_id' => $p['submission_id']]);

        $ctx->progress(50, '计算差异');
        $counts = [];
        $prodReader = $this->reader($origin);
        foreach ($p['system_ids'] as $app) {
            $cols = array_map(static fn ($c) => (int) $c['id'], $prodReader->columns($app));
            foreach ($prodReader->dataCounts($app, $cols) as $col => $n) {
                $counts['form:'.$col] = $n;
            }
        }
        $diff = (new DiffBuilder())->build($base, $target, $counts);
        $lint = (new Linter())->lint($base, $target, $diff, $p['reference_only_system_ids']);

        $saved = $this->packages->save((int) $ctx->task->id, 'submission', $target);
        $errors = count(array_filter($lint, static fn ($l) => $l['level'] === 'error'));
        $s = $diff['summary'];
        $ctx->log("差异：新增 {$s['added']}、修改 {$s['modified']}、删除 {$s['removed']}；lint error {$errors} 条，共 ".count($lint).' 条');

        return ['SUCCEEDED', [
            'submission_package' => $saved,
            'summary' => $s + ['lint_errors' => $errors, 'lint_warnings' => count(array_filter($lint, static fn ($l) => $l['level'] === 'warning'))],
            'tree' => $diff['tree'],
            'items' => $diff['items'],
            'lint' => $lint,
            // 发布预检用（billing /check）：新建系统数、各系统发布后的表单数（只算委托范围 + 新建系统，只读引用系统不算）
            'quota' => $this->quota($target, $diff['items'], $p['reference_only_system_ids']),
        ]];
    }

    /** @return array{new_systems: int, forms_per_system: array<string, int>} */
    private function quota(\Jdy2\TenantKit\Package\LogicalPackage $target, array $items, array $roSystems): array
    {
        $new = count(array_filter($items, static fn ($i) => $i['type'] === 'system' && $i['op'] === 'added'));
        $ro = array_map(static fn (int $id) => 'sys:'.$id, $roSystems);
        $forms = [];
        foreach ($target->ofType('form') as $o) {
            $sys = (string) $o['system'];
            if ($sys !== '' && ! in_array($sys, $ro, true)) {
                $forms[$sys] = ($forms[$sys] ?? 0) + 1;
            }
        }

        return ['new_systems' => $new, 'forms_per_system' => $forms];
    }
}

<?php

namespace Jdy2\TenantKit\Portable;

use Jdy2\TenantKit\Adapters\AdapterRegistry;
use Jdy2\TenantKit\Adapters\InstallContext;
use Jdy2\TenantKit\Adapters\Ports\AssetPort;
use Jdy2\TenantKit\Merge\ProductionWriter;

/**
 * 「挂到已有表单」的模板安装（M3 §4.3 第三种形态：template.approval / template.print / template.dataflow、ai_tool）。
 *
 * 先由 FieldMapper 算好映射（$opt['field_map'] = FieldMapper::scopeMap(...)），包里的 {"$field"} 全部换成目标字段：
 *  - 审批 → 目标表单已有启用版本时**新建版本、默认不启用**（opt.enable=true 才启用；在办实例用启流快照不受影响）；
 *    目标表单还没有审批流时新建并启用（否则流程表单不能提交）；
 *  - 打印 → 新建模板，不设默认；
 *  - 数据流 → 数据源登记（已登记的取并集）+ 新流（+ 可选看板，二期）；
 *  - AI 小工具 → 导入工具库（绑定到字段由前端向导做，绑定配置就是 aiBindings，不经 kit）。
 * 缺少的必填字段选「自动补字段」时（opt.add_fields = FieldMapper::addFields() 的结果 + opt.target_schema 目标表单当前 schema），
 * 目标表单再存一版（定义本身是版本链，可回退），补偿记录 definition_saved 带旧 schema。
 */
final class TemplateInstaller
{
    public function __construct(
        private readonly AdapterRegistry $adapters = new AdapterRegistry(),
        private readonly ?AssetPort $assets = null,
    ) {}

    /**
     * @param  array<string, mixed>  $opt  {system_id, column_id, field_map, add_fields?, target_schema?, enable?, bindings?, assets?, license_id?, sandbox?}
     * @return array{status: string, installed_keys: array<string, string>, journal: list<array<string, mixed>>, changes: list<string>, errors: list<array<string, mixed>>}
     */
    public function install(PortablePackage $pkg, ProductionWriter $w, array $opt, ?callable $log = null): array
    {
        $kind = $pkg->kind();
        if (! in_array($kind, ['template.approval', 'template.print', 'template.dataflow', 'ai_tool'], true)) {
            throw new \InvalidArgumentException($kind.' 不是挂到已有表单的模板');
        }
        $sys = (int) ($opt['system_id'] ?? 0);
        $col = (int) ($opt['column_id'] ?? 0);
        $journal = [];
        $changes = [];
        $errors = [];
        $push = function (array $e, string $msg) use (&$journal, &$changes, $log): void {
            $journal[] = $e;
            $changes[] = $msg;
            if ($log !== null) {
                $log($msg, (string) $e['op'], $e);
            }
        };
        $assetMap = (array) ($opt['assets'] ?? []);
        foreach ($pkg->assets as $sha => $a) {
            if (! isset($assetMap[$sha]) && $this->assets !== null) {
                $up = $this->assets->upload((string) $a['bytes'], (string) $a['mime'], $sha.'.'.$a['ext']);
                $assetMap[$sha] = ['id' => (int) $up['id'], 'url' => (string) ($up['url'] ?? '')];
                $push(['op' => 'asset_uploaded', 'adapter' => '_asset', 'file' => (int) $up['id']], '上传文件 '.substr($sha, 0, 12));
            }
        }
        $fieldMap = (array) ($opt['field_map'] ?? []);
        $installed = ['sys' => 'sys:'.$sys];
        if ($col > 0) {
            foreach (['col', 'form', 'flow', 'page', 'publish', 'ds'] as $p) {
                $installed[$p.':target'] = $p.':'.$col;
            }
        }

        // 补字段：目标表单再存一版
        if (! empty($opt['add_fields']['fields']) && is_array($opt['target_schema'] ?? null)) {
            $old = (array) $opt['target_schema'];
            $new = $old;
            $new['fieldSchema'] = array_merge(array_values((array) ($old['fieldSchema'] ?? [])), (array) $opt['add_fields']['fields']);
            $new['formSchema'] = (array) ($old['formSchema'] ?? []);
            $new['formSchema']['fieldCodeSeq'] = max((int) ($new['formSchema']['fieldCodeSeq'] ?? 0), (int) $opt['add_fields']['code_seq']);
            $def = $w->createDefinition($sys, $col, $new);
            $push(['op' => 'definition_saved', 'app' => $sys, 'col' => $col, 'def' => $def, 'old_schema' => $old, 'col_is_new' => false], '目标表单补字段（另存一版定义）');
            $fieldMap = (array) $opt['add_fields']['map'] + $fieldMap;
        }

        $scope = new InstallScope($installed, (array) ($opt['bindings'] ?? []), $fieldMap, $assetMap, InstallScope::ID,
            static fn (int $app, int $c): ?int => $w->latestDefinitionId($app, $c));
        $refs = new PortableRefs();

        foreach ($pkg->ofType('approval') as $biz => $o) {
            try {
                $flow = $refs->fromPortable($o['data']['flow'] ?? [], $scope, $biz);
                $oldActive = $w->activeApprovalFlowId($sys, $col);
                if ($oldActive !== null) {
                    $id = $w->createApprovalFlowVersion($sys, $col);
                    $w->saveApprovalFlow($sys, $col, $id, $flow);
                } else {
                    $id = $w->createApprovalFlow($sys, $col, $flow);
                }
                if ($oldActive === null || ($opt['enable'] ?? false)) {
                    $w->enableApprovalFlow($sys, $id);
                    $push(['op' => 'flow_enabled', 'app' => $sys, 'col' => $col, 'new' => $id, 'old' => $oldActive, 'col_is_new' => false], '新建并启用审批流「'.$o['name'].'」');
                } else {
                    $push(['op' => 'flow_draft_created', 'adapter' => '_draft', 'app' => $sys, 'col' => $col, 'flow' => $id], '新建审批流版本 #'.$id.'（未启用，可在审批设置里启用）');
                }
                $installed[$biz] = 'flow:'.$col;
            } catch (\Throwable $e) {
                $errors[] = ['step' => 'flows', 'object_key' => $biz, 'message' => $e->getMessage(), 'http_status' => 0];
            }
        }
        foreach ($pkg->ofType('print') as $biz => $o) {
            try {
                $d = $refs->fromPortable($o['data'], $scope, $biz);
                $tpl = $w->createPrintTemplate($sys, $col, (string) ($d['name'] ?? $o['name']), (array) ($d['body'] ?? []));
                $installed[$biz] = 'print:'.$sys.'/'.$tpl;
                $push(['op' => 'print_created', 'app' => $sys, 'tpl' => $tpl], '新建打印模板「'.$o['name'].'」');
            } catch (\Throwable $e) {
                $errors[] = ['step' => 'prints', 'object_key' => $biz, 'message' => $e->getMessage(), 'http_status' => 0];
            }
        }
        $ctx = new InstallContext($pkg, $installed, $scope, $refs, $sys, $opt);
        foreach (['pre', 'post', 'final'] as $phase) {
            foreach ($this->adapters->phase($phase) as $a) {
                $a->install($ctx);
            }
        }
        foreach ($ctx->journal as $i => $e) {
            $push($e, $ctx->changes[$i] ?? (string) $e['op']);
        }
        $errors = array_merge($errors, $ctx->errors);

        return ['status' => $errors === [] ? 'succeeded' : 'partial', 'installed_keys' => $ctx->installed + $installed, 'journal' => $journal, 'changes' => $changes, 'errors' => $errors];
    }
}

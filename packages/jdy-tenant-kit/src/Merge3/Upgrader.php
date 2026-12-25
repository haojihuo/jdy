<?php

namespace Jdy2\TenantKit\Merge3;

use Jdy2\TenantKit\Merge\MergeApplier;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Portable\InstallScope;
use Jdy2\TenantKit\Portable\Localizer;
use Jdy2\TenantKit\Portable\LocalizeException;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\PortableRefs;
use Jdy2\TenantKit\Portable\PostInstaller;

/**
 * 升级落库（M3 §6.3 第 3 步，kit 对象部分）：
 *   ThreeWayMerger(base=已装版本包, theirs=新版本包, ours=客户现状) → Localizer::rehydrate(merged, installedKeys)
 *   → MergeApplier::apply(prodNow, prodNow ⊕ merged, prodNow) → PostInstaller（只重写变了的看板 / 打印 / 新增发布范围）→ 旁路动作（审批草稿）。
 *
 * 目标包以 prodNow（客户系统现状，TenantReader 读）为底、叠加合并结果：包外的客户对象原样保留；
 * 合并结果里被厂商删掉（且客户没改）的打印模板等非数据对象从目标里去掉；栏目 / 表单永不删。
 * 字段删除走 MergeApplier 的 hidden_fields_mode=hide。适配器对象（数据流、消息…）的升级由 MI 对 changed 里的键调用各适配器（见交接单）。
 *
 * 补偿日志与 PackageInstaller 同格式，PackageInstaller::rollback() 可直接撤销（upgrade_rollback）。
 */
final class Upgrader
{
    /**
     * @param  array<string, string>  $installed  业务键 → 真实逻辑键（ins_objects）
     * @param  array<string, mixed>  $opt  {decisions, require_decisions?: bool, bindings, assets, tag, installer_iam_user_id,
     *                                      own_keys?: array<string, string> 传了 = $ours 是客户现状：现状里每个对象的业务键 → 真实逻辑键}
     * @return array{status: string, merge: array<string, mixed>, installed_keys: array<string, string>, journal: list<array<string, mixed>>, changes: list<string>, errors: list<array<string, mixed>>, undecided: list<string>}
     */
    public function upgrade(PortablePackage $old, PortablePackage $new, PortablePackage $ours, array $installed, LogicalPackage $prodNow, ProductionWriter $w, array $opt = [], ?callable $log = null): array
    {
        $journal = [];
        $changes = [];
        $push = function (array $entry, string $msg) use (&$journal, &$changes, $log): void {
            $journal[] = $entry;
            $changes[] = $msg;
            if ($log !== null) {
                $log($msg, (string) $entry['op'], $entry);
            }
        };
        $m = (new ThreeWayMerger())->merge($old, $new, $ours, (array) ($opt['decisions'] ?? []));
        $result = ['status' => 'succeeded', 'merge' => $m, 'installed_keys' => $installed, 'journal' => [], 'changes' => [], 'errors' => [], 'undecided' => $m['undecided']];
        if ($m['undecided'] !== [] && ($opt['require_decisions'] ?? false)) {
            return ['status' => 'needs_decision'] + $result;
        }
        $merged = $m['merged'];
        // 客户自己建的（没登记成应用的）：给出真实编号，不然会当成新的再建一份，引用它们的地方也会跟着改指过去
        $own = isset($opt['own_keys']) ? array_filter(array_diff_key((array) $opt['own_keys'], $installed), static fn ($l): bool => $prodNow->has((string) $l)) : [];
        try {
            $plan = (new Localizer())->rehydrate($merged, $installed + $own, $opt);
        } catch (LocalizeException $e) {
            return ['status' => 'failed', 'errors' => [['step' => 'localize', 'object_key' => $e->ref, 'message' => $e->getMessage(), 'http_status' => 0]]] + $result;
        }

        $target = new LogicalPackage($prodNow->meta);
        $target->objects = $prodNow->objects;
        $keep = [];
        if (isset($opt['own_keys'])) { // 按客户现状合并的：这次没有合进新内容的，一个字都不重写（转一圈再写回去，会多存一版，关联到已删除表单的也会丢编号）
            foreach (array_diff(array_keys($merged->objects), $m['changed']) as $biz) {
                $keep[(string) ($installed[$biz] ?? $own[$biz] ?? '')] = true;
            }
        }
        foreach ($plan->target->objects as $k => $o) {
            if (! isset($keep[$k]) || ! $prodNow->has((string) $k)) {
                $target->objects[$k] = $o;
            }
        }
        foreach ($old->objects as $biz => $o) {
            $real = $installed[$biz] ?? null;
            if ($real !== null && ! $merged->has($biz) && $ours->has($biz) && ! in_array($o['type'], ['system', 'column', 'form', 'publish_scope'], true)) {
                unset($target->objects[$real]);
            }
        }
        $oldNames = [];
        $oldBodies = [];
        foreach ($plan->deferred as $biz => $o) {
            $p = isset($installed[$biz]) ? $prodNow->get($installed[$biz]) : null;
            if ($p !== null && $o['type'] === 'print') {
                $oldNames[$biz] = (string) ($p['data']['name'] ?? $p['name']);
                $oldBodies[$biz] = (array) ($p['data']['body'] ?? []);
            }
        }

        $merge = (new MergeApplier())->apply($prodNow, $target, $prodNow, $w, ['hidden_fields_mode' => 'hide'] + $plan->mergeOptions,
            function (string $msg, string $op, array $entry) use ($push): void {
                $push($entry, $msg);
            });
        $errors = $merge['errors'];
        if (in_array($merge['status'], ['failed', 'rejected'], true)) {
            return ['status' => 'failed', 'journal' => $journal, 'changes' => $changes, 'errors' => $errors] + $result;
        }
        $all = $plan->installedKeys($merge['id_map']) + $installed;
        $installed = array_filter($all, static fn ($biz): bool => ! isset($own[$biz]) || $new->get((string) $biz) !== null, ARRAY_FILTER_USE_KEY); // 客户自己的不登记成应用的

        $scope = new InstallScope($plan->keyMap, (array) ($opt['bindings'] ?? []), [], (array) ($opt['assets'] ?? []), InstallScope::LOGICAL);
        $only = array_values(array_intersect($m['changed'], array_merge(array_keys($plan->deferred), array_keys($plan->publish), $plan->resaveForms)));
        $pi = (new PostInstaller())->run($merged, $plan, $installed, $w, $scope, ['only' => $only, 'old_print_names' => $oldNames, 'old_print_bodies' => $oldBodies] + $opt);
        foreach ($pi['journal'] as $i => $e) {
            $push($e, $pi['changes'][$i] ?? $e['op']);
        }
        $errors = array_merge($errors, $pi['errors']);

        $side = $this->sideActions($m['side'], $installed, $w, $scope, $push);
        $errors = array_merge($errors, $side);

        return ['status' => $errors === [] ? 'succeeded' : 'partial', 'merge' => $m, 'installed_keys' => $installed, 'journal' => $journal, 'changes' => $changes, 'errors' => $errors, 'undecided' => $m['undecided']];
    }

    /**
     * 旁路动作：两边都改了的审批流 → 厂商版本存为未启用的审批草稿（客户在审批设置里自己决定是否启用）。
     *
     * @return list<array<string, mixed>> errors
     */
    public function sideActions(array $side, array $installed, ProductionWriter $w, InstallScope $scope, callable $push): array
    {
        $errors = [];
        $refs = new PortableRefs();
        $sys = (int) substr((string) ($installed['sys'] ?? 'sys:0'), 4);
        $id = $scope->withMode(InstallScope::ID)->withLatestDefinition(static fn (int $a, int $c): ?int => $w->latestDefinitionId($a, $c));
        $id->keys = $installed + $scope->keys;
        foreach ($side as $s) {
            if ($s['op'] !== 'flow_draft') {
                continue;
            }
            try {
                $col = (int) substr((string) ($installed['col:'.substr((string) $s['key'], 5)] ?? 'col:0'), 4);
                $flow = $refs->fromPortable($s['data']['flow'] ?? [], $id, (string) $s['key']);
                $fid = $w->createApprovalFlowVersion($sys, $col);
                $w->saveApprovalFlow($sys, $col, $fid, $flow);
                $push(['op' => 'flow_draft_created', 'adapter' => '_draft', 'app' => $sys, 'col' => $col, 'flow' => $fid], '新版审批流「'.$s['name'].'」存为未启用的草稿版本 #'.$fid);
            } catch (\Throwable $e) {
                $errors[] = ['step' => 'flows', 'object_key' => $s['key'], 'message' => $e->getMessage(), 'http_status' => 0];
            }
        }

        return $errors;
    }
}

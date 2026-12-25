<?php

namespace Jdy2\TenantKit\Portable;

use Jdy2\TenantKit\Adapters\AdapterRegistry;
use Jdy2\TenantKit\Adapters\DataFactory;
use Jdy2\TenantKit\Adapters\InstallContext;
use Jdy2\TenantKit\Adapters\Ports\AssetPort;
use Jdy2\TenantKit\Merge\MergeApplier;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Snapshot\Rollbacker;

/**
 * 一次安装的编排（新系统 / 装进已有系统，M3 §4.3 前两种形态）。installer 的 install 任务直接调它：
 *
 *   资产上传 → pre 适配器（AI 小工具）→ Localizer → MergeApplier（系统、栏目、表单、审批、打印）
 *   → post 适配器（数据源、数据流、消息、单据转换、二维码）→ PostInstaller（看板、推迟的打印、发布范围）→ final 适配器（示例数据）
 *
 * 关键步骤（系统 / 栏目 / 表单定义，MergeApplier status=failed）失败：立即按统一补偿日志逆序回滚，返回 failed / compensated；
 * 非关键步骤失败：status=partial，照实列出，由调用方决定（安装向导「重试失败项」= repair 任务只补建缺失对象）。
 *
 * 补偿日志 journal：按时间顺序的统一列表，kit 自己的 op（MergeApplier / PostInstaller）与适配器的（带 adapter 字段）、
 * 资产上传（op=asset_uploaded）混排；rollback() 逆序分派。**调用方应在 $log 回调里逐条落库**（worker 被杀时据此回滚）。
 */
final class PackageInstaller
{
    public function __construct(
        private readonly AdapterRegistry $adapters = new AdapterRegistry(),
        private readonly ?AssetPort $assets = null,
    ) {}

    /**
     * @param  array<string, mixed>  $opt  Localizer::localize 的选项 + {license_id, sandbox, min_schedule_minutes, installer_iam_user_id}
     * @param  callable|null  $log  fn(string $msg, string $op, array $entry)
     * @return array{status: string, installed_keys: array<string, string>, system_id: int, journal: list<array<string, mixed>>, changes: list<string>, skipped: list<string>, errors: list<array<string, mixed>>, pending_publish: list<string>, rollback?: array<string, mixed>}
     */
    public function install(PortablePackage $pkg, ProductionWriter $w, array $opt = [], ?callable $log = null): array
    {
        $journal = [];
        $changes = [];
        $errors = [];
        $push = function (array $entry, string $msg) use (&$journal, &$changes, $log): void {
            $journal[] = $entry;
            $changes[] = $msg;
            if ($log !== null) {
                $log($msg, (string) $entry['op'], $entry);
            }
        };

        // 1 资产（同一企业内按 sha256 去重由 AssetPort 实现保证）
        $assetMap = (array) ($opt['assets'] ?? []);
        foreach ($pkg->assets as $sha => $a) {
            if (isset($assetMap[$sha])) {
                continue;
            }
            if ($this->assets === null) {
                return $this->fail('assets', 'asset:'.$sha, '没有配置 AssetPort，包里的文件传不上去', $journal, $changes, $w);
            }
            $up = $this->assets->upload((string) $a['bytes'], (string) $a['mime'], $sha.'.'.$a['ext']);
            $assetMap[$sha] = ['id' => (int) $up['id'], 'url' => (string) ($up['url'] ?? '')];
            $push(['op' => 'asset_uploaded', 'adapter' => '_asset', 'file' => (int) $up['id']], '上传文件 '.substr($sha, 0, 12));
        }

        $scope = new InstallScope([], (array) ($opt['bindings'] ?? []), (array) ($opt['field_map'] ?? []), $assetMap, InstallScope::ID,
            static fn (int $app, int $col): ?int => $w->latestDefinitionId($app, $col));
        $into = ($opt['target'] ?? 'new_system') === 'into_system';
        $refs = new PortableRefs();

        // 2 pre 适配器：系统还没建，sys 先用目标系统（装进已有系统）或 0
        $pre = new InstallContext($pkg, [], $scope, $refs, $into ? (int) $opt['system_id'] : 0, $opt);
        foreach ($this->adapters->phase('pre') as $a) {
            $a->install($pre);
        }
        foreach ($pre->journal as $i => $e) {
            $push($e, $pre->changes[$i] ?? $e['op']);
        }
        $errors = array_merge($errors, $pre->errors);

        // 3 Localizer + 合并引擎
        try {
            $plan = (new Localizer())->localize($pkg, $opt + ['assets' => $assetMap, 'resolved' => $pre->installed]);
        } catch (LocalizeException $e) {
            return $this->fail('localize', (string) $e->ref, $e->getMessage(), $journal, $changes, $w);
        }
        $merge = (new MergeApplier())->apply($plan->base, $plan->target, $plan->base, $w, $plan->mergeOptions,
            function (string $msg, string $op, array $entry) use ($push): void {
                $push($entry, $msg);
            });
        $errors = array_merge($errors, $merge['errors']);
        if (in_array($merge['status'], ['failed', 'rejected'], true)) {
            $rb = $this->rollback($journal, $w);

            return ['status' => 'failed', 'installed_keys' => [], 'system_id' => 0, 'journal' => $journal, 'changes' => $changes, 'skipped' => $merge['skipped'], 'errors' => $errors, 'pending_publish' => [], 'rollback' => $rb];
        }
        $installed = $plan->installedKeys($merge['id_map']) + $pre->installed;
        $sysId = (int) substr($installed['sys'], 4);

        // 4 post 适配器
        $post = new InstallContext($pkg, $installed, $scope, $refs, $sysId, $opt);
        foreach ($this->adapters->phase('post') as $a) {
            $a->install($post);
        }
        foreach ($post->journal as $i => $e) {
            $push($e, $post->changes[$i] ?? $e['op']);
        }
        $errors = array_merge($errors, $post->errors);
        $installed = $post->installed;

        // 5 看板、推迟的打印、发布范围
        $df = $this->adapters->get('dataflow');
        $dfFields = $df instanceof DataFactory ? $df->fieldsResolver($post) : null;
        $pScope = $df instanceof DataFactory ? $scope->withTokenResolver($df->tableResolver($post)) : $scope;
        $pi = (new PostInstaller())->run($pkg, $plan, $installed, $w, $pScope, $opt, $dfFields);
        foreach ($pi['journal'] as $i => $e) {
            $push($e, $pi['changes'][$i] ?? $e['op']);
        }
        $errors = array_merge($errors, $pi['errors']);

        // 6 final 适配器（示例数据）
        $fin = new InstallContext($pkg, $installed, $scope, $refs, $sysId, $opt);
        foreach ($this->adapters->phase('final') as $a) {
            $a->install($fin);
        }
        foreach ($fin->journal as $i => $e) {
            $push($e, $fin->changes[$i] ?? $e['op']);
        }
        $errors = array_merge($errors, $fin->errors);

        return [
            'status' => $errors === [] ? 'succeeded' : 'partial',
            'installed_keys' => $installed,
            'system_id' => $sysId,
            'journal' => $journal,
            'changes' => $changes,
            'skipped' => $merge['skipped'],
            'errors' => $errors,
            'pending_publish' => $pi['pending_publish'],
        ];
    }

    /**
     * 逆序撤销一份统一补偿日志（安装失败自动回滚、卸载「立即删」、upgrade_rollback 都用）。
     *
     * @return array{ok: bool, done: list<string>, incomplete: list<string>, incomplete_entries: list<array<string, mixed>>}
     */
    public function rollback(array $journal, ProductionWriter $w, ?callable $log = null): array
    {
        $rb = new Rollbacker();
        $done = [];
        $incomplete = [];
        $entries = [];
        foreach (array_reverse($journal) as $e) {
            try {
                if (($e['adapter'] ?? null) === '_draft') {
                    $msg = null; // 未启用的审批草稿版本不影响运行，保留（上游不允许删审批版本）
                } elseif (($e['adapter'] ?? null) === '_asset') {
                    $this->assets?->delete((int) $e['file']);
                    $msg = '删除上传的文件 #'.$e['file'];
                } elseif (isset($e['adapter'])) {
                    $msg = $this->adapters->undo($e);
                } else {
                    $msg = $rb->undoEntry($e, $w);
                }
                if ($msg !== null) {
                    $done[] = $msg;
                    if ($log !== null) {
                        $log($msg, (string) $e['op']);
                    }
                }
            } catch (\Throwable $x) {
                $label = (string) ($e['adapter'] ?? 'kit').':'.$e['op'];
                $incomplete[] = $label.'：'.$x->getMessage();
                $entries[] = ['label' => $label, 'message' => mb_substr($x->getMessage(), 0, 500), 'entry' => $e];
            }
        }

        return ['ok' => $incomplete === [], 'done' => $done, 'incomplete' => $incomplete, 'incomplete_entries' => $entries];
    }

    private function fail(string $step, string $key, string $msg, array $journal, array $changes, ProductionWriter $w): array
    {
        $rb = $journal !== [] ? $this->rollback($journal, $w) : ['ok' => true, 'done' => [], 'incomplete' => [], 'incomplete_entries' => []];

        return ['status' => 'failed', 'installed_keys' => [], 'system_id' => 0, 'journal' => $journal, 'changes' => $changes, 'skipped' => [], 'errors' => [['step' => $step, 'object_key' => $key, 'message' => $msg, 'http_status' => 0]], 'pending_publish' => [], 'rollback' => $rb];
    }
}

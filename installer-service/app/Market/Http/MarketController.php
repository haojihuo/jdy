<?php

namespace App\Market\Http;

use App\Market\Ports\PortContext;
use App\Market\Services\DataExporter;
use App\Market\Services\Installations;
use App\Market\Services\MarketTasks;
use App\Market\Services\Precheck;
use App\Market\Support\PackageRepository;
use App\Models\Task;
use App\Support\InstallerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * market → installer 市场口（契约 §5.3；MA InstallerClient）。只认 X-Installer-Internal-Token = INSTALLER_MARKET_TOKEN（RequireMarketToken）。
 * 响应统一 {code: OK, message, data}；错误走 W1 bootstrap 的 InstallerException 渲染。
 * 跨企业：带 company_id 的读接口一律按企业过滤，不是本企业的实例 / 任务 → 404。
 */
final class MarketController
{
    public function __construct(private readonly MarketTasks $tasks, private readonly Installations $installations) {}

    public function store(Request $r): JsonResponse
    {
        $out = $this->tasks->create($r->all());
        $t = $out['task'];

        return $this->ok(['task_id' => (string) $t->id, 'status' => $t->status, 'lane' => $t->lane, 'task_type' => $t->kind, 'replayed' => $out['replayed']], $out['replayed'] ? 200 : 201);
    }

    public function index(Request $r): JsonResponse
    {
        $q = DB::table('installer_tasks as t')->join('ins_task_ext as e', 'e.task_id', '=', 't.id')
            ->select('t.id', 't.kind', 't.lane', 't.status', 't.progress', 't.error', 't.company_id', 't.created_at', 't.finished_at', 'e.license_id', 'e.installation_id', 'e.package_sha256');
        foreach (['company_id' => 't.company_id', 'license_id' => 'e.license_id', 'installation_id' => 'e.installation_id'] as $k => $col) {
            if ($r->filled($k)) {
                $q->where($col, (int) $r->query($k));
            }
        }
        if ($r->filled('task_type')) {
            $q->whereIn('t.kind', explode(',', (string) $r->query('task_type')));
        }
        if ($r->filled('status')) {
            $q->whereIn('t.status', explode(',', strtoupper((string) $r->query('status'))));
        }
        $per = max(1, min(100, (int) $r->query('per_page', 20)));
        $page = max(1, (int) $r->query('page', 1));
        $total = (clone $q)->count();
        $items = $q->orderByDesc('t.id')->forPage($page, $per)->get()->map(fn ($t) => ['task_id' => (string) $t->id, 'task_type' => $t->kind, 'lane' => $t->lane, 'status' => $t->status,
            'progress' => (int) $t->progress, 'error' => $t->error, 'company_id' => (int) $t->company_id, 'license_id' => $t->license_id !== null ? (int) $t->license_id : null,
            'installation_id' => $t->installation_id !== null ? (string) $t->installation_id : null, 'package_sha256' => $t->package_sha256,
            'created_at' => (string) $t->created_at, 'finished_at' => $t->finished_at ? (string) $t->finished_at : null])->all();

        return $this->ok(['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    public function show(Request $r, int $id): JsonResponse
    {
        return $this->ok($this->tasks->detail($this->task($r, $id), max(0, (int) $r->query('after_seq', 0))));
    }

    public function retry(Request $r, int $id): JsonResponse
    {
        $t = $this->tasks->retry($this->task($r, $id));

        return $this->ok(['task_id' => (string) $t->id, 'status' => $t->status, 'task_type' => $t->kind, 'retry_of' => (string) $id], 201);
    }

    public function precheck(Request $r, Precheck $pre): JsonResponse
    {
        return $this->ok($pre->run($r->all()));
    }

    public function managedSystems(Request $r): JsonResponse
    {
        $company = (int) $r->query('company_id', 0);
        if ($company <= 0) {
            throw new InstallerException('VALIDATION_FAILED', '缺少 company_id', 422, ['errors' => ['company_id' => ['必填']]]);
        }
        $rows = DB::table('ins_installations')->where('company_id', $company)->where('mode', 'MANAGED')->whereIn('status', Installations::LIVE)->where('system_id', '>', 0)->get();

        return $this->ok(['items' => $rows->map(fn ($i) => ['system_id' => (int) $i->system_id, 'installation_id' => (string) $i->id, 'license_id' => $i->license_id !== null ? (int) $i->license_id : null,
            'product_code' => $i->product_code, 'version' => $i->version, 'status' => $i->status])->values()->all()]);
    }

    public function installations(Request $r): JsonResponse
    {
        $company = (int) $r->query('company_id', 0);
        if ($company <= 0) {
            throw new InstallerException('VALIDATION_FAILED', '缺少 company_id', 422, ['errors' => ['company_id' => ['必填']]]);
        }
        $q = DB::table('ins_installations')->where('company_id', $company)->where('sandbox', false)->orderByDesc('id');
        if ($r->filled('license_id')) {
            $q->where('license_id', (int) $r->query('license_id'));
        }

        return $this->ok(['items' => $q->limit(500)->get()->map(fn ($i) => $this->installations->brief($i))->all()]);
    }

    public function installation(Request $r, int $id): JsonResponse
    {
        $i = $this->installations->forCompany($id, (int) $r->query('company_id', 0));

        return $this->ok($this->installations->brief($i) + ['objects' => DB::table('ins_objects')->where('installation_id', $i->id)->orderBy('id')->get(['object_key', 'kind', 'platform_id', 'base_version'])->all()]);
    }

    /** MANAGED 无理由退款「业务数据 ≤ 20 行」判断（MA §3）：按实例逐表数，数到 limit 为止 */
    public function dataVolume(Request $r, int $id, DataExporter $ex): JsonResponse
    {
        $i = $this->installations->forCompany($id, (int) $r->query('company_id', 0));
        $limit = max(1, min(10000, (int) $r->query('limit', 1000)));

        return $this->ok(['installation_id' => (string) $i->id] + $ex->count($i, new PortContext((int) $i->company_id, 0, 0, (int) $i->id), $limit));
    }

    public function inventory(string $sha, PackageRepository $repo): JsonResponse
    {
        $read = $repo->inspect($sha);
        $pkg = $read['package'];

        return $this->ok(['package_sha256' => $sha, 'signed' => (bool) $read['signed'], 'kind' => $pkg->kind(), 'content_hash' => $pkg->contentHash(),
            'package' => (array) ($pkg->manifest['package'] ?? []), 'compat' => (array) ($pkg->manifest['compat'] ?? []), 'requires' => (array) ($pkg->manifest['requires'] ?? []),
            'roles' => array_values((array) ($pkg->manifest['roles'] ?? [])), 'departments' => array_values((array) ($pkg->manifest['departments'] ?? [])),
            'children' => (array) ($pkg->manifest['children'] ?? []), 'migrations' => (array) ($pkg->manifest['migrations'] ?? []),
            'inventory' => $pkg->inventory !== [] ? $pkg->inventory : ($pkg->manifest['inventory'] ?? null),
            'objects' => array_values(array_map(static fn ($k, $o) => ['key' => $k, 'type' => $o['type'], 'name' => $o['name'], 'parent' => $o['parent']], array_keys($pkg->objects), $pkg->objects))]);
    }

    public function buildReport(Request $r, int $id): JsonResponse
    {
        if ($r->query('with') === 'systems') { // 这些打包任务各是从哪个系统打的（不看 id）
            return $this->ok(['systems' => (object) app(\App\Market\Services\ReleaseInfo::class)->systems(array_slice(array_map('intval', explode(',', (string) $r->query('tasks'))), 0, 500))]);
        }
        $b = DB::table('pkg_builds')->where('id', $id)->first() ?? throw new InstallerException('NOT_FOUND', '构建不存在', 404);
        if (in_array($r->query('with'), ['source', 'diff'], true)) { // 打新版本页面用的只读信息
            $info = app(\App\Market\Services\ReleaseInfo::class);
            if ($r->query('with') === 'source') {
                return $this->ok($info->source($b));
            }
            $base = DB::table('pkg_builds')->where('id', (int) $r->query('base'))->where('product_code', $b->product_code)->first() ?? throw new InstallerException('NOT_FOUND', '对比的构建不存在', 404);

            return $this->ok($info->diff($b, $base));
        }

        return $this->ok(['build_id' => (string) $b->id, 'task_id' => (string) $b->task_id, 'status' => $b->status, 'product_code' => $b->product_code, 'version' => $b->version,
            'kind' => $b->kind, 'package_sha256' => $b->blob_sha256, 'content_hash' => $b->content_hash, 'source_kind' => $b->source_kind, 'source_ref' => $b->source_ref,
            'report' => json_decode((string) $b->report_json, true), 'fingerprint' => json_decode((string) $b->fingerprint_json, true), 'created_at' => (string) $b->created_at]);
    }

    public function residuals(Request $r): JsonResponse
    {
        $q = DB::table('ins_residuals')->orderByDesc('id');
        if ($r->filled('company_id')) {
            $q->where('company_id', (int) $r->query('company_id'));
        }
        $q->where('status', strtoupper((string) $r->query('status', 'OPEN')));
        $r->filled('label') && $q->where('label', (string) $r->query('label'));
        $per = max(1, min(100, (int) $r->query('per_page', 20)));
        $page = max(1, (int) $r->query('page', 1));
        $total = (clone $q)->count();

        return $this->ok(['items' => $q->forPage($page, $per)->get()->map(fn ($x) => ['id' => (string) $x->id, 'installation_id' => (string) $x->installation_id, 'task_id' => (string) $x->task_id,
            'company_id' => (int) $x->company_id, 'label' => $x->label, 'message' => $x->message, 'status' => $x->status, 'attempts' => (int) $x->attempts, 'last_error' => $x->last_error,
            'people' => $x->label === \App\Market\Support\ClosedForms::LABEL ? \App\Market\Support\ClosedForms::people((string) $x->entry_json) : [], // 因为冻结没放回去的人，只给客户自己和平台处理人看
            'created_at' => (string) $x->created_at])->all(), 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    /** 残留重试：按记下的补偿记录再撤一次（同 PackageInstaller::rollback 的单条） */
    public function residualRetry(int $id, \App\Market\Ports\PortFactory $ports, \App\Tenant\WriterFactory $writers): JsonResponse
    {
        $x = DB::table('ins_residuals')->where('id', $id)->first() ?? throw new InstallerException('NOT_FOUND', '残留记录不存在', 404);
        if (! in_array($x->status, ['OPEN', 'DISMISSED'], true)) { // 点了忽略的也能重试：系统、表单还在的，忽略了退款照样过不去
            throw new InstallerException('STATE_CONFLICT', '只有没清掉的残留能重试', 409, ['state' => $x->status, 'allowed' => ['OPEN', 'DISMISSED']]);
        }
        if ($x->label === \App\Market\Support\ClosedForms::LABEL) { // 不是要删的东西，是要放回去的填写权限
            $bad = app(\App\Market\Support\ClosedForms::class)->put($x);

            return $this->ok(['id' => (string) $id, 'status' => $bad === [] ? 'RESOLVED' : 'OPEN', 'incomplete' => $bad]);
        }
        $entry = json_decode((string) $x->entry_json, true);
        if (is_array($entry) && \App\Market\Support\GoneSystems::trim((int) $x->company_id, [$entry]) === []) { // jdy2-close: gone residual
            DB::table('ins_residuals')->where('id', $id)->update(['status' => 'RESOLVED', 'attempts' => (int) $x->attempts + 1, 'last_error' => null, 'updated_at' => now()]);

            return $this->ok(['id' => (string) $id, 'status' => 'RESOLVED', 'incomplete' => []]);
        }
        $kit = is_array($entry) && ! isset($entry['adapter']); // 系统、栏目、表单这些；其余是消息、数据流之类
        $undoing = \App\Market\Support\GoneSystems::undoing((int) $x->company_id, is_array($entry) ? [$entry] : []); // jdy2-close: undo scope
        $inst = DB::table('ins_installations')->where('id', $x->installation_id)->first();
        $tenants = app(\App\Tenant\TenantConnections::class);
        $op = ! empty($inst->sandbox) ? \App\Market\Support\Operator::id((int) $inst->created_by) : \App\Market\Support\AutoUninstall::operator($tenants->db((int) $x->company_id), (int) $x->company_id, (int) ($inst->created_by ?? 0));
        try {
            $held = $kit ? \App\Market\Support\AutoUninstall::held($tenants->db((int) $x->company_id), $tenants->names(), $inst !== null ? $this->installations->journal($inst) : [$entry],
                fn (int $sys) => $ports->links(new PortContext((int) $x->company_id, $op, (int) $x->task_id, (int) $x->installation_id), $sys), true) : null;
        } catch (\Throwable) {
            $held = ['COUNT_FAILED', \App\Market\Support\AutoUninstall::COUNT_FAILED];
        }
        if ($held !== null || ($kit && $op <= 0)) { // 后来又填了数据、搭了东西的，数不清的，都不能删；没有超级管理员的删不了
            $why = $held === null ? \App\Market\Support\AutoUninstall::NO_OPERATOR : $held[1].'，未删除，请企业确认后手工处理';
            $rb = ['ok' => false, 'incomplete' => [$x->label.'：'.$why]];
        } else {
            $pc = new PortContext((int) $x->company_id, $op, (int) $x->task_id, (int) $x->installation_id);
            $rb = (new \Jdy2\TenantKit\Portable\PackageInstaller($ports->registry($pc), $ports->assets($pc)))->rollback(is_array($entry) ? [$entry] : [], \App\Market\Support\UndoScope::limit($writers->make((int) $x->company_id, $op), is_array($entry) ? [$entry] : []));
        }
        DB::table('ins_residuals')->where('id', $id)->update(['status' => $rb['ok'] ? 'RESOLVED' : $x->status, 'attempts' => (int) $x->attempts + 1,
            'last_error' => $rb['ok'] ? null : mb_substr(implode('；', $rb['incomplete']), 0, 2000), 'updated_at' => now()]);

        return $this->ok(['id' => (string) $id, 'status' => $rb['ok'] ? 'RESOLVED' : $x->status, 'incomplete' => $rb['incomplete']]);
    }

    public function residualDismiss(Request $r, int $id): JsonResponse
    {
        if (DB::table('ins_residuals')->where('id', $id)->value('label') === \App\Market\Support\ClosedForms::LABEL) { // 忽略了就再也不放，员工一直打不开
            throw new InstallerException('STATE_CONFLICT', '这是还没放回去的填写权限，不能忽略，请点重试', 409);
        }
        $n = DB::table('ins_residuals')->where('id', $id)->where('status', 'OPEN')->update(['status' => 'DISMISSED', 'last_error' => mb_substr((string) $r->input('note', ''), 0, 2000) ?: null, 'updated_at' => now()]);
        if ($n === 0) {
            throw new InstallerException('NOT_FOUND', '残留记录不存在或已处理', 404);
        }

        return $this->ok(['id' => (string) $id, 'status' => 'DISMISSED']);
    }

    /** 导出文件下载（data_export / uninstall export_*）：按企业校验，过期 410 */
    public function export(Request $r, int $taskId): BinaryFileResponse
    {
        $t = $this->task($r, $taskId);
        $res = (array) ($t->result ?? []);
        $ex = (array) ($res['export'] ?? []);
        $path = (string) config('installer_market.export_dir').'/inst'.($res['installation_id'] ?? 0).'-t'.$t->id.'.zip';
        if ($ex === [] || ! is_file($path)) {
            throw new InstallerException('NOT_FOUND', '导出文件不存在', 404);
        }
        if (! empty($ex['expires_at']) && strtotime((string) $ex['expires_at']) < time()) {
            throw new InstallerException('EXPORT_EXPIRED', '导出文件已过保留期', 410);
        }

        return response()->download($path, (string) ($ex['file_name'] ?? basename($path)), ['Content-Type' => 'application/zip']);
    }

    /** 市场任务（有 ins_task_ext）；带 company_id 时按企业过滤，不是本企业的 → 404 */
    private function task(Request $r, int $id): Task
    {
        $t = Task::query()->find($id);
        $ext = $t ? DB::table('ins_task_ext')->where('task_id', $id)->first() : null;
        if ($t === null || $ext === null || ($r->filled('company_id') && (int) $t->company_id !== (int) $r->query('company_id'))) {
            throw new InstallerException('NOT_FOUND', '任务不存在', 404);
        }

        return $t;
    }

    private function ok(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }
}

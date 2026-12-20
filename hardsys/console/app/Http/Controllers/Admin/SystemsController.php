<?php

namespace App\Http\Controllers\Admin;

use App\Deploy\DeployService;
use App\Deploy\WorkspaceInspector;
use App\Gateway\PermissionResolver;
use App\Gateway\SessionService;
use App\Http\Controllers\Controller;
use App\Models\HsAudit;
use App\Models\HsRoleMapping;
use App\Models\HsScope;
use App\Models\HsSystem;
use App\Platform\PlatformProbe;
use App\Sandbox\SandboxManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * 「基础设置 → 写死系统设置」的后端（经平台网关 /api/v1/hardsys/** 透传）。
 * 全部按 company_id 隔离；写操作限企业管理员（RequireCompanyAdmin）。
 */
class SystemsController extends Controller
{
    public function __construct(
        private readonly DeployService $deploy,
        private readonly PermissionResolver $permissions,
        private readonly SessionService $sessions,
        private readonly SandboxManager $sandboxes,
    ) {}

    /** 可部署的工作区（装配产物）清单：只列本企业系统自己的目录（审计 Z-026，原来会把全平台工作区的名称和描述都列出来） */
    public function workspaces(Request $request, WorkspaceInspector $workspaces): JsonResponse
    {
        $slugs = HsSystem::query()->where('company_id', $this->companyId($request))->pluck('slug')->all();

        return response()->json(['items' => $workspaces->list(array_values(array_map('strval', $slugs)))]);
    }

    public function index(Request $request): JsonResponse
    {
        $items = HsSystem::query()
            ->where('company_id', $this->companyId($request))
            ->with(['currentDeployment.sandbox', 'serviceAccount'])
            ->orderByDesc('id')
            ->get()
            ->map(fn (HsSystem $s) => $this->present($s));

        return response()->json(['items' => $items, 'quota' => $this->sandboxes->usage(), 'company_quota' => $this->sandboxes->companyUsage($this->companyId($request)) + [
            'cpu_total' => (float) config('hardsys.sandbox.company_cpu_cores', 0), 'mem_total_mb' => (int) config('hardsys.sandbox.company_memory_mb', 0),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'slug' => ['required', 'regex:/^[a-z][a-z0-9-]{1,19}$/', Rule::unique('hs_systems', 'slug')],
            'name' => ['required', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:2000'],
            'menu_icon' => ['nullable', 'string', 'max:64'],
        ]);
        $system = HsSystem::query()->create([
            'company_id' => $this->companyId($request),
            'slug' => $data['slug'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'menu_icon' => $data['menu_icon'] ?? null,
            'status' => 'draft',
            'created_by' => $this->userId($request),
            'visibility' => ['all' => false, 'levels' => ['super_admin', 'admin'], 'dept_ids' => [], 'user_ids' => []],
        ]);
        HsAudit::record('admin', 'admin.system.create', $this->ctx($request, $system), 'ok', $system->slug);

        return response()->json($this->present($system), 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id)->load(['currentDeployment.sandbox', 'serviceAccount', 'scopes', 'roleMappings']);

        return response()->json($this->present($system, true));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:2000'],
            'menu_icon' => ['nullable', 'string', 'max:64'],
        ]);
        $system->fill($data)->save();

        return response()->json($this->present($system));
    }

    public function visibility(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $data = $request->validate([
            'all' => ['required', 'boolean'],
            'levels' => ['array'], 'levels.*' => [Rule::in(HsSystem::LEVELS)],
            'dept_ids' => ['array'], 'dept_ids.*' => ['integer', 'min:1'],
            'user_ids' => ['array'], 'user_ids.*' => ['integer', 'min:1'],
        ]);
        $system->visibility = [
            'all' => (bool) $data['all'],
            'levels' => array_values($data['levels'] ?? []),
            'dept_ids' => array_values(array_map('intval', $data['dept_ids'] ?? [])),
            'user_ids' => array_values(array_map('intval', $data['user_ids'] ?? [])),
        ];
        $system->save();
        // 可见范围变了：已有会话里的人可能不再可见，全部吊销让他们重新入场（审计 Z-092）
        $this->sessions->revokeAllForSystem($system);
        HsAudit::record('admin', 'admin.system.visibility', $this->ctx($request, $system), 'ok', $system->slug, $system->visibility);

        return response()->json(['visibility' => $system->visibilityRule()]);
    }

    public function scopes(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $data = $request->validate(['scopes' => ['required', 'array'], 'scopes.*' => [Rule::in(array_keys(HsScope::KNOWN))]]);
        $enabled = array_values(array_unique($data['scopes']));
        foreach (array_keys(HsScope::KNOWN) as $scope) {
            HsScope::query()->updateOrCreate(['system_id' => $system->id, 'scope' => $scope], ['enabled' => in_array($scope, $enabled, true)]);
        }
        HsAudit::record('admin', 'admin.system.scopes', $this->ctx($request, $system), 'ok', $system->slug, ['enabled' => $enabled]);

        return response()->json(['scopes' => $this->presentScopes($system)]);
    }

    public function roleMappings(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);

        return response()->json([
            'permissions' => (array) ($system->manifest['permissions'] ?? []),
            'mappings' => $system->roleMappings()->orderBy('permission')->get(),
        ]);
    }

    public function putRoleMappings(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $data = $request->validate([
            'mappings' => ['required', 'array'],
            'mappings.*.permission' => ['required', 'regex:/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/'],
            'mappings.*.subject_type' => ['required', Rule::in(HsRoleMapping::SUBJECT_TYPES)],
            'mappings.*.subject_id' => ['nullable', 'string', 'max:32'],
            'mappings.*.data_scope' => ['required', Rule::in(HsRoleMapping::DATA_SCOPES)],
        ]);
        $system->roleMappings()->delete();
        foreach ($data['mappings'] as $m) {
            HsRoleMapping::query()->firstOrCreate([
                'system_id' => $system->id,
                'permission' => $m['permission'],
                'subject_type' => $m['subject_type'],
                'subject_id' => (string) ($m['subject_id'] ?? ''),
            ], ['data_scope' => $m['data_scope']]);
        }
        // 角色映射变了：同样吊销这套系统的全部会话（审计 Z-092）
        $this->sessions->revokeAllForSystem($system);
        HsAudit::record('admin', 'admin.system.role_mappings', $this->ctx($request, $system), 'ok', $system->slug, ['count' => count($data['mappings'])]);

        return $this->roleMappings($request, $id);
    }

    public function deploy(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $data = $request->validate([
            'source' => ['nullable', 'regex:/^[a-z][a-z0-9-]{1,19}$/'],
            'cpus' => ['nullable', 'numeric', 'min:0.25', 'max:16'],
            'memory_mb' => ['nullable', 'integer', 'min:128', 'max:24576'],
        ]);
        try {
            $dep = $this->deploy->deploy($system, array_filter($data, fn ($v) => $v !== null), $this->userId($request));
        } catch (Throwable $e) {
            return response()->json(['code' => 'HS_DEPLOY_FAILED', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['deployment' => $dep, 'system' => $this->present($system->refresh()->load('currentDeployment.sandbox'))]);
    }

    public function undeploy(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $this->deploy->undeploy($system, $this->userId($request));

        return response()->json($this->present($system->refresh()));
    }

    public function deployments(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);

        return response()->json(['items' => $system->deployments()->with('sandbox')->orderByDesc('id')->limit(50)->get()]);
    }

    public function audit(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $q = HsAudit::query()->where('system_id', $system->id)->orderByDesc('id');
        if ($request->filled('action')) {
            $q->where('action', 'like', $request->string('action').'%');
        }

        return response()->json(['items' => $q->limit(200)->get()]);
    }

    /** 给 iframe 的一次性入场码（任何对该系统可见的成员都能要） */
    public function session(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        if (! $system->isDeployed()) {
            return response()->json(['code' => 'HS_NOT_DEPLOYED', 'message' => '系统尚未部署'], 409);
        }
        $m = app(PlatformProbe::class)->member($this->companyId($request), $this->userId($request));
        if (! $system->visibleTo($this->userId($request), $m['level'], $m['dept_ids'])) {
            HsAudit::record('user', 'gw.session', $this->ctx($request, $system), 'denied', $system->slug);

            return response()->json(['code' => 'HS_NOT_VISIBLE', 'message' => '你没有访问这个系统的权限'], 403);
        }
        $code = $this->sessions->issueCode($system, $this->companyId($request), $this->userId($request), $request->attributes->get('user_name'), SessionService::clientIpFrom($request));
        HsAudit::record('user', 'gw.session', $this->ctx($request, $system), 'ok', $system->slug);

        return response()->json(['enter_url' => $code['enter_url'], 'expires_in' => $code['expires_in'], 'base_path' => $this->sessions->cookiePath($system)]);
    }

    public function stats(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $stats = $this->sandboxes->refreshStats($this->deploy->sandboxShortName($system));

        return response()->json(['stats' => $stats]);
    }

    private function find(Request $request, int $id): HsSystem
    {
        return HsSystem::query()->where('company_id', $this->companyId($request))->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function present(HsSystem $s, bool $full = false): array
    {
        $dep = $s->relationLoaded('currentDeployment') ? $s->currentDeployment : null;
        $out = [
            'id' => $s->id,
            'slug' => $s->slug,
            'name' => $s->name,
            'description' => $s->description,
            'status' => $s->status,
            'menu_icon' => $s->menu_icon,
            'visibility' => $s->visibilityRule(),
            'entry_path' => '/hs/'.$s->slug.'/',
            'deployed' => $s->isDeployed(),
            'deployment' => $dep ? [
                'id' => $dep->id, 'label' => $dep->label, 'status' => $dep->status, 'cpus' => $dep->cpus, 'memory_mb' => $dep->memory_mb,
                'deployed_at' => $dep->deployed_at, 'sandbox' => $dep->sandbox ? ['name' => $dep->sandbox->name, 'status' => $dep->sandbox->status, 'host_port' => $dep->sandbox->host_port, 'last_stats' => $dep->sandbox->last_stats] : null,
            ] : null,
            'service_account' => $s->relationLoaded('serviceAccount') && $s->serviceAccount ? ['account' => $s->serviceAccount->account, 'token_prefix' => $s->serviceAccount->token_prefix, 'last_used_at' => $s->serviceAccount->last_used_at] : null,
            'created_at' => $s->created_at,
            'updated_at' => $s->updated_at,
        ];
        if ($full) {
            $out['manifest'] = $s->manifest;
            $out['scopes'] = $this->presentScopes($s);
            $out['role_mappings'] = $s->roleMappings;
            $out['known_scopes'] = HsScope::KNOWN;
        }

        return $out;
    }

    /** @return list<array{scope:string, label:string, enabled:bool}> */
    private function presentScopes(HsSystem $s): array
    {
        $enabled = $s->scopes()->where('enabled', true)->pluck('scope')->all();
        $out = [];
        foreach (HsScope::KNOWN as $k => $label) {
            $out[] = ['scope' => $k, 'label' => $label, 'enabled' => in_array($k, $enabled, true), 'pending' => in_array($k, HsScope::PENDING, true)];
        }

        return $out;
    }

    private function companyId(Request $r): int
    {
        return (int) $r->attributes->get('company_id');
    }

    private function userId(Request $r): int
    {
        return (int) $r->attributes->get('user_id');
    }

    /** @return array<string, mixed> */
    private function ctx(Request $r, HsSystem $s): array
    {
        return ['system_id' => $s->id, 'company_id' => $s->company_id, 'user_id' => $this->userId($r), 'ip' => $r->ip()];
    }
}

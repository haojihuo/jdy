<?php

namespace App\Http\Controllers\Admin;

use App\Gateway\SessionService;
use App\Http\Controllers\Controller;
use App\Models\HsAudit;
use App\Models\HsPlan;
use App\Models\HsPmSession;
use App\Models\HsPrototype;
use App\Models\HsSystem;
use App\Proto\ProtoBuilder;
use App\Proto\ProtoOrchestrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * 设计级原型（第 3 批）：/systems/{id}/pm/prototype、/systems/{id}/prototypes/**。企业管理员。
 */
class PrototypeController extends Controller
{
    public function __construct(private readonly ProtoOrchestrator $proto, private readonly ProtoBuilder $builder, private readonly SessionService $sessions) {}

    /** 首次生成（用当前已批准的计划书） */
    public function start(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:4000']]);
        [$s, $plan] = $this->sessionAndPlan($system);
        $base = $system->current_prototype_id ? HsPrototype::query()->where('system_id', $system->id)->find($system->current_prototype_id) : null;
        try {
            $p = $this->proto->start($system, $s, $plan, $this->userId($request), $data['note'] ?? null, $base);
        } catch (RuntimeException $e) {
            return response()->json(['code' => 'HS_PROTO_BUSY', 'message' => $e->getMessage()], 409);
        }
        HsAudit::record('admin', 'admin.proto.start', $this->ctx($request, $system), 'ok', $system->slug, ['prototype_id' => $p->id, 'version' => $p->version]);

        return response()->json(['prototype' => $this->view($system, $p)], 201);
    }

    public function index(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $items = HsPrototype::query()->where('system_id', $system->id)->orderByDesc('version')->get()
            ->map(fn (HsPrototype $p): array => $this->view($system, $p, false));

        return response()->json(['items' => $items, 'current_prototype_id' => $system->current_prototype_id, 'system_status' => $system->status]);
    }

    public function show(Request $request, int $id, int $pid): JsonResponse
    {
        $system = $this->find($request, $id);
        $p = HsPrototype::query()->where('system_id', $system->id)->findOrFail($pid);

        return response()->json(['prototype' => $this->view($system, $p)]);
    }

    /** 截图（png），工作台「预览」页的缩略图 */
    public function shot(Request $request, int $id, int $pid, string $file): Response
    {
        $system = $this->find($request, $id);
        $p = HsPrototype::query()->where('system_id', $system->id)->findOrFail($pid);
        if (! preg_match('/^[a-z0-9_\-]+\.png$/', $file)) {
            abort(404);
        }
        $path = $this->builder->shotsDir($system->slug, $p->version).'/'.$file;
        if (! is_file($path)) {
            abort(404);
        }

        return response((string) file_get_contents($path), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=300']);
    }

    /** 对话改原型：基于这一版，带修改意见出下一版 */
    public function revise(Request $request, int $id, int $pid): JsonResponse
    {
        $system = $this->find($request, $id);
        $base = HsPrototype::query()->where('system_id', $system->id)->findOrFail($pid);
        $data = $request->validate(['note' => ['required', 'string', 'min:2', 'max:4000']]);
        [$s, $plan] = $this->sessionAndPlan($system);
        try {
            $p = $this->proto->start($system, $s, $plan, $this->userId($request), $data['note'], $base);
        } catch (RuntimeException $e) {
            return response()->json(['code' => 'HS_PROTO_BUSY', 'message' => $e->getMessage()], 409);
        }
        HsAudit::record('admin', 'admin.proto.revise', $this->ctx($request, $system), 'ok', $system->slug, ['prototype_id' => $p->id, 'based_on' => $base->id]);

        return response()->json(['prototype' => $this->view($system, $p)], 201);
    }

    public function approve(Request $request, int $id, int $pid): JsonResponse
    {
        $system = $this->find($request, $id);
        $p = HsPrototype::query()->where('system_id', $system->id)->findOrFail($pid);
        if ($p->status !== 'ready') {
            return response()->json(['code' => 'HS_PROTO_STATE', 'message' => "当前状态 {$p->status} 不能批准"], 409);
        }
        $this->proto->approve($p, $this->userId($request));
        HsAudit::record('admin', 'admin.proto.approve', $this->ctx($request, $system), 'ok', $system->slug, ['prototype_id' => $p->id, 'version' => $p->version]);

        return response()->json(['ok' => true, 'prototype' => $this->view($system->fresh(), $p->fresh())]);
    }

    /** 预览入场：一次性码 → 会话 cookie → 302 到 /hs/{slug}/_proto/（不要求系统已部署；只限企业管理员，由 hs.admin 中间件保证） */
    public function session(Request $request, int $id, int $pid): JsonResponse
    {
        $system = $this->find($request, $id);
        $p = HsPrototype::query()->where('system_id', $system->id)->findOrFail($pid);
        if (! in_array($p->status, ['ready', 'approved', 'superseded'], true) || $p->dist_path === null) {
            return response()->json(['code' => 'HS_PROTO_NOT_READY', 'message' => '原型还没就绪'], 409);
        }
        // 预览永远是 current 链接指向的那版（最近一次 publish）；多版并存的切换留给第 4 批
        $code = $this->sessions->issueCode($system, (int) $request->attributes->get('company_id'), $this->userId($request), $request->attributes->get('user_name'), SessionService::clientIpFrom($request));
        $base = $this->sessions->cookiePath($system);
        $protoPath = $base.'/_proto/';
        HsAudit::record('user', 'gw.proto_session', $this->ctx($request, $system), 'ok', $system->slug, ['prototype_id' => $p->id]);

        return response()->json(['enter_url' => $code['enter_url'].'&next='.rawurlencode($protoPath), 'expires_in' => $code['expires_in'], 'base_path' => $protoPath, 'roles' => $p->roles ?? [], 'pages' => $this->pagesView($p)]);
    }

    // ------------------------------------------------------------ helpers

    /** @return array{0: HsPmSession, 1: HsPlan} */
    private function sessionAndPlan(HsSystem $system): array
    {
        $s = $system->current_pm_session_id ? HsPmSession::query()->find($system->current_pm_session_id) : null;
        if ($s === null) {
            abort(response()->json(['code' => 'HS_PM_NO_SESSION', 'message' => '还没有开始需求挖掘'], 404));
        }
        $plan = $system->current_plan_id ? HsPlan::query()->where('system_id', $system->id)->find($system->current_plan_id) : null;
        if ($plan === null || $plan->status !== 'approved') {
            abort(response()->json(['code' => 'HS_PLAN_NOT_APPROVED', 'message' => '先批准计划书，再生成原型'], 409));
        }

        return [$s, $plan];
    }

    /** @return array<string, mixed> */
    private function view(HsSystem $system, HsPrototype $p, bool $full = true): array
    {
        $judge = (array) (($p->scores ?? [])['judge'] ?? []);
        $out = [
            'id' => $p->id, 'version' => $p->version, 'status' => $p->status, 'plan_id' => $p->plan_id, 'rounds' => $p->rounds,
            'avg' => isset($judge['avg']) ? (float) $judge['avg'] : null, 'error' => $p->error, 'revision_note' => $p->revision_note,
            'pages' => count((array) ($p->pages ?? [])), 'roles' => count((array) ($p->roles ?? [])),
            'approved_at' => $p->approved_at?->toIso8601String(), 'created_at' => $p->created_at?->toIso8601String(), 'updated_at' => $p->updated_at?->toIso8601String(),
            'is_current' => $system->current_prototype_id === $p->id,
            'preview_path' => $p->dist_path ? $this->sessions->cookiePath($system).'/_proto/' : null,
        ];
        if ($full) {
            $out['pages'] = $this->pagesView($p);
            $out['roles'] = array_map(fn (array $r): array => array_intersect_key($r, array_flip(['key', 'name', 'level', 'data_scope', 'permissions', 'user_name', 'dept_name'])), (array) ($p->roles ?? []));
            $out['shots'] = array_map(fn (array $x): array => $x + ['url' => "/api/v1/hardsys/systems/{$system->id}/prototypes/{$p->id}/shots/{$x['file']}", 'score' => $judge['pages'][$x['file']]['score'] ?? null, 'issues' => $judge['pages'][$x['file']]['issues'] ?? []], (array) ($p->shots ?? []));
            $out['scores'] = $p->scores;
            $out['files'] = $p->files;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function pagesView(HsPrototype $p): array
    {
        return array_map(fn (array $pg): array => array_intersect_key($pg, array_flip(['key', 'path', 'title', 'kind', 'icon', 'permission', 'in_menu', 'description', 'actions', 'refs'])), (array) ($p->pages ?? []));
    }

    private function find(Request $request, int $id): HsSystem
    {
        return HsSystem::query()->where('company_id', (int) $request->attributes->get('company_id'))->findOrFail($id);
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

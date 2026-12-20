<?php

namespace App\Http\Controllers;

use App\Llm\ModelRegistry;
use App\Models\AssistRun;
use App\Models\Page;
use App\Models\PageTemplate;
use App\Models\PageVersion;
use App\Page\Admin\AssistAccess;
use App\Page\Admin\SdkCatalog;
use App\Page\Admin\TemplatePresenter;
use App\Page\Build\Compiler;
use App\Support\Audit\PlatformAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * 平台后台「系统设置 → 自定义页面」「消息与内容 → 平台模板」（平台后台 X5；契约 product/23 X5；方案 admin-plan/A4 C4、C10、§2.4–2.6）。
 * 路由 /api/v1/pages/admin/*，中间件 gateway.context → actor → platform.admin（平台企业超管 / 管理员）。
 *
 *   GET    /admin/overview                    模型链、限额、计费、截图、运行时（只读；密钥只说「已配置 / 未配置」）
 *   GET    /admin/assist-access               页面助手开放范围（现在生效的 + .env 默认）
 *   PUT    /admin/assist-access               改开放范围 {mode, company_ids[], version, reason, confirm:true}      L2 + 审计
 *   POST   /admin/assist-access/reset         恢复为 .env 默认 {version, reason, confirm:true}                       L2 + 审计
 *   GET    /admin/template-sources            平台企业自己的页面里，编译通过、能存成模板的版本
 *   GET    /admin/templates                   全部模板（含草稿、下架）
 *   POST   /admin/templates                   从平台企业的一版页面存模板 {page_id, version_id?, name, category?, description?, sort?}   审计
 *   GET    /admin/templates/{id}              带清单和源码
 *   PATCH  /admin/templates/{id}              改名称、分类、说明、排序                                               审计
 *   POST   /admin/templates/{id}/publish      发布给全部企业 {reason, confirm:true}                                  L2 + 审计
 *   POST   /admin/templates/{id}/unpublish    下架 {reason, confirm:true}                                             L2 + 审计
 *   DELETE /admin/templates/{id}              删（只能删没发布的）                                                   审计
 *   GET    /admin/sdk                         组件库：SDK 版本、组件清单、SDK 方法（只读）
 *
 * L2（方案 A4 §2.4：影响全体企业的改动）：请求里要带 confirm=true 和原因（2–200 字），没有回 422 CONFIRM_REQUIRED；
 * 前端弹二次确认框、填原因。审计一律 jdy-log-client（契约 23 E1），记前后摘要和原因。
 */
class PageAdminController extends Controller
{
    public function __construct(
        private readonly AssistAccess $access,
    ) {}

    public function overview(ModelRegistry $models, Compiler $compiler): JsonResponse
    {
        $providers = (array) config('models.providers');
        $catalog = (array) config('models.models');
        $usable = array_map(fn ($spec): string => $spec->id, $models->chain());
        $chain = [];
        foreach ((array) config('models.chain') as $i => $id) {
            $m = $catalog[$id] ?? null;
            $p = is_array($m) ? ($providers[$m['provider']] ?? null) : null;
            $chain[] = [
                'order' => $i + 1,
                'id' => (string) $id,
                'known' => is_array($m),
                'provider' => is_array($m) ? (string) $m['provider'] : null,
                'provider_label' => is_array($p) ? (string) ($p['label'] ?? '') : null,
                // 密钥只说配没配（A4 §2.6），值永不出这个服务
                'key_configured' => is_array($p) && trim((string) ($p['key'] ?? '')) !== '',
                'usable' => in_array($id, $usable, true),
                'effort' => is_array($m) ? ($m['effort'] ?? null) : null,
                'max_tokens' => is_array($m) ? (int) ($m['max_tokens'] ?? 0) : null,
                'vision' => is_array($m) && ! empty($m['vision']),
            ];
        }

        $stale = null;
        try {
            // 排队超过 3 分钟还没人接：多半是服务器上没装后台进程（22 只在 JDY2_PAGE_AI_COMPANIES 非空时装）
            $stale = AssistRun::query()->withoutGlobalScopes()->where('status', AssistRun::QUEUED)
                ->where('created_at', '<', now()->subMinutes(3))->count();
        } catch (\Throwable) {
            $stale = null;
        }

        return response()->json([
            'models' => [
                'chain' => $chain,
                'pin' => (string) config('models.pin') ?: null,
                'configured' => $usable !== [],
                'breaker' => (array) config('models.breaker'),
                'http' => (array) config('models.http'),
                'source' => 'env',
                'how' => 'page-service/.env 的 AI_MODELS_PAGE（或 PAGE_AI_MODELS）、AI_MODELS_PAGE_PIN；密钥 MOONSHOT/DASHSCOPE/ZHIPU_API_KEY。改 jdy2.conf 后重跑 22-page-service.sh',
            ],
            'assistant_limits' => [
                'max_rounds' => (int) config('assistant.max_rounds'),
                'max_work_seconds' => (int) config('assistant.max_work_seconds'),
                'max_input_tokens' => (int) config('assistant.max_input_tokens'),
                'max_output_tokens' => (int) config('assistant.max_output_tokens'),
                'max_screenshots' => (int) config('assistant.max_screenshots'),
                'max_message_chars' => (int) config('assistant.max_message_chars'),
                'max_source_chars' => (int) config('assistant.max_source_chars'),
                'lost_after' => (int) config('assistant.worker.lost_after'),
            ],
            'billing' => [
                'points_enabled' => (bool) config('assistant.billing.enabled'),
                'quota_enforce' => (bool) config('assistant.billing.enforce'),
                'min_points' => (float) config('assistant.billing.min_points'),
                'ai_service_connected' => (string) config('assistant.ai_internal_token') !== '',
                'plan_billing_connected' => (bool) config('billing.enabled') && (string) config('billing.token') !== '',
                'features' => ['f_custom_page', 'f_page_assist'],
                'meters' => ['max_custom_pages', 'page_builds', 'storage_mb'],
            ],
            'page_limits' => [
                'max_pages_per_company' => (int) config('page.max_pages_per_company'),
                'max_versions_per_page' => (int) config('page.max_versions_per_page'),
                'max_source_bytes' => (int) config('page.max_source_bytes'),
                'max_manifest_bytes' => (int) config('page.max_manifest_bytes'),
                'max_sources' => (int) config('page.max_sources'),
                'query_rate_per_minute' => (int) config('page.query_rate_per_minute'),
                'build_rate_per_minute' => (int) config('page.build_rate_per_minute'),
                'access_cache_seconds' => (int) config('page.access_cache_seconds'),
                'query_cache_seconds' => (int) config('page.query_cache_seconds'),
                'build_timeout' => (int) config('page.build.timeout'),
            ],
            'shots' => ['driver' => (string) config('assistant.shots.driver'), 'keep' => (int) config('assistant.shots.keep')],
            'runtime_version' => $compiler->runtimeVersion(),
            'build_driver' => (string) config('page.build.driver'),
            'worker' => ['stale_queued_runs' => $stale],
            'settings_cache_seconds' => (int) config('page.settings_cache_seconds'),
        ]);
    }

    // ------------------------------------------------------------------
    // 页面助手开放范围
    // ------------------------------------------------------------------

    public function assistAccess(): JsonResponse
    {
        return response()->json($this->accessView());
    }

    public function updateAssistAccess(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'string', Rule::in(AssistAccess::MODES)],
            'company_ids' => ['present', 'array', 'max:'.AssistAccess::MAX_COMPANIES],
            'company_ids.*' => ['integer', 'min:1', 'max:999999999999999999'],
            'version' => ['required', 'integer', 'min:0'],
        ]);
        if (($bad = $this->needConfirm($request)) !== null) {
            return $bad;
        }
        $reason = $this->reason($request);
        $saved = $this->access->save((string) $data['mode'], (array) $data['company_ids'], $reason, $this->userId($request), (int) $data['version']);
        if ($saved === null) {
            return $this->conflict();
        }
        PlatformAudit::record($request, 'custom_page.assist_access.update', 'pg_setting', AssistAccess::KEY,
            ['before' => self::accessDigest($saved['before']), 'after' => self::accessDigest($saved['after'])], $reason);

        return response()->json($this->accessView());
    }

    public function resetAssistAccess(Request $request): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        if (($bad = $this->needConfirm($request)) !== null) {
            return $bad;
        }
        $reason = $this->reason($request);
        $saved = $this->access->reset((int) $data['version']);
        if ($saved === null) {
            return $this->conflict();
        }
        PlatformAudit::record($request, 'custom_page.assist_access.reset', 'pg_setting', AssistAccess::KEY,
            ['before' => self::accessDigest($saved['before']), 'after' => self::accessDigest($saved['after'])], $reason);

        return response()->json($this->accessView());
    }

    // ------------------------------------------------------------------
    // 平台示例页模板
    // ------------------------------------------------------------------

    /** 平台企业自己的页面（CompanyScope 已限定在当前企业 = 平台企业），每个页面最近 10 个编译通过的版本 */
    public function templateSources(): JsonResponse
    {
        $pages = Page::query()->orderByDesc('updated_at')->limit(200)->get();
        $versions = PageVersion::query()->whereIn('page_id', $pages->pluck('id')->all())->where('build_status', PageVersion::OK)
            ->orderByDesc('version_no')->get(['id', 'page_id', 'version_no', 'note', 'origin', 'created_at'])->groupBy('page_id');
        $items = [];
        foreach ($pages as $page) {
            $list = ($versions[$page->id] ?? collect())->take(10);
            if ($list->isEmpty()) {
                continue;
            }
            $items[] = Present::page($page) + ['versions' => $list->map(fn (PageVersion $v): array => [
                'id' => $v->id, 'version_no' => $v->version_no, 'note' => $v->note, 'origin' => $v->origin,
                'is_published' => $v->id === $page->published_version_id, 'created_at' => $v->created_at?->toIso8601String(),
            ])->values()->all()];
        }

        return response()->json(['items' => $items]);
    }

    public function templates(): JsonResponse
    {
        $items = PageTemplate::query()->orderBy('sort')->orderByDesc('id')->get();

        return response()->json(['items' => $items->map(fn (PageTemplate $t): array => TemplatePresenter::admin($t))->values()]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page_id' => ['required', 'integer', 'min:1'],
            'version_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ] + $this->metaRules(true));
        if (PageTemplate::query()->count() >= (int) config('page.max_templates', 200)) {
            return response()->json(['code' => 'PAGE_TEMPLATE_TOO_MANY', 'message' => '模板太多了，先删掉一些不用的'], 422);
        }
        $page = Page::query()->find((int) $data['page_id']);
        if ($page === null) {
            return response()->json(['code' => 'PAGE_NOT_FOUND', 'message' => '平台企业里没有这个页面'], 404);
        }
        $versionId = (int) ($data['version_id'] ?? $page->current_version_id);
        $version = $versionId > 0 ? PageVersion::query()->where('page_id', $page->id)->find($versionId) : null;
        if ($version === null) {
            return response()->json(['code' => 'PAGE_NOT_FOUND', 'message' => '没有这个版本'], 404);
        }
        if ($version->build_status !== PageVersion::OK) {
            return response()->json(['code' => 'PAGE_NOT_BUILT', 'message' => '这一版没有编译通过，不能存成模板'], 409);
        }
        $userId = $this->userId($request);
        $t = PageTemplate::query()->create([
            'name' => trim((string) $data['name']),
            'category' => trim((string) ($data['category'] ?? '')) ?: 'general',
            'description' => isset($data['description']) ? trim((string) $data['description']) : null,
            'sort' => (int) ($data['sort'] ?? 0),
            'manifest' => $version->manifest,
            'source' => $version->source,
            'source_digest' => hash('sha256', $version->source),
            'runtime_version' => $version->runtime_version,
            'status' => PageTemplate::DRAFT,
            'source_company_id' => (int) $page->company_id,
            'source_page_id' => $page->id,
            'source_version_id' => $version->id,
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);
        PlatformAudit::record($request, 'custom_page.template.create', 'pg_template', (string) $t->id,
            ['after' => ['name' => $t->name, 'status' => $t->status, 'source_page_id' => $page->id, 'source_version_id' => $version->id]], null, 3);

        return response()->json(TemplatePresenter::admin($t, true), 201);
    }

    public function showTemplate(int $id): JsonResponse
    {
        $t = PageTemplate::query()->find($id);

        return $t === null ? $this->templateMissing() : response()->json(TemplatePresenter::admin($t, true));
    }

    public function updateTemplate(Request $request, int $id): JsonResponse
    {
        $t = PageTemplate::query()->find($id);
        if ($t === null) {
            return $this->templateMissing();
        }
        $data = $request->validate($this->metaRules(false));
        $before = ['name' => $t->name, 'category' => $t->category, 'description' => $t->description, 'sort' => $t->sort];
        foreach (['name', 'category', 'description'] as $k) {
            if (array_key_exists($k, $data)) {
                $t->{$k} = $data[$k] === null ? ($k === 'description' ? null : $t->{$k}) : trim((string) $data[$k]);
            }
        }
        if (array_key_exists('sort', $data) && $data['sort'] !== null) {
            $t->sort = (int) $data['sort'];
        }
        if ($t->category === '') {
            $t->category = 'general';
        }
        $t->updated_by = $this->userId($request);
        $t->save();
        PlatformAudit::record($request, 'custom_page.template.update', 'pg_template', (string) $t->id,
            ['before' => $before, 'after' => ['name' => $t->name, 'category' => $t->category, 'description' => $t->description, 'sort' => $t->sort]], null, 3);

        return response()->json(TemplatePresenter::admin($t));
    }

    public function publishTemplate(Request $request, int $id): JsonResponse
    {
        return $this->setStatus($request, $id, PageTemplate::PUBLISHED);
    }

    public function unpublishTemplate(Request $request, int $id): JsonResponse
    {
        return $this->setStatus($request, $id, PageTemplate::OFFLINE);
    }

    public function destroyTemplate(Request $request, int $id): JsonResponse
    {
        $t = PageTemplate::query()->find($id);
        if ($t === null) {
            return $this->templateMissing();
        }
        if ($t->status === PageTemplate::PUBLISHED) {
            return response()->json(['code' => 'PAGE_TEMPLATE_PUBLISHED', 'message' => '模板还在发布中，先下架再删'], 409);
        }
        $t->delete();
        PlatformAudit::record($request, 'custom_page.template.delete', 'pg_template', (string) $id,
            ['before' => ['name' => $t->name, 'status' => $t->status, 'use_count' => $t->use_count]], null, 3);

        return response()->json(['ok' => true]);
    }

    public function sdk(SdkCatalog $catalog): JsonResponse
    {
        return response()->json($catalog->describe());
    }

    // ------------------------------------------------------------------

    private function setStatus(Request $request, int $id, string $status): JsonResponse
    {
        $t = PageTemplate::query()->find($id);
        if ($t === null) {
            return $this->templateMissing();
        }
        if (($bad = $this->needConfirm($request)) !== null) {
            return $bad;
        }
        $reason = $this->reason($request);
        $before = $t->status;
        if ($status === PageTemplate::OFFLINE && $before !== PageTemplate::PUBLISHED) {
            return response()->json(['code' => 'PAGE_TEMPLATE_NOT_PUBLISHED', 'message' => '这个模板没有在发布中'], 409);
        }
        $t->status = $status;
        if ($status === PageTemplate::PUBLISHED) {
            $t->published_by = $this->userId($request);
            $t->published_at = now();
        }
        $t->updated_by = $this->userId($request);
        $t->save();
        PlatformAudit::record($request, $status === PageTemplate::PUBLISHED ? 'custom_page.template.publish' : 'custom_page.template.unpublish',
            'pg_template', (string) $t->id, ['before' => ['status' => $before], 'after' => ['status' => $t->status, 'name' => $t->name]], $reason);

        return response()->json(TemplatePresenter::admin($t));
    }

    /** @return array<string, mixed> */
    private function accessView(): array
    {
        $cur = $this->access->current();

        return [
            'mode' => $cur['mode'],
            'company_ids' => $cur['company_ids'],
            'source' => $cur['source'],
            'version' => $cur['version'],
            'reason' => $cur['reason'],
            'updated_by' => $cur['updated_by'] ?: null,
            'updated_at' => $cur['updated_at'],
            'invalid_stored_value' => ! empty($cur['invalid']),
            'env_default' => AssistAccess::envDefault(),
            'modes' => AssistAccess::MODES,
            'cache_seconds' => (int) config('page.settings_cache_seconds'),
        ];
    }

    /** @param array<string, mixed> $v */
    private static function accessDigest(array $v): array
    {
        return ['mode' => $v['mode'] ?? null, 'company_ids' => $v['company_ids'] ?? [], 'source' => $v['source'] ?? null, 'version' => $v['version'] ?? 0];
    }

    /** @return array<string, list<mixed>> */
    private function metaRules(bool $create): array
    {
        return [
            'name' => [$create ? 'required' : 'sometimes', 'string', 'min:1', 'max:100'],
            'category' => ['sometimes', 'nullable', 'string', 'max:40'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'sort' => ['sometimes', 'nullable', 'integer', 'min:-9999', 'max:9999'],
        ];
    }

    /** L2：二次确认 + 原因 */
    private function needConfirm(Request $request): ?JsonResponse
    {
        $reason = trim((string) $request->input('reason', ''));
        if ($request->input('confirm') !== true || mb_strlen($reason) < 2 || mb_strlen($reason) > 200) {
            return response()->json(['code' => 'CONFIRM_REQUIRED', 'message' => '这项改动影响所有企业：请二次确认并写明原因（2–200 字）'], 422);
        }

        return null;
    }

    private function reason(Request $request): string
    {
        return mb_substr(trim((string) $request->input('reason', '')), 0, 200);
    }

    private function userId(Request $request): int
    {
        return (int) $request->attributes->get('user_id');
    }

    private function conflict(): JsonResponse
    {
        return response()->json(['code' => 'PAGE_SETTING_CONFLICT', 'message' => '刚才有人改过这项设置，请刷新后再改'], 409);
    }

    private function templateMissing(): JsonResponse
    {
        return response()->json(['code' => 'PAGE_TEMPLATE_NOT_FOUND', 'message' => '没有这个模板'], 404);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Page;
use App\Models\PageVersion;
use App\Page\Assistant\Assistant;
use App\Page\Build\BuildUnavailable;
use App\Page\Build\BundleStore;
use App\Page\Build\VersionBuilder;
use App\Page\Manifest\ManifestValidator;
use App\Page\Platform\CompanyClient;
use App\Page\Query\AccessGate;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 做页面的一侧：建页面、存版本（清单 + 源码）、检查、发布。
 * 都要企业管理员，而且有这个系统的设计权限（和平台里「能不能设计这个系统的栏目」是同一个判断）。
 * 页面、版本都按企业隔离（模型上的 BelongsToCompany）：别的企业的编号查不到，回 404。
 */
class PagesController extends Controller
{
    public function __construct(
        private readonly AccessGate $gate,
        private readonly CompanyClient $company,
        private readonly VersionBuilder $builder,
        private readonly BundleStore $bundles,
    ) {}

    /** GET /pages?system_id= 这个系统里的页面 */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['system_id' => ['required', 'integer', 'min:1']]);
        $pages = Page::query()->where('system_id', (int) $data['system_id'])->orderBy('id')->get();
        // 设计权限是按系统给的：拿其中一个栏目问一次就够了
        if ($pages->isNotEmpty() && ! $this->designer($request, (int) $data['system_id'], $pages->first()->column_id)) {
            return $this->forbidden();
        }
        if ($pages->isEmpty() && (! $request->attributes->get('is_admin') || ! app(\App\Page\Platform\CompanyClient::class)->canUseCustomPage((int) $request->attributes->get('user_id')))) {
            return $this->forbidden();
        }

        return response()->json(['items' => $pages->map(fn (Page $p): array => Present::page($p))->values()]);
    }

    /** POST /pages {system_id, column_id, name?} 给一个「自定义页面」栏目建页面；已经有了就回已有的 */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'system_id' => ['required', 'integer', 'min:1'],
            'column_id' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $systemId = (int) $data['system_id'];
        $columnId = (int) $data['column_id'];
        $userId = (int) $request->attributes->get('user_id');
        if (! $this->designer($request, $systemId, $columnId)) {
            return $this->forbidden();
        }
        $column = ($this->company->columns($userId, $systemId) ?? [])[$columnId] ?? null;
        if ($column === null || $column['node_type'] !== CompanyClient::NODE_TYPE) {
            return response()->json(['code' => 'PAGE_COLUMN_INVALID', 'message' => '这个栏目不是「自定义页面」栏目'], 422);
        }

        $existing = Page::query()->where('system_id', $systemId)->where('column_id', $columnId)->first();
        if ($existing !== null) {
            return response()->json(Present::page($existing));
        }
        // 套餐的自定义页面数（max_custom_pages，STOCK）：当前数由本服务数（页面按企业隔离，这里数的就是本企业的），不够回 billing 原文 402
        app(\App\Support\Billing\BillingClient::class)->check((int) $request->attributes->get('company_id'), 'max_custom_pages', 1, (float) Page::query()->count(), $userId);
        if (Page::query()->count() >= (int) config('page.max_pages_per_company')) {
            return response()->json(['code' => 'PAGE_TOO_MANY', 'message' => '页面太多了，先删掉一些不用的'], 422);
        }
        $name = trim((string) ($data['name'] ?? '')) ?: ($column['name'] !== '' ? $column['name'] : '未命名页面');
        try {
            $page = Page::query()->create([
                'system_id' => $systemId,
                'column_id' => $columnId,
                'name' => mb_substr($name, 0, 100),
                'status' => Page::DRAFT,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
        } catch (QueryException) {
            // 两个人同时建：唯一索引拦住后面那个，回先建的
            $page = Page::query()->where('system_id', $systemId)->where('column_id', $columnId)->firstOrFail();

            return response()->json(Present::page($page));
        }

        return response()->json(Present::page($page), 201);
    }

    /** GET /pages/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $page = $this->page($request, $id);
        if ($page instanceof JsonResponse) {
            return $page;
        }
        $out = Present::page($page);
        foreach (['current' => $page->current_version_id, 'published' => $page->published_version_id] as $name => $versionId) {
            $version = $versionId ? PageVersion::query()->where('page_id', $page->id)->find($versionId) : null;
            $out[$name.'_version'] = $version ? Present::version($version, $page) : null;
        }

        return response()->json($out);
    }

    /** PATCH /pages/{id} {name} */
    public function update(Request $request, int $id): JsonResponse
    {
        $page = $this->page($request, $id);
        if ($page instanceof JsonResponse) {
            return $page;
        }
        $data = $request->validate(['name' => ['required', 'string', 'min:1', 'max:100']]);
        $page->name = trim($data['name']);
        $page->updated_by = (int) $request->attributes->get('user_id');
        $page->save();

        return response()->json(Present::page($page));
    }

    /** DELETE /pages/{id} 连同全部版本和编译出来的文件。栏目本身不动（栏目在平台的栏目配置里删）。 */
    public function destroy(Request $request, int $id, Assistant $assistant): JsonResponse
    {
        $page = $this->page($request, $id);
        if ($page instanceof JsonResponse) {
            return $page;
        }
        // 页面助手的对话、截图、没做完的任务一起删（正在跑的那一轮下一步找不到页面，自己停）
        $assistant->purge($page->id);
        $keys = PageVersion::query()->where('page_id', $page->id)->whereNotNull('bundle_key')->pluck('bundle_key')->all();
        DB::transaction(function () use ($page): void {
            PageVersion::query()->where('page_id', $page->id)->delete();
            $page->delete();
        });
        foreach ($keys as $key) {
            $this->bundles->delete($key);
        }

        return response()->json(['ok' => true]);
    }

    /** GET /pages/{id}/versions 最近的在前，不带源码 */
    public function versions(Request $request, int $id): JsonResponse
    {
        $page = $this->page($request, $id);
        if ($page instanceof JsonResponse) {
            return $page;
        }
        $versions = PageVersion::query()->where('page_id', $page->id)->orderByDesc('version_no')->limit(100)
            ->get(['id', 'company_id', 'page_id', 'version_no', 'build_status', 'build_errors', 'runtime_version', 'bundle_bytes', 'origin', 'note', 'created_by', 'created_at']);

        $names = $this->names($versions->pluck('created_by')->all());

        return response()->json(['items' => $versions->map(fn (PageVersion $v): array => Present::version($v, $page) + ['created_by_name' => $names[(int) $v->created_by] ?? null])->values()]);
    }

    /**
     * 存这些版本的人叫什么（工作台「版本」页要显示）。查不到的没有这个键。
     * 问的是平台的成员资料，有缓存；一个页面的版本通常就一两个人存的。
     *
     * @param  list<int|string|null>  $userIds
     * @return array<int, string>
     */
    private function names(array $userIds): array
    {
        $out = [];
        foreach (array_slice(array_values(array_unique(array_filter(array_map('intval', $userIds), fn (int $id): bool => $id > 0))), 0, 20) as $userId) {
            $name = trim((string) ($this->company->viewer($userId)['name'] ?? ''));
            if ($name !== '') {
                $out[$userId] = $name;
            }
        }

        return $out;
    }

    /** GET /pages/{id}/versions/{vid} 带清单和源码 */
    public function version(Request $request, int $id, int $vid): JsonResponse
    {
        $page = $this->page($request, $id);
        if ($page instanceof JsonResponse) {
            return $page;
        }
        $version = PageVersion::query()->where('page_id', $page->id)->find($vid);
        if ($version === null) {
            return $this->notFound('没有这个版本');
        }

        return response()->json(Present::version($version, $page, true) + ['created_by_name' => $this->names([$version->created_by])[(int) $version->created_by] ?? null]);
    }

    /**
     * POST /pages/{id}/versions {manifest, source, note?, origin?} 存一版并编译。
     * 清单不对：422 PAGE_MANIFEST_INVALID + errors[{path, message}]，不存。
     * 清单对：201，回这一版；build_status 是 ok 或 failed（failed 时 build_errors 里是「第几行、什么问题」）。
     */
    public function storeVersion(Request $request, int $id): JsonResponse
    {
        $page = $this->page($request, $id);
        if ($page instanceof JsonResponse) {
            return $page;
        }
        $input = $this->versionInput($request);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        $origin = in_array($request->input('origin'), ['manual', 'ai'], true) ? (string) $request->input('origin') : 'manual';
        try {
            $saved = $this->builder->save($page, $input['manifest'], $input['source'], (int) $request->attributes->get('user_id'), trim((string) $request->input('note', '')), $origin);
        } catch (BuildUnavailable $e) {
            return $this->buildDown($e);
        }
        if ($saved['version'] === null) {
            return $this->manifestInvalid($saved['manifest_errors']);
        }

        return response()->json(Present::version($saved['version'], $page->refresh(), true), 201);
    }

    /** POST /pages/{id}/versions/{vid}/build 重新查清单、重新编译这一版 */
    public function rebuild(Request $request, int $id, int $vid): JsonResponse
    {
        $page = $this->page($request, $id);
        if ($page instanceof JsonResponse) {
            return $page;
        }
        $version = PageVersion::query()->where('page_id', $page->id)->find($vid);
        if ($version === null) {
            return $this->notFound('没有这个版本');
        }
        try {
            $errors = $this->builder->rebuild($page, $version, (int) $request->attributes->get('user_id'));
        } catch (BuildUnavailable $e) {
            return $this->buildDown($e);
        }
        if ($errors !== []) {
            return $this->manifestInvalid($errors);
        }

        return response()->json(Present::version($version, $page, true));
    }

    /**
     * POST /pages/check {system_id, column_id, manifest, source} 只查不存（给写页面的人和 AI 反复试用）。
     * 回 {ok, manifest_errors[{path, message}], build_errors[{line, column, rule, message}], sources[…]}。
     */
    public function check(Request $request): JsonResponse
    {
        $data = $request->validate([
            'system_id' => ['required', 'integer', 'min:1'],
            'column_id' => ['required', 'integer', 'min:1'],
        ]);
        if (! $this->designer($request, (int) $data['system_id'], (int) $data['column_id'])) {
            return $this->forbidden();
        }
        $input = $this->versionInput($request);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        try {
            $result = $this->builder->check($input['manifest'], $input['source'], (int) $data['system_id'], (int) $request->attributes->get('user_id'));
        } catch (BuildUnavailable $e) {
            return $this->buildDown($e);
        }

        return response()->json([
            'ok' => $result['manifest_errors'] === [] && $result['build_errors'] === [],
            'manifest_errors' => $result['manifest_errors'],
            'build_errors' => $result['build_errors'],
            'sources' => Present::sources($result['sources']),
        ]);
    }

    /**
     * GET /pages/catalog?system_id=&column_id=[&form=栏目号 | &flow=数据流号] 写清单之前看「能读什么」。
     * column_id 是正在做的那个自定义页面栏目（拿它核对设计权限）。
     * 不带 form / flow：回这个系统里的表单栏目 {forms: [{column_id, name, type}]}（数据流列不出来，平台没有给内部用的清单接口，要知道数据流号）。
     * 带 form 或 flow：回这个数据源的字段 {kind, label, fields: [{name, label, type}]}；查不到是 422 PAGE_SOURCE_INVALID。
     */
    public function catalog(Request $request, ManifestValidator $validator): JsonResponse
    {
        $data = $request->validate([
            'system_id' => ['required', 'integer', 'min:1'],
            'column_id' => ['required', 'integer', 'min:1'],
            'form' => ['sometimes', 'integer', 'min:1'],
            'flow' => ['sometimes', 'integer', 'min:1'],
        ]);
        $systemId = (int) $data['system_id'];
        $userId = (int) $request->attributes->get('user_id');
        if (! $this->designer($request, $systemId, (int) $data['column_id'])) {
            return $this->forbidden();
        }
        if (isset($data['form']) || isset($data['flow'])) {
            $from = isset($data['form']) ? ['form' => [$systemId, (int) $data['form']]] : ['flow' => (int) $data['flow']];
            $found = $validator->describe($from, $systemId, $userId);
            if ($found['source'] === null) {
                return response()->json(['code' => 'PAGE_SOURCE_INVALID', 'message' => $found['errors'][0]['message'] ?? '这个数据源用不了', 'errors' => $found['errors']], 422);
            }

            return response()->json($found['source']);
        }
        $forms = [];
        foreach ($this->company->columns($userId, $systemId) ?? [] as $columnId => $column) {
            if (in_array($column['node_type'], ['form', 'flow_form'], true)) {
                $forms[] = ['column_id' => $columnId, 'name' => $column['name'], 'type' => $column['node_type']];
            }
        }

        return response()->json(['forms' => $forms]);
    }

    /** POST /pages/{id}/publish {version_id?} 发布一版（不写就是最新的那版）。要编译通过。 */
    public function publish(Request $request, int $id): JsonResponse
    {
        $page = $this->page($request, $id);
        if ($page instanceof JsonResponse) {
            return $page;
        }
        $data = $request->validate(['version_id' => ['sometimes', 'nullable', 'integer', 'min:1']]);
        $versionId = (int) ($data['version_id'] ?? $page->current_version_id);
        $version = $versionId > 0 ? PageVersion::query()->where('page_id', $page->id)->find($versionId) : null;
        if ($version === null) {
            return $this->notFound('没有可以发布的版本');
        }
        if ($version->build_status !== PageVersion::OK || ! $this->bundles->exists($version->bundle_key)) {
            return response()->json(['code' => 'PAGE_NOT_BUILT', 'message' => '这一版没有编译通过，不能发布', 'errors' => $version->build_errors ?? []], 409);
        }
        $userId = (int) $request->attributes->get('user_id');
        $errors = $this->builder->refresh($page, $version, $userId);
        if ($errors !== []) {
            return $this->manifestInvalid($errors);
        }
        $page->status = Page::PUBLISHED;
        $page->published_version_id = $version->id;
        $page->published_at = now();
        $page->published_by = $userId;
        $page->updated_by = $userId;
        $page->save();

        return response()->json(Present::page($page));
    }

    /** POST /pages/{id}/unpublish 撤下来：栏目还在，打开是「还没有发布」 */
    public function unpublish(Request $request, int $id): JsonResponse
    {
        $page = $this->page($request, $id);
        if ($page instanceof JsonResponse) {
            return $page;
        }
        $page->status = Page::DRAFT;
        $page->published_version_id = null;
        $page->published_at = null;
        $page->published_by = null;
        $page->updated_by = (int) $request->attributes->get('user_id');
        $page->save();

        return response()->json(Present::page($page));
    }

    // ------------------------------------------------------------------

    private function designer(Request $request, int $systemId, int $columnId): bool
    {
        return $this->gate->canDesign((int) $request->attributes->get('user_id'), (bool) $request->attributes->get('is_admin'), $systemId, $columnId);
    }

    /** 取页面并核对设计权限。别的企业的页面查不到（404）；本企业的但没有设计权限是 403。 */
    private function page(Request $request, int $id): Page|JsonResponse
    {
        $page = Page::query()->find($id);
        if ($page === null) {
            return $this->notFound('没有这个页面');
        }
        if (! $this->designer($request, $page->system_id, $page->column_id)) {
            return $this->forbidden();
        }

        return $page;
    }

    /** @return array{manifest: mixed, source: string}|JsonResponse */
    private function versionInput(Request $request): array|JsonResponse
    {
        $source = $request->input('source');
        $manifest = $request->input('manifest');
        if (! is_string($source) || trim($source) === '') {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '请求参数不完整或格式不对：source', 'errors' => ['source' => ['页面源码不能是空的']]], 422);
        }
        if (strlen($source) > (int) config('page.max_source_bytes')) {
            return response()->json(['code' => 'PAGE_SOURCE_TOO_LARGE', 'message' => '页面源码太大了'], 422);
        }
        if (! is_array($manifest)) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '请求参数不完整或格式不对：manifest', 'errors' => ['manifest' => ['数据清单要是一个对象']]], 422);
        }
        if (strlen((string) json_encode($manifest)) > (int) config('page.max_manifest_bytes')) {
            return response()->json(['code' => 'PAGE_MANIFEST_TOO_LARGE', 'message' => '数据清单太大了'], 422);
        }

        return ['manifest' => $manifest, 'source' => $source];
    }

    /** @param  list<array{path: string, message: string}>  $errors */
    private function manifestInvalid(array $errors): JsonResponse
    {
        return response()->json(['code' => 'PAGE_MANIFEST_INVALID', 'message' => '数据清单有问题：'.$errors[0]['message'], 'errors' => $errors], 422);
    }

    private function buildDown(BuildUnavailable $e): JsonResponse
    {
        return response()->json(['code' => 'PAGE_BUILD_UNAVAILABLE', 'message' => $e->getMessage().'，请稍后再试'], 503);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['code' => 'PAGE_FORBIDDEN', 'message' => '只有企业管理员、并且有这个系统设计权限的人才能做页面'], 403);
    }

    private function notFound(string $message): JsonResponse
    {
        return response()->json(['code' => 'PAGE_NOT_FOUND', 'message' => $message], 404);
    }
}

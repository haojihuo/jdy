<?php

namespace App\Http\Controllers;

use App\Models\Page;
use App\Models\PageVersion;
use App\Page\Access\DataScope;
use App\Page\Build\BundleStore;
use App\Page\Build\Compiler;
use App\Page\Platform\CompanyClient;
use App\Page\Platform\PlatformUnavailable;
use App\Page\Query\AccessGate;
use App\Page\Query\QueryDenied;
use App\Page\Query\QueryRejected;
use App\Page\Query\QueryRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * 看页面的一侧：打开栏目时取页面、页面运行时取数。
 * 每一次都先问「这个人能不能打开这个栏目」（AccessGate::canOpen）；企业号只从登录身份来（网关带过来的头），
 * 请求体里不收企业号；取数只按存下来的清单取，页面传什么都越不过清单。
 */
class RuntimeController extends Controller
{
    public function __construct(
        private readonly AccessGate $gate,
        private readonly CompanyClient $company,
        private readonly QueryRunner $runner,
        private readonly Compiler $compiler,
        private readonly BundleStore $bundles,
    ) {}

    /**
     * GET /pages/by-column?system_id=&column_id=[&version_id=]
     * 平台前端打开「自定义页面」栏目时调：回页面文件的地址、数据源的字段、访问者是谁。
     * version_id 只给做页面的人预览没发布的版本用。
     */
    public function byColumn(Request $request): JsonResponse
    {
        $data = $request->validate([
            'system_id' => ['required', 'integer', 'min:1'],
            'column_id' => ['required', 'integer', 'min:1'],
            'version_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        $systemId = (int) $data['system_id'];
        $columnId = (int) $data['column_id'];
        $userId = (int) $request->attributes->get('user_id');
        $canDesign = $this->gate->canDesign($userId, (bool) $request->attributes->get('is_admin'), $systemId, $columnId);
        if (! $canDesign && ! $this->gate->canOpen($userId, $systemId, $columnId)) {
            return $this->noAccess();
        }

        $page = Page::query()->where('system_id', $systemId)->where('column_id', $columnId)->first();
        if ($page === null) {
            return response()->json(['code' => 'PAGE_EMPTY', 'message' => '这个栏目还没有页面内容', 'can_design' => $canDesign], 404);
        }
        $preview = ! empty($data['version_id']);
        if ($preview && ! $canDesign) {
            return $this->noAccess();
        }
        $versionId = $preview ? (int) $data['version_id'] : (int) $page->published_version_id;
        $version = $versionId > 0 ? PageVersion::query()->where('page_id', $page->id)->find($versionId) : null;
        if ($version === null) {
            return response()->json(['code' => 'PAGE_NOT_PUBLISHED', 'message' => '这个页面还没有发布', 'can_design' => $canDesign, 'page' => $canDesign ? Present::page($page) : null], 404);
        }
        $runtime = $this->compiler->runtimeVersion();
        if ($version->build_status !== PageVersion::OK || $runtime === null || ! $this->bundles->exists($version->bundle_key)) {
            return response()->json(['code' => 'PAGE_NOT_BUILT', 'message' => '这一版页面没有编译好，打不开', 'can_design' => $canDesign], 409);
        }

        $prefix = (string) config('page.public_prefix');

        return response()->json([
            'page' => ['id' => $page->id, 'name' => $page->name, 'system_id' => $page->system_id, 'column_id' => $page->column_id, 'status' => $page->status],
            'version' => ['id' => $version->id, 'version_no' => $version->version_no, 'published' => $version->id === $page->published_version_id],
            'bundle' => [
                'key' => $version->bundle_key,
                'runtime' => $runtime,
                // 平台前端把这个地址放进 <iframe sandbox="allow-scripts">（同一个站点下的相对地址）
                'shell_url' => "{$prefix}/rt/{$runtime}/shell.html?b={$version->bundle_key}",
            ],
            'sources' => Present::sources($version->resolved['sources'] ?? []),
            'data_scope' => DataScope::of($version->resolved),
            'viewer' => $this->company->viewer($userId),
            'can_design' => $canDesign,
        ]);
    }

    /**
     * POST /pages/{id}/query {source, params?, version_id?}
     * 页面里 sdk.query() 最后落到这里。回 {items, total, page, page_size, has_more, updated_at}。
     */
    public function query(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:32'],
            'params' => ['sometimes', 'nullable', 'array'],
            'version_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        $userId = (int) $request->attributes->get('user_id');
        // 别的企业的页面号在这里查不到：和「没有这个页面」是同一个回答
        $page = Page::query()->find($id);
        if ($page === null) {
            return response()->json(['code' => 'PAGE_NOT_FOUND', 'message' => '没有这个页面'], 404);
        }
        $preview = ! empty($data['version_id']);
        if ($preview) {
            if (! $this->gate->canDesign($userId, (bool) $request->attributes->get('is_admin'), $page->system_id, $page->column_id)) {
                return $this->noAccess();
            }
        } elseif (! $this->gate->canOpen($userId, $page->system_id, $page->column_id)) {
            return $this->noAccess();
        }
        $versionId = $preview ? (int) $data['version_id'] : (int) $page->published_version_id;
        $version = $versionId > 0 ? PageVersion::query()->where('page_id', $page->id)->find($versionId) : null;
        if ($version === null) {
            return response()->json(['code' => 'PAGE_NOT_PUBLISHED', 'message' => '这个页面还没有发布'], 404);
        }

        $params = $data['params'] ?? [];
        if (count($params) > (int) config('page.max_params') + 4) {
            return response()->json(['code' => 'PAGE_QUERY_INVALID', 'message' => '参数太多了'], 422);
        }
        try {
            $result = $this->runner->run($version, $data['source'], $params, $this->company->viewer($userId));
        } catch (QueryDenied $e) {
            return response()->json(['code' => 'PAGE_SOURCE_DENIED', 'message' => $e->getMessage()], 403);
        } catch (QueryRejected $e) {
            return response()->json(['code' => 'PAGE_QUERY_INVALID', 'message' => $e->getMessage()], 422);
        } catch (PlatformUnavailable $e) {
            Log::warning('page.query.platform', ['page_id' => $page->id, 'source' => $data['source'], 'reason' => $e->reason, 'error' => $e->getMessage()]);
            if ($e->reason === 'stale') {
                // 表单、数据流在页面发布以后改过或者删了：页面要重新发布
                return response()->json(['code' => 'PAGE_SOURCE_STALE', 'message' => '这个页面用到的数据变了，请联系管理员重新发布页面'], 409);
            }
            if ($e->reason === 'updating') {
                return response()->json(['code' => 'PAGE_SOURCE_UPDATING', 'message' => $e->getMessage()], 503);
            }

            return response()->json(['code' => 'PAGE_PLATFORM_UNAVAILABLE', 'message' => '数据暂时取不到，请稍后再试'], 502);
        }

        return response()->json($result);
    }

    private function noAccess(): JsonResponse
    {
        return response()->json(['code' => 'PAGE_NO_ACCESS', 'message' => '你没有权限查看这个页面'], 403);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Page;
use App\Models\PageTemplate;
use App\Page\Admin\TemplatePresenter;
use App\Page\Build\BuildUnavailable;
use App\Page\Build\VersionBuilder;
use App\Page\Query\AccessGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 企业端「从平台模板创建」（平台后台 X5；方案 A4 C10：平台示例页，企业一键复制）。
 *
 *   GET  /pages/templates                 平台发布中的模板（企业管理员；做页面的人都是管理员）
 *   GET  /pages/templates/{tid}           一个模板（带清单和源码，给工作台预览 / 放进编辑区）
 *   POST /pages/{id}/from-template        {template_id} 把模板存成这个页面的新一版并编译（过套餐 f_custom_page、页面编译计量，与手工存一版完全一样）
 *
 * 复制是快照：模板以后改了、下架了，已复制的页面不变。
 * 模板的数据清单读的是平台企业的表单 / 数据流；复制到别的企业时清单多半对不上（栏目不存在、没有权限）——
 * 这时不存，回 422 PAGE_TEMPLATE_NEEDS_SOURCES + 清单错误 + 模板内容，工作台把它放进「代码」「清单」编辑区，
 * 让人把数据源换成自己企业的再保存。清单本来就是空的（纯展示页）或者恰好对得上的，直接存好。
 */
class PageTemplatesController extends Controller
{
    public function __construct(
        private readonly AccessGate $gate,
        private readonly VersionBuilder $builder,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $request->attributes->get('is_admin') || ! app(\App\Page\Platform\CompanyClient::class)->canUseCustomPage((int) $request->attributes->get('user_id'))) {
            return $this->forbidden();
        }
        $items = PageTemplate::query()->where('status', PageTemplate::PUBLISHED)->orderBy('sort')->orderByDesc('id')->limit(200)->get();

        return response()->json(['items' => $items->map(fn (PageTemplate $t): array => TemplatePresenter::tenant($t))->values()]);
    }

    public function show(Request $request, int $tid): JsonResponse
    {
        if (! $request->attributes->get('is_admin') || ! app(\App\Page\Platform\CompanyClient::class)->canUseCustomPage((int) $request->attributes->get('user_id'))) {
            return $this->forbidden();
        }
        $t = PageTemplate::query()->where('status', PageTemplate::PUBLISHED)->find($tid);

        return $t === null ? $this->missing() : response()->json(TemplatePresenter::tenant($t, true));
    }

    public function apply(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['template_id' => ['required', 'integer', 'min:1']]);
        $page = Page::query()->find($id);
        if ($page === null) {
            return response()->json(['code' => 'PAGE_NOT_FOUND', 'message' => '没有这个页面'], 404);
        }
        $userId = (int) $request->attributes->get('user_id');
        if (! $this->gate->canDesign($userId, (bool) $request->attributes->get('is_admin'), $page->system_id, $page->column_id)) {
            return $this->forbidden();
        }
        $t = PageTemplate::query()->where('status', PageTemplate::PUBLISHED)->find((int) $data['template_id']);
        if ($t === null) {
            return $this->missing();
        }
        PageTemplate::query()->whereKey($t->id)->increment('use_count');

        try {
            $saved = $this->builder->save($page, $t->manifest, $t->source, $userId, mb_substr('来自平台模板「'.$t->name.'」', 0, 200), 'manual', false);
        } catch (BuildUnavailable $e) {
            return response()->json(['code' => 'PAGE_BUILD_UNAVAILABLE', 'message' => $e->getMessage().'，请稍后再试'], 503);
        }
        if ($saved['version'] === null) {
            return response()->json([
                'code' => 'PAGE_TEMPLATE_NEEDS_SOURCES',
                'message' => '模板里的数据源在你的企业里用不了，已经把模板放进编辑区：把「清单」里的数据源换成自己企业的表单或数据流再保存。',
                'errors' => $saved['manifest_errors'],
                'template' => TemplatePresenter::tenant($t, true),
            ], 422);
        }

        return response()->json(Present::version($saved['version'], $page->refresh(), true), 201);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['code' => 'PAGE_FORBIDDEN', 'message' => '只有企业管理员、并且有这个系统设计权限的人才能做页面'], 403);
    }

    private function missing(): JsonResponse
    {
        return response()->json(['code' => 'PAGE_TEMPLATE_NOT_FOUND', 'message' => '这个模板不在了（可能已经下架）'], 404);
    }
}

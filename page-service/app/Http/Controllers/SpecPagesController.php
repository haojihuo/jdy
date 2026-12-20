<?php

namespace App\Http\Controllers;

use App\Models\AssistRun;
use App\Models\Page;
use App\Page\Assistant\Assistant;
use App\Page\Assistant\AssistantError;
use App\Page\Platform\CompanyClient;
use App\Page\Query\AccessGate;
use App\Support\Billing\BillingDenied;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 按需求书生成页面（契约 17 · A9），只给 ai-service 调（中间件 ai.internal）。
 *
 * GET  /page-internal/spec-capability   这家企业能不能用页面 AI {enabled, reason}
 * POST /page-internal/spec-runs         {system_id, column_id, name?, spec_text, spec?, auto_publish?, ref?}
 *                                       → 给栏目建页面（已有就用已有的）+ 排一轮自动模式的页面助手任务，202 {page_id, run_id, status}
 * GET  /page-internal/spec-runs/{page}  最近一轮的进度 {run_status, published, version_id, error, activity}
 *
 * 安全约束一条不放宽：栏目要是本企业系统里的「自定义页面」栏目；交需求书的人要是企业管理员并有这个系统的设计权限（与手动做页面同一个判断）；
 * 套餐的页面数 / 功能开关 / 助手运行次数照常扣；页面照样走沙箱编译、数据清单校验和取数权限。
 */
class SpecPagesController extends Controller
{
    public function __construct(
        private readonly AccessGate $gate,
        private readonly CompanyClient $company,
        private readonly Assistant $assistant,
    ) {}

    public function capability(Request $request): JsonResponse
    {
        $reason = $this->assistant->disabledReason((int) $request->attributes->get('company_id'));

        return response()->json([
            'enabled' => $reason === null,
            'reason' => $reason === null ? null : $reason.'自定义页面的需求书已经保存，请联系平台开通页面 AI 后再生成。',
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'system_id' => ['required', 'integer', 'min:1'],
            'column_id' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'spec_text' => ['required', 'string', 'min:1', 'max:'.max(200, (int) config('assistant.max_message_chars') - 150)],
            'spec' => ['sometimes', 'nullable', 'array'],
            'auto_publish' => ['sometimes', 'boolean'],
            'ref' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);
        $companyId = (int) $request->attributes->get('company_id');
        $userId = (int) $request->attributes->get('user_id');
        $systemId = (int) $data['system_id'];
        $columnId = (int) $data['column_id'];

        $reason = $this->assistant->disabledReason($companyId);
        if ($reason !== null) {
            return response()->json(['code' => 'ASSISTANT_DISABLED', 'message' => $reason], 403);
        }
        if (! $this->gate->canDesign($userId, (bool) $request->attributes->get('is_admin'), $systemId, $columnId)) {
            return response()->json(['code' => 'PAGE_FORBIDDEN', 'message' => '发布系统的人要是企业管理员、并且有这个系统的设计权限，才能让页面 AI 做页面'], 403);
        }
        $column = ($this->company->columns($userId, $systemId) ?? [])[$columnId] ?? null;
        if ($column === null || $column['node_type'] !== CompanyClient::NODE_TYPE) {
            return response()->json(['code' => 'PAGE_COLUMN_INVALID', 'message' => '这个栏目不是「自定义页面」栏目'], 422);
        }

        $page = Page::query()->where('system_id', $systemId)->where('column_id', $columnId)->first();
        if ($page === null) {
            try {
                // 与 PagesController::store 相同的两道：套餐页面数（STOCK）、每家企业的页面上限
                app(\App\Support\Billing\BillingClient::class)->check($companyId, 'max_custom_pages', 1, (float) Page::query()->count(), $userId);
            } catch (BillingDenied $e) {
                return $e->toResponse();
            }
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
                $page = Page::query()->where('system_id', $systemId)->where('column_id', $columnId)->firstOrFail();
            }
        }

        $text = "（这是 AI 生成系统时按需求书自动发起的任务，没有人在线回答问题、确认方案。按需求书做，拿不准就选保守、只读的做法，做完编译通过后调 done。）\n\n".trim($data['spec_text']);
        try {
            $out = $this->assistant->send($page, $userId, mb_substr($text, 0, (int) config('assistant.max_message_chars')), [
                'auto' => true,
                'auto_publish' => (bool) ($data['auto_publish'] ?? true),
                'ref' => $data['ref'] ?? null,
                'delegate' => $request->attributes->get('delegate'),
            ]);
        } catch (AssistantError $e) {
            return response()->json(['code' => $e->errorCode, 'message' => $e->getMessage(), 'page_id' => $page->id] + ($e->data !== null ? ['data' => $e->data] : []), $e->status);
        }

        return response()->json(['page_id' => $page->id, 'run_id' => $out['run_id'], 'status' => $out['status']], 202);
    }

    public function status(Request $request, int $id): JsonResponse
    {
        $page = Page::query()->find($id);
        if ($page === null) {
            return response()->json(['code' => 'PAGE_NOT_FOUND', 'message' => '没有这个页面'], 404);
        }
        $run = AssistRun::query()->where('page_id', $page->id)->orderByDesc('id')->first();
        $runStatus = match (true) {
            $run === null => 'none',
            in_array($run->status, AssistRun::ACTIVE, true) => 'running',
            default => (string) $run->status,
        };
        $state = (array) ($run?->state ?? []);
        $error = match ($runStatus) {
            'failed' => (string) ($run->error ?? '页面 AI 这一轮没做完。'),
            'stopped' => '页面 AI 这一轮被停下了。',
            'done' => $state['auto_publish_error'] ?? null,
            default => null,
        };

        return response()->json([
            'page_id' => $page->id,
            'run_id' => $run?->id,
            'run_status' => $runStatus,
            'version_id' => (int) ($state['built_version_id'] ?? 0) ?: null,
            // 这一轮是自动发布的就看这一轮发没发成；否则看页面现在是不是已发布
            'published' => $runStatus === 'done' && array_key_exists('auto_published', $state)
                ? (bool) $state['auto_published']
                : $page->status === Page::PUBLISHED && (int) $page->published_version_id > 0,
            'published_version_id' => $page->published_version_id,
            'error' => $error,
        ]);
    }
}

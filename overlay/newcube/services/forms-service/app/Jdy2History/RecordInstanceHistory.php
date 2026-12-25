<?php

namespace App\Jdy2History;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（第四波 Z3）：表单实例写接口的留痕中间件。由 Jdy2FormHistoryServiceProvider 按路径挂到已有路由上。
 *
 * 做法：进控制器前读一次记录（主表 + 子表行），控制器返回 2xx 后再读一次，两份比出差异，写进 jdy2_instance_history。
 * 写前读失败、写后读失败、写历史失败都只记日志，响应原样返回——留痕永远不能让业务写入失败。
 *
 *   POST   /api/v1/forms/instances                    create（响应里拿新记录号）
 *   PATCH  /api/v1/forms/instances                    update；本次请求里调过 workflow 的 sync-form-data（= 审批人按节点改字段）记 approval
 *   DELETE /api/v1/forms/instances                    delete
 *   POST / PATCH / DELETE /api/v1/forms/instances/subform-lines   subform_create / subform_update / subform_delete
 *   POST   /api/v1/internal/docgen/instances          create，source=docgen（重放的 200 不记）
 *   PATCH  /api/v1/internal/docgen/instances/fields   system，source=docgen（单据回写只读字段）
 *   PATCH  /api/v1/internal/docgen/instances/rows     system，source=docgen（跟随来源 / 并单改子表行）
 *
 * 例外：PATCH 在「表单已保存、同步审批快照失败」时上游回 502（数据其实已经写了），这种也照记，否则会漏一条真实修改。
 */
class RecordInstanceHistory
{
    public function __construct(
        private readonly InstanceSnapshotReader $reader,
        private readonly InstanceHistoryRecorder $recorder,
        private readonly HistoryRequestState $state,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! InstanceHistoryRecorder::enabled()) {
            return $next($request);
        }

        $route = $this->classify($request);
        if ($route === null) {
            return $next($request);
        }

        $maxLines = (int) config('jdy2_form_history.max_lines', 2000);
        $before = null;
        if ($route['instance_id'] !== '') {
            try {
                $before = $this->reader->read($route['company_id'], $route['header_system_id'], $route['instance_id'], $maxLines);
            } catch (\Throwable $e) {
                Log::warning('jdy2.form_history.before_failed', ['error' => $e->getMessage(), 'path' => $request->path()]);
            }
            if ($before === null) {
                // 记录不存在（控制器会自己报 404），或者读不到：都不留痕
                return $next($request);
            }
        }

        $this->state->reset();
        $response = $next($request);

        try {
            $this->afterWrite($request, $response, $route, $before, $maxLines);
        } catch (\Throwable $e) {
            Log::error('jdy2.form_history.after_failed', ['error' => $e->getMessage(), 'path' => $request->path()]);
        }

        return $response;
    }

    /**
     * @param  array{kind: string, company_id: int, header_system_id: int, instance_id: string, actor: int, source: string, docgen: bool}  $route
     * @param  array<string, mixed>|null  $before
     */
    private function afterWrite(Request $request, Response $response, array $route, ?array $before, int $maxLines): void
    {
        $status = $response->getStatusCode();
        $partial = $status === 502 && $route['kind'] === 'update';
        if (! ($status >= 200 && $status < 300) && ! $partial) {
            return;
        }

        $instanceId = $route['instance_id'];
        $op = $route['kind'];
        if ($op === 'create') {
            $body = json_decode((string) $response->getContent(), true);
            if (! is_array($body) || ($body['replayed'] ?? false) === true || $status !== 201) {
                return;
            }
            $instanceId = strtolower((string) ($body['mongo_instance_id'] ?? $body['instance_id'] ?? ''));
            if (strlen($instanceId) !== 24) {
                return;
            }
        }

        $after = $op === 'delete' ? null : $this->reader->read($route['company_id'], $route['header_system_id'], $instanceId, $maxLines);
        if ($op !== 'delete' && $after === null) {
            return;
        }

        $source = $route['source'];
        if ($op === 'update' && $this->state->approvalSynced()) {
            $op = 'approval';
            $source = 'approval';
        }

        $ref = $after ?? $before;
        $fieldSchema = $this->reader->latestFieldSchema(
            $route['company_id'],
            $route['header_system_id'],
            (int) ($ref['system_id'] ?? 0),
            (int) ($ref['column_id'] ?? 0),
            (string) ($ref['definition_mongo_object_id'] ?? '')
        );

        $actor = $route['actor'];
        $meta = ['request_id' => InstanceHistoryRecorder::requestId()];
        if ($route['docgen']) {
            $meta['actor_name'] = $actor > 0 ? '' : '系统';
            if ($route['kind'] === 'create') {
                $actor = (int) $request->input('created_by', 0);
                $meta['actor_name'] = '';
                // 单据生成写来的说明：草稿里哪一项没自动填、为什么（只有内部口令能走到这个入口）
                $note = $request->input('note');
                if (is_string($note) && trim($note) !== '') {
                    $meta['note'] = trim($note);
                }
            }
        }
        if ($partial) {
            $meta['note'] = '表单已保存，但同步到流转失败';
        }

        $this->recorder->recordSnapshots($route['company_id'], $instanceId, $op, $before, $after, $fieldSchema, $actor, $source, $meta);
    }

    /**
     * @return array{kind: string, company_id: int, header_system_id: int, instance_id: string, actor: int, source: string, docgen: bool}|null
     */
    private function classify(Request $request): ?array
    {
        $uri = trim((string) ($request->route()?->uri() ?? $request->path()), '/');
        $method = strtoupper($request->getMethod());
        $actor = (int) $request->headers->get('X-User-Id', 0);

        if (str_starts_with($uri, 'api/v1/internal/docgen/instances')) {
            $kind = match (true) {
                $uri === 'api/v1/internal/docgen/instances' && $method === 'POST' => 'create',
                $uri === 'api/v1/internal/docgen/instances/fields' && $method === 'PATCH' => 'system',
                $uri === 'api/v1/internal/docgen/instances/rows' && $method === 'PATCH' => 'system',
                default => null,
            };
            if ($kind === null) {
                return null;
            }

            return [
                'kind' => $kind,
                'company_id' => (int) $request->input('company_id', 0),
                'header_system_id' => (int) $request->input('system_id', 0),
                'instance_id' => $kind === 'create' ? '' : strtolower((string) $request->input('record_id', '')),
                'actor' => max(0, $actor),
                'source' => 'docgen',
                'docgen' => true,
            ];
        }

        $kind = match (true) {
            $uri === 'api/v1/forms/instances' && $method === 'POST' => 'create',
            $uri === 'api/v1/forms/instances' && $method === 'PATCH' => 'update',
            $uri === 'api/v1/forms/instances' && $method === 'DELETE' => 'delete',
            $uri === 'api/v1/forms/instances/subform-lines' && $method === 'POST' => 'subform_create',
            $uri === 'api/v1/forms/instances/subform-lines' && $method === 'PATCH' => 'subform_update',
            $uri === 'api/v1/forms/instances/subform-lines' && $method === 'DELETE' => 'subform_delete',
            default => null,
        };
        if ($kind === null) {
            return null;
        }
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return null;
        }

        return [
            'kind' => $kind,
            'company_id' => $companyId,
            'header_system_id' => (int) $request->headers->get('X-System-Id', 0),
            'instance_id' => $kind === 'create' ? '' : strtolower((string) $request->input('mongo_instance_id', '')),
            // 公开入口缺 X-User-Id 时上游把新记录记在 5 号名下；历史里如实记 0（未知）
            'actor' => max(0, $actor),
            // 经网关来的带着登录 Bearer；直连本服务的内部调用方（AI 小工具等）没有
            'source' => $request->headers->get('X-Jdy2-Submit-Source') === 'share' ? 'share' // jdy2-g5: share source（网关分享链接匿名提交）
                : (trim((string) $request->headers->get('Authorization', '')) !== '' ? 'web' : 'api'),
            'docgen' => false,
        ];
    }
}

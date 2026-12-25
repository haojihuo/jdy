<?php

namespace App\Jdy2Io\Http;

use App\Jdy2\NamedLock;
use App\Jdy2Billing\BillingDenied;
use App\Jdy2Io\ExportService;
use App\Jdy2Io\IoBilling;
use App\Jdy2Io\ImportService;
use App\Jdy2Io\IoContext;
use App\Jdy2Io\IoJobStore;
use App\Jdy2Io\IoRejected;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * jdy2 overlay（第四波 Z1）：表单数据导入导出接口（forms-service 这一侧）。路由见 Jdy2FormsIoServiceProvider。
 *
 *   GET  /api/v1/forms/instances/io-settings      开关、我能不能导入 / 导出、导出范围设置、字段清单、默认查重字段
 *   PUT  /api/v1/forms/instances/io-settings      改「允许导出的人」（只有管理员）
 *   GET  /api/v1/forms/instances/io-jobs          导入导出记录（能导入或能导出的人可看）
 *   POST /api/v1/forms/instances/import/start     登记一次导入（文件名、行数、查重设置）→ job_id
 *   POST /api/v1/forms/instances/import/preview   预览一批（≤500 行）
 *   POST /api/v1/forms/instances/import/commit    确认导入一批（≤200 行，带 job_id、batch_no）
 *   POST /api/v1/forms/instances/import/finish    收尾，返回计数
 *   POST /api/v1/forms/instances/export           导出取数（≤10000 行）
 *
 * 路径都在 /forms/instances/ 下：Jdy2FormAccessColumnGuard（权限头对应的栏目必须和 definition 一致）会自动挂上来。
 * 统一回包：成功 {code: OK, data}；失败 {code, message, data?}。
 */
final class FormsIoController extends Controller
{
    private const ROW_RULES = [
        'rows' => 'required|array|min:1',
        'rows.*.row_no' => 'required|integer|min:1|max:1000000',
        'rows.*.values' => 'present|array|max:100',
    ];

    public function settings(Request $request): JsonResponse
    {
        return $this->run(function () use ($request): JsonResponse {
            $ctx = IoContext::fromRequest($request);
            $jobs = $this->jobs($ctx);
            $scope = $jobs->exportScope($ctx->systemId, $ctx->columnId);
            $importOn = (bool) config('jdy2_forms_io.import_enabled', true);
            $exportOn = (bool) config('jdy2_forms_io.export_enabled', true);
            $dedupe = [];
            if (class_exists(\App\Jdy2Rules\FormRuleEngine::class)) {
                try {
                    $groups = app(\App\Jdy2Rules\FormRuleEngine::class)->uniqueFieldGroups($ctx->systemId, $ctx->columnId);
                    foreach ($groups as $g) {
                        $g = array_values(array_filter((array) $g, fn ($c): bool => is_string($c) && $ctx->catalog->dedupeAllowed($c)));
                        if ($g !== [] && count($g) <= 3) {
                            $dedupe = $g;
                            break;
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('jdy2.forms_io.unique_groups_failed', ['error' => $e->getMessage()]);
                }
                $ctx->reconnect();
            }

            return $this->ok([
                'import_enabled' => $importOn,
                'export_enabled' => $exportOn,
                'flow_form' => $ctx->isFlowForm(),
                'can_import' => $importOn && $ctx->canImport(),
                'import_block_reason' => $ctx->isFlowForm() ? '流程表单暂不支持导入' : null,
                'can_export' => $exportOn && $ctx->canExport($scope),
                'can_view_jobs' => ($importOn && $ctx->canImport()) || ($exportOn && $ctx->canExport($scope)),
                'export_scope' => $scope,
                'is_admin' => $ctx->isAdmin,
                'definition_id' => $ctx->definitionId,
                'form_title' => $ctx->formTitle,
                'file_base' => ExportService::safeFileBase($ctx->formTitle),
                'fields' => $ctx->catalog->describe(),
                'default_dedupe_fields' => $dedupe,
                'billing' => [
                    'import_allowed' => IoBilling::featureOn($ctx->companyId, IoBilling::F_IMPORT) !== false,
                    'export_allowed' => IoBilling::featureOn($ctx->companyId, IoBilling::F_EXPORT) !== false,
                    'import_remaining' => IoBilling::importRemaining($ctx->companyId),
                    'export_limit' => IoBilling::exportLimit($ctx->companyId),
                    'plan_export_limit' => IoBilling::planExportLimit($ctx->companyId),
                ],
                'limits' => [
                    'max_import_rows' => (int) config('jdy2_forms_io.max_import_rows', 5000),
                    'max_import_columns' => (int) config('jdy2_forms_io.max_import_columns', 100),
                    'preview_batch' => (int) config('jdy2_forms_io.preview_batch', 500),
                    'commit_batch' => (int) config('jdy2_forms_io.commit_batch', 200),
                    'max_export_rows' => (int) config('jdy2_forms_io.max_export_rows', 10000),
                ],
            ]);
        });
    }

    public function saveSettings(Request $request): JsonResponse
    {
        return $this->run(function () use ($request): JsonResponse {
            $v = $request->validate(['export_scope' => 'required|string|in:admins,readers']);
            $ctx = IoContext::fromRequest($request);
            if (! $ctx->isAdmin) {
                throw new IoRejected(403, 'FORM_IO_ADMIN_REQUIRED', '只有企业超管或该系统的管理员能修改导出权限');
            }
            $jobs = $this->jobs($ctx);
            $before = $jobs->exportScope($ctx->systemId, $ctx->columnId);
            $jobs->setExportScope($ctx->systemId, $ctx->columnId, $v['export_scope'], $ctx->userId);

            return $this->ok(['export_scope' => $v['export_scope'], 'before' => $before, 'system_id' => $ctx->systemId, 'column_id' => $ctx->columnId, 'form_title' => $ctx->formTitle]);
        });
    }

    private function jobs(IoContext $ctx): IoJobStore
    {
        $store = new IoJobStore($ctx->conn);
        $store->ensureTables();

        return $store;
    }

    public function listJobs(Request $request): JsonResponse
    {
        return $this->run(function () use ($request): JsonResponse {
            $v = $request->validate(['page' => 'sometimes|integer|min:1|max:10000', 'per_page' => 'sometimes|integer|min:1|max:'.(int) config('jdy2_forms_io.jobs_per_page_max', 50)]);
            $ctx = IoContext::fromRequest($request);
            $jobs = $this->jobs($ctx);
            $scope = $jobs->exportScope($ctx->systemId, $ctx->columnId);
            if (! $ctx->canImport() && ! $ctx->canExport($scope) && ! ($ctx->access['can_create'] ?? false)) {
                throw new IoRejected(403, 'FORM_IO_DENIED', '你没有查看导入导出记录的权限');
            }
            $page = (int) ($v['page'] ?? 1);
            $per = (int) ($v['per_page'] ?? 20);
            // 文件名里常带客户名、人名：只有管理员看得到所有人的，其他人只看自己的（S05-11）
            $res = $jobs->page($ctx->systemId, $ctx->columnId, $page, $per, $ctx->isAdmin ? null : $ctx->userId);

            return $this->ok($res + ['page' => $page, 'per_page' => $per]);
        });
    }

    public function start(Request $request): JsonResponse
    {
        return $this->run(function () use ($request): JsonResponse {
            $this->requireImport();
            $v = $request->validate([
                'file_name' => 'required|string|max:200',
                'total_rows' => 'required|integer|min:1',
                'column_count' => 'sometimes|integer|min:1',
                'dedupe_fields' => 'sometimes|array|max:3',
                'dedupe_fields.*' => 'string|max:128',
                'dedupe_mode' => 'required|string|in:skip,update,create',
                'mapped_fields' => 'sometimes|array|max:100',
                'mapped_fields.*' => 'string|max:128',
            ]);
            $ctx = $this->importContext($request);
            $max = (int) config('jdy2_forms_io.max_import_rows', 5000);
            if ((int) $v['total_rows'] > $max) {
                throw new IoRejected(422, 'FORM_IMPORT_TOO_MANY', "一次最多导入 {$max} 行");
            }
            if ((int) ($v['column_count'] ?? 0) > (int) config('jdy2_forms_io.max_import_columns', 100)) {
                throw new IoRejected(422, 'FORM_IMPORT_TOO_MANY_COLUMNS', '表格列数太多');
            }
            $dedupe = (new ImportService($ctx))->validDedupeFields((array) ($v['dedupe_fields'] ?? []));
            $jobs = $this->jobs($ctx);
            $id = $jobs->create([
                'type' => 'import',
                'system_id' => $ctx->systemId,
                'column_id' => $ctx->columnId,
                'definition_id' => $ctx->definitionId,
                'file_name' => self::cleanName((string) $v['file_name']),
                'total_rows' => (int) $v['total_rows'],
                'status' => 'running',
                'options' => json_encode(['dedupe_fields' => $dedupe, 'dedupe_mode' => $v['dedupe_mode'], 'mapped_fields' => array_values(array_slice((array) ($v['mapped_fields'] ?? []), 0, 100))], JSON_UNESCAPED_UNICODE),
                'committed_batches' => '[]',
                'operator_id' => $ctx->userId,
            ]);

            return $this->ok(['job_id' => $id, 'dedupe_fields' => $dedupe, 'dedupe_mode' => $v['dedupe_mode'], 'definition_id' => $ctx->definitionId]);
        });
    }

    public function preview(Request $request): JsonResponse
    {
        return $this->run(function () use ($request): JsonResponse {
            $this->requireImport();
            $v = $request->validate(array_merge(self::ROW_RULES, [
                'rows' => 'required|array|min:1|max:'.(int) config('jdy2_forms_io.preview_batch', 500),
                'dedupe_fields' => 'sometimes|array|max:3',
                'dedupe_fields.*' => 'string|max:128',
                'dedupe_mode' => 'required|string|in:skip,update,create',
            ]));
            $ctx = $this->importContext($request);
            $svc = new ImportService($ctx);
            $dedupe = $svc->validDedupeFields((array) ($v['dedupe_fields'] ?? []));

            return $this->ok($svc->preview(self::rows($v['rows']), $dedupe, $v['dedupe_mode']));
        });
    }

    public function commit(Request $request): JsonResponse
    {
        return $this->run(function () use ($request): JsonResponse {
            $this->requireImport();
            $v = $request->validate(array_merge(self::ROW_RULES, [
                'rows' => 'required|array|min:1|max:'.(int) config('jdy2_forms_io.commit_batch', 200),
                'job_id' => 'required|integer|min:1',
                'batch_no' => 'required|integer|min:1|max:100000',
            ]));
            $ctx = $this->importContext($request);
            $jobs = $this->jobs($ctx);
            $job = $this->ownJob($jobs, $ctx, (int) $v['job_id']);
            if ((string) $job->status !== 'running') {
                throw new IoRejected(409, 'FORM_IMPORT_JOB_CLOSED', '这次导入已经结束');
            }
            $lock = NamedLock::name('jdy2iojob', (string) $ctx->companyId, (string) $job->id);
            if (! NamedLock::acquire($lock, 0)) {
                throw new IoRejected(409, 'FORM_IMPORT_BUSY', '这次导入的上一批还在处理中');
            }
            try {
                $job = $jobs->find((int) $job->id);
                $done = json_decode((string) ($job->committed_batches ?? '[]'), true);
                if (in_array((int) $v['batch_no'], is_array($done) ? array_map('intval', $done) : [], true)) {
                    throw new IoRejected(409, 'FORM_IMPORT_BATCH_DONE', '这一批已经导入过了', ['job' => IoJobStore::present($job)]);
                }
                $sum = (int) $job->created_count + (int) $job->updated_count + (int) $job->skipped_count + (int) $job->failed_count;
                if ($sum + count($v['rows']) > (int) $job->total_rows) {
                    throw new IoRejected(422, 'FORM_IMPORT_TOO_MANY', '提交的行数超过了登记的总行数');
                }
                $opt = json_decode((string) ($job->options ?? '{}'), true);
                $opt = is_array($opt) ? $opt : [];
                $svc = new ImportService($ctx);
                $dedupe = $svc->validDedupeFields((array) ($opt['dedupe_fields'] ?? []));
                $mode = in_array($opt['dedupe_mode'] ?? '', ImportService::MODES, true) ? (string) $opt['dedupe_mode'] : 'skip';
                // 套餐：这一批行数超过本月剩余可导入行数 → 整批拒绝（402 QUOTA_EXCEEDED，data.remaining）
                IoBilling::checkImportRows($ctx->companyId, $ctx->userId, count($v['rows']));
                $res = $svc->commit((int) $job->id, self::rows($v['rows']), $dedupe, $mode);
                $ctx->reconnect();
                $jobs->addCounts((int) $job->id, $res['counts'], (int) $v['batch_no']);
                // 记用量 = 实际新增 + 更新的行数；幂等键带任务号和批次号（重放的批次上面已 409，billing 侧也只记一次）
                IoBilling::recordImportRows($ctx->companyId, $ctx->userId, (int) $job->id, (int) $v['batch_no'],
                    (int) $res['counts']['created_count'] + (int) $res['counts']['updated_count']);
                $res['job'] = IoJobStore::present($jobs->find((int) $job->id));

                return $this->ok($res);
            } finally {
                NamedLock::release($lock);
            }
        });
    }

    public function finish(Request $request): JsonResponse
    {
        return $this->run(function () use ($request): JsonResponse {
            $this->requireImport();
            $v = $request->validate(['job_id' => 'required|integer|min:1', 'aborted' => 'sometimes|boolean']);
            $ctx = IoContext::fromRequest($request);
            $jobs = $this->jobs($ctx);
            $job = $this->ownJob($jobs, $ctx, (int) $v['job_id']);
            if ((string) $job->status === 'running') {
                $jobs->update((int) $job->id, ['status' => ! empty($v['aborted']) ? 'aborted' : 'done', 'finished_at' => now()]);
            }
            $job = $jobs->find((int) $job->id);

            return $this->ok(['job' => IoJobStore::present($job), 'form_title' => $ctx->formTitle, 'system_id' => $ctx->systemId, 'column_id' => $ctx->columnId]);
        });
    }

    public function export(Request $request): JsonResponse
    {
        return $this->run(function () use ($request): JsonResponse {
            if (! (bool) config('jdy2_forms_io.export_enabled', true)) {
                throw new IoRejected(404, 'FORM_EXPORT_DISABLED', '导出功能未开启');
            }
            $v = $request->validate([
                'field_ids' => 'sometimes|array|max:300',
                'field_ids.*' => 'required|string|max:128',
                'columns' => 'sometimes|array|max:300',
                'columns.*' => 'string|max:128',
                'status' => 'sometimes|nullable|string|max:32',
                'sort_field' => 'sometimes|nullable|string|max:128',
                'sort_order' => 'sometimes|nullable|string|in:asc,desc',
                'filter_match_mode' => 'sometimes|nullable|string|in:all,any',
                'filters' => 'sometimes|array|max:50',
                'filters.*.fieldId' => 'required_with:filters|string|max:128',
                'filters.*.operator' => 'required_with:filters|string|max:32',
                'filters.*.match_target' => 'sometimes|string|in:raw,display',
                'filters.*.value' => 'sometimes|nullable',
                'keyword' => 'sometimes|nullable|string|max:128',
                'keyword_field_ids' => 'sometimes|array',
                'keyword_field_ids.*' => 'required|string|max:128',
                'field_types' => 'sometimes|array',
                'field_types.*' => 'string|max:64',
            ]);
            $ctx = IoContext::fromRequest($request);
            $jobs = $this->jobs($ctx);
            $scope = $jobs->exportScope($ctx->systemId, $ctx->columnId);
            if ($ctx->canExport($scope)) {
                IoBilling::requireExport($ctx->companyId, $ctx->userId);
            } else {
                throw new IoRejected(403, 'FORM_EXPORT_DENIED', ($ctx->access['can_read'] ?? false)
                    ? '这张表单只允许管理员导出'
                    : '你没有查看这张表单数据的权限');
            }
            $res = (new ExportService($ctx))->fetch($v);
            $ctx->reconnect();
            $summary = ExportService::filterSummary($v);
            $jobId = $jobs->create([
                'type' => 'export',
                'system_id' => $ctx->systemId,
                'column_id' => $ctx->columnId,
                'definition_id' => $ctx->requestDefinitionId,
                'file_name' => ExportService::safeFileBase($ctx->formTitle),
                'total_rows' => $res['total'],
                'status' => 'done',
                'filter_summary' => $summary,
                'operator_id' => $ctx->userId,
                'finished_at' => now(),
            ]);

            return $this->ok([
                'job_id' => $jobId,
                'total' => $res['total'],
                'items' => $res['items'],
                'form_title' => $ctx->formTitle,
                'file_base' => ExportService::safeFileBase($ctx->formTitle),
                'filter_summary' => $summary,
                'system_id' => $ctx->systemId,
                'column_id' => $ctx->columnId,
            ]);
        });
    }

    // ---------- 内部 ----------

    private function requireImport(): void
    {
        if (! (bool) config('jdy2_forms_io.import_enabled', true)) {
            throw new IoRejected(404, 'FORM_IMPORT_DISABLED', '导入功能未开启');
        }
    }

    private function importContext(Request $request): IoContext
    {
        $ctx = IoContext::fromRequest($request);
        if ($ctx->isFlowForm()) {
            throw new IoRejected(422, 'FORM_IMPORT_FLOW_UNSUPPORTED', '流程表单暂不支持导入');
        }
        if (! ($ctx->access['can_create'] ?? false)) {
            throw new IoRejected(403, 'FORM_IMPORT_DENIED', '你没有在这张表单新增数据的权限');
        }
        // 套餐不含导入 → 403 FEATURE_NOT_IN_PLAN（billing §5.1 原样回，前端弹升级框）
        IoBilling::requireImport($ctx->companyId, $ctx->userId);
        // jdy2-counter: 要扣减的单子不能批量导入；被加减的数不从表格收
        $rule = \App\Jdy2Counter\CounterGuard::activeRule($ctx->companyId, $ctx->conn, $ctx->systemId, $ctx->columnId);
        if ($rule !== '') {
            throw new IoRejected(422, 'FORM_IMPORT_COUNTER', \App\Jdy2Counter\CounterGuard::importMessage($rule));
        }

        return $ctx;
    }

    private function ownJob(IoJobStore $jobs, IoContext $ctx, int $id): object
    {
        $job = $jobs->find($id);
        if ($job === null || (string) $job->type !== 'import' || (int) $job->operator_id !== $ctx->userId
            || (int) $job->system_id !== $ctx->systemId || (int) $job->column_id !== $ctx->columnId) {
            throw new IoRejected(404, 'FORM_IMPORT_JOB_NOT_FOUND', '找不到这次导入');
        }

        return $job;
    }

    /** @return list<array{row_no: int, values: array<string, mixed>}> */
    private static function rows(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $vals = [];
            foreach ((array) ($r['values'] ?? []) as $code => $val) {
                if (! is_string($code) || preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/', $code) !== 1) {
                    throw new IoRejected(422, 'VALIDATION_FAILED', '字段标识不对');
                }
                if ($val !== null && ! is_scalar($val)) {
                    throw new IoRejected(422, 'VALIDATION_FAILED', '单元格的值只能是文字或数字');
                }
                $vals[$code] = $val;
            }
            $out[] = ['row_no' => (int) $r['row_no'], 'values' => $vals];
        }

        return $out;
    }

    private static function cleanName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';

        return mb_substr(trim($name), 0, 200);
    }

    private function ok(array $data): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data]);
    }

    private function run(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (BillingDenied $e) {
            return $e->render();
        } catch (IoRejected $e) {
            return response()->json(array_filter(['code' => $e->errorCode, 'message' => $e->getMessage(), 'data' => $e->data ?: null], static fn ($v) => $v !== null), $e->status);
        } catch (ValidationException $e) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => $e->validator->errors()->first(), 'errors' => $e->errors()], 422);
        } catch (\Throwable $e) {
            Log::error('jdy2.forms_io.failed', ['error' => $e->getMessage(), 'file' => $e->getFile().':'.$e->getLine()]);

            return response()->json(['code' => 'FORM_IO_FAILED', 'message' => '处理失败，请稍后重试'], 500);
        }
    }
}

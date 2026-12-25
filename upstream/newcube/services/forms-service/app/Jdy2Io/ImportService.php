<?php

namespace App\Jdy2Io;

use App\Domain\Forms\FormInstanceService;
use App\Domain\Forms\FormSubmittedValueChecker;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Jdy2\NamedLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay（第四波 Z1）：导入的预览与确认（契约 Z1 第 3–5 条）。
 *
 * 一行的处理：按映射把单元格转成存储值（ValueConverter）→ 长度 / 数字（上游 FormSubmittedValueChecker，逐字段调，
 * 好把每个字段的错都报出来）→ 新增时补固定默认值、查必填 → 查重 → Z2 规则（FormRuleEngine::validate，mode=import）。
 *
 * 确认导入：
 *   - 新增走上游 FormInstanceService::store（只读剔除、数字归一、流水号、Mongo 主单、索引表，和页面提交同一套），状态为「已提交」；
 *     套餐记录数照查（FormsQuota，和 POST /forms/instances 的中间件同一个口径）；
 *   - 合并更新走上游 updateInstance：带数据权限头（不在范围内的更新不了）、带乐观锁（读到的 updated_at）、只覆盖本次映射且非空的字段；
 *   - 每行之后调 Z3 InstanceHistoryRecorder::record（op = import_create / import_update，source = import）；
 *   - 不逐条推送消息：整个请求里把消息中心地址置空（上游 deferAfterInstanceSaved 见到空地址就不发），汇总也不推；
 *   - 流程表单一期不支持导入（start 时就拒绝），所以不会启动审批。
 * 同一查重键用命名锁串行（两个导入同时跑也不会因为都没查到而各建一条）；Z2 的唯一规则另由 withUniqueLocks 加锁。
 */
final class ImportService
{
    public const MODES = ['skip', 'update', 'create'];

    private ValueConverter $converter;

    private ?\App\Jdy2Rules\RuleViewer $viewer = null;

    public function __construct(private readonly IoContext $ctx)
    {
        $this->converter = new ValueConverter(
            new OrgDirectory($ctx->conn),
            new SelectDataMatcher($ctx),
            (int) config('jdy2_forms_io.max_cell_chars', 5000),
        );
    }

    /**
     * @param  list<string>  $codes
     * @return list<string> 校验过的查重字段
     */
    public function validDedupeFields(array $codes): array
    {
        $codes = array_values(array_unique(array_filter(array_map('strval', $codes))));
        if (count($codes) > 3) {
            throw new IoRejected(422, 'FORM_IMPORT_DEDUPE_INVALID', '查重字段最多 3 个');
        }
        foreach ($codes as $code) {
            if (! $this->ctx->catalog->dedupeAllowed($code)) {
                throw new IoRejected(422, 'FORM_IMPORT_DEDUPE_INVALID', '字段「'.$this->ctx->catalog->labelOf($code).'」不能用来查重');
            }
        }

        return $codes;
    }

    /**
     * 预览：每行 ok / error / duplicate。
     *
     * @param  list<array{row_no: int, values: array<string, mixed>}>  $rows
     * @return array<string, mixed>
     */
    public function preview(array $rows, array $dedupeFields, string $mode): array
    {
        $this->useViewer(true);
        $finder = new DuplicateFinder($this->ctx, $dedupeFields);
        $prepared = [];
        foreach ($rows as $i => $row) {
            $prepared[$i] = $this->prepare($row['values'], $mode === 'update');
        }
        $existing = $finder->findExisting(array_map(static fn (array $p): array => $p['values'], $prepared));

        $seen = [];
        $out = [];
        $counts = ['ok' => 0, 'error' => 0, 'duplicate' => 0];
        foreach ($rows as $i => $row) {
            $p = $prepared[$i];
            $key = $finder->key($p['values']);
            $res = ['row_no' => (int) $row['row_no'], 'status' => 'ok', 'action' => 'create', 'errors' => $p['errors'], 'dedupe_key' => $key, 'match_count' => 0];
            $hits = $key !== null ? ($existing[$key] ?? []) : [];
            $dupInFile = $key !== null && isset($seen[$key]);
            if ($key !== null && ! $dupInFile) {
                $seen[$key] = (int) $row['row_no'];
            }
            $res['match_count'] = count($hits);

            if ($hits !== [] || $dupInFile) {
                $res['status'] = 'duplicate';
                $res['duplicate_of'] = $hits !== [] ? 'existing' : 'row';
                if ($dupInFile) {
                    $res['duplicate_row'] = $seen[$key];
                }
                $res['action'] = $mode;
                if ($mode === 'update' && $hits !== []) {
                    $problem = $this->updateProblem($hits);
                    if ($problem !== null) {
                        $res['errors'][] = ['field' => null, 'label' => '', 'message' => $problem];
                    }
                }
            }

            if ($res['errors'] === [] && $res['action'] !== 'skip') {
                // 规则校验（Z2）：更新按合并后的值
                if ($res['action'] === 'update' && count($hits) === 1) {
                    $before = $hits[0]['root'];
                    $res['errors'] = $this->ruleErrors(array_merge($before, $p['values']), $before, $hits[0]['id']);
                } else {
                    // 新增（含「更新」模式下只和文件里前面某行重复的：那一行到时候先建出来）按新增校验
                    $res['errors'] = $this->ruleErrors($this->withDefaults($p['values']), null, null, true);
                }
            }
            if ($res['errors'] !== []) {
                $res['status'] = 'error';
            }
            $counts[$res['status']]++;
            $out[] = $res;
        }

        return ['rows' => $out, 'counts' => $counts];
    }

    /**
     * 确认导入一批。
     *
     * @param  list<array{row_no: int, values: array<string, mixed>}>  $rows
     * @return array{rows: list<array<string, mixed>>, counts: array<string, int>}
     */
    public function commit(int $jobId, array $rows, array $dedupeFields, string $mode): array
    {
        // 导入不逐条推消息（契约 Z1 第 5 条）：本请求里置空消息中心地址，上游 deferAfterInstanceSaved 见空即返回
        config(['services.crontab.url' => '']);
        $this->useViewer(false);

        $finder = new DuplicateFinder($this->ctx, $dedupeFields);
        $counts = ['created_count' => 0, 'updated_count' => 0, 'skipped_count' => 0, 'failed_count' => 0];
        $out = [];
        foreach ($rows as $row) {
            $rowNo = (int) $row['row_no'];
            try {
                $r = $this->commitRow($finder, $mode, $row['values'], $jobId);
            } catch (\Throwable $e) {
                Log::warning('jdy2.forms_import.row_failed', ['job_id' => $jobId, 'row_no' => $rowNo, 'error' => $e->getMessage()]);
                $r = ['result' => 'failed', 'errors' => [['field' => null, 'label' => '', 'message' => '保存失败，请稍后重试这一行']]];
            }
            if ($r['result'] === 'failed' && $this->viewer?->probed) {
                // 和看不到的数据比过、最后没存成：算一次试探（同页面提交，见 FormRulesGuard）
                $this->viewer->hit($this->ctx->systemId, $this->ctx->columnId);
            }
            if ($this->viewer !== null) {
                $this->viewer->probed = false;
            }
            $r['row_no'] = $rowNo;
            $counts[$r['result'].'_count']++;
            $out[] = $r;
            $this->ctx->reconnect();
        }

        return ['rows' => $out, 'counts' => $counts];
    }

    /** @return array<string, mixed> */
    private function commitRow(DuplicateFinder $finder, string $mode, array $cells, int $jobId): array
    {
        $p = $this->prepare($cells, $mode === 'update');
        if ($p['errors'] !== []) {
            return ['result' => 'failed', 'errors' => $p['errors']];
        }
        $key = $finder->key($p['values']);
        $lock = null;
        if ($key !== null) {
            $lock = NamedLock::name('jdy2io', (string) $this->ctx->companyId, (string) $this->ctx->columnId, $key);
            if (! NamedLock::acquire($lock, 10)) {
                return ['result' => 'failed', 'errors' => [['field' => null, 'label' => '', 'message' => '有人正在导入相同的数据，请稍后重试这一行']]];
            }
        }
        try {
            $hits = $key !== null ? ($finder->findExisting([$p['values']])[$key] ?? []) : [];
            if ($hits !== [] && $mode === 'skip') {
                return ['result' => 'skipped', 'instance_id' => $hits[0]['id']];
            }
            if ($hits !== [] && $mode === 'update') {
                return $this->updateExisting($hits, $p['values'], $jobId);
            }

            return $this->create($p['values'], $jobId);
        } finally {
            if ($lock !== null) {
                NamedLock::release($lock);
            }
        }
    }

    /** @return array<string, mixed> */
    private function create(array $values, int $jobId): array
    {
        $values = $this->withDefaults($values);
        $run = function () use ($values, $jobId): array {
            $errors = $this->ruleErrors($values, null, null, true);
            if ($errors !== []) {
                return ['result' => 'failed', 'errors' => $errors];
            }
            if (class_exists(\App\Jdy2Billing\FormsQuota::class)) {
                try {
                    \App\Jdy2Billing\FormsQuota::checkNewRecord($this->ctx->companyId, $this->ctx->userId);
                } catch (\App\Jdy2Billing\BillingDenied) {
                    return ['result' => 'failed', 'errors' => [['field' => null, 'label' => '', 'message' => '已达到套餐的记录数上限，不能再新增']]];
                }
            }
            try {
                $res = app(FormInstanceService::class)->store(
                    $this->ctx->companyId, $this->ctx->userId, $this->ctx->definitionId, 'submit', $values, [], $this->ctx->headerSystemId
                );
            } catch (\InvalidArgumentException $e) {
                return ['result' => 'failed', 'errors' => [['field' => null, 'label' => '', 'message' => $e->getMessage()]]];
            }
            $id = (string) ($res['mongo_instance_id'] ?? $res['instance_id'] ?? '');
            $this->ctx->reconnect();
            $after = $this->readRoot($id) ?? $values;
            $this->history($id, 'import_create', null, $after, $jobId);

            return ['result' => 'created', 'instance_id' => $id];
        };

        return $this->withRuleLocks($values, $run);
    }

    /**
     * @param  list<array{id: string, created_by: int, root: array<string, mixed>}>  $hits
     * @return array<string, mixed>
     */
    private function updateExisting(array $hits, array $values, int $jobId): array
    {
        $problem = $this->updateProblem($hits);
        if ($problem !== null) {
            return ['result' => 'failed', 'errors' => [['field' => null, 'label' => '', 'message' => $problem]]];
        }
        $id = $hits[0]['id'];
        $before = $hits[0]['root'];
        if ($values === []) {
            return ['result' => 'skipped', 'instance_id' => $id];
        }
        $merged = array_merge($before, $values);
        $run = function () use ($id, $before, $merged, $values, $jobId): array {
            $errors = $this->ruleErrors($merged, $before, $id);
            if ($errors !== []) {
                return ['result' => 'failed', 'errors' => $errors];
            }
            $idx = DB::connection($this->ctx->conn)->table($this->ctx->indexTable())
                ->where('system_id', $this->ctx->systemId)->where('column_id', $this->ctx->columnId)
                ->where('mongo_instance_id', $id)->first();
            if ($idx === null) {
                return ['result' => 'failed', 'errors' => [['field' => null, 'label' => '', 'message' => '要更新的记录已不存在']]];
            }
            try {
                \App\Jdy2\GuardedInstanceWrite::see(request(), $id, null, $before); // jdy2-auto: guarded write —— 规则是按这份内容查的
                $detail = app(FormInstanceService::class)->updateInstance(
                    $this->ctx->companyId, $this->ctx->definitionId, $id, $values, null, null,
                    $this->ctx->headerSystemId, $this->ctx->access, $this->ctx->userId, (string) ($idx->updated_at ?? '')
                );
            } catch (\InvalidArgumentException $e) {
                return ['result' => 'failed', 'errors' => [['field' => null, 'label' => '', 'message' => $e->getMessage()]]];
            } catch (\RuntimeException $e) {
                $msg = match ($e->getMessage()) {
                    FormInstanceService::ERR_INSTANCE_STALE => '这条记录刚被别人修改，请重新导入这一行',
                    'instance not found', 'instance access denied', 'instance mutate denied' => '已有相同记录，但不在你可修改的数据范围内',
                    FormInstanceService::ERR_FLOW_FORM_LOCKED => FormInstanceService::ERR_FLOW_FORM_LOCKED,
                    default => throw $e,
                };

                return ['result' => 'failed', 'errors' => [['field' => null, 'label' => '', 'message' => $msg]]];
            }
            $this->ctx->reconnect();
            $after = is_array($detail['root_values'] ?? null) ? $detail['root_values'] : $merged;
            $this->history($id, 'import_update', $before, $after, $jobId);

            return ['result' => 'updated', 'instance_id' => $id];
        };

        return $this->withRuleLocks($merged, $run);
    }

    /** 命中的已有记录能不能更新；能返回 null */
    private function updateProblem(array $hits): ?string
    {
        if (count($hits) > 1) {
            return '已有 '.count($hits).' 条记录和这一行的查重字段相同，无法确定更新哪一条';
        }
        if (! ($this->ctx->access['can_mutate'] ?? false) || ! $this->ctx->inScope($hits[0]['created_by'])) {
            return '已有相同记录，但不在你可修改的数据范围内';
        }

        return null;
    }

    /**
     * 转换一行。合并更新时空单元格不算（不覆盖），新增时空单元格不写。
     *
     * @return array{values: array<string, mixed>, errors: list<array{field: ?string, label: string, message: string}>}
     */
    private function prepare(array $cells, bool $forUpdate): array
    {
        $values = [];
        $errors = [];
        $schema = $this->ctx->catalog->fieldSchema();
        $checker = app(FormSubmittedValueChecker::class);
        foreach ($cells as $code => $raw) {
            $code = (string) $code;
            $field = $this->ctx->catalog->importable($code);
            if ($field === null) {
                $errors[] = ['field' => $code, 'label' => $this->ctx->catalog->labelOf($code), 'message' => '这个字段不能导入'];

                continue;
            }
            [$v, $err, $empty] = $this->converter->convert($field, $raw);
            $label = FieldCatalog::label($field);
            if ($err !== null) {
                $errors[] = ['field' => $code, 'label' => $label, 'message' => $err];

                continue;
            }
            if ($empty) {
                continue;
            }
            try {
                $checker->assertValid($schema, [$code => $v], null);
            } catch (\InvalidArgumentException $e) {
                $errors[] = ['field' => $code, 'label' => $label, 'message' => $e->getMessage()];

                continue;
            }
            $values[$code] = $v;
        }
        if (! $forUpdate && $errors === []) {
            $errors = $this->requiredErrors($this->withDefaults($values));
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /** @return list<array{field: ?string, label: string, message: string}> */
    private function requiredErrors(array $values): array
    {
        $errors = [];
        foreach ($this->ctx->catalog->rootFields() as $code => $field) {
            if (($field['required'] ?? false) !== true || ($field['visible'] ?? true) === false) {
                continue;
            }
            if ($this->ctx->catalog->notImportableReason($field) !== null) {
                continue; // 附件、流水号等表格填不了的不查（上游服务端也不查必填）
            }
            if ($this->ctx->catalog->hiddenByRelation($field, $values)) {
                continue;
            }
            $v = $values[$code] ?? null;
            if ($v === null || $v === '' || $v === []) {
                $errors[] = ['field' => (string) $code, 'label' => FieldCatalog::label($field), 'message' => '「'.FieldCatalog::label($field).'」必填'];
            }
        }

        return $errors;
    }

    /** 新增时：没给值的字段补表单里配置的固定默认值（同页面「新增」打开时的初值） */
    private function withDefaults(array $values): array
    {
        foreach ($this->ctx->catalog->rootFields() as $code => $field) {
            if (array_key_exists($code, $values) || FieldCatalog::isFormula($field)) {
                continue;
            }
            $type = (string) ($field['type'] ?? '');
            if (! in_array($type, ['input_text', 'textarea', 'number', 'radio', 'select', 'checkbox', 'multi_select', 'date_time'], true)) {
                continue;
            }
            $ss = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
            if ((string) ($ss['defaultMode'] ?? '') !== 'custom' || ($type === 'date_time' && ($ss['defaultCurrentTime'] ?? false) === true)) {
                continue;
            }
            $d = $ss['defaultValue'] ?? null;
            if ($d === null || $d === '' || $d === []) {
                continue;
            }
            if (is_array($d)) {
                $d = implode('、', array_map('strval', array_filter($d, 'is_scalar')));
            }
            [$v, $err, $empty] = $this->converter->convert($field, $d);
            if ($err === null && ! $empty) {
                $values[$code] = $v;
            }
        }

        return $values;
    }

    /** @return list<array{field: ?string, label: string, message: string}> */
    private function ruleErrors(array $values, ?array $before, ?string $instanceId, bool $creating = false): array
    {
        if (! class_exists(\App\Jdy2Rules\FormRuleEngine::class)) {
            return [];
        }
        if ($creating) {
            $values = \App\Jdy2Formula\FormulaGate::rulesRoot($this->ctx->companyId, $this->ctx->catalog->fieldSchema(), $values, []); // 公式字段按服务端算的值过规则
        }
        try {
            $errs = app(\App\Jdy2Rules\FormRuleEngine::class)->validate(
                $this->ctx->systemId, $this->ctx->columnId, $this->ctx->catalog->fieldSchema(), $values,
                $before, 'import', $instanceId, $this->ctx->userId, (bool) ($this->ctx->access['is_super_admin'] ?? false), $this->viewer
            );
        } catch (\Throwable $e) {
            Log::error('jdy2.forms_import.rule_engine_failed', ['error' => $e->getMessage()]);

            return [['field' => null, 'label' => '', 'message' => '校验规则暂时无法执行，请稍后重试']];
        } finally {
            $this->ctx->reconnect();
        }
        $out = [];
        foreach (is_array($errs) ? $errs : [] as $e) {
            $field = isset($e['field']) && is_string($e['field']) && $e['field'] !== '' ? $e['field'] : null;
            $out[] = ['field' => $field, 'label' => $field !== null ? $this->ctx->catalog->labelOf($field) : '', 'message' => (string) ($e['message'] ?? '不符合校验规则'), 'rule_id' => (string) ($e['rule_id'] ?? '')];
        }

        return $out;
    }

    /** 规则替谁跑：预览时和看不到的数据重复一律不提，确认导入时只笼统说重复 */
    private function useViewer(bool $preview): void
    {
        if (class_exists(\App\Jdy2Rules\RuleViewer::class)) {
            $this->viewer = \App\Jdy2Rules\RuleViewer::fromAccess($this->ctx->companyId, $this->ctx->userId, $this->ctx->access, $preview);
        }
    }

    private function withRuleLocks(array $values, callable $fn): array
    {
        if (! class_exists(\App\Jdy2Rules\FormRuleEngine::class)) {
            return $fn();
        }

        return app(\App\Jdy2Rules\FormRuleEngine::class)->withUniqueLocks($this->ctx->systemId, $this->ctx->columnId, $values, $fn);
    }

    private function readRoot(string $id): ?array
    {
        if (strlen($id) !== 24 || ! ctype_xdigit($id)) {
            return null;
        }
        try {
            $doc = app(TenantMongoWriter::class)->findOneById($this->ctx->dbName, $this->ctx->instancesColl(), $id);
        } catch (\Throwable) {
            return null;
        }

        return is_array($doc['root_values'] ?? null) ? $doc['root_values'] : null;
    }

    private function history(string $id, string $op, ?array $before, ?array $after, int $jobId): void
    {
        if (! class_exists(\App\Jdy2History\InstanceHistoryRecorder::class)) {
            return;
        }
        try {
            app(\App\Jdy2History\InstanceHistoryRecorder::class)->record(
                $this->ctx->systemId, $this->ctx->columnId, $id, $op, $before, $after,
                $this->ctx->catalog->fieldSchema(), $this->ctx->userId, 'import', ['job_id' => $jobId, 'company_id' => $this->ctx->companyId]
            );
        } catch (\Throwable $e) {
            Log::error('jdy2.forms_import.history_failed', ['instance_id' => $id, 'error' => $e->getMessage()]);
        } finally {
            $this->ctx->reconnect();
        }
    }
}

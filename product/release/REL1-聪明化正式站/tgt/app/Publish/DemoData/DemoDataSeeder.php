<?php

namespace App\Publish\DemoData;

use App\Models\AiDemoInstance;
use App\Publish\AiRunClient;
use App\Publish\ImportFailure;
use App\Publish\TenantWriter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 往一套刚发布的系统里灌演示数据，以及按账本把它们精准清掉。
 *
 * 分工：ai-service 决定「先填哪张表、每张表填什么内容」；这里负责把内容变成
 * 表单认得的值并写进去 —— 关联字段换成真实的引用对象，成员 / 部门字段挑企业里
 * 真实存在的人，子表行按子表字段 id 分组，流水号留给 forms-service 生成。
 *
 * 每写成一条就在账本（AiDemoInstance）记一行，流程表单再替它把审批走完
 * （{@see ApprovalWalker}）。清除时只按账本逐条核对后软删，绝不按条件扫租户库，
 * 真实数据不可能被碰到（详见 {@see self::clear()}）。
 *
 * 一张表单失败不中断：后面的表单照填（引用它的字段会因为没有样例而留空）。
 * 全部写完后把这套系统的数据流各跑一遍，聚合页 / 仪表盘立刻有数。
 */
class DemoDataSeeder
{
    /** 每张表单的目标行数：基础资料少一点，单据多一点 */
    private const ROWS_BASE = 6;

    private const ROWS_FLOW = 8;

    /** W2：统计报表的数据源表单填几行（DemoDataService::MAX_ROWS 以内） */
    private const ROWS_REPORT = 10;

    /** 一趟最多写多少条：防止几十张表单把租户库灌成垃圾场，也给清除一个可预期的时长 */
    public const MAX_TOTAL_ROWS = 200;

    /** 流程单里按这个比例在第一个节点驳回，列表上才有「已驳回」的样子 */
    private const REJECT_PERCENT = 20;

    /** @var array<string, array<int, array{ref: array<string, mixed>, display: array<string, mixed>}>> formKey → 已写入的行 */
    private array $written = [];

    /** @var array<int, array{id: int, name: string, dept_id: int|null, dept_name: string}> */
    private array $members = [];

    /** @var array<int, array<string, mixed>> */
    private array $errors = [];

    private int $rowsWritten = 0;

    private int $approvalsWalked = 0;

    private int $approvalsStuck = 0;

    /**
     * @param  array<string, mixed>  $claim  ai-service demo-runs 返回的 data：run / plan
     * @param  callable(array<string, mixed>): void  $report  进度回报
     * @return array{status: string, progress: array<string, mixed>, errors: array<int, array<string, mixed>>}
     */
    public function seed(AiRunClient $runs, TenantWriter $writer, int $companyId, int $sessionId, array $claim, callable $report): array
    {
        $run = is_array($claim['run'] ?? null) ? $claim['run'] : [];
        $plan = is_array($claim['plan'] ?? null) ? $claim['plan'] : [];
        $idMap = is_array($run['id_map'] ?? null) ? $run['id_map'] : [];
        $appId = (int) ($run['system_app_id'] ?? 0);
        $batch = (string) Str::uuid();
        $walker = new ApprovalWalker($writer);

        $definitions = is_array($idMap['definitions'] ?? null) ? $idMap['definitions'] : [];
        $columns = is_array($idMap['columns'] ?? null) ? $idMap['columns'] : [];

        $forms = array_values(array_filter(
            is_array($plan['forms'] ?? null) ? $plan['forms'] : [],
            fn ($form): bool => is_array($form)
                && (int) ($definitions[$form['key'] ?? ''] ?? 0) > 0
                && (int) ($columns[$form['key'] ?? ''] ?? 0) > 0,
        ));

        $total = count($forms) + 1; // +1：跑数据流
        $done = 0;
        $formCount = count($forms);
        // 箭头函数按值捕获，$done 会一直是 0；这里要的是每次调用时的实时值
        $progress = function (?string $current) use ($total, &$done, $formCount): array {
            return $this->progress($total, $done, $current, $formCount);
        };

        if ($appId <= 0 || $forms === []) {
            $this->errors[] = [
                'step' => 'demo',
                'object_key' => '',
                'message' => $appId <= 0 ? '找不到已发布的系统，无法生成演示数据。' : '这套系统里没有可以填数据的表单。',
            ];

            return ['status' => 'failed', 'progress' => $progress(null), 'errors' => $this->errors];
        }

        $this->members = $writer->listMembers();
        $report($progress($forms[0]['name'] ?? null));

        foreach ($forms as $i => $form) {
            $key = (string) $form['key'];
            $definitionId = (int) $definitions[$key];

            $ledger = [
                'company_id' => $companyId,
                'session_id' => $sessionId,
                'system_id' => $appId,
                'definition_id' => $definitionId,
                'column_id' => (int) $columns[$key],
                'form_key' => $key,
                'batch' => $batch,
            ];

            try {
                $this->seedForm($runs, $writer, $walker, $sessionId, $appId, $definitionId, $form, $ledger);
            } catch (ImportFailure $e) {
                $this->errors[] = $e->toArray();
            } catch (ConnectionException $e) {
                $this->errors[] = ['step' => 'demo', 'object_key' => $key, 'message' => 'AI 服务不可达：'.$e->getMessage()];
            } catch (Throwable $e) {
                Log::error('demo data seed form crashed', ['session_id' => $sessionId, 'form' => $key, 'error' => $e->getMessage()]);
                $this->errors[] = ['step' => 'demo', 'object_key' => $key, 'message' => '生成「'.($form['name'] ?? $key).'」的演示数据时出错：'.$e->getMessage()];
            }

            $done++;
            // 报下一张表单的名字：界面上看到的是「正在做什么」，而不是「刚做完什么」
            $report($progress($forms[$i + 1]['name'] ?? null));
        }

        $this->runDataFlows($writer, $idMap);
        $done++;

        $status = match (true) {
            $this->rowsWritten === 0 => 'failed',
            $this->errors !== [] => 'partially_succeeded',
            default => 'succeeded',
        };

        return ['status' => $status, 'progress' => $progress(null), 'errors' => $this->errors];
    }

    /**
     * 清除演示数据并把报表重算一遍。
     *
     * 精准删除的五条硬约束（改这段代码前先读一遍）：
     *  1. 只遍历账本：company_id + session_id + system_id 三者都匹配、且还没清除的行。
     *     永远不按「某张表单的全部数据」「某个时间段的数据」之类的条件去租户库找。
     *  2. 每行删前先读上游详情核对：definition_id、mongo_instance_id、created_by（账本
     *     记了谁就必须是谁）、index_id（两边都有时必须相等）。任一不符 → 记 mismatch
     *     跳过，绝不删。
     *  3. 删除走上游的单条软删接口，一次只传一个 mongo_instance_id。
     *  4. 上游回成功、或回 404（已经不在了）才把账本行标 deleted_at；别的失败原样留在
     *     账本里，下次再清。账本行永不物理删除。
     *  5. 在途审批先以发起人身份撤回（尽力而为），再删表单；审批历史留在 workflow，
     *     上游没有删审批实例的接口，也不该有。
     *
     * @param  array<string, mixed>  $idMap
     * @return array{deleted: int, gone: int, mismatch: int, failed: int, remaining: int, instances: int, errors: array<int, array<string, mixed>>}
     */
    public function clear(TenantWriter $writer, int $companyId, int $sessionId, int $appId, array $idMap): array
    {
        $rows = AiDemoInstance::query()
            ->forSystem($companyId, $appId)
            ->where('session_id', $sessionId)
            ->live()
            ->orderBy('id')
            ->get();

        $result = ['deleted' => 0, 'gone' => 0, 'mismatch' => 0, 'failed' => 0, 'remaining' => 0, 'instances' => 0, 'errors' => []];

        if ($rows->isEmpty()) {
            // 账本是空的就什么都不碰：连数据流都不用重跑
            return $result;
        }

        foreach ($rows as $row) {
            $this->revokeIfRunning($writer, $appId, $row);

            try {
                $outcome = $this->deleteLedgerRow($writer, $appId, $row);
            } catch (ImportFailure $e) {
                $outcome = 'failed';
                $row->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
                $result['errors'][] = ['step' => 'demo', 'object_key' => $row->form_key.'#'.$row->mongo_instance_id, 'message' => '删除失败：'.$e->getMessage()];
            }

            $result[$outcome]++;
        }

        $result['instances'] = $result['deleted'] + $result['gone'];
        $result['remaining'] = $result['mismatch'] + $result['failed'];

        if ($result['instances'] > 0) {
            $this->runDataFlows($writer, $idMap);
        }

        return $result;
    }

    /**
     * 整套系统已回滚（应用连同表单一起删了）：账本同步关账，不发任何删除请求。
     *
     * @return int 关掉的行数
     */
    public static function closeLedgerForRolledBackSystem(int $companyId, int $appId): int
    {
        return AiDemoInstance::query()
            ->forSystem($companyId, $appId)
            ->live()
            ->update([
                'deleted_at' => now(),
                'delete_reason' => AiDemoInstance::REASON_ROLLED_BACK,
                'updated_at' => now(),
            ]);
    }

    /**
     * 账本统计，给界面显示「已有 N 条演示数据」。
     *
     * @return array{live: int, by_form: array<string, int>, last_batch_at: string|null, stuck_approvals: int, failed_clears: int}
     */
    public static function summary(int $companyId, int $sessionId, int $appId): array
    {
        $live = AiDemoInstance::query()->forSystem($companyId, $appId)->where('session_id', $sessionId)->live();

        $byForm = [];

        foreach ((clone $live)->get(['form_key']) as $row) {
            $byForm[(string) $row->form_key] = ($byForm[(string) $row->form_key] ?? 0) + 1;
        }

        $last = (clone $live)->max('created_at');

        return [
            'live' => array_sum($byForm),
            'by_form' => $byForm,
            'last_batch_at' => $last !== null ? (string) $last : null,
            'stuck_approvals' => (clone $live)->where('approval_status', AiDemoInstance::APPROVAL_STUCK)->count(),
            'failed_clears' => (clone $live)->whereNotNull('last_error')->count(),
        ];
    }

    /** @return 'deleted'|'gone'|'mismatch' */
    private function deleteLedgerRow(TenantWriter $writer, int $appId, AiDemoInstance $row): string
    {
        $detail = $writer->getFormInstance($appId, $row->definition_id, $row->mongo_instance_id);

        if ($detail === null) {
            $row->markDeleted(AiDemoInstance::REASON_GONE);

            return 'gone';
        }

        $mismatch = match (true) {
            $detail['definition_id'] !== $row->definition_id => '表单定义不一致（上游 '.$detail['definition_id'].'，账本 '.$row->definition_id.'）',
            $row->created_by > 0 && $detail['created_by'] !== $row->created_by => '创建人不一致（上游 '.$detail['created_by'].'，账本 '.$row->created_by.'）',
            $row->index_id > 0 && $detail['index_id'] > 0 && $detail['index_id'] !== $row->index_id => '索引 id 不一致（上游 '.$detail['index_id'].'，账本 '.$row->index_id.'）',
            default => null,
        };

        if ($mismatch !== null) {
            Log::warning('demo data: ledger row mismatch, refusing to delete', ['row' => $row->id, 'why' => $mismatch]);
            $row->forceFill(['last_error' => '核对不一致，未删除：'.$mismatch])->save();

            return 'mismatch';
        }

        if (! $writer->deleteFormInstance($appId, $row->definition_id, $row->mongo_instance_id, (int) $row->column_id)) {
            $row->markDeleted(AiDemoInstance::REASON_GONE);

            return 'gone';
        }

        $row->markDeleted(AiDemoInstance::REASON_CLEARED);

        return 'deleted';
    }

    /** 在途审批先撤回。撤不回（已被人办完、引擎拒绝）不阻断删除 */
    private function revokeIfRunning(TenantWriter $writer, int $appId, AiDemoInstance $row): void
    {
        if ((int) $row->approval_instance_id <= 0
            || ! in_array($row->approval_status, [AiDemoInstance::APPROVAL_RUNNING, AiDemoInstance::APPROVAL_STUCK], true)) {
            return;
        }

        try {
            $writer->approvalRevoke($appId, (int) $row->approval_instance_id, $row->created_by, '清除演示数据');
            $row->forceFill(['approval_status' => AiDemoInstance::APPROVAL_REVOKED])->save();
        } catch (ImportFailure $e) {
            Log::info('demo data: revoke before delete failed (continuing)', ['row' => $row->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param  array<string, mixed>  $form
     * @param  array<string, mixed>  $ledger  这张表单所有账本行共用的字段
     */
    private function seedForm(AiRunClient $runs, TenantWriter $writer, ApprovalWalker $walker, int $sessionId, int $appId, int $definitionId, array $form, array $ledger): void
    {
        $key = (string) $form['key'];
        $isFlow = ($form['node_type'] ?? 'form') === 'flow_form';
        $samples = $this->samplesFor($form);
        // W2：报表 / 预警的数据源表单多填几行（10 行），看板的分组、趋势才看得出来；总量仍受 MAX_TOTAL_ROWS 管
        $base = ($form['report_fields'] ?? []) !== [] ? self::ROWS_REPORT : ($isFlow ? self::ROWS_FLOW : self::ROWS_BASE);
        $count = min($base, self::MAX_TOTAL_ROWS - $this->rowsWritten);

        if ($count <= 0) {
            throw new ImportFailure('demo', $key, '这一趟已写满 '.self::MAX_TOTAL_ROWS.' 条，「'.($form['name'] ?? $key).'」没有再填。');
        }

        $response = $runs->demoRows($sessionId, [
            'form_key' => $key,
            'count' => $count,
            'parent_samples' => $samples === [] ? (object) [] : $samples,
        ]);

        if ($response->failed()) {
            throw new ImportFailure('demo', $key, (string) ($response->json('message') ?? ('AI 没能给出演示数据（HTTP '.$response->status().'）')), $response->status());
        }

        $rows = is_array($response->json('data.rows')) ? $response->json('data.rows') : [];

        if ($rows === []) {
            throw new ImportFailure('demo', $key, 'AI 没有给出可用的演示数据行。');
        }

        $fieldsById = $this->indexFields($form);
        $written = 0;

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $values = $this->translate(is_array($row['values'] ?? null) ? $row['values'] : [], $form['fields'], $definitionId);
            $subforms = [];

            foreach (is_array($row['subforms'] ?? null) ? $row['subforms'] : [] as $subformId => $lines) {
                $spec = $fieldsById[(string) $subformId] ?? null;

                if ($spec === null || ! is_array($lines)) {
                    continue;
                }

                foreach ($lines as $line) {
                    if (is_array($line)) {
                        $subforms[(string) $subformId][] = $this->translate($line, $spec['fields'], $definitionId);
                    }
                }
            }

            if ($this->rowsWritten >= self::MAX_TOTAL_ROWS) {
                break;
            }

            /*
             * 默认以「触发演示数据的操作人」身份提交（审计 Z-048）：以前随机挑一个真实成员当创建人 / 发起人，
             * 等于替没有操作过的人提交了单据，审计上和真实操作分不开。
             * AI_DEMO_IMPERSONATE_MEMBERS=true 时恢复旧行为（创建人分散到各成员，演示效果更像真的）。
             */
            $creator = (bool) config('atomic.demo_impersonate_members', false) ? $this->pickMember() : null;
            $createdBy = $creator !== null ? (int) $creator['id'] : 0;

            try {
                $created = $writer->createDemoInstance($appId, $definitionId, $values, $subforms, $createdBy, $key.'#'.($index + 1));
            } catch (ImportFailure $e) {
                // 单行失败记一笔接着写；一行写不进去通常是字段值形态问题，不该让整张表没数据
                $this->errors[] = $e->toArray();

                continue;
            }

            // 先记账再做别的：写进去的瞬间就要能被清掉，哪怕后面审批那一步崩了
            $entry = AiDemoInstance::query()->create($ledger + [
                'mongo_instance_id' => $created['mongo_instance_id'],
                'index_id' => $created['index_id'],
                'created_by' => $createdBy > 0 ? $createdBy : $writer->operatorId(),
            ]);

            if ($isFlow || $created['approval'] !== null) {
                $this->walkApproval($walker, $appId, $entry, $key.'#'.($index + 1));
            }

            $this->written[$key][] = [
                'ref' => [
                    'mongoInstanceId' => $created['mongo_instance_id'],
                    'indexId' => $created['index_id'],
                    'definitionId' => $definitionId,
                ],
                'display' => $this->displayOf($values, $form['fields']),
            ];
            $written++;
            $this->rowsWritten++;
        }

        if ($written === 0) {
            throw new ImportFailure('demo', $key, '「'.($form['name'] ?? $key).'」一行演示数据都没写进去。');
        }
    }

    /** 替一条流程单把审批走完，结果回写账本；走不完只记一条提示，不影响这条数据本身 */
    private function walkApproval(ApprovalWalker $walker, int $appId, AiDemoInstance $entry, string $objectKey): void
    {
        $reject = random_int(1, 100) <= self::REJECT_PERCENT;
        $result = $walker->walk($appId, $entry->mongo_instance_id, $entry->created_by, $reject);

        if ($result['status'] === null) {
            return;
        }

        $entry->forceFill([
            'approval_instance_id' => $result['instance_id'] > 0 ? $result['instance_id'] : null,
            'approval_status' => $result['status'],
            'last_error' => $result['error'] !== null ? mb_substr($result['error'], 0, 500) : null,
        ])->save();

        if ($result['status'] === AiDemoInstance::APPROVAL_STUCK) {
            $this->approvalsStuck++;
            $this->errors[] = [
                'step' => 'demo',
                'object_key' => $objectKey,
                'message' => '这条流程单的审批没能自动走完，可能留在某位审批人的待办里：'.($result['error'] ?? ''),
                'soft' => true,
            ];

            return;
        }

        // 停在审批中、留给真人处理的（默认不冒用审批人身份，见 ApprovalWalker）不算「走完」
        if ($result['status'] === AiDemoInstance::APPROVAL_RUNNING) {
            return;
        }

        $this->approvalsWalked++;
    }

    /**
     * 把 AI 给的值翻成表单真正存的值。
     *
     * @param  array<string, mixed>  $values  code → 值
     * @param  array<int, array<string, mixed>>  $fields  该层的字段说明
     * @return array<string, mixed>
     */
    private function translate(array $values, array $fields, int $definitionId): array
    {
        $out = [];

        foreach ($fields as $field) {
            $code = (string) $field['code'];
            $type = (string) $field['type'];

            switch ($type) {
                case 'member_picker':
                    $member = $this->pickMember();
                    if ($member !== null) {
                        $out[$code] = $member;
                    }
                    break;

                case 'member_multi':
                    $picked = $this->pickMembers(random_int(1, 2));
                    if ($picked !== []) {
                        $out[$code] = $picked;
                    }
                    break;

                case 'department_picker':
                    $dept = $this->pickDepartment();
                    if ($dept !== null) {
                        $out[$code] = $dept;
                    }
                    break;

                case 'department_multi':
                    $dept = $this->pickDepartment();
                    if ($dept !== null) {
                        $out[$code] = [$dept];
                    }
                    break;

                case 'select_data':
                    $ref = $this->resolveReference($values[$code] ?? null, $field);
                    if ($ref !== null) {
                        $out[$code] = $ref;
                    }
                    break;

                default:
                    if (array_key_exists($code, $values) && $values[$code] !== null && $values[$code] !== '') {
                        $out[$code] = $values[$code];
                    }
            }
        }

        return $out;
    }

    /**
     * 序号 → 关联对象 {mongoInstanceId, indexId, definitionId, displaySnapshot}。
     *
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>|null
     */
    private function resolveReference(mixed $raw, array $field): ?array
    {
        $target = (string) ($field['target_form_key'] ?? '');
        $rows = $this->written[$target] ?? [];

        if ($target === '' || $rows === [] || ! is_numeric($raw)) {
            return null;
        }

        $row = $rows[(int) $raw - 1] ?? null;

        if ($row === null) {
            return null;
        }

        $display = $row['display'];
        $wanted = is_array($field['display_fields'] ?? null) ? $field['display_fields'] : [];

        if ($wanted !== []) {
            $picked = array_intersect_key($display, array_fill_keys($wanted, true));
            $display = $picked !== [] ? $picked : $display;
        }

        return $row['ref'] + ['displaySnapshot' => $display];
    }

    /**
     * 一行的「展示值」：标签 → 标量值，给父表样例和 displaySnapshot 用。
     *
     * @param  array<string, mixed>  $values
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private function displayOf(array $values, array $fields): array
    {
        $display = [];

        foreach ($fields as $field) {
            $code = (string) $field['code'];
            $value = $values[$code] ?? null;

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if (is_array($value)) {
                // 成员 / 部门 / 关联：取名字；多选：拼起来
                if (isset($value['name'])) {
                    $value = $value['name'];
                } elseif (isset($value['displaySnapshot']) && is_array($value['displaySnapshot'])) {
                    $value = implode(' ', array_map('strval', array_filter($value['displaySnapshot'], 'is_scalar')));
                } elseif (array_is_list($value)) {
                    $value = implode('、', array_map(
                        fn ($v): string => is_array($v) ? (string) ($v['name'] ?? '') : (string) $v,
                        $value,
                    ));
                } else {
                    continue;
                }
            }

            if (is_scalar($value) && (string) $value !== '') {
                $display[(string) $field['label']] = $value;
            }
        }

        return $display;
    }

    /**
     * 给 AI 看的父表样例：formKey → [{标签: 值}]。
     *
     * @param  array<string, mixed>  $form
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function samplesFor(array $form): array
    {
        $samples = [];

        foreach (is_array($form['parents'] ?? null) ? $form['parents'] : [] as $parent) {
            $rows = $this->written[(string) $parent] ?? [];

            if ($rows === []) {
                continue;
            }

            $samples[(string) $parent] = array_map(fn (array $row): array => $row['display'], array_slice($rows, 0, 10));
        }

        return $samples;
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array<string, array<string, mixed>>  子表字段 id → 子表说明
     */
    private function indexFields(array $form): array
    {
        $out = [];

        foreach (is_array($form['subforms'] ?? null) ? $form['subforms'] : [] as $subform) {
            if (is_array($subform) && isset($subform['id'])) {
                $out[(string) $subform['id']] = $subform;
            }
        }

        return $out;
    }

    /** @return array{id: string, name: string}|null */
    private function pickMember(): ?array
    {
        if ($this->members === []) {
            return null;
        }

        $member = $this->members[array_rand($this->members)];

        return ['id' => (string) $member['id'], 'name' => $member['name']];
    }

    /** @return array<int, array{id: string, name: string}> */
    private function pickMembers(int $count): array
    {
        if ($this->members === []) {
            return [];
        }

        $keys = (array) array_rand($this->members, min($count, count($this->members)));
        $out = [];

        foreach ($keys as $key) {
            $out[] = ['id' => (string) $this->members[$key]['id'], 'name' => $this->members[$key]['name']];
        }

        return $out;
    }

    /** @return array{id: string, name: string}|null */
    private function pickDepartment(): ?array
    {
        $withDept = array_values(array_filter($this->members, fn (array $m): bool => ($m['dept_id'] ?? null) > 0));

        if ($withDept === []) {
            return null;
        }

        $member = $withDept[array_rand($withDept)];

        return ['id' => (string) $member['dept_id'], 'name' => $member['dept_name']];
    }

    /** @param array<string, mixed> $idMap */
    private function runDataFlows(TenantWriter $writer, array $idMap): void
    {
        $dataFactoryAppId = (int) config('atomic.data_factory_app_id', 1);

        foreach (is_array($idMap['data_flows'] ?? null) ? $idMap['data_flows'] : [] as $code => $entry) {
            $flowId = (int) (is_array($entry) ? ($entry['id'] ?? 0) : $entry);

            if ($flowId <= 0 || (is_array($entry) && ($entry['published'] ?? true) === false)) {
                continue;
            }

            try {
                $writer->runDataFlow($dataFactoryAppId, $flowId, (string) $code);
            } catch (ImportFailure $e) {
                // 报表没刷出来不算演示数据失败：定时任务迟早会再算一遍
                Log::warning('demo data: data flow run failed', ['flow_id' => $flowId, 'error' => $e->getMessage()]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function progress(int $total, int $done, ?string $current, int $formCount): array
    {
        $formsDone = min($done, $formCount);

        return [
            'total' => $total,
            'done' => $done,
            'step' => $current ?? ($done >= $formCount ? '刷新报表' : null),
            'steps' => [[
                'key' => 'demo',
                'label' => '生成演示数据',
                'total' => $formCount,
                'done' => $formsDone,
                'skipped' => 0,
                'status' => $done >= $total ? ($this->errors !== [] ? 'failed' : 'done') : 'running',
            ]],
            'rows_written' => $this->rowsWritten,
            'approvals_walked' => $this->approvalsWalked,
            'approvals_stuck' => $this->approvalsStuck,
        ];
    }
}

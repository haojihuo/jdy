<?php

namespace App\Modules\Sandbox\Services;

use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 委托第二批 W1（G §5 ①⑥）：沙箱发布 / 回滚的残留清理队列（表 sbx_residuals）。
 *
 *  收集  SandboxService::syncPublish（COMPENSATE_INCOMPLETE）/ syncRollback（回滚不完整）时调 harvest()：
 *        installer 结果里 rollback.incomplete_entries 每条一行（带补偿记录，可重试）；rollback.incomplete 里没有记录的文字、
 *        回滚后与快照不一致的对象（mismatches）各一行（只能人工处理）。harvestLegacy() 把 G 第一批已有的不完整发布补进来（只有文字）。
 *        harvestAbandoned()（tick 里跑）：平台放弃的发布（W4：dlg_publishes.status = ABANDONED）——放弃时安装器任务可能还在跑，
 *        之后跑成功了内容就留在生产、委托已终止企业不能再回滚 → 进队列一行（op = rollback_publish），「重试」= 对这次发布发起整次回滚
 *        （installer delegation_rollback，与企业回滚同一条路，结果由 SandboxService 同步；回滚仍不完整的部分照常另列新行）。
 *  处理  平台端发起（同一委托的若干行）→ 另一位平台管理员审核通过（DualReview 动作 SANDBOX_RESIDUAL）→ execute()：
 *        RETRY   建 installer residual_cleanup 任务（只经各服务写接口逐条重做），行 → EXECUTING；tick() 落回结果：成功 RESOLVED，失败回 OPEN；
 *        DISMISS 人工已处理 / 无需处理 → DISMISSED。
 *  同一委托同时只能有一张待审单（DualReview 的 open_key，目标 = sbx_residual_dlg:<委托号>）。
 */
class ResidualService
{
    public const ACTION = 'SANDBOX_RESIDUAL';

    /** 整次回滚一次发布（平台放弃的发布用），不是 installer 补偿记录 */
    public const OP_ROLLBACK_PUBLISH = 'rollback_publish';

    public const OPS = ['app_created', 'app_renamed', 'column_created', 'column_renamed', 'column_moved', 'column_deleted', 'definition_saved', 'form_published', 'flow_enabled', 'print_created', 'print_updated', 'print_deleted', 'page_published'];

    public function __construct(private readonly Upstreams $up) {}

    /**
     * @param  array<string, mixed>  $taskResult  installer 任务 result（含 rollback.{incomplete, incomplete_entries}、mismatches）
     * @return int 新建行数
     */
    public function harvest(object $pub, int $originCompanyId, string $source, array $taskResult, ?string $fallbackMessage = null): int
    {
        $rb = (array) ($taskResult['rollback'] ?? []);
        $entries = array_values(array_filter((array) ($rb['incomplete_entries'] ?? []), static fn ($e) => is_array($e) && is_array($e['entry'] ?? null)));
        $rows = [];
        foreach ($entries as $i => $e) {
            $op = (string) ($e['entry']['op'] ?? '');
            $rows[] = ['op' => in_array($op, self::OPS, true) ? $op : null, 'label' => (string) ($e['label'] ?? $op), 'message' => (string) ($e['message'] ?? ''),
                'entry' => in_array($op, self::OPS, true) ? $e['entry'] : null, 'key' => 'e'.$i];
        }
        if ($entries === []) {
            // 老 installer（没有 incomplete_entries）或补偿本身崩了：只有文字
            foreach (array_values((array) ($rb['incomplete'] ?? [])) as $i => $m) {
                $rows[] = ['op' => null, 'label' => '补偿未完成', 'message' => is_string($m) ? $m : json_encode($m, JSON_UNESCAPED_UNICODE), 'entry' => null, 'key' => 't'.$i];
            }
        }
        foreach (array_values((array) ($taskResult['mismatches'] ?? [])) as $i => $m) {
            $key = is_array($m) ? (string) ($m['key'] ?? '') : (string) $m;
            $rows[] = ['op' => null, 'label' => '与发布前快照不一致：'.$key, 'message' => '回滚后这个对象与发布前快照不一致，请核对生产（可能是上面某条没撤掉的连带结果）', 'entry' => null, 'key' => 'm'.$i];
        }
        if ($rows === [] && $fallbackMessage !== null) {
            $rows[] = ['op' => null, 'label' => '补偿未完成', 'message' => $fallbackMessage, 'entry' => null, 'key' => 'f'];
        }

        $n = 0;
        foreach ($rows as $r) {
            $n += DB::table('sbx_residuals')->insertOrIgnore([
                'delegation_id' => (int) $pub->delegation_id, 'publish_id' => (int) $pub->id, 'origin_company_id' => $originCompanyId, 'source' => $source,
                'op' => $r['op'], 'label' => mb_substr($r['label'], 0, 255), 'message' => mb_substr($r['message'], 0, 4000),
                'entry_json' => $r['entry'] !== null ? json_encode($r['entry'], JSON_UNESCAPED_UNICODE) : null,
                'status' => 'OPEN', 'uid' => hash('sha256', $source.'|'.$pub->id.'|'.$r['key']), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        if ($n > 0) {
            Log::warning('sandbox.residuals_harvested', ['delegation_id' => (int) $pub->delegation_id, 'publish_id' => (int) $pub->id, 'source' => $source, 'rows' => $n]);
        }

        return $n;
    }

    /** G 第一批已经结束的不完整发布 / 回滚（报告里只有文字）补进队列。可重复调用。@return int 新建行数 */
    public function harvestLegacy(): int
    {
        $n = 0;
        $pubs = DB::table('sbx_publishes as p')->join('sbx_sandboxes as s', 's.delegation_id', '=', 'p.delegation_id')
            ->whereIn('p.status', ['PUBLISH_FAILED', 'ROLLBACK_INCOMPLETE'])->get(['p.*', 's.customer_company_id']);
        foreach ($pubs as $p) {
            if (DB::table('sbx_residuals')->where('publish_id', $p->id)->exists()) {
                continue; // 第二批之后的已按逐条记录收过
            }
            $report = Clock::decode($p->report_json);
            $texts = $p->status === 'ROLLBACK_INCOMPLETE' ? (array) ($report['rollback']['incomplete'] ?? [])
                : (($report['task_status'] ?? '') === 'COMPENSATE_INCOMPLETE' ? (array) ($report['incomplete'] ?? []) : []);
            if ($texts === [] && ! ($p->status === 'PUBLISH_FAILED' && ($report['task_status'] ?? '') === 'COMPENSATE_INCOMPLETE') && $p->status !== 'ROLLBACK_INCOMPLETE') {
                continue;
            }
            $n += $this->harvest($p, (int) $p->customer_company_id, 'legacy', ['rollback' => ['incomplete' => $texts]], '发布 / 回滚不完整（第一批报告没有逐条记录），请对照发布报告人工核对生产');
        }

        return $n;
    }

    /** 平台放弃的发布（W4）后来在生产跑成功了：进队列，可「重试」= 整次回滚。可重复调用。@return int 新建行数 */
    public function harvestAbandoned(): int
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('dlg_publishes')) {
            return 0;
        }
        $n = 0;
        $abandoned = DB::table('dlg_publishes')->where('status', 'ABANDONED')->get(['delegation_id', 'submission_id']);
        foreach ($abandoned as $a) {
            $pub = DB::table('sbx_publishes as p')->join('sbx_sandboxes as s', 's.delegation_id', '=', 'p.delegation_id')
                ->where('p.delegation_id', (int) $a->delegation_id)->where('p.submission_id', (int) $a->submission_id)->where('p.status', 'PUBLISHED')
                ->orderByDesc('p.id')->first(['p.*', 's.customer_company_id']);
            if ($pub === null || ! $pub->task_id) {
                continue; // 还在跑（等它结束）/ 失败已自动回滚（COMPENSATE_INCOMPLETE 的由 syncPublish 收）/ 已回滚
            }
            $n += DB::table('sbx_residuals')->insertOrIgnore([
                'delegation_id' => (int) $pub->delegation_id, 'publish_id' => (int) $pub->id, 'origin_company_id' => (int) $pub->customer_company_id, 'source' => 'abandoned',
                'op' => self::OP_ROLLBACK_PUBLISH, 'label' => '平台放弃的发布已写进生产（发布 #'.$pub->id.'）',
                'message' => '平台按超时放弃了这次发布，但安装器任务之后跑完了，内容留在客户生产里，委托单已终止、企业不能再自己回滚。确认要撤掉就「重试」（= 整次回滚这次发布）；企业愿意保留就「标记已处理」。',
                'entry_json' => json_encode(['op' => self::OP_ROLLBACK_PUBLISH, 'publish_task_id' => (int) $pub->task_id], JSON_UNESCAPED_UNICODE),
                'status' => 'OPEN', 'uid' => hash('sha256', 'abandoned|'.$pub->id), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $n;
    }

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int} */
    public function list(array $filter, int $page, int $size): array
    {
        $q = DB::table('sbx_residuals')->orderByDesc('id');
        if (($filter['status'] ?? '') !== '') {
            $q->where('status', strtoupper((string) $filter['status']));
        }
        foreach (['delegation_id', 'publish_id', 'origin_company_id'] as $k) {
            if ((int) ($filter[$k] ?? 0) > 0) {
                $q->where($k, (int) $filter[$k]);
            }
        }
        $total = (clone $q)->count();
        $rows = $q->forPage($page, $size)->get();
        $pending = $this->pendingReviews($rows->pluck('review_id')->filter()->map(static fn ($v) => (int) $v)->all());

        return ['items' => $rows->map(fn ($r) => $this->shape($r, $pending))->all(), 'total' => $total, 'page' => $page, 'page_size' => $size];
    }

    public function show(int $id): array
    {
        $r = DB::table('sbx_residuals')->where('id', $id)->first() ?? throw PartnerException::notFound('残留条目不存在');
        $out = $this->shape($r, $this->pendingReviews($r->review_id ? [(int) $r->review_id] : []));
        $out['entry'] = Clock::decode($r->entry_json) ?: null;

        return $out;
    }

    /**
     * 发起前的校验（审核单由控制器经 DualReview::request 建）。
     *
     * @param  list<int>  $ids
     * @return array{delegation_id: int, action: string, ids: list<int>}
     */
    public function prepareRequest(int $delegationId, string $action, array $ids): array
    {
        $action = strtoupper($action);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v) => $v > 0)));
        if (! in_array($action, ['RETRY', 'DISMISS'], true)) {
            throw PartnerException::validation(['action' => ['只能是 RETRY（重试）或 DISMISS（标记已处理）']]);
        }
        if ($ids === [] || count($ids) > 200) {
            throw PartnerException::validation(['ids' => ['选 1–200 条']]);
        }
        $rows = DB::table('sbx_residuals')->whereIn('id', $ids)->get();
        if ($rows->count() !== count($ids) || $rows->contains(static fn ($r) => (int) $r->delegation_id !== $delegationId)) {
            throw PartnerException::validation(['ids' => ['所选条目必须都属于委托 #'.$delegationId]]);
        }
        $notOpen = $rows->filter(static fn ($r) => $r->status !== 'OPEN');
        if ($notOpen->isNotEmpty()) {
            throw PartnerException::stateConflict((string) $notOpen->first()->status, ['OPEN'], '有条目已在处理或已关闭：#'.$notOpen->pluck('id')->implode('、#'));
        }
        if ($action === 'RETRY' && ($manual = $rows->filter(static fn ($r) => $r->entry_json === null))->isNotEmpty()) {
            throw PartnerException::validation(['ids' => ['这些条目没有补偿记录，不能自动重试，只能人工处理后标记：#'.$manual->pluck('id')->implode('、#')]]);
        }

        return ['delegation_id' => $delegationId, 'action' => $action, 'ids' => $ids];
    }

    /** 审核单建好后把单号记到行上（列表显示「待审核」） */
    public function markRequested(array $ids, int $reviewId): void
    {
        DB::table('sbx_residuals')->whereIn('id', $ids)->update(['review_id' => $reviewId, 'updated_at' => now()]);
    }

    /** DualReview 执行器：审核通过后执行 */
    public function execute(array $payload, object $req): array
    {
        $ids = array_values(array_map('intval', (array) ($payload['ids'] ?? [])));
        $dlg = (int) ($payload['delegation_id'] ?? 0);
        $rows = DB::table('sbx_residuals')->whereIn('id', $ids)->where('delegation_id', $dlg)->where('status', 'OPEN')->get();
        if ($rows->isEmpty()) {
            throw PartnerException::stateConflict('NONE', ['OPEN'], '所选条目都已不在待处理状态');
        }
        $reviewer = (int) ($req->reviewer_id ?? 0);
        if (($payload['action'] ?? '') === 'DISMISS') {
            DB::table('sbx_residuals')->whereIn('id', $rows->pluck('id')->all())->where('status', 'OPEN')->update([
                'status' => 'DISMISSED', 'resolution' => mb_substr('人工处理，双人确认关闭（审核单 #'.$req->id.'）：'.(string) ($req->reason ?? ''), 0, 500),
                'resolved_by' => $reviewer ?: null, 'resolved_at' => now(), 'review_id' => (int) $req->id, 'updated_at' => now(),
            ]);

            return ['dismissed' => $rows->count()];
        }

        $items = [];
        $rollbacks = [];
        foreach ($rows as $r) {
            $entry = Clock::decode($r->entry_json);
            if ($entry === []) {
                throw PartnerException::validation(['ids' => ['#'.$r->id.' 没有补偿记录，不能重试']]);
            }
            if (($entry['op'] ?? '') === self::OP_ROLLBACK_PUBLISH) {
                $rollbacks[] = $this->rollbackAbandoned($r, $entry, $req);
            } else {
                $items[] = ['residual_id' => (int) $r->id, 'entry' => $entry];
            }
        }
        if ($items === []) {
            return ['rollback_tasks' => $rollbacks];
        }
        $company = (int) $rows->first()->origin_company_id;
        $t = $this->up->createTask('residual_cleanup', 'sbx:residual:'.$req->id, [
            'origin_company_id' => $company, 'operator_user_id' => $this->operatorFor($rows->first()), 'delegation_id' => $dlg, 'items' => $items,
        ], $dlg);
        DB::table('sbx_residuals')->whereIn('id', array_column($items, 'residual_id'))->update([
            'status' => 'EXECUTING', 'task_id' => (int) $t['id'], 'review_id' => (int) $req->id, 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now(),
        ]);

        return ['task_id' => (int) $t['id'], 'items' => count($items), 'rollback_tasks' => $rollbacks];
    }

    /**
     * 放弃的发布整次回滚：与企业回滚同一个 installer 任务，发布记录转 ROLLING_BACK，由 SandboxService 的定时同步落结果、收新残留。
     * XB2（RB2 P1-3）：带 strict——可能在放弃之后很久才执行，installer 逐条核对生产现状，企业改过的对象跳过、另列为新残留。
     */
    private function rollbackAbandoned(object $r, array $entry, object $req): int
    {
        $pub = DB::table('sbx_publishes')->where('id', (int) $r->publish_id)->first();
        if ($pub === null || $pub->status !== 'PUBLISHED') {
            throw PartnerException::stateConflict((string) ($pub->status ?? 'NONE'), ['PUBLISHED'], '发布 #'.$r->publish_id.' 已不是「已发布」状态，不能整次回滚');
        }
        $operator = $this->operatorFor($r);
        $t = $this->up->createTask('delegation_rollback', 'sbx:rollback:'.$pub->id, ['publish_task_id' => (int) $entry['publish_task_id'], 'operator_user_id' => $operator, 'strict' => true], (int) $r->delegation_id);
        DB::table('sbx_publishes')->where('id', $pub->id)->where('status', 'PUBLISHED')
            ->update(['status' => 'ROLLING_BACK', 'rollback_task_id' => (int) $t['id'], 'rollback_by' => $operator, 'updated_at' => now()]);
        DB::table('sbx_residuals')->where('id', $r->id)->update(['status' => 'EXECUTING', 'task_id' => (int) $t['id'], 'review_id' => (int) $req->id, 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);

        return (int) $t['id'];
    }

    /** 定时：把跑完的 residual_cleanup 任务结果落回队列。@return int 处理的任务数 */
    public function tick(): int
    {
        $this->harvestAbandoned();
        $n = 0;
        foreach (DB::table('sbx_residuals')->where('status', 'EXECUTING')->whereNotNull('task_id')->distinct()->pluck('task_id') as $taskId) {
            try {
                $t = $this->up->task((int) $taskId);
            } catch (Throwable $e) {
                Log::warning('sandbox.residual_task_unreadable', ['task_id' => $taskId, 'error' => $e->getMessage()]);

                continue;
            }
            $status = (string) ($t['status'] ?? '');
            if (! in_array($status, ['SUCCEEDED', 'FAILED', 'COMPENSATED', 'COMPENSATE_INCOMPLETE', 'CANCELLED'], true)) {
                continue;
            }
            $results = [];
            foreach ((array) (($t['result'] ?? [])['results'] ?? []) as $r) {
                $results[(int) ($r['residual_id'] ?? 0)] = $r;
            }
            foreach (DB::table('sbx_residuals')->where('task_id', $taskId)->where('status', 'EXECUTING')->get() as $row) {
                $r = $results[(int) $row->id] ?? null;
                if ($row->op === self::OP_ROLLBACK_PUBLISH && in_array($status, ['SUCCEEDED', 'COMPENSATE_INCOMPLETE'], true)) {
                    // 整次回滚跑完：不完整的部分由 SandboxService::syncRollback 另列为新条目（source = rollback）
                    DB::table('sbx_residuals')->where('id', $row->id)->update(['status' => 'RESOLVED', 'resolution' => $status === 'SUCCEEDED' ? '已整次回滚' : '已整次回滚，但不完整：撤不掉的部分已另列为新条目', 'resolved_at' => now(), 'last_error' => null, 'updated_at' => now()]);
                } elseif ($status === 'SUCCEEDED' && $r !== null && ! empty($r['ok'])) {
                    DB::table('sbx_residuals')->where('id', $row->id)->update(['status' => 'RESOLVED', 'resolution' => mb_substr('重试成功：'.(string) ($r['message'] ?? ''), 0, 500), 'resolved_at' => now(), 'last_error' => null, 'updated_at' => now()]);
                } else {
                    $err = $r !== null ? (string) ($r['message'] ?? '') : '任务 '.$status.'：'.(string) ($t['error'] ?? '没有这条的结果');
                    DB::table('sbx_residuals')->where('id', $row->id)->update(['status' => 'OPEN', 'last_error' => mb_substr($err, 0, 500), 'updated_at' => now()]);
                }
            }
            $n++;
        }

        return $n;
    }

    /** 重试用谁的身份调各服务写接口：沿用当初发布 / 回滚的客户企业操作人 */
    private function operatorFor(object $row): int
    {
        $pub = $row->publish_id ? DB::table('sbx_publishes')->where('id', $row->publish_id)->first() : null;
        $op = (int) ($pub->rollback_by ?? 0) ?: (int) ($pub->published_by ?? 0);
        if ($op <= 0) {
            $op = (int) (DB::table('dlg_delegations')->where('id', $row->delegation_id)->value('created_by') ?? 0);
        }

        return max(1, $op);
    }

    /** @param list<int> $reviewIds @return array<int, true> 还在待审的单号 */
    private function pendingReviews(array $reviewIds): array
    {
        if ($reviewIds === []) {
            return [];
        }

        return array_fill_keys(DB::table('pt_admin_requests')->whereIn('id', $reviewIds)->where('status', 'PENDING')->pluck('id')->map(static fn ($v) => (int) $v)->all(), true);
    }

    private function shape(object $r, array $pending): array
    {
        return [
            'id' => (int) $r->id, 'delegation_id' => (int) $r->delegation_id, 'publish_id' => $r->publish_id !== null ? (int) $r->publish_id : null,
            'origin_company_id' => (int) $r->origin_company_id, 'source' => (string) $r->source, 'op' => $r->op, 'label' => (string) $r->label, 'message' => (string) $r->message,
            'retryable' => $r->entry_json !== null, 'status' => (string) $r->status,
            'review_id' => $r->review_id !== null ? (int) $r->review_id : null, 'review_pending' => $r->review_id !== null && isset($pending[(int) $r->review_id]),
            'task_id' => $r->task_id !== null ? (int) $r->task_id : null, 'attempts' => (int) $r->attempts, 'last_error' => $r->last_error, 'resolution' => $r->resolution,
            'created_at' => self::iso($r->created_at), 'resolved_at' => self::iso($r->resolved_at),
        ];
    }

    private static function iso(mixed $v): ?string
    {
        return $v === null ? null : \Illuminate\Support\Carbon::parse((string) $v)->toIso8601String();
    }
}

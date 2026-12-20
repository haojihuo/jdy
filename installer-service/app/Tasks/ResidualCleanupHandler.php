<?php

namespace App\Tasks;

use App\Models\Task;
use App\Support\InstallerException;
use Jdy2\TenantKit\Snapshot\Rollbacker;
use Throwable;

/**
 * residual_cleanup（W1，G §5 ①⑥）：残留清理队列里平台双人确认「重试」后，逐条重做撤不掉的补偿记录。
 * 条目来自发布自动回滚（COMPENSATE_INCOMPLETE）或企业回滚（delegation_rollback）结果里的 rollback.incomplete_entries，
 * 由 partner-service 的 sbx_residuals 保存、审核通过后原样传回。只走各服务写接口（同 HttpProductionWriter），不直写生产库。
 *
 * payload: {origin_company_id, operator_user_id, delegation_id?, items: [{residual_id, entry: {op, app, col?, ...}}]}
 * 结果：SUCCEEDED + results[{residual_id, ok, message}]（每条独立成败；全部失败也是 SUCCEEDED——任务本身跑完了，
 * 逐条结果由 partner-service 落回队列）。
 *
 * XB2：
 *  - RB2 P1-2：每条补偿记录必须原样出现在「该企业（有委托号时还要同一委托）的某个发布任务」的 journal 里才执行，
 *    并且只对这些核对过的条目登记撤销口权限——partner 侧送来的条目不能借残留清理去撤别的企业 / 别的对象；
 *  - RB2 P1-3：一律按严格模式撤（Rollbacker strict）：企业在发布之后自己改过的对象跳过，留在队列里由人工确认。
 */
final class ResidualCleanupHandler extends BaseHandler implements WritesCompany
{
    private const OPS = ['app_created', 'app_renamed', 'column_created', 'column_renamed', 'column_moved', 'column_deleted', 'definition_saved', 'form_published', 'flow_enabled', 'print_created', 'print_updated', 'print_deleted', 'page_published'];

    public function writeCompanyId(array $payload): int
    {
        return (int) ($payload['origin_company_id'] ?? 0);
    }

    public function validate(array $p): array
    {
        $items = [];
        foreach ((array) ($p['items'] ?? []) as $i) {
            $e = is_array($i['entry'] ?? null) ? $i['entry'] : null;
            if ($e === null || ! in_array($e['op'] ?? '', self::OPS, true) || (int) ($e['app'] ?? 0) <= 0 || (int) ($i['residual_id'] ?? 0) <= 0) {
                throw new InstallerException('VALIDATION_FAILED', '残留条目不对', 422, ['errors' => ['items' => ['每条要有 residual_id 和合法的补偿记录 entry']]]);
            }
            $items[] = ['residual_id' => (int) $i['residual_id'], 'entry' => $e];
        }
        if ($items === [] || count($items) > 200) {
            throw new InstallerException('VALIDATION_FAILED', '残留条目数量不对', 422, ['errors' => ['items' => ['1–200 条']]]);
        }

        return [
            'origin_company_id' => $this->requireInt($p, 'origin_company_id'),
            'operator_user_id' => $this->requireInt($p, 'operator_user_id'),
            'delegation_id' => (int) ($p['delegation_id'] ?? 0),
            'items' => $items,
        ];
    }

    public function handle(TaskContext $ctx): array
    {
        $p = $ctx->task->payload;
        $registered = $this->registeredEntries((int) $p['origin_company_id'], (int) ($p['delegation_id'] ?? 0));
        $known = array_values(array_filter($p['items'], fn ($item) => isset($registered[self::canon($item['entry'])])));
        $writer = $this->scopeUndo($this->writers->make((int) $p['origin_company_id'], (int) $p['operator_user_id']), array_column($known, 'entry'));
        $rb = new Rollbacker();
        $results = [];
        $n = count($p['items']);
        foreach ($p['items'] as $i => $item) {
            $ctx->progress((int) (100 * $i / max(1, $n)));
            if (! isset($registered[self::canon($item['entry'])])) {
                $msg = '补偿记录不属于企业 #'.(int) $p['origin_company_id'].' 的任何发布任务，未执行';
                $results[] = ['residual_id' => $item['residual_id'], 'ok' => false, 'message' => $msg];
                $ctx->log('残留 #'.$item['residual_id'].'：'.$msg, 'error', 'residual');

                continue;
            }
            try {
                $msg = $rb->undoEntry($item['entry'], $writer, true) ?? '无需处理';
                $results[] = ['residual_id' => $item['residual_id'], 'ok' => true, 'message' => $msg];
                $ctx->log('残留 #'.$item['residual_id'].' 已处理：'.$msg, 'info', 'residual');
            } catch (Throwable $e) {
                $results[] = ['residual_id' => $item['residual_id'], 'ok' => false, 'message' => mb_substr($e->getMessage(), 0, 500)];
                $ctx->log('残留 #'.$item['residual_id'].' 仍未处理：'.$e->getMessage(), 'error', 'residual');
            }
        }

        return ['SUCCEEDED', ['results' => $results, 'ok' => count(array_filter($results, static fn ($r) => $r['ok'])), 'failed' => count(array_filter($results, static fn ($r) => ! $r['ok']))]];
    }

    /**
     * 该企业（有委托号时限定同一委托）所有发布任务 journal 里的补偿记录，按规范化 JSON 建索引。
     *
     * @return array<string, true>
     */
    private function registeredEntries(int $company, int $delegationId): array
    {
        $q = Task::query()->where('kind', 'delegation_publish')->where('lock_company_id', $company);
        if ($delegationId > 0) {
            $q->where('delegation_id', $delegationId);
        }
        $out = [];
        foreach ($q->orderBy('id')->get(['id', 'journal_json']) as $t) {
            foreach ($t->journal() as $e) {
                if (is_array($e)) {
                    $out[self::canon($e)] = true;
                }
            }
        }

        return $out;
    }

    /** 键排序后的 JSON：partner 存取一遍（json 编解码）后仍能与 journal 原文对上 */
    private static function canon(array $e): string
    {
        $sort = static function (array $a) use (&$sort): array {
            if (! array_is_list($a)) {
                ksort($a);
            }
            foreach ($a as $k => $v) {
                if (is_array($v)) {
                    $a[$k] = $sort($v);
                }
            }

            return $a;
        };

        return (string) json_encode($sort($e), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** 被杀：每条反操作本身幂等（删 / 恢复 / 改回），标记失败让平台重新发起即可 */
    public function recover(TaskContext $ctx): array
    {
        $ctx->log('worker 中途退出，残留清理未完成（可重新发起，单条反操作可重复执行）', 'error');

        return ['FAILED', ['error' => 'WORKER_INTERRUPTED']];
    }
}

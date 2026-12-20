<?php

namespace App\Tasks;

use App\Models\Task;
use App\Support\InstallerException;
use Jdy2\TenantKit\Snapshot\Rollbacker;
use Jdy2\TenantKit\Snapshot\SnapshotVerifier;

/**
 * delegation_rollback（P5 §3.5 回滚，验收期内）：按发布任务落库的补偿记录逆序执行，再把生产导出与 pre_publish 快照逐对象比对。
 * 只回配置不回数据；补偿不完整或比对不一致 → COMPENSATE_INCOMPLETE（照实报告，进平台残留清理）。
 * W1：result.rollback.incomplete_entries 带回每条撤不掉的补偿记录，partner-service 据此建残留清理队列（sbx_residuals）。
 * payload: {publish_task_id, operator_user_id, strict?}
 * XB2（RB2 P1-3）：strict = 平台放弃的发布整次回滚（残留队列「重试」，可能在几周以后执行）——撤前逐条核对生产现状，
 * 企业改过的对象跳过、进残留由人工确认（Rollbacker 严格模式）。企业自己发起的回滚不带 strict。
 */
final class DelegationRollbackHandler extends BaseHandler implements WritesCompany
{
    public function writeCompanyId(array $payload): int
    {
        return (int) ($payload['origin_company_id'] ?? 0);
    }

    public function validate(array $p): array
    {
        $id = $this->requireInt($p, 'publish_task_id');
        $t = Task::query()->find($id);
        if (! $t || $t->kind !== 'delegation_publish') {
            throw new InstallerException('NOT_FOUND', '发布任务不存在', 404);
        }
        if ($t->status !== 'SUCCEEDED') {
            throw new InstallerException('STATE_CONFLICT', '只有发布成功的任务能回滚', 409, ['state' => $t->status, 'allowed' => ['SUCCEEDED']]);
        }

        // origin_company_id：企业锁 + 任务列表按企业筛（W1）
        return ['publish_task_id' => $id, 'operator_user_id' => $this->requireInt($p, 'operator_user_id'), 'origin_company_id' => (int) ($t->payload['origin_company_id'] ?? 0), 'delegation_id' => (int) $t->delegation_id,
            'strict' => filter_var($p['strict'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }

    public function handle(TaskContext $ctx): array
    {
        $pub = Task::query()->findOrFail((int) $ctx->task->payload['publish_task_id']);
        $origin = (int) $pub->payload['origin_company_id'];
        $journal = $pub->journal();
        $pre = $this->load($pub->result['pre_snapshot']);

        $ctx->progress(10, '逆序补偿 '.count($journal).' 步');
        $writer = $this->scopeUndo($this->writers->make($origin, (int) $ctx->task->payload['operator_user_id']), $journal);
        $strict = ! empty($ctx->task->payload['strict']);
        $rb = (new Rollbacker())->rollback($journal, $writer, fn (string $m) => $ctx->log($m, 'info', 'rollback'), $strict);
        foreach ($rb['incomplete'] as $m) {
            $ctx->log($m, 'error', 'incomplete');
        }

        $ctx->progress(80, '回滚后与发布前快照比对');
        [$apps, $newKeys] = $this->created($journal, (array) ($pub->result['apps'] ?? []));
        $now = $this->reader($origin)->read($apps);
        $mm = (new SnapshotVerifier())->mismatches($pre, $now, $newKeys, true);
        foreach (array_slice($mm, 0, 20) as $m) {
            $ctx->log('与快照不一致：'.$m['key'], 'warning', 'verify');
        }
        $ok = $rb['ok'] && $mm === [];
        $ctx->progress(100, $ok ? '回滚完成，生产与发布前快照一致' : '回滚未完全恢复，已列出残留项');

        return [$ok ? 'SUCCEEDED' : 'COMPENSATE_INCOMPLETE', ['rollback' => $rb, 'mismatches' => $mm]];
    }

    /** 本次新建对象的逻辑键（回滚后必须读不到） @return array{0: list<int>, 1: list<string>} */
    private function created(array $journal, array $apps): array
    {
        $keys = [];
        foreach ($journal as $e) {
            switch ($e['op']) {
                case 'app_created':
                    $apps[] = (int) $e['app'];
                    $keys[] = 'sys:'.$e['app'];
                    break;
                case 'column_created':
                    foreach (['col', 'form', 'flow', 'publish', 'page'] as $p) {
                        $keys[] = $p.':'.$e['col'];
                    }
                    break;
                case 'print_created':
                    $keys[] = 'print:'.$e['app'].'/'.$e['tpl'];
                    break;
            }
        }

        return [array_values(array_unique(array_map('intval', $apps))), $keys];
    }
}

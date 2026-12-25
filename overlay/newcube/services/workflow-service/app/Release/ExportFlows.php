<?php

namespace App\Release;

use App\Jdy2\CustomerStats\TenantProbe;
use Illuminate\Support\Collection;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;
use RuntimeException;

/** 审批记录：每个系统一个 xlsx，三个工作表（审批单、每一步、操作记录）。只写人看得懂的内容，不放流程设计。 */
class ExportFlows
{
    private const STATUS = ['running' => '审批中', 'approved' => '已通过', 'rejected' => '已驳回', 'returned' => '已退回', 'revoked' => '已撤回', 'cancelled' => '已取消', 'pending' => '待处理', 'done' => '已处理', 'skipped' => '已跳过', 'closed' => '已关闭', 'transferred' => '已转交'];

    private const ACTION = ['approve' => '同意', 'auto_approve' => '自动通过', 'reject' => '驳回', 'return' => '退回', 'transfer' => '转交', 'add_sign' => '加签', 'resubmit' => '重新提交', 'submit' => '提交', 'revoke' => '撤回', 'cancel' => '取消', 'skip' => '跳过',
        'node_activated' => '进入节点', 'condition_matched' => '条件判断', 'instance_approved' => '审批通过', 'instance_rejected' => '审批驳回', 'form_updated' => '修改了表单', 'remind' => '催办'];

    protected int $maxRows = 100000;

    /** @var array<string, string> */
    private array $users;

    public function __construct(private readonly TenantProbe $probe) {}

    public function run(Job $job): void
    {
        $this->probe->forget();
        if (! $this->probe->exists($job->company)) {
            throw new RuntimeException('export: no tenant db');
        }
        $this->users = $job->shared('people')['user'];
        $columns = array_column($job->shared('columns'), 'name', 'id');
        $job->each('flows', fn (): array => array_values(array_filter($job->shared('systems'), fn (array $s): bool => $this->probe->hasTable($job->company, $this->table($s['id'], 'instances')))),
            fn (array $s, Unit $out) => $this->system($job, $s, $columns, $out));
    }

    public function estimate(Job $job): int
    {
        return (int) $this->probe->bytes($job->company);
    }

    /** @param array{id: int, name: string, dir: string} $s @param array<int, string> $columns */
    private function system(Job $job, array $s, array $columns, Unit $out): void
    {
        $cid = $job->company;
        $tz = (string) config('app.timezone');
        $t = static fn (mixed $v): string => Job::time($v, $tz);
        $all = fn () => $this->probe->table($cid, $this->table($s['id'], 'instances'))->where('system_id', $s['id'])->where('created_at', '<=', $job->cutoffAt($tz));
        $versions = $this->probe->hasTable($cid, $this->table($s['id'], 'flows')) ? $this->probe->table($cid, $this->table($s['id'], 'flows'))->pluck('version', 'id')->all() : [];
        $before = $all()->count();
        $wb = null;
        $books = $n = $gone = $last = 0;
        do {
            $rows = $all()->where('id', '>', $last)->orderBy('id')->limit($job->batch)
                ->get(['id', 'column_id', 'form_instance_id', 'flow_version_id', 'status', 'initiator_id', 'started_at', 'ended_at', 'result_comment', 'created_at']);
            $ids = $rows->pluck('id')->all();
            $docs = $this->docs($cid, $s['id'], $rows->pluck('form_instance_id')->filter()->all());
            $tasks = $this->children($cid, $s['id'], 'tasks', $ids, ['id', 'instance_id', 'node_name', 'assignee_id', 'status', 'action', 'comment', 'signature_file_id', 'created_at', 'completed_at']);
            $actions = $this->children($cid, $s['id'], 'actions', $ids, ['id', 'instance_id', 'actor_id', 'action', 'created_at']);
            foreach ($rows as $r) {
                $last = (int) $r->id;
                $doc = $docs[(string) $r->form_instance_id] ?? null;
                if (($doc->status ?? null) === 'deleted') {
                    $gone++; // 单据已经删了，它的审批也不放

                    continue;
                }
                if ($wb === null || $wb->rows(0) >= $this->maxRows || $wb->rows(1) >= 900000 || $wb->rows(2) >= 900000) {
                    $wb?->close();
                    $books++;
                    $wb = $this->book($out, $s['dir'], $books);
                }
                $no = $doc !== null ? (string) $doc->id : ((string) $r->form_instance_id !== '' ? 'M'.$r->form_instance_id : '');
                $flow = ($columns[(int) $r->column_id] ?? '（表单已删除）').(isset($versions[$r->flow_version_id]) ? ' 第 '.$versions[$r->flow_version_id].' 版' : '');
                $wb->row(0, [$last, $no, $flow, $this->who($r->initiator_id), $t($r->started_at ?? $r->created_at), $t($r->ended_at), self::STATUS[$r->status] ?? $r->status, $r->result_comment]);
                foreach ($tasks[$last] ?? [] as $i => $k) {
                    $sign = null;
                    if ((int) $k->signature_file_id > 0) {
                        $sign = '附件/'.$s['dir'].'/审批签名/'.$last.'/签名-'.$k->id.'.png';
                        $out->attach($sign, 'id', (int) $k->signature_file_id, '审批签名', $s['dir'].' / 审批单 '.$last);
                    }
                    $wb->row(1, [$last, $no, $i + 1, $k->node_name, $this->who($k->assignee_id), self::STATUS[$k->status] ?? $k->status, $k->action === null ? null : (self::ACTION[$k->action] ?? $k->action), $k->comment, $t($k->created_at), $t($k->completed_at), $sign]);
                    $out->add('steps', 1);
                }
                foreach ($actions[$last] ?? [] as $a) {
                    $wb->row(2, [$last, $no, $t($a->created_at), $this->who($a->actor_id), self::ACTION[$a->action] ?? $a->action]);
                }
                $n++;
            }
            if ($ids !== []) {
                $job->pace();
            }
        } while (count($ids) === $job->batch);
        ($wb ?? $this->book($out, $s['dir'], 1))->close();
        if ($n + $gone > $before || $n + $gone < $all()->count()) {
            throw new RuntimeException('export: approval count mismatch');
        }
        $out->add('approvals', $n);
        $out->counted('审批', $s['dir'], $n);
    }

    private function book(Unit $out, string $dir, int $n): Workbook
    {
        $wb = new Workbook($out->file('流程记录/'.$dir.($n > 1 ? '-'.$n : '').'.xlsx'));
        $wb->sheet('审批单', ['审批单号', '单据编号', '流程', '发起人', '开始时间', '结束时间', '结果', '说明']);
        $wb->sheet('每一步', ['审批单号', '单据编号', '第几步', '节点', '处理人', '状态', '处理结果', '意见', '到达时间', '处理时间', '签名图片']);
        $wb->sheet('操作记录', ['审批单号', '单据编号', '时间', '操作人', '操作']);

        return $wb;
    }

    /** @param list<mixed> $mongoIds @return array<string, object{id: int, status: string}> */
    private function docs(int $cid, int $system, array $mongoIds): array
    {
        foreach ([$this->prefix().$system.'_form_instances_index', 'form_instances_index'] as $table) {
            if ($mongoIds !== [] && $this->probe->hasTable($cid, $table)) {
                return $this->probe->table($cid, $table)->whereIn('mongo_instance_id', array_map('strval', $mongoIds))->get(['id', 'status', 'mongo_instance_id'])->keyBy('mongo_instance_id')->all();
            }
        }

        return [];
    }

    /** @param list<int> $ids @param list<string> $cols @return array<int, list<object>> */
    private function children(int $cid, int $system, string $kind, array $ids, array $cols): array
    {
        $table = $this->table($system, $kind);
        if ($ids === [] || ! $this->probe->hasTable($cid, $table)) {
            return [];
        }
        // 老库可能没有后来加的列（例如签名）
        $have = array_values(array_filter($cols, fn (string $c): bool => $this->has[$table.'.'.$c] ??= $this->probe->hasColumn($cid, $table, $c)));

        return $this->probe->table($cid, $table)->whereIn('instance_id', $ids)->orderBy('id')->get($have)
            ->map(static fn (object $r): object => (object) ((array) $r + array_fill_keys($cols, null)))->groupBy('instance_id')->map(static fn (Collection $c): array => $c->all())->all();
    }

    /** @var array<string, bool> */
    private array $has = [];

    private function who(mixed $userId): string
    {
        $id = (int) $userId;

        return $id <= 0 ? '系统' : ($this->users['u'.$id] ?? '（已不在企业的人）');
    }

    private function table(int $system, string $kind): string
    {
        return $this->prefix().$system.'_approval_'.$kind;
    }

    private function prefix(): string
    {
        return (string) config('tenant.app_table_prefix', 'system_');
    }
}

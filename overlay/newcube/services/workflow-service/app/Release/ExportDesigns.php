<?php

namespace App\Release;

use App\Jdy2\CustomerStats\TenantProbe;
use App\Jdy2\FlowNodeKinds;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Secrets;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;
use RuntimeException;

/**
 * 流程设计：每个系统一个 xlsx。「流程」一行一版，「每一步」按走向编号，写清谁来办、条件和走向。
 * 只写认得的设置，写成文字；不认得的设置不放，也不给原始配置。
 */
class ExportDesigns
{
    private const STATUS = ['active' => '正在用', 'draft' => '草稿', 'history' => '以前用过'];

    private const STRATEGY = ['all' => '每个人都要同意', 'any' => '有一个人同意就行', 'order' => '按顺序一个一个来'];

    private const EMPTY_POLICY = ['skip' => '自动跳过', 'toMember' => '转给指定的人', 'pause' => '停下来等处理'];

    private const REVOKE = ['none' => '不能撤回', 'before_approve' => '还没人处理时能撤回', 'any' => '没结束都能撤回'];

    private const OP = ['eq' => '等于', 'ne' => '不等于', 'in' => '等于任意一个', 'notIn' => '不等于任何一个', 'contains' => '包含', 'notContains' => '不包含', 'containsAny' => '勾了其中任意一个', 'containsAll' => '全都勾了',
        'gt' => '大于', 'gte' => '大于或等于', 'lt' => '小于', 'lte' => '小于或等于', 'between' => '在范围内', 'empty' => '没有填', 'notEmpty' => '填了'];

    private const BUTTON = ['approve' => '同意', 'reject' => '拒绝', 'transfer' => '转交', 'addSign' => '加签', 'rollback' => '退回'];

    private const FIELD = ['editable' => '能改', 'hidden' => '看不到'];

    private const TIMEOUT = ['remind' => '超时提醒', 'autoPass' => '超时自动通过', 'escalate' => '超时转给'];

    public function __construct(private readonly TenantProbe $probe) {}

    public function run(Job $job): void
    {
        $this->probe->forget();
        if (! $this->probe->exists($job->company)) {
            throw new RuntimeException('export: no tenant db');
        }
        $names = array_column($job->shared('columns'), 'name', 'id');
        $users = $job->shared('people')['user'];
        $job->each('designs', fn (): array => array_values(array_filter($job->shared('systems'), fn (array $s): bool => $this->probe->hasTable($job->company, $this->table($s['id'])))),
            fn (array $s, Unit $out) => $this->system($job, $s, $names, $users, $out));
    }

    /** @param array{id: int, name: string, dir: string} $s @param array<int, string> $names @param array<string, string> $users */
    private function system(Job $job, array $s, array $names, array $users, Unit $out): void
    {
        $tz = (string) config('app.timezone');
        $all = fn () => $this->probe->table($job->company, $this->table($s['id']))->where('system_id', $s['id'])->where('created_at', '<=', $job->cutoffAt($tz));
        $before = $all()->count();
        $wb = new Workbook($out->file('流程设计/'.$s['dir'].'.xlsx'));
        $wb->sheet('流程', ['流程', '第几版', '状态', '有几步', '发起人能不能撤回', '谁建的', '什么时候建的', '谁启用的', '什么时候启用的']);
        $wb->sheet('每一步', ['流程', '第几版', '编号', '在哪条分支里', '名称', '类型', '谁来办', '多人时', '符合什么条件才走这条', '找不到人时', '抄送给谁', '能点的按钮', '要不要签名', '限时', '字段']);
        $wb->sheet('怎么看编号', ['说明']);
        $wb->row(2, ['编号就是走向：1 办完走 2，2 办完走 3，都办完流程就结束。']);
        $wb->row(2, ['「2.1」「2.2」是第 2 步的几条分支，从上往下看，先符合哪条就走哪条；都不符合，走写着「其他情况」的那条。']);
        $wb->row(2, ['「2.1.1」「2.1.2」是那条分支里的第几步，走完回到外面，接着走第 3 步。']);
        $n = $last = 0;
        do {
            $rows = $all()->where('id', '>', $last)->orderBy('id')->limit(50)->get();
            foreach ($rows as $r) {
                $last = (int) $r->id;
                $flow = json_decode((string) $r->flow_json, true);
                if (! is_array($flow)) {
                    throw new RuntimeException('export: flow not readable');
                }
                $flow = Secrets::strip($flow);
                $name = $names[(int) $r->column_id] ?? '（表单已删除）';
                $steps = [];
                $this->walk(self::list($flow['nodes'] ?? null), '', '', $steps);
                $wb->row(0, [$name, (int) $r->version, self::STATUS[$r->status] ?? $r->status, count(array_filter($steps, static fn (array $x): bool => ! in_array($x[3], ['条件分支', '分支'], true))),
                    self::REVOKE[self::str($flow['settings'] ?? null, 'revokeRule')] ?? self::REVOKE['none'], self::who($users, $r->created_by), Job::time($r->created_at, $tz), $r->published_by === null ? null : self::who($users, $r->published_by), Job::time($r->published_at, $tz)]);
                foreach ($steps as $x) {
                    $wb->row(1, [$name, (int) $r->version, ...$x]);
                }
                $n++;
            }
            if ($rows->isNotEmpty()) {
                $job->pace();
            }
        } while ($rows->count() === 50);
        $wb->close();
        if ($n > $before || $n < $all()->count()) {
            throw new RuntimeException('export: design count mismatch');
        }
        $out->add('designs', $n);
        $out->counted('流程设计', $s['dir'], $n);
    }

    /**
     * @param  list<array<mixed>>  $nodes
     * @param  list<list<string|null>>  $out  编号、在哪条分支里、名称、类型……
     */
    private function walk(array $nodes, string $no, string $in, array &$out, int $depth = 0): void
    {
        if ($depth > 30) {
            throw new RuntimeException('export: flow too deep');
        }
        foreach ($nodes as $i => $n) {
            $id = $no.($i + 1);
            $name = self::str($n, 'name');
            if (($n['type'] ?? null) !== 'condition') {
                $out[] = $this->step($n, $id, $in, $name);

                continue;
            }
            $out[] = [$id, $in, $name, '条件分支', ...array_fill(0, 9, null)];
            $branches = self::list($n['branches'] ?? null);
            // 和程序走的时候同一个先后：优先级小的先比；「其他情况」最后
            usort($branches, static fn (array $a, array $b): int => [! empty($a['isDefault']), (int) ($a['priority'] ?? 0)] <=> [! empty($b['isDefault']), (int) ($b['priority'] ?? 0)]);
            foreach ($branches as $k => $b) {
                $bid = $id.'.'.($k + 1);
                $bname = self::str($b, 'name') ?: '分支 '.($k + 1);
                $out[] = [$bid, $in, $bname, '分支', null, null, ! empty($b['isDefault']) ? '其他情况' : self::condition((array) ($b['condition'] ?? [])), ...array_fill(0, 6, null)];
                $this->walk(self::list($b['children'] ?? null), $bid.'.', ($in === '' ? '' : $in.' / ').$bname, $out, $depth + 1);
            }
        }
    }

    /** @param array<mixed> $n @return list<string|null> */
    private function step(array $n, string $id, string $in, string $name): array
    {
        $a = (array) ($n['approver'] ?? []);
        $adv = (array) ($n['advanced'] ?? []);
        $empty = self::str($adv, 'emptyPolicy') ?: 'skip';
        $kind = FlowNodeKinds::kindOf($n);
        $sign = (array) ($n['signature'] ?? []);
        $limit = (array) ($n['notify'] ?? []);
        $hours = $kind === FlowNodeKinds::APPROVE ? 0 : (int) ($limit['deadlineHours'] ?? 0);
        $timeout = self::str($limit, 'onTimeout') ?: 'remind';

        return [$id, $in, $name, FlowNodeKinds::label($kind), self::source($a), self::STRATEGY[self::str($a, 'strategy')] ?? null, null,
            (self::EMPTY_POLICY[$empty] ?? self::EMPTY_POLICY['pause']).($empty === 'toMember' ? '：'.self::people($adv['emptyPolicyMembers'] ?? null) : '').self::auto($adv),
            self::source((array) ($n['cc'] ?? []), true), self::buttons(self::list($n['buttons'] ?? null)), empty($sign['enabled']) ? null : (empty($sign['required']) ? '可以签' : '必须签'),
            $hours <= 0 ? null : $hours.' 小时，'.(self::TIMEOUT[$timeout] ?? self::TIMEOUT['remind']).($timeout === 'escalate' ? self::people($limit['escalateMembers'] ?? null) : ''), self::fields(self::list($n['fields'] ?? null))];
    }

    /** @param array<mixed> $s */
    private static function source(array $s, bool $cc = false): ?string
    {
        $child = empty($s['includeChildDepts']) ? '' : '（含下级部门）';
        $text = match (self::str($s, 'mode')) {
            'member' => self::people($s['members'] ?? null),
            'role' => '角色：'.self::people($s['roles'] ?? null),
            'memberField' => '表单里「'.self::str($s, 'memberFieldLabel').'」选的人',
            'initiator' => '发起人自己',
            'deptLeader' => '发起人的第 '.max(1, (int) ($s['deptLeaderLevel'] ?? 1)).' 级部门负责人',
            'subordinates' => (self::str($s, 'subordinateScope') === 'members' ? '发起人负责的部门里的人' : '发起人的下级部门负责人').$child,
            'deptMembers' => '部门：'.self::people($s['depts'] ?? null).$child.(self::str($s, 'deptPick') === 'leaders' ? '，只要负责人' : '，全部成员'),
            default => '',
        };

        return $text !== '' ? $text : ($cc ? null : '没有设置');
    }

    /** @param array<mixed> $g */
    private static function condition(array $g): string
    {
        $out = [];
        foreach (self::list($g['rules'] ?? null) as $r) {
            $op = self::str($r, 'operator') ?: 'eq';
            $v = self::people($r['valueRefs'] ?? null) ?: self::str($r, 'value');
            $out[] = '「'.self::str($r, 'fieldLabel').'」'.(empty($r['isSubfield']) ? '' : '（明细里有一行）').(self::OP[$op] ?? $op).match (true) {
                in_array($op, ['empty', 'notEmpty'], true) => '',
                $op === 'between' => ' '.$v.' 到 '.self::str($r, 'value2'),
                default => ' '.$v,
            }.(empty($r['includeSubDepts']) ? '' : '（含下级部门）').(empty($r['includeEmpty']) ? '' : '，没填也算');
        }

        return $out === [] ? '没有设置条件，走不到' : implode(self::str($g, 'logic') === 'any' ? "\n或者 " : "\n并且 ", $out);
    }

    /** @param array<mixed> $adv */
    private static function auto(array $adv): string
    {
        $a = array_filter((array) ($adv['autoApprove'] ?? []), 'is_string');

        return (in_array('initiator', $a, true) ? '；办的人就是发起人时自动通过' : '').(in_array('adjacent', $a, true) ? '；和上一步是同一个人时自动通过' : '');
    }

    /** @param list<array<mixed>> $list */
    private static function buttons(array $list): ?string
    {
        $out = [];
        foreach ($list as $b) {
            $key = self::str($b, 'key');
            if (empty($b['enabled']) || ! isset(self::BUTTON[$key])) {
                continue;
            }
            $label = self::str($b, 'label');
            $who = self::people($b['candidates'] ?? null);
            $out[] = self::BUTTON[$key].($label !== '' && $label !== self::BUTTON[$key] ? '（显示成「'.$label.'」）' : '').($who === '' ? '' : '，可以交给：'.$who).($key === 'rollback' && self::str($b, 'scope') === 'prev' ? '，只能退到上一步' : '');
        }

        return $out === [] ? null : implode("\n", $out);
    }

    /** 默认都是「能看不能改」，只写不一样的 @param list<array<mixed>> $list */
    private static function fields(array $list): ?string
    {
        $by = [];
        foreach ($list as $f) {
            $v = self::str($f, 'visibility');
            if (isset(self::FIELD[$v])) {
                $by[self::FIELD[$v]][] = self::str($f, 'label');
            }
        }

        return $by === [] ? null : implode("\n", array_map(static fn (string $k, array $v): string => $k.'：'.implode('、', $v), array_keys($by), $by));
    }

    private static function people(mixed $list): string
    {
        return implode('、', array_filter(array_map(static fn (array $x): string => self::str($x, 'name') ?: '（没有名字）', self::list($list))));
    }

    private static function str(mixed $a, string $k): string
    {
        $v = is_array($a) ? ($a[$k] ?? null) : null;

        return is_scalar($v) ? trim((string) $v) : '';
    }

    /** @return list<array<mixed>> */
    private static function list(mixed $v): array
    {
        return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    }

    /** @param array<string, string> $users */
    private static function who(array $users, mixed $id): string
    {
        return (int) $id <= 0 ? '系统' : ($users['u'.(int) $id] ?? '（已不在企业的人）');
    }

    private function table(int $system): string
    {
        return config('tenant.app_table_prefix', 'system_').$system.'_approval_flows';
    }
}

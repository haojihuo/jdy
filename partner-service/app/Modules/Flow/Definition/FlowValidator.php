<?php

namespace App\Modules\Flow\Definition;

use App\Modules\Eligibility\Services\RuleEvaluator;
use App\Modules\Flow\Support\AgreementText;
use App\Modules\Flow\Support\J;
use Illuminate\Support\Facades\DB;

/**
 * 发布校验 V1~V13（P2 §3.6）。返回 [{rule, level: error|warning, node_id, message}]，有 error 不能发布。
 */
final class FlowValidator
{
    public const MAX_NODES = 60;

    /** 有人办理的节点（V6：环上至少要有一个） */
    private const HUMAN_OR_WAIT = ['form', 'upload', 'review', 'self_check', 'payment', 'exam', 'esign', 'wait'];

    /** 有副作用的自动动作（P2 §4.4-5：只能放在审核通过之后，环内警告） */
    private const SIDE_EFFECT_ACTIONS = ['grant_gift', 'directory_on', 'activate_role', 'set_plan', 'tag'];

    /** @var list<array{rule:string, level:string, node_id:?string, message:string}> */
    private array $issues = [];

    private Graph $g;

    public function __construct(private readonly string $purpose, private readonly string $flowCode = '') {}

    /** @return list<array{rule:string, level:string, node_id:?string, message:string}> */
    public function validate(array $graph): array
    {
        $this->issues = [];
        $this->g = Graph::parse($graph);
        foreach ($this->g->parseErrors as $e) {
            $this->err('V3', null, $e);
        }
        foreach ($this->g->nodes as $id => $n) {
            if (! isset(NodeTypes::TYPES[$n['type']])) {
                $this->err('V3', $id, "未知节点类型：{$n['type']}");
            } elseif (NodeTypes::TYPES[$n['type']]['reserved'] ?? false) {
                $this->err('V11', $id, "「{$n['name']}」是预留节点（{$n['type']}），一期不能发布");
            }
        }
        $this->v1();
        if ($this->g->start === null) {
            return $this->issues;
        }
        $this->v2();
        $this->v3();
        $this->v4();
        $this->v5();
        $this->v6();
        $this->v7();
        $this->v8();
        $this->v9();
        $this->v10();
        $this->v11();
        $this->v12();
        $this->v13();
        $this->nodeConfigs();

        return $this->issues;
    }

    public static function hasErrors(array $issues): bool
    {
        foreach ($issues as $i) {
            if ($i['level'] === 'error') {
                return true;
            }
        }

        return false;
    }

    public function graph(): Graph
    {
        return $this->g;
    }

    private function err(string $rule, ?string $node, string $msg): void
    {
        $this->issues[] = ['rule' => $rule, 'level' => 'error', 'node_id' => $node, 'message' => $msg];
    }

    private function warn(string $rule, ?string $node, string $msg): void
    {
        $this->issues[] = ['rule' => $rule, 'level' => 'warning', 'node_id' => $node, 'message' => $msg];
    }

    private function ofType(string $type): array
    {
        return array_keys(array_filter($this->g->nodes, static fn ($n) => $n['type'] === $type));
    }

    /** V1 恰好 1 个 start；至少 1 个 end_pass（fragment 至少 1 个结束） */
    private function v1(): void
    {
        $starts = $this->ofType('start');
        if (count($starts) !== 1) {
            $this->err('V1', null, '必须恰好有 1 个开始节点，现在有 '.count($starts).' 个');
        }
        if ($this->purpose === 'fragment') {
            if ($this->ofType('end_pass') === [] && $this->ofType('end_reject') === []) {
                $this->err('V1', null, '片段流程至少要有 1 个结束节点');
            }
        } elseif ($this->ofType('end_pass') === []) {
            $this->err('V1', null, '至少要有 1 个「结束（通过）」节点');
        }
    }

    /** V2 全部从 start 可达；每个节点都能到达某个结束节点 */
    private function v2(): void
    {
        $reach = $this->g->reach($this->g->start);
        foreach ($this->g->nodes as $id => $n) {
            if (! isset($reach[$id])) {
                $this->err('V2', $id, "「{$n['name']}」从开始走不到");
            }
        }
        // 反向可达：能到结束节点的集合（审核驳回 / 缴费超时等缺省出口也通向内置结束）
        $canEnd = [];
        foreach ($this->g->nodes as $id => $n) {
            if (NodeTypes::isEnd($n['type']) || $this->hasImplicitEnd($id)) {
                $canEnd[$id] = true;
            }
        }
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($this->g->nodes as $id => $_) {
                if (isset($canEnd[$id])) {
                    continue;
                }
                foreach ($this->g->succ($id) as $to) {
                    if (isset($canEnd[$to])) {
                        $canEnd[$id] = true;
                        $changed = true;
                        break;
                    }
                }
            }
        }
        foreach ($this->g->nodes as $id => $n) {
            if (isset($reach[$id]) && ! isset($canEnd[$id])) {
                $this->err('V2', $id, "「{$n['name']}」走不到任何结束节点（死胡同）");
            }
        }
    }

    /** 缺省出口会走内置结束（驳回 / 关闭）的节点 */
    private function hasImplicitEnd(string $id): bool
    {
        $t = $this->g->nodes[$id]['type'];
        $outs = $this->g->outs[$id];

        return ($t === 'review' && ! isset($outs['reject']))
            || ($t === 'payment' && ! isset($outs['timeout']))
            || ($t === 'exam' && ! isset($outs['fail']));
    }

    /** V3 结束节点无出边；必填出口都已连线 */
    private function v3(): void
    {
        foreach ($this->g->nodes as $id => $n) {
            $type = $n['type'];
            $outs = $this->g->outs[$id];
            if (NodeTypes::isEnd($type)) {
                if ($outs !== []) {
                    $this->err('V3', $id, "结束节点「{$n['name']}」不能有出线");
                }

                continue;
            }
            if ($type === 'goto') {
                if (empty($n['config']['target']) || ! isset($this->g->nodes[(string) $n['config']['target']])) {
                    $this->err('V3', $id, "「{$n['name']}」没有选择跳转目标");
                }

                continue;
            }
            if ($type === 'condition') {
                foreach ((array) ($n['config']['branches'] ?? []) as $b) {
                    if (! isset($outs[(string) ($b['id'] ?? '')])) {
                        $this->err('V3', $id, "条件「{$n['name']}」的分支「".($b['name'] ?? $b['id'] ?? '?').'」没有连线');
                    }
                }

                continue;
            }
            $allowed = NodeTypes::TYPES[$type]['ports'] ?? [];
            foreach (NodeTypes::TYPES[$type]['required'] ?? [] as $p) {
                if (! isset($outs[$p])) {
                    $this->err('V3', $id, "「{$n['name']}」的出口「{$p}」没有连线");
                }
            }
            foreach (array_keys($outs) as $p) {
                if (! in_array($p, $allowed, true)) {
                    $this->err('V3', $id, "「{$n['name']}」没有出口「{$p}」");
                }
            }
            if ($type === 'review' && isset($outs['timeout']) && ($n['config']['timeout_action'] ?? '') !== 'timeout_port') {
                $this->warn('V3', $id, "「{$n['name']}」连了超时出口，但超时动作不是「走超时出口」");
            }
        }
    }

    /** V4 条件节点必须有默认分支；引用的变量须在所有到达路径上已产生 */
    private function v4(): void
    {
        foreach ($this->ofType('condition') as $id) {
            $n = $this->g->nodes[$id];
            if (! isset($this->g->outs[$id]['default'])) {
                $this->err('V4', $id, "条件「{$n['name']}」必须有默认分支");
            }
            foreach ((array) ($n['config']['branches'] ?? []) as $b) {
                if (($b['id'] ?? '') === 'default') {
                    $this->err('V4', $id, "条件「{$n['name']}」的分支 id 不能叫 default");
                }
                $tree = (array) ($b['when'] ?? []);
                foreach (RuleEvaluator::validateTree($tree, true) as $e) {
                    $this->err('V4', $id, "条件「{$n['name']}」分支「".($b['name'] ?? $b['id'] ?? '?')."」：{$e}");
                }
                foreach ($this->varsOf($tree) as $var) {
                    $parts = explode('.', $var);
                    $src = $parts[1] ?? '';
                    if (in_array($parts[0], ['form', 'review', 'pay', 'exam', 'check', 'file', 'wait', 'action'], true)) {
                        if (! isset($this->g->nodes[$src])) {
                            $this->err('V4', $id, "条件「{$n['name']}」引用了不存在的节点：{$var}");
                        } elseif (! $this->dominates($src, $id)) {
                            $this->warn('V4', $id, "条件「{$n['name']}」引用的 {$var} 不是每条路径都会产生，没有时按空值处理");
                        }
                    }
                }
            }
        }
    }

    /** $a 是否在所有 start→$b 的路径上 */
    private function dominates(string $a, string $b): bool
    {
        if ($a === $b || $a === $this->g->start) {
            return true;
        }

        return ! $this->reachAvoiding($b, $a);
    }

    private function reachAvoiding(string $target, string $avoid): bool
    {
        $seen = [$this->g->start => true];
        $q = [$this->g->start];
        while ($q !== []) {
            $n = array_shift($q);
            if ($n === $target) {
                return true;
            }
            foreach ($this->g->forward($n) as $m) {
                if ($m !== $avoid && ! isset($seen[$m])) {
                    $seen[$m] = true;
                    $q[] = $m;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private function varsOf(array $tree): array
    {
        $out = [];
        $walk = static function (array $g) use (&$walk, &$out): void {
            foreach ((array) ($g['items'] ?? []) as $it) {
                if (is_array($it) && isset($it['items'])) {
                    $walk($it);
                } elseif (is_array($it) && isset($it['var'])) {
                    $out[] = (string) $it['var'];
                }
            }
        };
        $walk($tree);

        return $out;
    }

    /** V5 goto / 显式回边 / 审核固定退回目标必须是前序节点 */
    private function v5(): void
    {
        $anc = $this->g->ancestors();
        foreach ($this->g->edges as $e) {
            $explicit = $e['back'] || $this->g->nodes[$e['source']]['type'] === 'goto';
            if ($explicit && ! in_array($e['target'], $anc[$e['source']] ?? [], true) && $e['target'] !== $e['source']) {
                $this->err('V5', $e['source'], "「{$this->g->nodes[$e['source']]['name']}」的退回 / 跳转目标「{$this->g->nodes[$e['target']]['name']}」不是前序节点");
            }
        }
        foreach ($this->ofType('review') as $id) {
            foreach ((array) ($this->g->nodes[$id]['config']['return_targets'] ?? []) as $t) {
                if (! in_array((string) $t, $anc[$id] ?? [], true)) {
                    $this->err('V5', $id, "审核「{$this->g->nodes[$id]['name']}」的退回目标 {$t} 不是前序节点");
                }
            }
        }
    }

    /** V6 每个环上至少有一个需要人办理的节点或等待节点 */
    private function v6(): void
    {
        $auto = [];
        foreach ($this->g->nodes as $id => $n) {
            if (! in_array($n['type'], self::HUMAN_OR_WAIT, true)) {
                $auto[$id] = true;
            }
        }
        foreach ($this->g->backEdges as $key => $_) {
            [$src, $port] = explode('|', $key, 2);
            $dst = $this->g->outs[$src][$port];
            if (! isset($auto[$src]) || ! isset($auto[$dst])) {
                continue;
            }
            // 只经过自动节点，能否从 dst 前向走到 src
            $seen = [$dst => true];
            $q = [$dst];
            $found = $dst === $src;
            while ($q !== [] && ! $found) {
                $n = array_shift($q);
                foreach ($this->g->forward($n) as $m) {
                    if (! isset($auto[$m]) || isset($seen[$m])) {
                        continue;
                    }
                    if ($m === $src) {
                        $found = true;
                        break;
                    }
                    $seen[$m] = true;
                    $q[] = $m;
                }
            }
            if ($found) {
                $this->err('V6', $src, "「{$this->g->nodes[$src]['name']}」→「{$this->g->nodes[$dst]['name']}」构成纯自动环（环上没有人办理或等待的节点）");
            }
        }
    }

    /** 回边形成的环上的节点 @return array<string, true> */
    private function cycleNodes(): array
    {
        $in = [];
        foreach ($this->g->backEdges as $key => $_) {
            [$src, $port] = explode('|', $key, 2);
            $dst = $this->g->outs[$src][$port];
            $fromDst = $this->g->reach($dst, [], true);
            foreach ($this->g->nodes as $id => $_n) {
                // 在 dst 之后、且能前向走到 src 的节点都在环上
                if (isset($fromDst[$id]) && isset($this->g->reach($id, [], true)[$src])) {
                    $in[$id] = true;
                }
            }
        }

        return $in;
    }

    /** V7 缴费节点在环里 → 警告（已付保留，不重复收）；有副作用的动作在环里 → 警告 */
    private function v7(): void
    {
        $cyc = $this->cycleNodes();
        foreach ($cyc as $id => $_) {
            $n = $this->g->nodes[$id];
            if ($n['type'] === 'payment') {
                $this->warn('V7', $id, "缴费「{$n['name']}」在退回环里：退回后可能重复进入，已付金额将保留，不会重复收");
            }
            if ($n['type'] === 'action') {
                foreach ((array) ($n['config']['actions'] ?? []) as $a) {
                    if (in_array($a['type'] ?? '', self::SIDE_EFFECT_ACTIONS, true)) {
                        $this->warn('V7', $id, "自动动作「{$n['name']}」有副作用（".($a['type'] ?? '').'），放在退回环里会重复执行');
                    }
                }
            }
        }
    }

    /** V8 缴费：金额 > 0；保证金 / 预存款必须选入账钱包类型且存在 */
    private function v8(): void
    {
        $wallets = array_values(array_unique(array_merge(['PREPAID', 'DEPOSIT'], array_filter([
            (string) config('partner.lifecycle.deposit_wallet', 'DEPOSIT'), (string) config('partner.lifecycle.prepaid_wallet', 'PREPAID'),
        ]), (array) config('partner.flow.wallet_types', []))));
        foreach ($this->ofType('payment') as $id) {
            $n = $this->g->nodes[$id];
            $items = (array) ($n['config']['items'] ?? []);
            // 入驻 / 加身份 / 续费 / 升级默认用 A 的身份订单（A 按套餐定价），不必配费用项；配了 fee_source=custom 才按本节点费用项自建订单
            $coreOrder = in_array($this->purpose, ['onboard', 'add_role', 'renew', 'upgrade'], true) && ($n['config']['fee_source'] ?? 'auto') !== 'custom';
            if ($items === [] && ! $coreOrder) {
                $this->err('V8', $id, "缴费「{$n['name']}」没有费用项");
            }
            foreach ($items as $it) {
                $kind = (string) ($it['fee_kind'] ?? '');
                if (! isset(NodeTypes::FEE_KINDS[$kind])) {
                    $this->err('V8', $id, "缴费「{$n['name']}」的费用类型不对：{$kind}");
                }
                $src = (string) ($it['amount']['source'] ?? 'fixed');
                if ($src === 'fixed' && (int) ($it['amount']['cents'] ?? 0) <= 0) {
                    $this->err('V8', $id, "缴费「{$n['name']}」的「".(NodeTypes::FEE_KINDS[$kind] ?? $kind).'」金额必须大于 0');
                }
                if ($src === 'var' && empty($it['amount']['var'])) {
                    $this->err('V8', $id, "缴费「{$n['name']}」按变量取金额但没选变量");
                }
                if (! in_array($src, ['fixed', 'plan', 'var'], true)) {
                    $this->err('V8', $id, "缴费「{$n['name']}」的金额来源不对：{$src}");
                }
                if (in_array($kind, ['deposit', 'prepay'], true)) {
                    $w = (string) ($it['wallet_type'] ?? '');
                    if ($w === '' || ! in_array($w, $wallets, true)) {
                        $this->err('V8', $id, "缴费「{$n['name']}」的".NodeTypes::FEE_KINDS[$kind].'必须选择存在的入账钱包类型');
                    }
                }
            }
            if (! in_array($n['config']['refund_policy'] ?? 'to_cash', ['to_cash', 'manual', 'none'], true)) {
                $this->err('V8', $id, "缴费「{$n['name']}」的退款策略不对");
            }
        }
    }

    /** V9 审核岗位存在且至少 1 名成员；会签人数 ≥ 1 */
    private function v9(): void
    {
        foreach ($this->ofType('review') as $id) {
            $n = $this->g->nodes[$id];
            $c = $n['config'];
            $users = array_filter((array) ($c['user_ids'] ?? []));
            $members = 0;
            if (! empty($c['post_code'])) {
                $post = DB::table('pf_review_posts')->where('code', (string) $c['post_code'])->where('status', 'ACTIVE')->first();
                if ($post === null) {
                    $this->err('V9', $id, "审核「{$n['name']}」的岗位 {$c['post_code']} 不存在");
                } else {
                    $members = DB::table('pf_review_post_members')->where('post_id', $post->id)->count();
                    if ($members < 1) {
                        $this->err('V9', $id, "审核「{$n['name']}」的岗位「{$post->name}」还没有成员");
                    }
                }
            } elseif ($users === []) {
                $this->err('V9', $id, "审核「{$n['name']}」没有设置岗位或审核人");
            }
            $mode = (string) ($c['mode'] ?? 'any');
            if (! in_array($mode, ['any', 'all', 'order'], true)) {
                $this->err('V9', $id, "审核「{$n['name']}」的方式不对");
            }
            if ($mode !== 'any' && ! empty($c['post_code'])) {
                $cnt = (int) ($c['sign_count'] ?? 1);
                if ($cnt < 1) {
                    $this->err('V9', $id, "审核「{$n['name']}」的会签人数至少 1");
                } elseif ($members > 0 && $cnt > $members) {
                    $this->err('V9', $id, "审核「{$n['name']}」的会签人数 {$cnt} 超过岗位成员数 {$members}");
                }
            }
            if (in_array($c['timeout_action'] ?? '', ['auto_pass'], true) && in_array($this->purpose, ['onboard', 'add_role', 'upgrade'], true)) {
                $this->warn('V9', $id, "审核「{$n['name']}」超时自动通过：入驻类流程不建议开启");
            }
        }
    }

    /** V10 用途限制（P2 §3.5 最后一列） */
    private function v10(): void
    {
        foreach ($this->g->nodes as $id => $n) {
            $t = $n['type'];
            if ($this->purpose === 'profile_change' && ! in_array($t, ['start', 'form', 'upload', 'review', 'notify', 'end_pass', 'end_reject'], true)) {
                $this->err('V10', $id, "资料变更流程只允许 表单 / 上传 / 审核 / 通知 / 结束 节点，「{$n['name']}」不允许");
            }
            if ($this->purpose === 'downgrade' && $t === 'payment') {
                foreach ((array) ($n['config']['items'] ?? []) as $it) {
                    if (($it['fee_kind'] ?? '') !== 'deposit') {
                        $this->err('V10', $id, '降级流程只允许收保证金，不允许其他收费');
                    }
                }
            }
            if ($this->purpose === 'exit' && $t === 'action') {
                foreach ((array) ($n['config']['actions'] ?? []) as $a) {
                    if (in_array($a['type'] ?? '', ['activate_role', 'set_plan', 'grant_gift'], true)) {
                        $this->err('V10', $id, '退出流程不允许「开通角色 / 设档位 / 发赠送权益」类动作');
                    }
                }
            }
        }
        if (! isset(NodeTypes::PURPOSES[$this->purpose])) {
            $this->err('V10', null, "未知用途：{$this->purpose}");
        }
    }

    /** V11 子流程：引用片段已发布、深度 ≤ 2、无循环引用（一期节点预留，已在开头报错） */
    private function v11(): void
    {
        foreach ($this->ofType('subflow') as $id) {
            $code = (string) ($this->g->nodes[$id]['config']['flow_code'] ?? '');
            if ($code === '' || $code === $this->flowCode) {
                $this->err('V11', $id, '子流程不能为空，也不能引用自己');

                continue;
            }
            $flow = DB::table('pf_flows')->where('flow_code', $code)->first();
            $ver = DB::table('pf_flow_versions')->where('flow_code', $code)->where('status', 'published')->orderByDesc('version')->first();
            if ($flow === null || $flow->purpose !== 'fragment' || $ver === null) {
                $this->err('V11', $id, "子流程 {$code} 必须是已发布的片段流程");

                continue;
            }
            foreach ((array) (J::dec($ver->graph_json)['nodes'] ?? []) as $sub) {
                if (($sub['type'] ?? '') === 'subflow') {
                    $this->err('V11', $id, "子流程 {$code} 里又引用了子流程（深度超过 2）");
                }
            }
        }
    }

    /** V12 到达 end_pass 前至少经过一次审核（renew / downgrade / fragment 除外） */
    private function v12(): void
    {
        if (in_array($this->purpose, ['renew', 'downgrade', 'fragment'], true)) {
            return;
        }
        $skip = [];
        foreach ($this->ofType('review') as $id) {
            $skip[$id] = true;
        }
        $r = $this->g->reach($this->g->start, $skip);
        foreach ($this->ofType('end_pass') as $id) {
            if (isset($r[$id])) {
                $this->warn('V12', $id, "存在不经过平台审核就到达「{$this->g->nodes[$id]['name']}」的路径（全自动通过）");
            }
        }
    }

    /** V13 节点名唯一；节点数 ≤ 60 */
    private function v13(): void
    {
        $names = [];
        foreach ($this->g->nodes as $id => $n) {
            if (isset($names[$n['name']])) {
                $this->err('V13', $id, "节点名重复：{$n['name']}");
            }
            $names[$n['name']] = true;
        }
        if (count($this->g->nodes) > self::MAX_NODES) {
            $this->err('V13', null, '节点数 '.count($this->g->nodes).' 超过上限 '.self::MAX_NODES);
        }
    }

    /** 各节点自身配置（表单字段、上传槽位、考试试卷、等待参数） */
    private function nodeConfigs(): void
    {
        foreach ($this->g->nodes as $id => $n) {
            $c = $n['config'];
            switch ($n['type']) {
                case 'form':
                    if (! empty($c['form_code'])) {
                        $q = DB::table('pf_forms')->where('code', (string) $c['form_code'])->where('status', 'published');
                        if (! empty($c['form_version'])) {
                            $q->where('version', (int) $c['form_version']);
                        }
                        if (! $q->exists()) {
                            $this->err('V3', $id, "表单「{$n['name']}」引用的表单 {$c['form_code']} 没有已发布版本");
                        }
                    } elseif (empty($c['fields'])) {
                        $this->err('V3', $id, "表单「{$n['name']}」没有字段");
                    } else {
                        foreach (FormSchema::validateSchema((array) $c['fields']) as $e) {
                            $this->err('V3', $id, "表单「{$n['name']}」：{$e}");
                        }
                    }
                    break;
                case 'review':
                    foreach (FormSchema::validateSchema((array) ($c['fields'] ?? [])) as $e) {
                        $this->err('V3', $id, "审核「{$n['name']}」的审核字段：{$e}");
                    }
                    break;
                case 'upload':
                    if (empty($c['slots'])) {
                        $this->err('V3', $id, "上传「{$n['name']}」没有文件槽位");
                    }
                    break;
                case 'self_check':
                    if (empty($c['items']) && empty($c['agreement'])) {
                        $this->err('V3', $id, "自查「{$n['name']}」没有检查项也没有协议");
                    }
                    if (! empty($c['agreement']) && ! AgreementText::ready($c['agreement'])) {
                        $this->warn('V3', $id, "「{$n['name']}」的协议《".($c['agreement']['title'] ?? '').'》没有正文也没有链接：申请人会卡在这一步，不能勾选同意');
                    }
                    break;
                case 'exam':
                    $mode = (string) ($c['mode'] ?? 'exam');
                    if ($mode === 'exam' && ! DB::table('pf_exam_papers')->where('code', (string) ($c['paper_code'] ?? ''))->exists()) {
                        $this->err('V3', $id, "考试「{$n['name']}」的试卷不存在");
                    }
                    if ($mode === 'training' && ! DB::table('pf_trainings')->where('code', (string) ($c['training_code'] ?? ''))->exists()) {
                        $this->err('V3', $id, "培训「{$n['name']}」的培训资料不存在");
                    }
                    break;
                case 'wait':
                    $mode = (string) ($c['mode'] ?? 'delay');
                    if ($mode === 'event') {
                        $this->err('V11', $id, "等待「{$n['name']}」的外部事件模式一期预留，暂不能发布");
                    } elseif ($mode === 'delay' && (float) ($c['hours'] ?? 0) <= 0) {
                        $this->err('V3', $id, "等待「{$n['name']}」的时长必须大于 0");
                    } elseif ($mode === 'until' && empty($c['until']) && empty($c['until_var'])) {
                        $this->err('V3', $id, "等待「{$n['name']}」没有设置到期日期");
                    } elseif (! in_array($mode, ['delay', 'until', 'manual', 'event'], true)) {
                        $this->err('V3', $id, "等待「{$n['name']}」的模式不对");
                    }
                    break;
                case 'action':
                    foreach ((array) ($c['actions'] ?? []) as $a) {
                        if (! isset(NodeTypes::ACTIONS[$a['type'] ?? ''])) {
                            $this->err('V3', $id, "自动动作「{$n['name']}」的动作类型不对：".($a['type'] ?? ''));
                        } elseif (in_array($a['type'], ['coupon', 'webhook'], true)) {
                            $this->err('V11', $id, "自动动作「{$n['name']}」的 {$a['type']} 一期预留");
                        }
                    }
                    break;
            }
        }
    }
}

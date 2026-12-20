<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 建系统时按业务推断「一张单做完自动生成下一张」（产物阶段，ArtifactsService::interpret 调；不调模型、不花点数）。
 *
 * 认法：
 *  1. 业务上前后相接的单据对（巡检 / 检查发现问题 → 整改，整改 → 复查 / 验收，采购申请 → 采购订单 / 入库，
 *     报修 → 派工，事故调查 → 纠正措施，资质审查 → 协议，计划 → 记录……），按单据名认；
 *  2. 或者：后一张单据里有一项「从前一张里选」（整改单的「关联巡检单」），而且后一张的名字是接着做的那类（整改 / 复查 / 验收 / 派工…）；
 *  两种都要求至少有两项能带过去，否则带不出东西的规则没有意义。
 *
 * 触发：来源要审批的，审批通过后自动生成；不走审批的，做成列表上勾选后点「生成」（平台只在流程结束时自动触发）。
 * 条件：「发现问题 → 整改」类，来源上有「不合格 / 有隐患 / 异常」这类结果选项时只对它生成；
 *       「整改完 → 复查」类且只能手工时，只对「已完成」的生成。
 * 一个系统最多推断 DocRules::MAX_INFERRED 条；会绕成圈的不要。客户在对话里加的、删的都不会被这里改回去（只在第一次铺）。
 */
final class DocRuleInference
{
    /**
     * [来源名, 目标名, 类别, 为什么]。类别：problem 发现问题才生成；done 做完才生成；plain 直接生成。
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private const PAIRS = [
        ['/(巡检|巡查|检查|排查|点检|自查|抽查|督查|稽查|验收)(?!.*(计划|整改))/u', '/(整改|隐患登记|隐患台账|问题(登记|台账|清单)|纠正)/u', 'problem', '检查发现问题后要整改'],
        ['/(检测|监测)(报告|记录)/u', '/(隐患登记|隐患台账|整改)/u', 'problem', '检测超标要转成隐患整改'],
        ['/整改(?!.*(验收|复查|复核))/u', '/(复查|复核|验收|复检|核查)/u', 'done', '整改完成后要有人复查验收'],
        ['/(隐患登记|隐患台账|隐患上报|问题登记)/u', '/整改(通知|单|任务)/u', 'plain', '登记的隐患要下发整改'],
        ['/(采购申请|请购|采购计划)/u', '/(采购订单|采购单|采购合同)/u', 'plain', '采购申请批准后下采购订单'],
        ['/(采购订单|采购单|采购合同)/u', '/(入库|收货|到货|验收)/u', 'plain', '采购的东西到了要入库'],
        ['/(采购申请|请购)/u', '/入库/u', 'plain', '采购申请批准后按申请入库'],
        ['/(领用申请|领料申请|出库申请)/u', '/(出库|领料|发放)(单|记录|登记)/u', 'plain', '领用申请批准后出库'],
        ['/(销售订单|订单)/u', '/(发货|出库|送货)/u', 'plain', '订单确认后安排发货'],
        ['/(报修|故障(报告|上报|登记)|维修申请)/u', '/(派工|派单|维修(工单|单|记录)|工单)/u', 'plain', '报修后派人去修'],
        ['/(维修工单|派工|维修单)/u', '/(回访|满意度|验收)/u', 'plain', '修完回访确认'],
        ['/(投诉|客诉)/u', '/(处理|回访|整改)/u', 'plain', '投诉要跟进处理'],
        ['/事故(调查|分析)/u', '/(纠正|预防|整改)(措施|项|单)?/u', 'plain', '事故调查结论要拆成整改措施'],
        ['/演练(记录|实施)?$/u', '/演练(评估|总结|改进)/u', 'plain', '演练完要评估改进'],
        ['/(资质审查|准入审查|准入申请|供应商(审核|评审))/u', '/(协议|合同|准入登记)/u', 'plain', '审查通过后签协议'],
        ['/(入职申请|录用审批)/u', '/(员工档案|入职登记|人员台账)/u', 'plain', '入职批准后建档'],
        ['/(请假|出差)申请/u', '/(销假|报销)/u', 'plain', '申请批准后接着办'],
        ['/(合同评审|合同审批)/u', '/(合同台账|收款计划|付款计划)/u', 'plain', '合同批准后登记执行'],
    ];

    /** 「后一张」的名字：接着前一张做的那类单据 */
    private const FOLLOW_UP = '/(整改|复查|复核|验收|派工|派单|处理|回访|评估|入库|出库|发货|纠正|协议|反馈)/u';

    /** 基础资料（被查的那一方） */
    private const MASTER = '/(台账|档案|清单|名录|目录|库|标准|制度|规程|预案|信息)$/u';

    /** 发现问题的选项 */
    private const BAD = '/^(不合格|不通过|未通过|有问题|存在问题|有隐患|存在隐患|发现隐患|异常|超标|不符合|需整改)$/u';

    /** 「是否发现问题」「有无隐患」这类项：选「是 / 有」就是发现了问题 */
    private const FOUND_FIELD = '/(是否|有无)(发现|存在|有)?(问题|隐患|异常|超标)/u';

    /** 判断结果的项 */
    private const RESULT_FIELD = '/(结果|结论|是否(合格|通过|发现|存在|有)|判定|评定|有无|隐患|问题)/u';

    /** 做完了的选项 */
    private const DONE = '/^(已完成|完成|已整改|整改完成|已落实|已办结|已处理|已关闭|已闭环)$/u';

    /**
     * 推断出的规则（已 normalize）。missing 不为空的是「建议」：目标里有生成时填不了的必填项，
     * 不写进蓝图，只在说明里列出来等客户补一句（DocRuleStage）；能配全的排在前面。
     *
     * @return list<array<string, mixed>>
     */
    public static function infer(Blueprint $bp): array
    {
        $forms = [];
        foreach ($bp->formColumns() as $c) {
            $key = (string) ($c['key'] ?? '');
            if ($key !== '' && $bp->fields($key) !== []) {
                $forms[$key] = (string) ($c['name'] ?? $key);
            }
        }

        $candidates = [];
        foreach ($forms as $src => $srcName) {
            foreach ($forms as $dst => $dstName) {
                if ($src === $dst) {
                    continue;
                }
                $hit = self::pairOf($srcName, $dstName);
                $refers = self::refersTo($bp, $dst, $src);
                // 只有「从前一张里选」、没有业务对子时：前一张是台账、档案这类基础资料的不算（那是查资料，不是接着办）
                if ($hit === null && (! $refers || preg_match(self::FOLLOW_UP, $dstName) !== 1 || preg_match(self::MASTER, $srcName) === 1)) {
                    continue;
                }
                [$kind, $reason, $rank] = $hit ?? ['plain', $dstName.'接着'.$srcName.'做', 50];
                $rule = self::build($bp, $src, $dst, $kind, $reason, $hit !== null);
                if ($rule === null) {
                    continue;
                }
                // 有「从前一张里选」的更确定；同一张目标优先挑名字最贴的那张来源
                $candidates[] = ['rule' => $rule, 'score' => (100 - $rank) + ($refers ? 30 : 0) + count($rule['mappings']) + (self::gaps($bp, $rule) === 0 ? 200 : -10 * self::gaps($bp, $rule))];
            }
        }

        usort($candidates, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        $picked = [];
        $perSource = [];
        $out = $bp;
        foreach ($candidates as $c) {
            $rule = $c['rule'];
            if (count($picked) >= DocRules::MAX_INFERRED || ($perSource[$rule['source']] ?? 0) >= 2) {
                continue;
            }
            // 反方向已经有了（甲 → 乙、乙 → 甲），留分高的那条
            if (isset($picked[$rule['target'].'|'.$rule['source']])) {
                continue;
            }
            $trial = DocRules::put($out, [...array_values($picked), $rule]);
            if (DocRuleCheck::cycles($trial) !== []) {
                continue;
            }
            $picked[$rule['source'].'|'.$rule['target']] = $rule;
            $perSource[$rule['source']] = ($perSource[$rule['source']] ?? 0) + 1;
        }

        return array_values($picked);
    }

    /** @return array{0: string, 1: string, 2: int}|null [类别, 为什么, 第几条（越前越确定）] */
    public static function pairOf(string $srcName, string $dstName): ?array
    {
        // 「年度安全培训计划」→「安全培训记录」：同一件事的计划和执行记录
        if (preg_match('/^(.*?)(计划|安排)$/u', $srcName, $m) === 1 && preg_match('/(记录|实施|执行)(单|表)?$/u', $dstName) === 1) {
            $core = (string) preg_replace('/^(年度|月度|季度|周|年|月)/u', '', $m[1]);
            $dstCore = (string) preg_replace('/(记录|实施|执行)(单|表)?$/u', '', $dstName);
            if (mb_strlen($core) >= 2 && mb_strlen($dstCore) >= 2 && (mb_strpos($core, $dstCore) !== false || mb_strpos($dstCore, $core) !== false)) {
                return ['plain', '计划定了要按计划执行并记录', 30];
            }
        }

        foreach (self::PAIRS as $i => [$s, $t, $kind, $reason]) {
            if (preg_match($s, $srcName) === 1 && preg_match($t, $dstName) === 1) {
                return [$kind, $reason, $i];
            }
        }

        return null;
    }

    /** 目标单据里有一项「从来源单据里选」 */
    private static function refersTo(Blueprint $bp, string $dst, string $src): bool
    {
        foreach ($bp->fields($dst) as $f) {
            if (($f['type'] ?? '') === 'select_data' && ($f['specialSettings']['__targetFormKey'] ?? '') === $src) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null 带不出两项的不要 */
    private static function build(Blueprint $bp, string $src, string $dst, string $kind, string $reason, bool $paired = false): ?array
    {
        $flow = DocRules::isFlow($bp, $src);
        $rule = DocRules::normalize($bp, [
            'source' => $src,
            'target' => $dst,
            'trigger' => $flow ? 'approved' : 'manual',
            'origin' => 'inferred',
            'reason' => $reason,
            // 推断的一律生成草稿：能带的带过去、默认值照填，要人写的必填项留给收到草稿的人补齐再提交（提交时页面查必填）；
            // 目标要审批的，补完提交后再进流程
            'submit_mode' => 'draft',
            'conditions' => self::conditions($bp, $src, $kind, $flow),
        ]);
        // 「发现问题才生成」却认不出哪一项表示有问题：每张都生成就错了，不配
        if ($kind === 'problem' && $rule['conditions'] === []) {
            return null;
        }
        $rule = DocRuleMapper::autoMap($bp, $rule);
        $carried = array_filter($rule['mappings'], static fn (array $m): bool => in_array($m['source']['kind'] ?? '', ['root', 'row'], true));

        if (count($carried) + count($rule['subforms']) < 2) {
            return null;
        }
        // 必填项先给默认值（当天、发起人、表单默认值…）；还是填不了的记下来。太多就不是前后手，连建议也不提
        $rule = DocRuleMapper::fillRequired($bp, $rule);
        $rule['missing'] = DocRules::missing($bp, $rule);
        // 草稿里留给人补的必填项也算「这一对接得上不上」的尺子：太多就不是前后手（动火许可证 → 出入库记录这种），不配
        if (self::gaps($bp, $rule) > ($paired ? 3 : 1)) {
            return null;
        }

        return $rule;

    }

    /** 目标里生成时填不上的必填项个数（配不上的 + 草稿里留给人补的） */
    private static function gaps(Blueprint $bp, array $rule): int
    {
        return count($rule['missing']) + count(DocRules::fillLater($bp, $rule));
    }

    /** @return list<array{field: string, op: string, value: string}> */
    public static function conditions(Blueprint $bp, string $src, string $kind, bool $flow): array
    {
        if ($kind === 'plain' || ($kind === 'done' && $flow)) {
            return [];
        }
        $pattern = $kind === 'problem' ? self::BAD : self::DONE;
        foreach (DocRuleFields::root($bp->fields($src)) as $f) {
            if (! in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true)) {
                continue;
            }
            if ($kind === 'problem' && preg_match(self::RESULT_FIELD, (string) ($f['label'] ?? '')) !== 1) {
                continue;
            }
            if ($kind === 'done' && preg_match('/(状态|进度|结果|情况)$/u', (string) ($f['label'] ?? '')) !== 1) {
                continue;
            }
            $found = $kind === 'problem' && preg_match(self::FOUND_FIELD, (string) ($f['label'] ?? '')) === 1;
            foreach (DocRuleFields::options($f) as $o) {
                if (preg_match($pattern, $o) === 1 || ($found && in_array($o, ['是', '有'], true))) {
                    return [['field' => (string) $f['id'], 'op' => 'eq', 'value' => $o]];
                }
            }
        }

        return [];
    }
}

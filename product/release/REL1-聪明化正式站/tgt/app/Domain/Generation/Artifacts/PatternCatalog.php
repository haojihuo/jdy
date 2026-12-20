<?php

namespace App\Domain\Generation\Artifacts;

use App\Models\AiPattern;
use Throwable;

/**
 * 审批流 / 打印模板的模式库。
 *
 * 为什么不让模型直接吐整份审批流 JSON 或整份打印模板：
 * 审批流一个节点有 8 个必填子对象，打印模板是二维网格 + 合并区 + 子表区段，
 * 模型每次都能编出「看起来对」的结构，但 isDefault 忘了标、merge 子格没占位、
 * 锚点行算错一格 —— 这些都是导进去之后才炸的问题。
 *
 * 所以这里存「骨架」：一套封闭的步骤/区块词汇表，由 PHP 构建器展开成平台契约。
 * 模型只负责选骨架 + 填参数（哪个字段做条件、阈值多少、表头放哪几个字段）。
 *
 * 骨架优先从 ai_pattern_library 表读（可以不改代码加模式），表里没有就用内置的。
 */
class PatternCatalog
{
    /** @var array<string, array>|null 进程内缓存，一次生成里会问很多次 */
    private ?array $approval = null;

    /** @var array<string, array>|null */
    private ?array $print = null;

    /** @return array<string, array> code => pattern */
    public function approvalPatterns(): array
    {
        return $this->approval ??= $this->load(AiPattern::KIND_APPROVAL_FLOW, self::builtinApproval());
    }

    /** @var array<string, array> 专家知识包带来的版式，盖在通用骨架之上 */
    private array $expertPrint = [];

    /** @return array<string, array> code => pattern */
    public function printPatterns(): array
    {
        return array_replace(
            $this->print ??= $this->load(AiPattern::KIND_PRINT_TEMPLATE, self::builtinPrint()),
            $this->expertPrint,
        );
    }

    /**
     * 叠上专家知识包里的打印版式。
     *
     * 返回新实例而不是就地改：这个对象是从容器里取的，一次请求里可能被多处
     * 共享，让某一次生成的专家版式渗到别处是最难查的那种错。
     *
     * 同名时专家版式覆盖通用骨架 —— 行业里管这张纸叫什么样，比我们的通用
     * 猜测有分量。
     *
     * @param  array<string, array>  $templates
     */
    public function withExpertTemplates(array $templates): self
    {
        if ($templates === []) {
            return $this;
        }

        $clone = clone $this;
        $clone->expertPrint = array_replace($this->expertPrint, $templates);

        return $clone;
    }

    public function approval(string $code): ?array
    {
        return $this->approvalPatterns()[$code] ?? null;
    }

    public function print(string $code): ?array
    {
        return $this->printPatterns()[$code] ?? null;
    }

    /** 模型选型用的清单，只给它需要的信息：编码、名字、什么时候用 */
    public function menuFor(string $kind): string
    {
        $patterns = $kind === AiPattern::KIND_APPROVAL_FLOW ? $this->approvalPatterns() : $this->printPatterns();
        $lines = [];

        foreach ($patterns as $code => $pattern) {
            $line = '- '.$code.'：'.$pattern['name'];

            if (($pattern['description'] ?? '') !== '') {
                $line .= ' —— '.$pattern['description'];
            }

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, array>  $builtin
     * @return array<string, array>
     */
    private function load(string $kind, array $builtin): array
    {
        try {
            $rows = AiPattern::activeOfKind($kind);
        } catch (Throwable) {
            // 表还没迁移（例如单测只建了部分表）不该让整个生成挂掉
            return $builtin;
        }

        $patterns = $builtin;

        foreach ($rows as $row) {
            $skeleton = $row->skeleton_json;

            if (! is_array($skeleton) || $skeleton === []) {
                continue;
            }

            $patterns[$row->code] = [
                'code' => $row->code,
                'name' => (string) $row->name,
                'description' => (string) ($row->description ?? ''),
                'skeleton' => $skeleton,
            ];
        }

        return $patterns;
    }

    // ---------- 内置骨架 ----------

    /**
     * 审批骨架词汇表：
     *   steps[].type      = approval | threshold
     *   approval.approver = dept_leader:N | form_member | form_member2 | initiator
     *   approval.strategy = all | any | order
     *   threshold.branches[] = { name, operator, thresholdIndex, steps[] }
     *
     * approver 刻意不提供 member（指定人）：生成阶段还没有真实的用户 id，
     * 硬编一个只会让审批流一启动就找不到人。要指定人由用户在设计器里改。
     *
     * form_member  取参数 memberFieldKey 指向的人员字段（第一负责人）。
     * form_member2 取参数 secondMemberFieldKey 指向的另一个人员字段（安全管理员会签、
     *   主要负责人上报等场景）；表单里没有第二人员字段时退回主管审批。
     *
     * @return array<string, array>
     */
    public static function builtinApproval(): array
    {
        return self::index([
            [
                'code' => 'single_approver',
                'name' => '一级审批',
                'description' => '只需直属上级审批，适合请假、报销单等轻量单据',
                'skeleton' => [
                    'settings' => ['revokeRule' => 'before_approve'],
                    'steps' => [
                        ['type' => 'approval', 'name' => '直属上级审批', 'approver' => 'dept_leader:1', 'strategy' => 'all'],
                    ],
                ],
            ],
            [
                'code' => 'two_level',
                'name' => '两级审批',
                'description' => '直属上级 + 上级的上级，适合采购、合同等需要复核的单据',
                'skeleton' => [
                    'settings' => ['revokeRule' => 'before_approve'],
                    'steps' => [
                        ['type' => 'approval', 'name' => '直属上级审批', 'approver' => 'dept_leader:1', 'strategy' => 'all'],
                        ['type' => 'approval', 'name' => '部门负责人审批', 'approver' => 'dept_leader:2', 'strategy' => 'all'],
                    ],
                ],
            ],
            [
                'code' => 'owner_then_leader',
                'name' => '负责人 + 上级审批',
                'description' => '先由表单里指定的负责人审，再走直属上级，适合有明确对接人的业务单据',
                'skeleton' => [
                    'settings' => ['revokeRule' => 'before_approve'],
                    'steps' => [
                        ['type' => 'approval', 'name' => '负责人确认', 'approver' => 'form_member', 'strategy' => 'any'],
                        ['type' => 'approval', 'name' => '直属上级审批', 'approver' => 'dept_leader:1', 'strategy' => 'all'],
                    ],
                ],
            ],
            [
                'code' => 'owner_then_safety',
                'name' => '负责人 + 安全会签',
                'description' => '先由作业/业务负责人确认，再由安全管理员会签，适合动火、受限空间、高处等危险作业票以及各类安全审批。'
                    .'用 memberFieldKey 指作业负责人字段、secondMemberFieldKey 指安全管理员字段',
                'skeleton' => [
                    'settings' => ['revokeRule' => 'before_approve'],
                    'steps' => [
                        ['type' => 'approval', 'name' => '负责人确认', 'approver' => 'form_member', 'strategy' => 'any'],
                        ['type' => 'approval', 'name' => '安全管理员审核', 'approver' => 'form_member2', 'strategy' => 'all'],
                    ],
                ],
            ],
            [
                'code' => 'owner_safety_leader',
                'name' => '负责人 + 安全 + 分管领导',
                'description' => '作业负责人 → 安全管理员 → 分管领导三级会签，适合特级动火、受限空间等高风险作业。'
                    .'memberFieldKey 指作业负责人、secondMemberFieldKey 指安全管理员',
                'skeleton' => [
                    'settings' => ['revokeRule' => 'before_approve'],
                    'steps' => [
                        ['type' => 'approval', 'name' => '负责人确认', 'approver' => 'form_member', 'strategy' => 'any'],
                        ['type' => 'approval', 'name' => '安全管理员审核', 'approver' => 'form_member2', 'strategy' => 'all'],
                        ['type' => 'approval', 'name' => '分管领导审批', 'approver' => 'dept_leader:2', 'strategy' => 'all'],
                    ],
                ],
            ],
            [
                'code' => 'owner_safety_workshop_plant',
                'name' => '负责人 + 安全 + 车间 + 厂级',
                'description' => '作业负责人 → 安全管理员 → 车间主任 → 分厂长四级审批。'
                    .'特级动火、受限空间、大型吊装这类一旦出事就是重大事故的作业票用它；'
                    .'memberFieldKey 指作业负责人、secondMemberFieldKey 指安全管理员',
                'skeleton' => [
                    'settings' => ['revokeRule' => 'before_approve'],
                    'steps' => [
                        ['type' => 'approval', 'name' => '作业负责人确认', 'approver' => 'form_member', 'strategy' => 'any'],
                        ['type' => 'approval', 'name' => '安全管理员审核', 'approver' => 'form_member2', 'strategy' => 'all'],
                        ['type' => 'approval', 'name' => '车间主任审批', 'approver' => 'dept_leader:1', 'strategy' => 'all'],
                        ['type' => 'approval', 'name' => '分厂长审批', 'approver' => 'dept_leader:2', 'strategy' => 'all'],
                    ],
                ],
            ],
            [
                'code' => 'safety_confirm_only',
                'name' => '安全管理员确认',
                'description' => '只需安全管理员或安全员一人确认，适合安全检查记录、教育培训记录、'
                    .'隐患整改验收这类需要留痕但不必层层上报的记录。secondMemberFieldKey 指安全管理员字段',
                'skeleton' => [
                    'settings' => ['revokeRule' => 'before_approve'],
                    'steps' => [
                        ['type' => 'approval', 'name' => '安全管理员确认', 'approver' => 'form_member2', 'strategy' => 'all'],
                    ],
                ],
            ],
            [
                'code' => 'dept_then_main',
                'name' => '上级 + 主要负责人',
                'description' => '直属上级初审后上报企业主要负责人，适合事故事件上报、重大隐患、重大事项。'
                    .'secondMemberFieldKey 指「上报负责人 / 主要负责人」这类人员字段',
                'skeleton' => [
                    'settings' => ['revokeRule' => 'before_approve'],
                    'steps' => [
                        ['type' => 'approval', 'name' => '直属上级审批', 'approver' => 'dept_leader:1', 'strategy' => 'all'],
                        ['type' => 'approval', 'name' => '主要负责人审批', 'approver' => 'form_member2', 'strategy' => 'all'],
                    ],
                ],
            ],
            [
                'code' => 'amount_threshold',
                'name' => '金额分级审批',
                'description' => '按金额大小决定审批层级，金额越大加签越多，适合报销、付款、采购',
                'skeleton' => [
                    'settings' => ['revokeRule' => 'before_approve'],
                    'steps' => [
                        ['type' => 'approval', 'name' => '直属上级审批', 'approver' => 'dept_leader:1', 'strategy' => 'all'],
                        [
                            'type' => 'threshold',
                            'name' => '按金额分级',
                            'branches' => [
                                [
                                    'name' => '大额',
                                    'operator' => 'gte',
                                    'thresholdIndex' => 1,
                                    'steps' => [
                                        ['type' => 'approval', 'name' => '部门负责人审批', 'approver' => 'dept_leader:2', 'strategy' => 'all'],
                                        ['type' => 'approval', 'name' => '总经理审批', 'approver' => 'dept_leader:3', 'strategy' => 'all'],
                                    ],
                                ],
                                [
                                    'name' => '中额',
                                    'operator' => 'gte',
                                    'thresholdIndex' => 0,
                                    'steps' => [
                                        ['type' => 'approval', 'name' => '部门负责人审批', 'approver' => 'dept_leader:2', 'strategy' => 'all'],
                                    ],
                                ],
                            ],
                            'elseName' => '小额直接通过',
                        ],
                    ],
                ],
            ],
        ]);
    }

    /**
     * 打印骨架词汇表：
     *   cols        = 列宽数组（px）
     *   blocks[].type = title | header_pairs | subform_table | footer_block | signature_row | spacer
     *
     * @return array<string, array>
     */
    public static function builtinPrint(): array
    {
        return self::index([
            [
                'code' => 'standard_document',
                'name' => '标准单据',
                'description' => '标题 + 两列表头字段 + 明细表格 + 备注 + 签字行，适合合同、采购单、出入库单',
                'skeleton' => [
                    'cols' => [90, 150, 90, 150],
                    'printOptions' => ['printPurpose' => 'document', 'heightMode' => 'dynamic', 'repeatHeader' => true],
                    'blocks' => [
                        ['type' => 'title', 'height' => 42, 'fontSize' => 18],
                        ['type' => 'header_pairs', 'columns' => 2],
                        ['type' => 'subform_table'],
                        ['type' => 'footer_block'],
                        ['type' => 'signature_row', 'labels' => ['制单人', '审核人', '负责人']],
                    ],
                ],
            ],
            [
                'code' => 'simple_record',
                'name' => '简明记录',
                'description' => '标题 + 两列字段，没有明细表格，适合客户档案、员工信息等主档表单',
                'skeleton' => [
                    'cols' => [90, 160, 90, 160],
                    'printOptions' => ['printPurpose' => 'document', 'heightMode' => 'dynamic', 'repeatHeader' => false],
                    'blocks' => [
                        ['type' => 'title', 'height' => 40, 'fontSize' => 17],
                        ['type' => 'header_pairs', 'columns' => 2],
                        ['type' => 'footer_block'],
                        ['type' => 'signature_row', 'labels' => ['填表人', '审核人']],
                    ],
                ],
            ],
            [
                'code' => 'work_permit',
                'name' => '作业票',
                'description' => '标题 + 表头 + 安全措施确认明细 + 两道签字区，适合动火证、受限空间作业票、'
                    .'高处作业票等必须签字留档并现场悬挂的单据。安全措施逐条确认是这类票的核心，'
                    .'所以明细表格不能省；两道签字区分别对应「审批前」与「作业后验收关闭」',
                'skeleton' => [
                    'cols' => [95, 145, 95, 145],
                    'printOptions' => ['printPurpose' => 'document', 'heightMode' => 'dynamic', 'repeatHeader' => true],
                    'blocks' => [
                        ['type' => 'title', 'height' => 44, 'fontSize' => 18],
                        ['type' => 'header_pairs', 'columns' => 2],
                        ['type' => 'subform_table'],
                        ['type' => 'footer_block'],
                        ['type' => 'signature_row', 'labels' => ['申请人', '作业负责人', '安全管理员', '审批人']],
                        ['type' => 'signature_row', 'labels' => ['作业完工确认', '现场清理确认', '验收人', '关闭时间']],
                    ],
                ],
            ],
            [
                'code' => 'inspection_checklist',
                'name' => '检查表',
                'description' => '标题 + 少量表头 + 大幅检查项明细 + 签字行，适合安全检查表、隐患排查表、'
                    .'应急物资盘点表这类「以清单为主体、表头只是场次信息」的记录',
                'skeleton' => [
                    'cols' => [90, 160, 90, 160],
                    'printOptions' => ['printPurpose' => 'document', 'heightMode' => 'dynamic', 'repeatHeader' => true],
                    'blocks' => [
                        ['type' => 'title', 'height' => 40, 'fontSize' => 17],
                        ['type' => 'header_pairs', 'columns' => 2],
                        ['type' => 'subform_table'],
                        ['type' => 'signature_row', 'labels' => ['检查人', '被检查单位', '复核人']],
                    ],
                ],
            ],
            [
                'code' => 'detail_label',
                'name' => '标签卡片',
                'description' => '窄幅单列标签，适合物料标签、资产卡片这类贴在实物上的小票',
                'skeleton' => [
                    'cols' => [80, 180],
                    'paper' => ['type' => 'A5', 'orientation' => 'landscape'],
                    'printOptions' => ['printPurpose' => 'detail_label', 'heightMode' => 'fixed', 'repeatHeader' => false],
                    'blocks' => [
                        ['type' => 'title', 'height' => 34, 'fontSize' => 15],
                        ['type' => 'header_pairs', 'columns' => 1],
                    ],
                ],
            ],
        ]);
    }

    /** @param array<int, array> $patterns */
    private static function index(array $patterns): array
    {
        $indexed = [];

        foreach ($patterns as $pattern) {
            $indexed[$pattern['code']] = $pattern;
        }

        return $indexed;
    }
}

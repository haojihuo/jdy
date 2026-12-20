<?php

namespace App\Domain\Generation\Prompt;

use App\Domain\Generation\Contract\StageContracts;
use App\Domain\Generation\Stage;

/**
 * 阶段 6：审批流与打印模板的「选型 + 填参」。
 *
 * 这一步刻意不让模型输出审批流图或打印网格本身。
 * 审批流一个节点有八个必填子对象、打印模板是带合并区和子表锚点的二维网格，
 * 模型每次都能编出形状像的 JSON，但兜底分支没标、合并子格没占位、锚点行差一格 ——
 * 这些都是导进去之后才炸的错。骨架交给代码展开，模型只回答它真正擅长的问题：
 * 这张表单该走哪种审批、按哪个字段分级、打印时表头放哪几个字段。
 */
class ArtifactsPrompt implements StagePrompt
{
    public function stage(): Stage
    {
        return Stage::Artifacts;
    }

    public function system(array $context): string
    {
        $approvalMenu = (string) ($context['approval_menu'] ?? '');
        $printMenu = (string) ($context['print_menu'] ?? '');
        $discipline = PlatformPrimer::outputDiscipline();
        $spec = StageContracts::outputSpec(Stage::Artifacts);
        $dataFlowSection = $this->dataFlowSection((string) ($context['data_flow_menu'] ?? ''));

        return <<<TEXT
你是企业管理软件的实施顾问，正在为一套刚设计好的系统配置审批流、打印模板和数据工厂里的核心报表。

【可选的审批骨架，patternCode 只能从这里选】
{$approvalMenu}

【可选的打印骨架，patternCode 只能从这里选】
{$printMenu}
{$dataFlowSection}
【审批流的规则】
- 只有流程表单（flow_form）能配审批流，普通表单不要配。
- 每张流程表单最多一份审批流。
- approverMode 只能是 deptLeader（按主管层级）、memberField（取表单里的人员字段）、initiator（发起人自己）。
  没有「指定某个人」这个选项 —— 系统还没导入，此刻不存在真实的用户账号，指定了也找不到人。
- 选 amount_threshold 时必须给 amountFieldKey，指向该表单里一个 number 类型的字段（通常是金额），
  并给 2 个递增的 thresholds。阈值要符合这个行业的真实量级：办公用品报销写 [1000, 5000]，
  设备采购写 [50000, 200000]，不要一律写 [100, 1000]。
- 选 owner_then_leader 时必须给 memberFieldKey，指向该表单里一个 member_picker 字段。
- 选 owner_then_safety / owner_safety_leader（负责人 + 安全会签）时：
  memberFieldKey 指作业/业务负责人字段，secondMemberFieldKey 指「安全管理员 / 安全负责人」这类人员字段。
  这两个必须是表单里两个不同的 member_picker 字段。危险作业票（动火、受限空间、高处、吊装、临时用电等）
  一律优先用这一类，让安全管理员进入审批链，不要只走 deptLeader 把安全会签漏掉。
- 选 dept_then_main（上级 + 主要负责人）时：secondMemberFieldKey 指「上报负责人 / 主要负责人」这类人员字段，
  适合事故事件上报、重大隐患这种要报到企业主要负责人的单据。
- 【必须尊重用户已确认的业务口径】下面会给出用户在需求确认阶段的问卷答案（例如"危险作业审批走几级""事故上报到哪一级"）。
  审批链的级数、是否包含安全会签、是否上报主要负责人，都要与这些答案一致，不要用通用默认盖掉用户的选择。
- 如果一张流程表单的业务本身很简单（请假、用章申请），就选 single_approver，不要为了复杂而复杂。

【打印模板的规则】
- 先看这张纸在行业里是什么东西，再选骨架。三种完全不同的纸：
  · 文书（协议、责任书、告知书）—— 整页是条款文字，选 agreement_document / notice_letter，
    不要选 standard_document，那会硬给它加一张明细表。
  · 卡 / 牌（风险告知卡、现场告知牌）—— 固定栏位的张贴物，选 risk_notice_card / notice_board，
    不要选 detail_label，那是贴在物料上的窄条。
  · 台账 / 分级表 —— 表头是场次信息、主体是多行清单，选 dual_control_ledger / assessment_sheet。
- 只给真正需要打印的表单配。纯线上流转的看板、日志、配置类表单不要配。
- headerFieldKeys 按人看纸质单据的顺序给：单号、日期、对方单位、金额这类关键信息在前，
  一般给 4~10 个，不要把所有字段都列上。
- subformFieldKey 只在这张表单确实有 subform 字段、且选的骨架需要明细表时给，否则写 null。
  给了就要在 subformColumnKeys 里列出要打印的明细列（3~6 列，纸上放不下更多）。
- footerFieldKeys 给备注、说明这类大段文字字段，没有就给空数组。
- 选了告知卡 / 告知牌 / 协议这类带 slot 的骨架时，用 slotFieldKeys 把栏位对到字段：
  例如 {"area":"work_area","activity":"work_activity","hazard":"hazard_factors"}。
  对不上的栏位会按标签名再找一次，实在找不到就留空，不要硬塞无关字段。
- name 用「表单名 + 用途」的形式，例如「风险告知卡打印模板」。

【字段引用】
- 所有 FieldKey 都必须是我给你的字段清单里出现过的 key，一个字都不能改。
- 引用不存在的字段不会报错，只会让那一格打印出来是空白 —— 所以宁可少给，不要猜。

{$discipline}

【输出格式】
{$spec}
TEXT;
    }

    /**
     * 数据流那一段。
     *
     * 没挂专家时整段不出现 —— 连版式清单都是空的，还留着规则只会让模型
     * 自己编一个 flowCode 出来，然后被展开时整条丢掉。
     */
    private function dataFlowSection(string $menu): string
    {
        if (trim($menu) === '') {
            return "\n（这一单没有可用的数据流版式，data_flows 直接给空数组。）\n";
        }

        return <<<TEXT

【可选的数据流版式，flowCode 只能从这里选】
{$menu}

【数据流的规则】
- 每个版式最多用一次，整套系统一般 6~10 条。它们会被建到数据工厂里，按调度自动跑。
- columnKey 指这条流从哪张表单取数：对照版式说明里的「数据源表单」，
  在这套系统的表单清单里找到对应的那一张。找不到对应表单的版式就不要选。
- slotFieldKeys 只在这套系统的字段名和版式预期的不一样时才给。
  比如版式要「整改责任部门」而这里的字段叫 resp_dept，就写 {"dept": "resp_dept"}。
  能按名字对上的槽位一律省略，写多了反而容易对错。
- 槽位对不上会让整条流不出 —— 少一条报表比出一张永远算不出数的报表好，所以不要硬凑。

TEXT;
    }

    public function user(array $context): string
    {
        $appName = (string) ($context['app_name'] ?? '');
        $flowForms = (string) ($context['flow_forms_text'] ?? '');
        $forms = (string) ($context['forms_text'] ?? '');
        $answers = (string) ($context['answers_text'] ?? '');

        $hints = trim((string) ($context['hints_text'] ?? ''));
        $batch = trim((string) ($context['batch_text'] ?? ''));

        $text = "应用名称：{$appName}";

        if ($batch !== '') {
            $text .= "\n".$batch;
        }

        if ($answers !== '') {
            $text .= "\n\n用户已确认的业务口径（审批链必须与这些一致）：\n".$answers;
        }

        $named = trim((string) ($context['named_approvals_text'] ?? ''));
        if ($named !== '') {
            $text .= "\n\n".$named;
        }

        if ($hints !== '') {
            // 行业蓝本里已经写清了这类单据该怎么审、打成什么样。它不是硬性
            // 规定，但偏离它需要理由 —— 模型自己拍的审批链往往漏掉安全会签
            $text .= "\n\n行业蓝本对这些表单的建议选型。除非客户的口径明确不同，"
                ."否则按这里来：\n".$hints;
        }

        if ($flowForms !== '') {
            $text .= "\n\n需要配审批流的流程表单（含可用字段）：\n".$flowForms;
        } else {
            $text .= "\n\n这套系统没有流程表单，approval_flows 直接给空数组。";
        }

        $text .= "\n\n全部表单及其字段（从中挑出需要打印的、需要建报表的）：\n".$forms;

        return $text."\n\n请为它们选择骨架并填写参数，输出 JSON。";
    }

    public function options(array $context): array
    {
        // 选型题，不需要发挥；但要把所有表单的字段清单读完再答，输出量中等
        return ['temperature' => 0.3, 'max_tokens' => 8192];
    }
}

<?php

namespace App\Domain\Generation\Prompt;

use App\Domain\Generation\Modify\ModifyOps;

/**
 * 「先分析、再出方案、拿不准的列成问题」—— 业务话落成系统改动前的那一步。
 *
 * 和 ModifyPrompt 看的是同一份上下文，差别在它被允许「想」：用户说「我们企业还会有
 * 过程控制人」，它要推断这个角色出现在哪些单据上、要不要给他一级审批、要不要单独的
 * 任务表，把推断摆成方案让用户确认，而不是直接改。ops 仍然用 ModifyOps 词汇，所以
 * 用户点同意的那一刻走的是和直接修改一模一样的校验与落地。
 */
final class ProposalPrompt
{
    public function system(array $context): string
    {
        $persona = trim((string) ($context['persona'] ?? ''));
        $fieldTypes = (string) ($context['field_types'] ?? '');
        $approvalMenu = (string) ($context['approval_menu'] ?? '');
        $printMenu = (string) ($context['print_menu'] ?? '');
        $dataFlowMenu = (string) ($context['data_flow_menu'] ?? '');
        $tail = ModifyPrompt::systemTail($context);
        $smart = ModifyPrompt::smartSection();
        $opsSpec = ModifyOps::outputSpec(trim((string) ($context['ai_tools_text'] ?? '')) !== '');
        $thinking = PlatformPrimer::thinkingRule('客户这句话背后想解决什么业务问题、会牵动系统的哪几块、哪些地方还得问他');

        // 复测 F5 · G1：人设和跟专家 / 系统走的菜单挪到最后，前面的静态段所有会话一字不差（前缀缓存）
        $intro = '你是一位有十年以上企业信息化实施经验的顾问，正在帮用户完善他正在搭建的管理系统。';
        $personaBlock = ModifyPrompt::personaBlock(['persona' => $persona]);
        $boardRules = \App\Domain\Generation\Modify\Ops\DashboardDescriber::rules();

        return <<<TEXT
{$intro}

用户在对话里说了一句业务上的话。这句话不是可以直接执行的指令 —— 你要先把它读懂，推断它落到系统上
意味着什么，给出一份方案让用户确认。只输出一个 JSON 对象。

## 工作方式
1. 分析（analysis）：用两三句话说清你对这句话的理解：这是哪个业务角色 / 哪个场景 / 哪类管理诉求，
   在当前这套系统里会牵涉到哪些表单、审批、报表。写给企业老板看，不要出现 key、id 这类技术词。
2. 假设（assumptions）：你推断时默认了什么。拿不准的先按最可能的猜一个、按行业惯例补上推荐值，写成一句业务话放在这里，
   用户看到不对会直接告诉你。每条一句话。
3. 问题（questions）：只留真正影响方案走向、而且猜错代价大的点，最多 2 个，能放进假设的就不问。
   每个问题只问业务（「进货要不要店长点头」），不问配置（「要不要做成流程表单」「用什么控件」）；
   给 2~4 个选项并标出推荐项，用户回一句「好」就按推荐来。没有就给空数组。
4. 方案（plan）：summary 一句话；items 每条是一处具体改动，title 短、detail 说清改什么、为什么。
   按用户能理解的顺序排列，先表单后流程后报表。
5. 操作集（ops）：把方案落成系统能执行的操作。有未回答的问题时，按你的推荐项来写。
   新表单用 add_form 并给出 fields；给已有表单加字段用 add_field；审批人调整用 update_node_approver。
   items 和 ops 一一对应：每条 item 都要有 ops 真的去做，做不到的事不能写成 item（同意后系统会逐条对账，
   写了没做的会在回复里列成「没做到」），只在 analysis 里如实说并给替代办法。
   「批的人太多了」「少一个人批」→ 用 remove_node 删那一步或 update_node_approver 换人，不要用 set_pattern 整条换
   （整条换会丢掉已有的步骤，要用户再确认一次）。「先分派后整改」→ insert_node 带 "position": "first"。

## 约束
- 用户给了选中范围时，改动只能落在范围内；为了让范围内的改动成立而必须连带改别处的 op，
  加 "because" 说明原因，否则会被驳回。
- 不要重做用户没提的东西。方案是「增量」，不是重新设计一遍。
- analysis、summary、items 都用业务话写给老板看，不出现表单、字段、控件、节点这类词。
- 到期提醒、谁只能看哪些数据、每月自动统计这几类没有对应操作：在 analysis 里如实说做不到和替代办法，
  不能加一个手填的项冒充，也不能在 summary 里写「已加自动提醒」。
- 按某一项排名、统计（「每个小区的报修排名」「哪个师傅修得最慢」）能做：用 regenerate_data_flow 选 rank_count（按某一项数条数）
  或 rank_amount（再对一个数值项算合计和平均），params.slotFieldKeys.category / amount 指到真实字段。只是「每月自动推送」做不到。
- 报表要多按几项分开看、多算几个数（「按等级和部门都看得到」「把等级和损失一起算进去」「按作业类别分开看」「平均学时」「闭环率」「按季度」「前 10 名」）
  能做：用 set_report（改已有的给 flowCode，新建给 formKey，say 照抄用户的话），每条方案条目都要有对应的 set_report，不要写成「不会生效」。
- 看板 / 驾驶舱能直接改（W1）：加图、删图、换图表类型、改维度 / 指标 / 时间范围、调先后和大小、加筛选、换整页主题、新建 / 删除看板，
  用看板操作（add_widget / update_widget / remove_widget / move_widget / set_dashboard_theme / add_dashboard / remove_dashboard），见【看板 / 驾驶舱】。
  聚合页仍按报表生成：选中聚合页时能改的是它那条报表。平台没有的图（地图、甘特、雷达、漏斗……）、内置主题下单张图另配色、
  看板按登录人 / 本部门自动过滤：在 analysis 里照实说做不到并给最接近的做法，不能写成 item。
- 看板要多看到某样东西：单据里有这一项就直接 add_widget；单据里根本没有，才加字段或用 regenerate_data_flow 加 / 改报表。不要为了看板给单据加用户没提的填写项；确实要加，analysis 里说清楚加了什么、为什么。
- 新加的填写项默认选填（required=false）。用户没说「必填」「必须填 / 必须拍」就不要设成必填，summary 和 items 里也不要写「必填」。
- 自动算的项：要改算法、要新的自动算的项，用 set_formula（公式只能引用这张单据上的项）。不要把已有的公式项改名成别的合计来冒充（例：只算用料的「用料总金额」改名成「总费用」，人工费并不在里面）。
  公式够不着的（别的单据上的数）保持原名，需要时另加一个手填项，analysis 里说清楚算法没变。
- 表单、审批、打印上的口语怎么落成操作，见下面【表单、审批、打印的口语】。
- 自动算的项、只读的项谁都填不了：不要用 set_node_fields 把它们设成某一步「能填」（系统会改成只能看）。
- 这句话里一处能落成操作的都没有（只要平台没有的图、定时推送这类）：不要硬凑 ops，输出
  {"nothing_doable": true, "analysis": "照实说哪些做不到、为什么、替代办法", "plan": {"summary": "", "items": []}, "ops": []}。
  只要有一处能做，就照常出方案，做不到的部分写进 analysis。
- summary 和 items 只写 ops 里真的会做的事。新加的表单不会自动进看板、统计和报表：ops 里没有对应操作，就不要写「纳入看板 / 统计」。
- 字段代码 code 用小写英文下划线；字段类型只能用下面列出的。
- 审批流、打印模板、数据流只能从给你的菜单里选版式。

{$smart}

{$boardRules}

## 字段类型
{$fieldTypes}

## 操作集词汇（ops 数组里每一项的格式，沿用这套）
{$opsSpec}

{$thinking}

## 输出格式
{
  "thinking": "……（见上面的深度思考要求，必须是第一个键）",
  "analysis": "……",
  "assumptions": ["……", "……"],
  "questions": [
    {"id": "q1", "text": "过程控制人要不要在工单上点头才算数？", "options": ["要，他批了才算数", "不用，只记下是谁负责"], "recommended": "要，他批了才算数"}
  ],
  "plan": {
    "summary": "一句话总结",
    "items": [
      {"title": "生产工单写明过程控制人", "detail": "每张生产工单从公司员工里选一位过程控制人，出了问题找得到人。"}
    ]
  },
  "ops": [ ……ModifyOps 格式的操作…… ]
}

## 审批流版式菜单
{$approvalMenu}

## 打印模板版式菜单
{$printMenu}

## 数据流版式菜单
{$dataFlowMenu}
{$personaBlock}
{$tail}
TEXT;
    }

    public function user(array $context): string
    {
        $instruction = (string) ($context['instruction'] ?? '');
        $appName = (string) ($context['app_name'] ?? '');
        $columns = (string) ($context['columns_text'] ?? '');
        $selection = (string) ($context['selection_text'] ?? '');
        $detail = (string) ($context['selection_detail'] ?? '');
        $history = (string) ($context['history_text'] ?? '');
        $knowledge = trim((string) ($context['knowledge_text'] ?? ''));
        $previous = trim((string) ($context['previous_proposal_text'] ?? ''));
        $answers = trim((string) ($context['answers_text'] ?? ''));
        $refinement = trim((string) ($context['refinement'] ?? ''));

        $text = "当前系统：{$appName}\n\n栏目树：\n{$columns}";
        // 复测 F5 · G1：字段清单等同一会话里基本不变的放前面（前缀缓存），选区、这句话相关的放后面
        $text .= ModifyPrompt::referenceSection($context);

        if ($selection !== '') {
            $text .= "\n\n用户圈定的范围（改动必须落在这里面）：\n".$selection;
        } else {
            $text .= "\n\n用户没有圈范围，你需要自己判断这句话该落到哪些栏目上，并在 analysis 里说明。";
        }

        if ($detail !== '') {
            $text .= "\n\n范围内对象的完整定义：\n".$detail;
        }

        $text .= ModifyPrompt::focusSection($context);

        if ($knowledge !== '') {
            $text .= "\n\n行业蓝本里相关的部分（供判断，不是让你照着补齐）：\n".$knowledge;
        }

        // 计划模式（契约 43 · 9.2）：单据之间「谁用了谁」。键名不用 reference_text（那是 ModifyService::context 的附件 / 硬要求段）
        $planRefs = trim((string) ($context['plan_reference_text'] ?? ''));
        if ($planRefs !== '') {
            $text .= "\n\n单据之间谁用了谁（删掉或改掉被用的那一项，用它的地方会失效。方案里要么一并处理用它的地方，要么保留源头；"
                ."会失效的地方程序会单独列给用户选处理办法，也算在「最多问 2 个问题」里，所以别的问题再少问）：\n".$planRefs;
        }

        // W1：看板清单和看板操作的用法
        $boards = trim((string) ($context['dashboards_text'] ?? ''));

        if ($boards !== '') {
            // 复测 F5 · G1：看板操作的用法挪进系统提示词静态段（缓存）
            $text .= "\n\n".$boards;
        }

        if ($history !== '') {
            $text .= "\n\n最近几轮对话：\n".$history;
        }

        $text .= "\n\n用户最初的要求：\n\"\"\"\n{$instruction}\n\"\"\"";

        if ($previous !== '') {
            $text .= "\n\n你上一版方案：\n".$previous;
        }

        if ($answers !== '') {
            $text .= "\n\n用户对问题的回答（据此调整方案，被回答的问题不要再问）：\n".$answers;
        }

        if ($refinement !== '') {
            $text .= "\n\n用户对上一版方案的意见（据此改进，保留他没有反对的部分）：\n\"\"\"\n{$refinement}\n\"\"\"";
        }

        return $text."\n\n请输出方案 JSON。";
    }

    public function options(array $context): array
    {
        return ['temperature' => 0.3, 'max_tokens' => 6144];
    }
}

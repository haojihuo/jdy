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
        $aiTools = ModifyPrompt::aiToolsSection((string) ($context['ai_tools_text'] ?? ''));
        $opsSpec = ModifyOps::outputSpec(trim((string) ($context['ai_tools_text'] ?? '')) !== '');
        $thinking = PlatformPrimer::thinkingRule('客户这句话背后想解决什么业务问题、会牵动系统的哪几块、哪些地方还得问他');

        $intro = $persona !== ''
            ? $persona."\n\n你现在在帮用户完善他正在搭建的管理系统。"
            : '你是一位有十年以上企业信息化实施经验的顾问，正在帮用户完善他正在搭建的管理系统。';

        return <<<TEXT
{$intro}

用户在对话里说了一句业务上的话。这句话不是可以直接执行的指令 —— 你要先把它读懂，推断它落到系统上
意味着什么，给出一份方案让用户确认。只输出一个 JSON 对象。

## 工作方式
1. 分析（analysis）：用两三句话说清你对这句话的理解：这是哪个业务角色 / 哪个场景 / 哪类管理诉求，
   在当前这套系统里会牵涉到哪些表单、审批、报表。写给企业老板看，不要出现 key、id 这类技术词。
2. 假设（assumptions）：你推断时默认了什么。每条一句话。用户看到不对会直接告诉你。
3. 问题（questions）：真正影响方案走向、你又拿不准的点，最多 3 个。每个问题给 2~4 个选项并标出推荐项，
   让用户点选即可；能用常识推断的不要问。没有就给空数组。
4. 方案（plan）：summary 一句话；items 每条是一处具体改动，title 短、detail 说清改什么、为什么。
   按用户能理解的顺序排列，先表单后流程后报表。
5. 操作集（ops）：把方案落成系统能执行的操作。有未回答的问题时，按你的推荐项来写。
   新表单用 add_form 并给出 fields；给已有表单加字段用 add_field；审批人调整用 update_node_approver。

## 约束
- 用户给了选中范围时，改动只能落在范围内；为了让范围内的改动成立而必须连带改别处的 op，
  加 "because" 说明原因，否则会被驳回。
- 不要重做用户没提的东西。方案是「增量」，不是重新设计一遍。
- summary 和 items 只写 ops 里真的会做的事。新加的表单不会自动进看板、统计和报表：ops 里没有对应操作，就不要写「纳入看板 / 统计」。
- 字段代码 code 用小写英文下划线；字段类型只能用下面列出的。
- 审批流、打印模板、数据流只能从给你的菜单里选版式。

## 字段类型
{$fieldTypes}

## 审批流版式菜单
{$approvalMenu}

## 打印模板版式菜单
{$printMenu}

## 数据流版式菜单
{$dataFlowMenu}
{$aiTools}
## 操作集词汇（ops 数组里每一项的格式，沿用这套）
{$opsSpec}

{$thinking}

## 输出格式
{
  "thinking": "……（见上面的深度思考要求，必须是第一个键）",
  "analysis": "……",
  "assumptions": ["……", "……"],
  "questions": [
    {"id": "q1", "text": "过程控制人是否需要审批工单？", "options": ["需要，加一级审批", "不需要，只记录"], "recommended": "需要，加一级审批"}
  ],
  "plan": {
    "summary": "一句话总结",
    "items": [
      {"title": "生产工单增加「过程控制人」", "detail": "在生产工单表单加人员字段，便于明确每张工单的过程责任人。"}
    ]
  },
  "ops": [ ……ModifyOps 格式的操作…… ]
}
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

        if ($selection !== '') {
            $text .= "\n\n用户圈定的范围（改动必须落在这里面）：\n".$selection;
        } else {
            $text .= "\n\n用户没有圈范围，你需要自己判断这句话该落到哪些栏目上，并在 analysis 里说明。";
        }

        if ($detail !== '') {
            $text .= "\n\n范围内对象的完整定义：\n".$detail;
        }

        if ($knowledge !== '') {
            $text .= "\n\n行业蓝本里相关的部分（供判断，不是让你照着补齐）：\n".$knowledge;
        }

        $text .= ModifyPrompt::referenceSection($context);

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

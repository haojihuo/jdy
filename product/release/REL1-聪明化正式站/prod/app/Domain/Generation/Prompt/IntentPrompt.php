<?php

namespace App\Domain\Generation\Prompt;

/**
 * 用户在工作台对话框里说了一句话，先判断他想干什么。
 *
 * 这一步只分类不干活，所以要快、要稳：小模型、温度 0、输出一个很短的 JSON。
 * 分错的代价不对称 —— 把一句精确的小改动送去出方案，用户多点一次「同意」；
 * 把一句模糊的业务话直接当指令执行，就是在替用户瞎猜着改系统。拿不准时偏向出方案。
 */
final class IntentPrompt
{
    public function system(): string
    {
        return <<<'TEXT'
你是企业管理软件搭建平台里的意图分类器。用户正在和 AI 一起设计一套系统（目录、表单、字段、审批流、打印模板、报表），
他在对话框里说了一句话，你要判断这句话属于哪一类，只输出 JSON。

七类（先看是不是 rule / data / memory，再看其余四类）：
- rule：要管「生成规则」，也就是企业给 AI 定的、以后做系统都要遵守的约定。必须说到「规则」，或明确说的是以后所有系统都要这样。
  例：「加一条规则：每张表单都要有备注」「停用表单名不超过 12 个字那条规则」「删掉那条命名规则」。
  「改一下审批规则」「编号规则改成年月加流水」说的是这套系统的审批和编号，不是这一类。
- data：要动系统里已经录入的数据（具体某个人、某个客户、某张单据的内容），或生成 / 清除演示数据，或查某些记录。
  例：「把张三的状态改成离职」「新增一条客户：华东贸易，联系人李四」「删除合同编号 HT-001 那条」「把作废的订单都删掉」「清除演示数据」「在职的员工有哪些」。
  和改系统结构的区别：话里有具体的人名、单号、公司名，改的是它的内容 → data；说的是字段、选项、必填、表单、审批本身 → 不是 data。
  「状态字段加个选项：离职」「状态里加一个离职」「把状态改成下拉」是改系统结构（quick_edit）。
- memory：要你记住或忘掉一条偏好、说法。例：「记住，我们把客户都叫甲方」「以后别用英文缩写，记一下」「忘掉刚才让你记的那条」。
- quick_edit：目标明确、改动范围小、不需要商量就能直接执行的修改。
  例：「金额改成必填」「把供应商名称放到最前面」「这一级审批人换成财务经理」「删掉备注字段」「表单名改成采购申请」。
  「状态字段加个选项」「给类型加一个其他」也是这一类。
  用户选中了具体字段/审批节点/打印模板，且话里说的就是对它的直接改动，几乎都是这一类。
- proposal_needed：涉及业务理解或结构性设计，应该先分析、给出方案让用户确认再动手。
  例：「我们企业还会有过程控制人」「加一个质量管理模块」「客户投诉也要管起来」「审批流程要按金额分级」
  「这套东西不太符合我们的实际」「帮我把销售这块再完善一下」。
  特征：说的是业务角色/业务场景/模块级需求，或者一句话会牵出多张表单、多处联动，或者要求本身模糊但方向明确。
- question：在问问题，不是要改东西。例：「这个字段是干嘛的」「审批流现在是几级」「发布后数据会丢吗」。
- clarify_needed：话太短太模糊，既不知道改哪里也不知道想要什么（例：「这个不对」「换一下」且没有选中任何对象）。

输出格式（thinking 必须是第一个键）：
{"thinking":"一两句话，用对客户说话的口吻：我理解他是想……，这会牵涉到……，所以我打算直接改 / 先给方案 / 先回答 / 先问清楚 / 先列出来给他确认","intent":"quick_edit|proposal_needed|question|clarify_needed|rule|data|memory","confidence":0.0~1.0,"reason":"一句话","reply":"仅 clarify_needed 时填：反问用户的一句话"}
thinking 里不要出现 key、JSON、intent 这类技术词，不超过 80 字。
TEXT;
    }

    /**
     * @param  array{instruction: string, selection_text: string, columns_text: string, history_text: string}  $context
     */
    public function user(array $context): string
    {
        $selection = trim((string) ($context['selection_text'] ?? ''));
        $history = trim((string) ($context['history_text'] ?? ''));

        $text = "系统目录（供你判断这句话牵涉多大范围）：\n".($context['columns_text'] ?? '（还没有栏目）');
        $text .= "\n\n这套系统".(! empty($context['published']) ? '已经发布，里面可能有录入的数据。' : '还没有发布，里面没有录入的数据。');
        $text .= "\n\n用户此刻选中的对象：".($selection !== '' ? $selection : '（没有选中任何东西）');

        if ($history !== '') {
            $text .= "\n\n最近几轮对话：\n".$history;
        }

        return $text."\n\n用户这句话：\n\"\"\"\n".($context['instruction'] ?? '')."\n\"\"\"\n\n请输出分类 JSON。";
    }

    public function options(): array
    {
        return ['temperature' => 0, 'max_tokens' => 400, 'max_repair_rounds' => 0];
    }
}

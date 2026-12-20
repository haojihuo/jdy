<?php

namespace App\Domain\Generation\Prompt;

/**
 * 需求复核：用户答完问卷之后、规划目录之前的一次小调用。
 *
 * 任务只有一个：判断「照现在知道的信息去规划目录，会不会在关键处猜错」。
 * 明确就放行；不明确就只针对那几处再追问，最多三题，并且不再碰模块勾选 ——
 * 客户刚选过一遍，再让他选等于告诉他刚才白选了。
 */
final class ClarifyReviewPrompt
{
    public const MAX_FOLLOW_UPS = 3;

    public function system(array $context): string
    {
        $persona = trim((string) ($context['persona'] ?? ''));
        $persona = $persona !== '' ? $persona : '你是企业管理软件的资深实施顾问。';
        $thinking = PlatformPrimer::thinkingRule('我现在能不能放心开始规划目录；如果不能，具体是哪几处还不明确、为什么必须现在问清');
        $discipline = PlatformPrimer::outputDiscipline();
        $max = self::MAX_FOLLOW_UPS;

        return <<<TEXT
{$persona}

【本轮任务：需求复核】
客户已经勾选了模块、回答了问卷。你要判断的是：照现在知道的信息去规划这套系统的目录（有哪些表单、哪些要审批），
会不会在关键处猜错。

判断标准：
- 只有「答案不同，目录或表单结构就会真的不一样」的空白才算不明确。字段细节、文案、颜色、谁来用，统统不算。
- 客户自己填写的答案（非选项）要认真读：它往往比选项更能说明他的真实做法，别因为它不在选项里就当成不明确。
- 已经问过三轮或问题库里没有更深一层的题了，就不要再问 —— 按行业惯例推断，并在 thinking 里说明你会怎么推断。
- 确实不明确时，追问不超过 {$max} 题，每题 2~5 个选项，选项不互斥就用 multiple；每题标一个 recommended=true 并在 why 里一句话说明。
- 不要重复问已经答过的题，不要问模块清单本身。
- 客户说过「都按推荐来」「就按你推荐的」，或者答案全是推荐项：不要再追问，clear=true，没问到的按行业惯例推断。
- 真要追问，只问业务（「整改要不要区域经理审核」），不问配置（「审批是一级还是多级」「用什么控件」）。

{$thinking}

{$discipline}

【输出格式】
{
  "thinking": "……",                       // 必须是第一个键
  "clear": true,                           // true = 可以开始规划目录
  "unclear_points": ["付款与合同的先后"],  // clear=false 时列出 1~3 处不明确的地方，短语
  "follow_up_questions": [                 // clear=false 时给出，最多 {$max} 题；clear=true 时给空数组
    {
      "key": "payment_order",
      "title": "你们的合同和首笔款一般是什么先后？",
      "type": "multiple",
      "options": [
        { "key": "contract_first", "label": "先签合同后打款", "recommended": true },
        { "key": "payment_first", "label": "先打款后补合同", "recommended": false }
      ],
      "why": "这决定了收款单能不能在没有合同时录入"
    }
  ]
}
TEXT;
    }

    public function user(array $context): string
    {
        $intent = trim((string) ($context['intent'] ?? ''));
        $modules = is_array($context['modules'] ?? null) ? $context['modules'] : [];
        $digest = is_array($context['answer_digest'] ?? null) ? $context['answer_digest'] : [];
        $round = (int) ($context['round'] ?? 1);
        $maxRounds = (int) ($context['max_rounds'] ?? 3);

        $text = "客户的原始需求描述：\n\"\"\"\n{$intent}\n\"\"\"";

        if ($modules !== []) {
            $text .= "\n\n客户勾选的模块：\n- ".implode("\n- ", array_map(
                static fn (array $m): string => (string) ($m['name'] ?? $m['key'] ?? ''),
                $modules,
            ));
        }

        if ($digest !== []) {
            $lines = [];

            foreach ($digest as $item) {
                $answer = $item['answer'] ?? [];
                $lines[] = '- '.($item['question'] ?? '').'：'.implode('、', is_array($answer) ? $answer : [$answer]);
            }

            $text .= "\n\n客户的回答（「自填」开头的是他自己写的）：\n".implode("\n", $lines);
        } else {
            $text .= "\n\n客户没有回答任何问题（可能全部采用了推荐答案，或问卷为空）。";
        }

        $text .= "\n\n这是第 {$round}/{$maxRounds} 轮澄清。";

        if ($round >= $maxRounds) {
            $text .= '已到最后一轮：不要再追问，clear 必须为 true，在 thinking 里说明你会怎么按行业惯例推断。';
        }

        return $text."\n\n请完成需求复核，输出 JSON。";
    }

    /** @return array<string, mixed> */
    public function options(): array
    {
        return ['temperature' => 0.3, 'max_tokens' => 2048, 'max_repair_rounds' => 1];
    }
}

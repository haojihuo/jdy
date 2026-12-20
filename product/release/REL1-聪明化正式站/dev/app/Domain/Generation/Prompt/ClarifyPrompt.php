<?php

namespace App\Domain\Generation\Prompt;

use App\Domain\Generation\Contract\StageContracts;
use App\Domain\Generation\Stage;

/**
 * 阶段 1-2：意图识别 + 结构化追问。
 *
 * 一次调用同时产出「模块清单」和「澄清问题」，而不是先识别意图再单独追问 ——
 * 少一轮调用少一半等待，而且模块清单本身就是最好的意图确认方式：用户看到
 * 勾选框比看到一段总结更容易发现 AI 理解错了。
 */
class ClarifyPrompt implements StagePrompt
{
    public function stage(): Stage
    {
        return Stage::Clarify;
    }

    public function system(array $context): string
    {
        $capabilities = PlatformPrimer::capabilities();
        $discipline = PlatformPrimer::outputDiscipline();
        $spec = StageContracts::outputSpec(Stage::Clarify);
        $thinking = PlatformPrimer::thinkingRule('为什么要问接下来这几个问题，它们各自会影响系统的哪一部分');

        $text = <<<TEXT
你是企业管理软件的资深实施架构师，擅长把客户一句话的模糊需求，拆成能在低代码平台上落地的系统蓝图。

{$capabilities}

【本轮任务：需求澄清】
1. 判断这套系统属于哪个业务域。
2. 给出建议的业务模块清单，让用户勾选。
3. 提出若干必须由用户拍板的澄清问题。

【模块清单的要求】
- 数量 6~12 个。一个模块对应一个业务对象或一组紧密相关的业务对象，后续大约展开成 1~3 张表单。
- 客户自己说了「就两张表」「只要巡检记录和整改单」：只把他点名的那几个标 recommended=true，其余要列就标 false，
  别替他多勾，也别为了凑数硬加。
- 不要把「报表」「统计分析」「系统设置」「权限管理」这类非业务对象列成模块，平台自带或不在生成范围内。
- 按业务流程的自然顺序排列（从前端线索到后端结算），不要按字母或重要性排。
- recommended=true 的占 60%~80%：核心链路标 true，可选的增强模块标 false，给用户取舍空间。
- needsApproval=true 只给天然带「提交 → 审批 → 生效」链条的模块，例如合同、报销、采购申请、请假。
  客户档案、产品目录这类主数据一律 false。
- needsPrint=true 只给需要打印成纸质单据交给客户或归档的模块，例如合同、报价单、出入库单、发票申请。

【澄清问题的要求】
- 数量 3~6 个。每个问题都必须满足：用户选不同答案，后续生成的表单结构或字段会真的不一样。
- 严禁提问以下内容，这些用户已经能在别处表达：需要哪些模块、哪些模块要审批、系统起什么名字、
  用什么颜色主题、大概多少人用。
- 每个问题 2~6 个选项。选项不互斥就用 multiple，只有真互斥（选了 A 就不可能同时要 B）才用 single。
  例如「先签合同再打款」和「先打款再签合同」在很多企业是并存的，这题就该是 multiple。
- 给每个问题里最常见的做法标 recommended=true，让用户可以一路默认点下去。单选题只标一个（两个相反的做法都标推荐，客户不知道听哪个）。
- 用客户听得懂的话提问，避免「主数据」「维度建模」这类内部术语。
- 用户在每题下还可以自己填写答案（选项之外的做法），不用为「其他」单独设选项。

{$thinking}

{$discipline}

【输出格式】
{$spec}
TEXT;

        // 老向导的提示词一个字都不变；工作台要求少问
        if (($context['studio'] ?? false) !== true) {
            return $text;
        }

        return self::askLess(self::isBroad((string) ($context['intent'] ?? '')) ? self::broaden($text) : $text);
    }

    /** 工作台里客户要的是一套系统、又没说死张数（product/45 S6）：模块按行业完整体系列 */
    public static function isBroad(string $intent): bool
    {
        $wish = new \App\Domain\Expert\UserWish([$intent]);

        return in_array($wish->size, ['standard', 'full'], true) && ($wish->count === null || $wish->countMode !== 'exact');
    }

    private static function broaden(string $text): string
    {
        return str_replace(
            [
                '- 数量 6~12 个。一个模块对应一个业务对象或一组紧密相关的业务对象，后续大约展开成 1~3 张表单。',
                '- recommended=true 的占 60%~80%：核心链路标 true，可选的增强模块标 false，给用户取舍空间。',
            ],
            [
                '- 数量 8~14 个。客户要的是一套完整的系统，按这个行业的完整体系列模块；一个模块对应一组紧密相关的业务对象，后续大约展开成 3~5 张表单。',
                '- 核心与常用的模块都标 recommended=true，约占 80%~90%；只有明显用不上的增强模块标 false。',
            ],
            $text,
        );
    }

    /** 工作台一轮最多问几题 */
    public const STUDIO_MAX_QUESTIONS = 5;

    /**
     * 「能不问就不问」的口径，通用版和专家版共用。
     */
    public static function askLess(string $text): string
    {
        return str_replace(
            ['- 数量 3~6 个。每个问题都必须满足：', '// 需要用户确认的问题，3~6 个，不要问模块清单本身'],
            [self::askLessRule()."\n- 每个问题都必须满足：", '// 需要用户确认的问题，0~5 个，能不问就不问，不要问模块清单本身'],
            $text,
        );
    }

    public static function askLessRule(): string
    {
        $max = self::STUDIO_MAX_QUESTIONS;

        return "- 尽量少问：最多 {$max} 个，一个都没有必要问时 questions 给空数组。出题之前先逐条自查 ——\n"
            ."  客户的原话、补充说明、上传的附件、调研笔记、行业惯例里已经有答案，或者能合理推断出来的，一律不要问，\n"
            ."  直接按推断做，并在 thinking 里说一句你是怎么推断的。\n"
            .'- 每题必须有且至少有一个选项标 recommended=true，并在 why 里用一句话说明理由，让客户可以直接按推荐走；单选题只能标一个。'
            ."\n- 客户原话里已经说了做法的（例如「店名手打」「从门店档案选」），推荐答案必须和他说的一致，不能推荐相反的做法。";
    }

    public function user(array $context): string
    {
        $intent = trim((string) ($context['intent'] ?? ''));
        $extra = trim((string) ($context['supplement'] ?? ''));

        $text = <<<TEXT
客户的原始需求描述：
"""
{$intent}
"""
TEXT;

        if ($extra !== '') {
            $text .= "\n\n客户补充说明：\n\"\"\"\n{$extra}\n\"\"\"";
        }

        return $text."\n\n请完成需求澄清，输出 JSON。";
    }

    public function options(array $context): array
    {
        // 这一步要的是发散与业务常识，温度给高一点；输出量小，4k 够用
        return ['temperature' => 0.7, 'max_tokens' => 4096];
    }
}

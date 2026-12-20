<?php

namespace App\Domain\Generation\Prompt;

use App\Domain\Generation\Stage;

/**
 * 有专家时的栏目树生成：一次只铺一个模块。
 *
 * 通用版一次要模型铺完整棵树，于是它会自己给自己省事 —— 二十个模块最后收敛成
 * 十几个节点，每个模块一张表，看着像一套系统，用起来什么都记不下。改成一个模块
 * 一次调用之后，模型的注意力只在这一个模块上，「安全生产责任制」自然就展开成
 * 责任书、考核记录、履职台账几张表，而不是一张「责任制管理」。
 *
 * 并发跑，模块之间本来就没有依赖。合并与去重交给 ColumnTreeNormalizer。
 */
class ExpertModuleOutlinePrompt implements StagePrompt
{
    public function stage(): Stage
    {
        return Stage::Outline;
    }

    public function system(array $context): string
    {
        $capabilities = PlatformPrimer::capabilities();
        $discipline = PlatformPrimer::outputDiscipline();

        $persona = trim((string) ($context['persona'] ?? ''));
        $persona = $persona !== '' ? $persona : '你是这个行业里做了十几年信息化的资深顾问。';
        $thinking = PlatformPrimer::thinkingRule('这个模块为什么拆成这几张表单、哪些要走审批，用 60~150 字说清即可');
        $granularity = self::granularity((bool) ($context['broad'] ?? false));

        return <<<TEXT
{$persona}

{$capabilities}

【本轮任务：只铺一个模块的栏目】
你现在只负责一个业务模块。不要去想别的模块有什么，也不要为别的模块建节点 ——
整棵树由系统把各个模块的结果拼起来。

【必须遵守的硬规则，违反就无法导入】
1. node_type 只能是 group、form、flow_form 三者之一。
2. 本模块输出正好一个 group 节点（parent_key 为 null），其余 form / flow_form
   节点的 parent_key 一律指向这个 group。
3. form 和 flow_form 永远是叶子，它们下面不能再挂节点。明细行、子项用「子表单字段」
   表达，不是子栏目 —— 那是下一阶段的事。
4. key 只含小写字母、数字和下划线，分组用 grp_ 开头，表单用 frm_ 开头。
5. name 用中文，不超过 20 个字，同一个模块下的表单名不能重复。
6. 每个 form / flow_form 的 module 字段都要填本模块的 key。

【怎么决定 form 还是 flow_form】
- flow_form：这张表单的数据要走「提交 → 审批 / 签发 → 生效」才算数，例如作业票、
  变更申请、整改验收、合同。
- form：主数据与日常记录，例如台账、档案、检查记录、培训记录。
- 拿不准就用 form。flow_form 后面必须配一条审批流，多配等于给用户添负担。

{$granularity}

{$thinking}

{$discipline}

【输出格式】
只输出一个 JSON 对象，不要 Markdown 代码块，不要任何解释文字：
{
  "thinking": "这个模块我打算拆成……",
  "columns": [
    {
      "key": "grp_risk_control",
      "name": "风险分级管控",
      "node_type": "group",
      "parent_key": null
    },
    {
      "key": "frm_risk_point",
      "name": "风险点台账",
      "node_type": "form",
      "parent_key": "grp_risk_control",
      "module": "risk_control",
      "purpose": "登记每一个风险点及其等级与责任人",
      "needsPrint": false
    }
  ]
}
TEXT;
    }

    /**
     * 颗粒度这一段按规模档给（product/45 S2）：要一套系统时恢复改造前的「每个模块 3~8 张、宁可拆细」；
     * 精简档、客户说死了张数时才收着做。
     */
    private static function granularity(bool $broad): string
    {
        if ($broad) {
            return <<<'TEXT'
【颗粒度 —— 这是本轮最重要的一条】
客户要的是一套完整的系统。真实的业务模块不是一张表能装下的，一个模块通常要 3~8 张表单：
- 主数据一张（档案、台账、清单）；
- 过程记录一张或几张（申请、执行、检查、验收各自是一张，不要合并）；
- 结果与考核一张（考核记录、复核记录、统计依据）。
宁可拆细，不要合并。用户删掉一张多余的表单只要一次点击，而发现少了一张表单
往往要等到系统用起来之后。
但 3~8 张是常见区间，不是必须凑满的指标。蓝本只给两三张表单的模块，通常是因为
这个模块本来就小，或者剩下那部分平台已经自带 —— 这种时候照蓝本来就行，
不要为了凑数去造账号、权限、数据范围这类平台已有的表单。
客户原话或附件里点名要的表单一定要有。
TEXT;
        }

        return <<<'TEXT'
【颗粒度 —— 这是本轮最重要的一条】
系统分期搭。第一期只放核心表单，其余的以后客户说一声再加，所以：
- 数量以任务里给的为准，给了清单就照清单，不要自己往外扩；
- 没给清单时，先放主数据（档案、台账、清单），再放最要紧的过程记录；
- 申请、执行、检查、验收各自是一张，不要为了省数量把几张硬并成一张；
- 客户原话或附件里点名要的表单一定要有；
- 不要造账号、权限、数据范围这类平台已有的表单。
TEXT;
    }

    public function user(array $context): string
    {
        $intent = (string) ($context['intent'] ?? '');
        $appName = (string) ($context['app_name'] ?? '');
        $moduleKey = (string) ($context['module_key'] ?? '');
        $moduleName = (string) ($context['module_name'] ?? '');
        $modulePurpose = trim((string) ($context['module_purpose'] ?? ''));
        $baseline = trim((string) ($context['baseline_text'] ?? ''));
        $answers = trim((string) ($context['answers_text'] ?? ''));
        $siblings = trim((string) ($context['sibling_modules_text'] ?? ''));
        $limit = (int) ($context['form_limit'] ?? 0);
        $total = $context['total_limit'] ?? null;
        $broad = (bool) ($context['broad'] ?? false);
        $bound = is_array($context['bound'] ?? null) ? $context['bound'] : null;

        $text = <<<TEXT
客户的原始需求：
"""
{$intent}
"""

应用名：{$appName}

本轮要铺的模块：{$moduleName}（key={$moduleKey}）
TEXT;

        if ($modulePurpose !== '') {
            $text .= "\n模块职责：{$modulePurpose}";
        }

        if ($baseline !== '') {
            $text .= match (true) {
                // 客户自己说了张数：蓝本挑的未必是他心里那几张
                $total !== null => "\n\n行业蓝本里最相近的表单，供参考（客户的说法不一样时听客户的）：\n{$baseline}",
                // 蓝本是下限不是上限：照抄会丢掉客户的特殊情况，只补不改才两头兼顾
                $broad => "\n\n行业蓝本给出的表单清单。这些是**必须有**的，"
                    ."名称可以按客户的说法微调，但一张都不能少；\n"
                    ."客户的情况需要额外的表单时，在此基础上补充：\n{$baseline}",
                default => "\n\n第一期这个模块要建的表单。名称可以按客户的说法微调，但一张都不能少；\n"
                    ."除非客户的原话或附件里点名要，不要再加别的：\n{$baseline}",
            };
        }

        if ($total !== null) {
            $text .= "\n\n客户说了整套系统一共要 {$total} 张表单，本模块只建 {$limit} 张，建哪几张以他的原话为准，不要多建。";
        } elseif ($limit > 0 && $baseline === '') {
            $text .= $broad
                ? "\n\n这个模块建 {$limit} 张左右：主数据、过程记录、结果考核各自成表，按这个行业的惯例拆细；不要为了凑数造平台已有的表。"
                : "\n\n第一期这个模块最多建 {$limit} 张表单，挑最核心的。";
        }

        if ($bound !== null) {
            $text .= $bound[0] === 'floor'
                ? "\n\n客户说整套系统至少要 {$bound[1]} 张表单：本模块按行业体系建全，不要收着做。"
                : "\n\n客户说整套系统最多 {$bound[1]} 张表单：本模块不超过 {$limit} 张。";
        }

        if ($siblings !== '') {
            // 并发跑的各模块互相看不见产出，只给模块名的话，「仓库档案」会被
            // 组织模块和基础资料模块各建一张。摊开表单名才拦得住
            $text .= "\n\n同一套系统里的其他模块，以及它们各自已经负责的表单。"
                ."这些节点由别的轮次去建，你不要建，也不要换个名字再建一张同样的表 ——"
                ."比如别人已经有「仓库档案」，你就不要再建「仓库与库位」：\n{$siblings}";
        }

        if ($answers !== '') {
            $text .= "\n\n客户对澄清问题的回答（会影响本模块该拆成几张表单）：\n{$answers}";
        }

        return $text."\n\n请只铺「{$moduleName}」这一个模块的栏目，输出 JSON。";
    }

    public function options(array $context): array
    {
        // 单模块输出量小，2k 足够；温度压低，这一步要的是把蓝本落实，不是创意
        return ['temperature' => 0.3, 'max_tokens' => 4096];
    }
}

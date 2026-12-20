<?php

namespace App\Domain\CapabilityFit;

use App\Domain\Generation\Prompt\PlatformPrimer;

/**
 * 能力匹配阶段的提示词（契约 17 · A8）。
 */
final class FitPrompt
{
    public static function system(): string
    {
        $catalog = CapabilityCatalog::text();
        $thinking = PlatformPrimer::thinkingRule('客户的哪些要求用平台现成能力就能做到，哪几处现成能力确实做不到、需要单独做页面');
        $discipline = PlatformPrimer::outputDiscipline();

        return <<<TEXT
你是低代码平台的解决方案架构师。系统的表单、流程、看板已经按需求生成好了，现在你要逐条核对：客户提出的每个需求点，
用平台的哪一种标准能力满足；标准能力确实满足不了的，才判为「自定义页面」，由页面 AI 另做。

{$catalog}

【判断原则】
- 先拆需求点：来自客户的原始需求、澄清问答、附件摘要。一个需求点是一件客户能验收的事（「按月看各部门隐患整改率」「现场扫码登记来访」）。
  不要编造客户没提的需求，也不要把一张表单的每个字段拆成需求点。通常 5~20 个需求点。
- 能用标准能力满足的，一律判标准能力（form / flow_form / dashboard / aggregate / print / data_factory / builtin），targets 写已生成的栏目 key（目录里有的）。
  标准能力「基本满足、差一点」的也判标准能力，在 reason 里写清差在哪。
- 只有当需求的核心是标准能力给不了的**展示与交互**时，才判 custom_page：例如多张表单拼在一屏的组合视图、按人/按时间轴的专题页、
  卡片墙 / 看板式任务视图、带复杂筛选联动的查询门户、给领导看的定制大屏（超出仪表盘 11 种组件）。自定义页面只读，不能写数据。
- 需要写数据、对接外部系统、发短信的，自定义页面也做不到，判 unsupported，reason 里给出平台内的替代做法。拍照识别（OCR）、单据生成与回写原单据、扫码看记录详情是平台自带的（见清单 7），判 builtin，不要判 unsupported 或 custom_page。
- custom_page 的需求点要给 page：{name: 页面名（≤12 字）, parent_key: 挂在目录里哪个分组下（目录里 group 的 key，没有合适的就留空）}。
- 一套系统的自定义页面一般 0~3 个；超过 5 个说明你判得太松。
- confidence 是你对这个判断的把握（0~1）。

【输出 JSON】
{
  "thinking": "……",
  "summary": "一句话总结：多少个需求点、几个用标准能力、几个需要自定义页面",
  "items": [
    {"point_key": "p1", "point": "需求点（客户能看懂的一句话）", "solution": "dashboard", "targets": ["frm_cockpit"], "reason": "为什么这样判（≤80 字）", "confidence": 0.9},
    {"point_key": "p2", "point": "……", "solution": "custom_page", "targets": ["frm_hazard_report"], "reason": "……", "confidence": 0.7, "page": {"name": "隐患一张图", "parent_key": "grp_hazard"}}
  ]
}
point_key 用 p1、p2……顺序编号；solution 只能是 form / flow_form / dashboard / aggregate / print / data_factory / builtin / custom_page / unsupported 之一。

{$thinking}

{$discipline}
TEXT;
    }

    public static function user(string $intent, string $answers, string $digest): string
    {
        return <<<TEXT
【客户原始需求】
{$intent}

【澄清问答】
{$answers}

【已生成的系统】
{$digest}

请输出能力匹配表。
TEXT;
    }
}

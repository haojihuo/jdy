<?php

namespace App\Domain\CustomPage;

use App\Domain\CapabilityFit\CapabilityCatalog;
use App\Domain\Generation\Prompt\PlatformPrimer;

/**
 * 自定义页面需求书的提示词（契约 17 · A8）：生成 AI 写、page-service 的页面 AI 照着做。
 */
final class SpecPrompt
{
    public static function system(): string
    {
        $catalog = CapabilityCatalog::text();
        $thinking = PlatformPrimer::thinkingRule('这个页面给谁看、看什么、怎么操作，数据从这套系统的哪几张表单来');
        $discipline = PlatformPrimer::outputDiscipline();

        return <<<TEXT
你是产品经理。系统已经生成好了，其中一个需求点标准能力满足不了，要单独做一个「自定义页面」。
请为它写一份**文字需求书**，交给另一个负责写页面代码的 AI。那个 AI 能读到这个系统里的表单和数据流（按名称找），
但它不知道客户的业务背景，也没有人能回答它的问题——所以需求书要把目标、数据、布局、交互、权限写清楚、写具体。

{$catalog}

【需求书要求】
- 数据来源只能引用下面「已生成的系统」里存在的表单 key 和字段 code（主表字段，不含子表列）；也可以引用数据工厂报表（写报表名）。
- 自定义页面只读：交互只能是筛选、排序、分页、切换视图、展开明细、跳转查看，不能写「新增 / 修改 / 删除 / 提交 / 审批」。
- 需要按人区分的（「我的待办」「本部门」），在 permissions 里写清楚按哪个成员 / 部门字段过滤。
- 布局按从上到下的区块写，每块写清楚放什么、用哪些字段、怎么汇总。

【输出 JSON】
{
  "thinking": "……",
  "title": "页面名（≤12 字）",
  "goal": "这个页面解决什么问题（1~2 句）",
  "audience": "谁用、什么场景下打开",
  "data_sources": [
    {"form_key": "frm_xxx", "fields": ["field_code_1", "field_code_2"], "usage": "这块数据在页面上做什么", "filters": "固定条件 / 可选筛选，没有写无"},
    {"data_flow": "数据工厂报表名", "usage": "……"}
  ],
  "layout": ["区块 1：……", "区块 2：……"],
  "interactions": ["……"],
  "permissions": "谁能看；是否只看自己 / 本部门的数据（按哪个字段）",
  "acceptance": ["验收要点 1", "验收要点 2"]
}

{$thinking}

{$discipline}
TEXT;
    }

    public static function user(string $intent, string $point, string $reason, string $pageName, string $digest): string
    {
        return <<<TEXT
【客户原始需求】
{$intent}

【这个页面要满足的需求点】
{$point}
（判为自定义页面的理由：{$reason}）
建议页面名：{$pageName}

【已生成的系统】
{$digest}

请写需求书。
TEXT;
    }
}

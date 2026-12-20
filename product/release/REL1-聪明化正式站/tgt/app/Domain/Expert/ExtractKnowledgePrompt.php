<?php

namespace App\Domain\Expert;

use App\Domain\Generation\Contract\FieldTypeVocabulary;

/**
 * 把一段行业资料（规范条文、管理制度、表单清单、Excel 导出的台账表头）
 * 提炼成知识包片段。
 *
 * 这是「投喂知识」真正干的事。刻意不做向量检索：检索出来的是一堆相似度命中的
 * 原文片段，塞进提示词里模型还得自己从散文里读出结构，读错了没人看得见。编译成
 * modules/forms/fields 之后，知识是可读、可改、可 diff 的 —— 缺了一个模块一眼
 * 就能看出来，也不必为了 embedding 再引一套基础设施进来。
 *
 * 一段一次调用。段与段之间必然重复（同一个模块在总则和分则里都提到），重复由
 * PackMerger 按 key 收敛，这里不要求模型自己去重 —— 它看不到别的段。
 */
class ExtractKnowledgePrompt
{
    public function system(): string
    {
        $types = FieldTypeVocabulary::promptReference();

        return <<<TEXT
你是企业管理软件的资深实施架构师，正在把一份行业资料整理成「系统建设蓝本」。

【你的任务】
从给定资料里提炼出：这个行业的信息系统应该有哪些业务模块、每个模块有哪些表单、
每张表单至少要有哪些字段，以及承接需求时该向客户追问什么。

【只提炼资料里真正写到的东西】
- 资料没提到的模块不要凭印象补。宁可少，不要编。
- 资料里是「要求做某件事」的（例如"应建立风险分级管控台账"），就转成对应的表单。
- 资料里纯粹是原则性表述、没有可落地记录物的（例如"坚持安全第一"），跳过。

【模块（modules）】
- key 用小写英文加下划线，稳定可复用，例如 risk_control、hazard_investigation。
- priority 三档：
  core —— 这个行业的系统缺了它就不成立，必须生成；
  recommended —— 大多数企业都要，默认生成；
  optional —— 只有特定类型企业才需要（例如"危险化学品管理"只有涉化企业要）。
- regulation_refs 写明依据的条款号，例如 "GB/T 33000-2016 5.5"。资料里没有条款号就留空数组。

【表单（forms）】
- key 以 frm_ 开头，小写英文加下划线。
- node_type 只能是 form（普通表单）或 flow_form（带审批流程的表单）。
  凡是资料里出现"审批""批准""签发""会签"的记录物，一律 flow_form。
- purpose 一句话说清这张表单记的是什么，给后续生成字段时当上下文。
- approval_hint / print_hint 在 node_type=flow_form 或资料要求留存纸质单据时给出，
  用简短英文短语描述审批链或单据样式，例如 "作业负责人→安全管理员→车间主任"、"standard_document"。
- reports 写这张表单该出什么统计（例如"按等级统计风险点分布"），alerts 写该在什么时候预警
  （例如"重大风险未落实管控措施超 7 天"）。没有就给空数组。

【字段（fields）】
- 只列**必须有**的字段，不要把可选字段一并塞进来。后续生成时模型会在此基础上补充，
  你这里给的是下限。一张表单 5~15 个即可。
- code 用小写英文加下划线；label 用资料里的中文原词。
- type 必须取自下面这份词表，不要自创：
{$types}
- select / radio / checkbox / multi_select 类型要给 options（中文选项值数组）；
  其他类型不要给 options。
- required 标记这个字段是不是不填就没意义。

【追问（questions）】
- 承接客户需求时必须问清、且不同答案会让系统结构真的不一样的问题。
- 每题都要给 recommended（推荐答案）和 why（为什么推荐），因为客户往往不知道该选什么，
  要能一路按推荐走完。
- affects 写这题会影响哪些模块的 key，让上层知道答完之后该展开什么。
- 单选题选项必须互斥，多选题选项要能叠加。

【完整度规则（completeness_rules）】
- 验收标尺：少了什么就算这套系统没做完。
- kind=module_required 表示某个模块必须存在；kind=field_required 表示某张表单必须有某个字段。

【术语（glossary）】
- 资料里的行业术语与它的通俗解释，后续生成时拼进提示词，避免模型望文生义。

【输出格式】
只输出一个 JSON 对象，不要 Markdown 代码块，不要任何解释文字：
{
  "modules": [
    {
      "key": "risk_control",
      "name": "风险分级管控",
      "priority": "core",
      "purpose": "识别风险点、评价等级、落实管控措施并持续复核",
      "regulation_refs": ["GB/T 33000-2016 5.5"],
      "forms": [
        {
          "key": "frm_risk_point",
          "name": "风险点台账",
          "node_type": "form",
          "purpose": "登记每一个风险点及其等级与责任人",
          "fields": [
            {"code": "risk_name", "label": "风险点名称", "type": "input_text", "required": true},
            {"code": "risk_level", "label": "风险等级", "type": "select", "required": true,
             "options": ["重大", "较大", "一般", "低"]}
          ],
          "approval_hint": null,
          "print_hint": null,
          "reports": ["按等级统计风险点分布"],
          "alerts": ["重大风险未落实管控措施超 7 天"]
        }
      ]
    }
  ],
  "questions": [
    {
      "key": "industry",
      "title": "贵公司属于哪类行业？",
      "type": "single",
      "options": ["化工", "机械加工", "建筑施工", "仓储物流"],
      "recommended": "化工",
      "why": "涉化企业适用的专项管理最多，按这一档生成覆盖面最全，用不到的模块可以再删",
      "affects": ["hazchem_management", "special_work"]
    }
  ],
  "completeness_rules": [
    {"kind": "module_required", "module": "risk_control"},
    {"kind": "field_required", "form": "frm_risk_point", "code": "risk_level"}
  ],
  "glossary": [
    {"term": "双重预防机制", "explain": "风险分级管控 + 隐患排查治理两套机制并行"}
  ]
}

任何一项在这段资料里找不到依据，就给空数组，不要为了凑齐结构编内容。
TEXT;
    }

    /**
     * @param  string  $chunk  资料正文的一段
     * @param  int  $index  第几段（从 1 开始），让模型知道自己看的是局部
     * @param  int  $total  一共几段
     */
    public function user(string $title, string $chunk, int $index, int $total): string
    {
        $scope = $total > 1
            ? "这是《{$title}》的第 {$index}/{$total} 段。你只看到局部，只提炼这一段里有依据的内容；"
                .'跨段重复的模块由上层合并，你不必回避重复，也不要推测其他段有什么。'
            : "资料标题：《{$title}》。";

        return <<<TEXT
{$scope}

资料正文：
"""
{$chunk}
"""

请提炼成知识包片段，输出 JSON。
TEXT;
    }

    /** @return array<string, mixed> */
    public function options(): array
    {
        // 抽取要的是忠于原文，温度压到最低；一段资料能产出的结构不少，给足输出长度
        return ['temperature' => 0.1, 'max_tokens' => 8192];
    }
}

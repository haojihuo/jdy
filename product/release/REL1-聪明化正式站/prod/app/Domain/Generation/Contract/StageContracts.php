<?php

namespace App\Domain\Generation\Contract;

use App\Domain\Generation\Stage;

/**
 * 各阶段的输出契约。
 *
 * 同一份定义两处用：拼进提示词告诉模型「必须长这样」，以及在解析前做一次
 * 结构性校验（顶层键是否齐全、类型是否对）。业务规则校验各阶段自己再做。
 */
class StageContracts
{
    /**
     * 写进提示词的输出格式说明。刻意用注释版 JSON 而不是标准 JSON Schema ——
     * 实测模型对带中文注释的样例更听话，也更省 token。
     */
    public static function outputSpec(Stage $stage): string
    {
        return match ($stage) {
            Stage::Clarify => <<<'SPEC'
{
  "thinking": "我理解您要做的是……",      // 必须是第一个键：面向客户的深度思考，100~300 字
  "domain": "crm",                       // 业务域英文短码：crm / erp / oa / hrm / scm / project / other
  "app": { "name": "客户关系管理" },      // 应用名称，中文，不超过 20 字
  "summary": "一句话说明这套系统解决什么问题",
  "modules": [                           // 建议的业务模块，6~12 个
    {
      "key": "customer",                 // 英文短码，小写下划线，全局唯一
      "name": "客户管理",                 // 中文名
      "description": "维护客户档案与联系人",
      "recommended": true,               // 是否默认勾选
      "needsApproval": false,            // 该模块是否通常需要审批
      "needsPrint": false                // 该模块是否通常需要打印单据
    }
  ],
  "questions": [                         // 需要用户确认的问题，3~6 个，不要问模块清单本身
    {
      "key": "sales_process",
      "title": "你们的销售流程包含哪些阶段？",
      "type": "multiple",                // single | multiple
      "required": true,
      "options": [
        { "key": "lead", "label": "线索", "recommended": true },
        { "key": "opportunity", "label": "商机", "recommended": true }
      ]
    }
  ]
}
SPEC,

            Stage::Outline => <<<'SPEC'
{
  "thinking": "这套系统我打算这样拆……",  // 必须是第一个键：面向客户的深度思考，100~300 字
  "app": { "name": "客户关系管理" },
  "columns": [                           // 扁平栏目列表，用 parent_key 表达层级
    {
      "key": "grp_customer",             // 蓝图内稳定唯一 key，分组用 grp_ 前缀
      "name": "客户管理",                 // 中文名，同级不可重复
      "node_type": "group",              // group（纯分组，不能承载表单）
      "parent_key": null                 // 顶层为 null
    },
    {
      "key": "frm_customer",             // 表单用 frm_ 前缀
      "name": "客户档案",
      "node_type": "form",               // form（普通表单）| flow_form（需要审批的表单）
      "parent_key": "grp_customer",      // 只能挂在 node_type=group 的节点下
      "module": "customer",              // 对应上一阶段的模块 key
      "purpose": "记录客户基础信息",
      "needsPrint": false                // 是否需要打印模板
    }
  ]
}
SPEC,

            Stage::Fields => <<<'SPEC'
{
  "title": "客户档案",                     // 表单标题
  "fields": [
    {
      "key": "customer_name",            // 英文语义键，小写下划线。服务端据此生成存储 code
      "label": "客户名称",                // 中文名
      "type": "input_text",              // 必须来自给定的类型清单
      "required": true,
      "description": "",                 // 字段说明，可省略
      "span": "1/3",                     // 1/3 | 1/2 | 2/3 | full，可省略用默认
      "options": [                        // 仅 radio/checkbox/select/multi_select 需要
        { "label": "重要客户", "value": "vip" }
      ],
      "options_from": {                   // 选项在用户附件的表格里时用它代替 options：只写引用，取值由系统完成
        "attachment_id": 12, "sheet": "Sheet1", "column": "部门名称"
      },
      "default": "重要客户",              // 可选：默认值。选择型填某个选项；日期当天写 "@now"；成员当前登录人写 "@me"；本部门写 "@dept"
      "semantic": "money",               // 仅 number 可选：money / percent，用于格式化
      "format": "YYYY-MM-DD",            // 仅 date_time 可选：YYYY-MM-DD 或 YYYY-MM-DD HH:mm
      "formula": "[qty] * [price]",      // 该算出来的字段才写。用 [字段key] 引用，见公式规则
      "relation": {                       // 仅 select_data 需要
        "targetFormKey": "frm_customer", // 目标表单的栏目 key
        "displayFields": ["客户名称"],
        "fillMappings": [ { "from": "phone", "to": "contact_phone" } ]
      },
      "children": [ /* 仅 subform 需要，结构同上，不可再嵌套 subform */ ]
    }
  ]
}
SPEC,

            Stage::Relations => <<<'SPEC'
{
  "relations": [
    {
      "fromFormKey": "frm_opportunity",  // 发起方表单栏目 key
      "fromFieldKey": "customer",        // 发起方 select_data 字段的 key
      "toFormKey": "frm_customer",       // 目标表单栏目 key
      "displayFields": ["客户名称"],      // 选择弹窗里展示的目标表单字段中文名
      "fillMappings": [                   // 选中后回填到本表单的字段
        { "fromFieldKey": "phone", "toFieldKey": "contact_phone" }
      ]
    }
  ]
}
SPEC,

            Stage::Artifacts => <<<'SPEC'
{
  "approval_flows": [
    {
      "columnKey": "frm_contract",       // 必须是 node_type=flow_form 的栏目
      "patternCode": "three_level",      // 从给定的审批骨架清单里选一个
      "params": {
        "amountFieldKey": "amount",      // 条件分叉依据的字段 key（须存在于该表单）
        "thresholds": [10000, 100000],
        "approverMode": "deptLeader",    // member | memberField | initiator | deptLeader
        "deptLeaderLevel": 1,
        "memberFieldKey": null,          // 第一负责人字段 key（owner_then_* 必填）
        "secondMemberFieldKey": null     // 第二人员字段 key（owner_then_safety 指安全管理员、dept_then_main 指主要负责人）
      }
    }
  ],
  "print_templates": [
    {
      "columnKey": "frm_contract",
      "patternCode": "standard_document",
      "name": "合同打印模板",
      "params": {
        "titleText": "销售合同",
        "headerFieldKeys": ["contract_no", "customer", "amount"],
        "subformFieldKey": "items",       // 需要展开成表格的子表单字段 key，可为 null
        "subformColumnKeys": ["sku", "qty", "price"],
        "footerFieldKeys": ["remark"]
      }
    }
  ],
  "data_flows": [                        // 数据工厂里的核心报表 / 预警流；没有行业版式时给空数组
    {
      "flowCode": "hazard_close_rate_by_dept",  // 从给定的数据流版式清单里选一个
      "columnKey": "frm_hazard_item",    // 这条流从哪张表单取数
      "name": "隐患整改闭环率",            // 数据流名称，可省略用版式默认名
      "params": {
        "slotFieldKeys": {                // 版式槽位对到这张表单里的字段 key，对得上的可以省略
          "dept": "owner_dept",
          "status": "status"
        }
      }
    }
  ]
}
SPEC,

            default => '{}',
        };
    }

    /**
     * 顶层结构校验。只管「形状」，不管业务规则。
     */
    public static function validateShape(Stage $stage, array $json): ValidationResult
    {
        $result = new ValidationResult;

        $requireArray = static function (string $key) use ($json, $result): void {
            if (! isset($json[$key]) || ! is_array($json[$key])) {
                $result->add(ValidationIssue::error(
                    'shape.missing_array',
                    "输出缺少数组字段 {$key}。",
                    $key,
                    "补齐顶层 {$key} 字段，且必须是数组。",
                ));
            }
        };

        match ($stage) {
            Stage::Clarify => (function () use ($requireArray, $json, $result): void {
                $requireArray('modules');
                $requireArray('questions');

                if (! is_string($json['domain'] ?? null) || trim((string) ($json['domain'] ?? '')) === '') {
                    $result->add(ValidationIssue::error(
                        'shape.missing_domain',
                        '输出缺少 domain 字段。',
                        'domain',
                        '给出业务域英文短码，如 crm。',
                    ));
                }
            })(),

            Stage::Outline => $requireArray('columns'),

            Stage::Fields => $requireArray('fields'),

            Stage::Relations => $requireArray('relations'),

            Stage::Artifacts => (function () use ($json, $result): void {
                // 三个都可以为空数组（有些系统确实不需要审批、打印或报表），但键必须存在
                foreach (['approval_flows', 'print_templates', 'data_flows'] as $key) {
                    if (array_key_exists($key, $json) && ! is_array($json[$key])) {
                        $result->add(ValidationIssue::error(
                            'shape.not_array',
                            "{$key} 必须是数组。",
                            $key,
                            "把 {$key} 改成数组；没有内容就给空数组 []。",
                        ));
                    }
                }
            })(),

            default => null,
        };

        return $result;
    }
}

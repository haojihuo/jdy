<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;

/**
 * AI 修改指令的输出契约。
 *
 * 刻意让模型输出「操作集」而不是「改完之后的完整蓝图」。理由是三条：
 *  1. 一次重写整份蓝图，模型会顺手把没让它改的地方也改掉（字段顺序、code、
 *     审批级数），用户完全无法预期；
 *  2. 操作集能逐条校验、逐条拒绝，哪一条越界就只驳那一条；
 *  3. 操作集能原样展示给用户看「这次改了什么」，也是撤回的语义单位。
 */
class ModifyOps
{
    /** 允许的操作名。不在这张表里的一律拒绝，不做模糊匹配 */
    public const ALLOWED = [
        // 栏目
        'add_group',
        'add_form',
        'rename_column',
        'move_column',
        'remove_column',
        // 字段
        'add_field',
        'update_field',
        'remove_field',
        'reorder_fields',
        'add_subform',
        // 审批流
        'set_pattern',
        'update_node_approver',
        'rename_node',
        'insert_node',
        'remove_node',
        // 打印模板
        'regenerate_print',
        // 数据工厂
        'regenerate_data_flow',
        'remove_data_flow',
        // AI 小工具挂载
        'bind_ai_tool',
        'unbind_ai_tool',
    ];

    /**
     * 写进提示词的输出格式说明。
     *
     * @param  bool  $aiTools  这个人此刻能不能挂 AI 小工具；不能时这两个操作一个字都不提，免得模型去许诺做不到的事
     */
    public static function outputSpec(bool $aiTools = true): string
    {
        $spec = self::fullSpec();

        return $aiTools ? $spec : (string) preg_replace('~,\s*// ---- AI 小工具.*?(?=\n  \]\n\})~su', '', $spec);
    }

    private static function fullSpec(): string
    {
        return <<<'SPEC'
{
  "reply": "一句话回应用户，说明你做了什么或为什么没法做（中文，不超过 120 字）",
  "needs_clarification": false,   // 指令太含糊、不知道要改哪个对象时置 true 并把问题写在 reply 里，ops 给空数组
  // 用户给了选区时，op 的目标必须落在选区内；为了让选区内的改动成立而必须连带改别处的，
  // 在那条 op 上加 "because": "原因"（如先给表单加人员字段再指定为审批人），否则会被驳回
  "ops": [
    // ---- 栏目 ----
    { "op": "add_group",     "key": "grp_new", "name": "新分组", "parentKey": null },
    { "op": "add_form",      "key": "frm_new", "name": "新表单", "nodeType": "form", "parentKey": "grp_new", "purpose": "这张表单记录什么", "needsPrint": false },
    { "op": "rename_column", "key": "frm_x", "name": "新名称" },
    { "op": "move_column",   "key": "frm_x", "parentKey": "grp_y" },
    { "op": "remove_column", "key": "frm_x" },

    // ---- 字段（formKey 必须是 form 或 flow_form 栏目的 key）----
    { "op": "update_field",  "formKey": "frm_x", "fieldId": "fld_3",
      "set": { "label": "新标签", "required": true, "readonly": false, "description": "说明",
               "type": "select", "options": [{ "label": "选项一" }], "span": "1/2",
               // 选项在用户附件的表格里时，用 options_from 代替 options（只写引用，取值由系统完成，不要自己抄）
               "options_from": { "attachment_id": 12, "sheet": "Sheet1", "column": "部门名称" },
               // 默认值：选择型填某个选项；日期当天 "@now"；成员当前登录人 "@me"；本部门 "@dept"
               "default": "选项一",
               "semantic": "money", "precision": 2,          // 仅 number
               "format": "YYYY-MM-DD HH:mm",                 // 仅 date_time
               "relation": { "targetFormKey": "frm_y", "displayFields": ["名称"] } } },   // 仅 select_data
    // set 里只写要改的键；add_field 的 field 也支持 options_from / default / semantic / format / relation
    // 下拉、单选、多选互换时原来的选项会保留，不用重写 options
    { "op": "add_field",     "formKey": "frm_x", "afterFieldId": "fld_3",
      "field": { "key": "safety_officer", "label": "安全管理员", "type": "member_picker", "required": true } },
    { "op": "add_subform",   "formKey": "frm_x",
      "field": { "key": "items", "label": "明细", "type": "subform",
                 "children": [ { "key": "sku", "label": "物料", "type": "input_text" } ] } },
    { "op": "remove_field",  "formKey": "frm_x", "fieldId": "fld_9" },
    { "op": "reorder_fields","formKey": "frm_x", "fieldIds": ["fld_2", "fld_1", "fld_3"] },

    // ---- 审批流（formKey 必须是 flow_form）----
    // 整条链要换一套走法时用 set_pattern，只动某一级时用下面三个
    { "op": "set_pattern",   "formKey": "frm_x", "patternCode": "owner_safety_leader",
      "params": { "memberFieldKey": "owner", "secondMemberFieldKey": "safety_officer", "deptLeaderLevel": 2 } },
    { "op": "update_node_approver", "formKey": "frm_x", "nodeId": "appr_2",
      "approver": { "mode": "deptLeader", "deptLeaderLevel": 2, "memberFieldCode": null, "strategy": "all" } },
    { "op": "rename_node",   "formKey": "frm_x", "nodeId": "appr_2", "name": "安全管理员会签" },
    { "op": "insert_node",   "formKey": "frm_x", "afterNodeId": "appr_1", "name": "安全管理员会签",
      "approver": { "mode": "memberField", "memberFieldCode": "safety_officer", "strategy": "all" } },
    { "op": "remove_node",   "formKey": "frm_x", "nodeId": "appr_3" },

    // ---- 打印模板 ----
    { "op": "regenerate_print", "formKey": "frm_x", "patternCode": "standard_document",
      "params": { "titleText": "作业票", "headerFieldKeys": ["ticket_no"], "subformFieldKey": null, "footerFieldKeys": [] } },

    // ---- 数据工厂（一条数据流按 flowCode 唯一，重新生成即覆盖）----
    // formKey 只在要换数据源表单时才给，不给就沿用这条流现在指的那张
    { "op": "regenerate_data_flow", "flowCode": "hazard_close_rate_by_dept",
      "name": "隐患整改闭环率", "schedule": "daily_1",
      "params": { "slotFieldKeys": { "dept": "owner_dept", "status": "status" } } },
    { "op": "remove_data_flow", "flowCode": "hazard_close_rate_by_dept" },

    // ---- AI 小工具（toolId 只能取「可用的 AI 小工具」清单里的）----
    // hostFieldId：承载主入参的字段（图片工具 = 图片字段），表单里已有就一定填它的 id；
    //              给 null 时系统先按 hostLabel 找同名字段，找不到才新建
    // inputs：其它入参从哪个字段取（key = 入参 key，值 = fieldId），选填入参可省
    // outputs：不给 = 全部出参都回填，目标字段按名字匹配、匹配不到就按出参类型新建；
    //          给了就只回填列出的：targetFieldId 为 null 时先按出参名找同名字段，没有才新建
    { "op": "bind_ai_tool", "formKey": "frm_x", "toolId": 3, "trigger": "auto_on_upload",
      "hostFieldId": null, "hostLabel": "铭牌照片",
      "inputs": { "hint": "fld_2" },
      "outputs": [ { "paramKey": "device_name", "targetFieldId": "fld_3" }, { "paramKey": "model", "targetFieldId": null } ] },
    { "op": "unbind_ai_tool", "formKey": "frm_x", "fieldId": "fld_5", "toolId": 3 }
  ]
}
SPEC;
    }

    /** 顶层形状校验：只看是不是一组认识的操作，业务合法性交给 BlueprintPatcher */
    public static function validateShape(array $json): ValidationResult
    {
        $result = new ValidationResult;

        if (! array_key_exists('ops', $json) || ! is_array($json['ops'])) {
            $result->add(ValidationIssue::error(
                'modify.missing_ops',
                '输出缺少 ops 数组。',
                'ops',
                '补齐顶层 ops 字段；确实什么都不用改就给空数组 []，并在 reply 里说明原因。',
            ));

            return $result;
        }

        foreach ($json['ops'] as $index => $op) {
            $path = 'ops.'.$index;

            if (! is_array($op)) {
                $result->add(ValidationIssue::error('modify.op_not_object', '每一条操作都必须是对象。', $path));

                continue;
            }

            $name = is_string($op['op'] ?? null) ? $op['op'] : '';

            if (! in_array($name, self::ALLOWED, true)) {
                $result->add(ValidationIssue::error(
                    'modify.unknown_op',
                    "操作 {$name} 不在允许的清单里。",
                    $path,
                    'op 只能取这些值：'.implode('、', array_diff(self::ALLOWED, ['bind_ai_tool', 'unbind_ai_tool'])).'。',
                ));
            }
        }

        return $result;
    }
}

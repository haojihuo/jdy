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
        'move_node',
        'set_node_fields',
        'set_node_rollback',
        'convert_to_flow',
        // 打印模板
        'regenerate_print',
        // 数据工厂
        'regenerate_data_flow',
        'remove_data_flow',
        // AI 小工具挂载
        'bind_ai_tool',
        'unbind_ai_tool',
        // ---- W3：表单 / 审批 / 打印聪明化（实现在 Modify/Ops/）----
        ...Ops\FormOps::OPS,
        ...Ops\ApprovalOps::OPS,
        ...Ops\PrintOps::OPS,
        // ---- W2：统计报表聪明化（实现在 Modify/Ops/ReportOps）----
        ...Ops\ReportOps::OPS,
        // ---- W1：驾驶舱 / 看板（实现在 Modify/Ops/DashboardOps.php）----
        ...Ops\DashboardOps::OPS,
        // ---- R2：单据生成规则（实现在 Modify/Ops/DocRuleOps.php）----
        ...Ops\DocRuleOps::OPS,
    ];

    /**
     * 写进提示词的输出格式说明。
     *
     * @param  bool  $aiTools  这个人此刻能不能挂 AI 小工具；不能时这两个操作一个字都不提，免得模型去许诺做不到的事
     */
    public static function outputSpec(bool $aiTools = true): string
    {
        $spec = self::fullSpec();
        // W3：表单公式 / 编号 / 带出、审批条件 / 抄送 / 签名、打印小改，放在 AI 小工具前面
        $spec = str_replace('    // ---- AI 小工具', Ops\FormOps::SPEC."\n".Ops\ApprovalOps::SPEC."\n".Ops\PrintOps::SPEC."\n\n    // ---- AI 小工具", $spec);
        // W2：统计报表（set_report）接在数据工厂那一段后面
        $spec = str_replace('    { "op": "remove_data_flow", "flowCode": "hazard_close_rate_by_dept" },', '    { "op": "remove_data_flow", "flowCode": "hazard_close_rate_by_dept" },'."\n".Ops\ReportOps::SPEC, $spec);
        // W1：看板操作也放在 AI 小工具前面（AI 小工具那段在没权限时整段裁掉，看板不能跟着被裁）
        $spec = str_replace('    // ---- AI 小工具', Ops\DashboardOps::SPEC."\n\n    // ---- AI 小工具", $spec);
        // R2：单据生成规则也放在 AI 小工具前面
        $spec = str_replace('    // ---- AI 小工具', Ops\DocRuleOps::SPEC."\n\n    // ---- AI 小工具", $spec);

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
               "voiceInput": true,                           // 仅 input_text / textarea：填表时可以说话转文字（语音输入），false 关掉
               "relation": { "targetFormKey": "frm_y", "displayFields": ["名称"] } } },   // 仅 select_data
    // set 里只写要改的键；add_field 的 field 也支持 options_from / default / semantic / format / relation / voiceInput
    // 下拉、单选、多选互换时原来的选项会保留，不用重写 options
    { "op": "add_field",     "formKey": "frm_x", "afterFieldId": "fld_3",
      "field": { "key": "safety_officer", "label": "安全管理员", "type": "member_picker", "required": true } },
    // 往已有的明细（子表）里加一列：写 parentFieldId；不要再建一个同名明细
    { "op": "add_field",     "formKey": "frm_x", "parentFieldId": "fld_8",
      "field": { "key": "photo", "label": "现场照片", "type": "image_upload", "required": true } },
    // 同一批里 add_form 新建的表单可以直接 add_field，字段生成时会带上
    // 「手机上一页太长 / 想折叠 / 分页」：平台没有折叠、分页、分步填写的属性，不要编 collapse / mobileLayout 之类的 set。
    //   能做的：reorder_fields 把常填的挪前；add_field type=divider 分段；不常用的 required=false 或 visible=false。
    // 「先分派后整改」「整改完要复查」：插步骤的同时用 set_node_fields 给每一步设可填项
    //   （分派填负责人和期限，整改填整改说明和照片，复查填复查结论）；程序也会按步骤名补上。
    // 选择型字段必须给真实选项，不许留「选项1 / 选项2」「待补充…」；用户没说就按行业或已有数据推荐一组
    // 不许用手填项冒充平台能力：「已提醒 / 未提醒」不是提醒，手填的排名表不是统计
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
    // insert_node 放最前面写 "position": "first"，放某一步前面写 beforeNodeId（不写锚点放最后）
    // 锚点可以是条件分支里的步骤：新步骤放进那个分支（「超过 8000 的先店长再老板」= beforeNodeId 写分支里「老板审批」的 id）
    { "op": "insert_node",   "formKey": "frm_x", "position": "first", "name": "区域经理分派",
      "approver": { "mode": "memberField", "memberFieldCode": "region_manager", "strategy": "all" } },
    // 调整先后：position 取 first / last，或给 beforeNodeId / afterNodeId
    { "op": "move_node",     "formKey": "frm_x", "nodeId": "appr_4", "beforeNodeId": "appr_3" },
    // 某一步审批人能填哪几项：editable 这一步能填，readonly 只能看，hidden 看不到；没列的保持原样
    { "op": "set_node_fields", "formKey": "frm_x", "nodeId": "appr_2",
      "fields": [ { "fieldId": "fld_7", "visibility": "editable" }, { "fieldId": "fld_9", "visibility": "hidden" } ] },
    // 没弄好退回重做：scope 取 prev（退回上一步）或 all_before（之前任一步）
    { "op": "set_node_rollback", "formKey": "frm_x", "nodeId": "appr_3", "enabled": true, "scope": "prev" },
    // 普通单据改成要审批的单据（只在系统还没发布时能做；改完用 set_pattern / insert_node 细调）
    { "op": "convert_to_flow", "formKey": "frm_y", "patternCode": "single_approver", "params": {} },
    // 删步骤、删表、删字段、整条换骨架都会丢东西，系统会先让用户确认；只动一两步时用上面这几个，别用 set_pattern 整条换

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

    /**
     * 复测 F6 · G1：模型偶尔把操作名写在别的键里（type / action / operation），或者写成 {"update_field": {...}}。
     * 以前整批打回重出一轮（会话 65 一次修改两轮修复，多花 18 点）；能认出来的这里就地改正，认不出的照旧打回。
     *
     * @param  array<int, mixed>  $ops
     * @return array<int, mixed>
     */
    /**
     * 复测 F7 · R1：模型把整份回答 {reply, ops} 当成 ops 里的一项（日志 op_unrecognised keys=[reply, ops]），
     * 或者 ops 里套 ops、整份 JSON / ops 写成字符串。先把外壳拆平，再按操作名就地改正。
     * 里层的 reply / needs_clarification 只在外层没写时才用。
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    public static function normalizeEnvelope(array $json): array
    {
        // 外壳：{"result": {...}} / {"data": {...}} / {"response": {...}}
        if (! array_key_exists('ops', $json)) {
            foreach (['result', 'data', 'response', 'output', 'answer'] as $k) {
                $inner = self::decoded($json[$k] ?? null);

                if (is_array($inner) && array_key_exists('ops', $inner)) {
                    $json = $inner + array_diff_key($json, [$k => true]);

                    break;
                }
            }
        }
        $ops = self::decoded($json['ops'] ?? null);

        if (! is_array($ops)) {
            return $json;
        }
        // ops 本身是一份 {reply, ops}
        if (! array_is_list($ops) && array_key_exists('ops', $ops) && ! isset($ops['op'])) {
            $ops = [$ops];
        } elseif (! array_is_list($ops) && isset($ops['op'])) {
            $ops = [$ops];
        }

        $nested = [];
        $json['ops'] = self::flatten(array_values($ops), $nested, 0);

        foreach ($nested as $env) {
            if (trim((string) ($json['reply'] ?? '')) === '' && is_string($env['reply'] ?? null) && trim($env['reply']) !== '') {
                $json['reply'] = $env['reply'];
            }
            if (! array_key_exists('needs_clarification', $json) && array_key_exists('needs_clarification', $env)) {
                $json['needs_clarification'] = (bool) $env['needs_clarification'];
            }
        }
        $json['ops'] = self::normalizeOps($json['ops']);

        return $json;
    }

    /**
     * @param  list<mixed>  $ops
     * @param  list<array<string, mixed>>  $nested  拆出来的里层外壳（取 reply 用）
     * @return list<mixed>
     */
    private static function flatten(array $ops, array &$nested, int $depth): array
    {
        $out = [];

        foreach ($ops as $op) {
            $op = self::decoded($op);

            if ($depth < 4 && is_array($op) && array_is_list($op)) {
                // ops 里套了一个数组
                $out = [...$out, ...self::flatten($op, $nested, $depth + 1)];

                continue;
            }
            if ($depth < 4 && is_array($op) && ! isset($op['op']) && array_key_exists('ops', $op)) {
                // 整份 {reply, ops, needs_clarification} 被当成一项
                $nested[] = $op;
                $inner = self::decoded($op['ops']);
                $out = [...$out, ...(is_array($inner) ? self::flatten(array_is_list($inner) ? $inner : [$inner], $nested, $depth + 1) : [])];

                continue;
            }
            $out[] = $op;
        }

        return $out;
    }

    /** 字符串形式的 JSON 解出来；别的原样返回 */
    private static function decoded(mixed $v): mixed
    {
        if (! is_string($v)) {
            return $v;
        }
        $t = trim($v);

        if ($t === '' || ! in_array($t[0], ['{', '['], true)) {
            return $v;
        }
        $d = json_decode($t, true);

        return is_array($d) ? $d : $v;
    }

    public static function normalizeOps(array $ops): array
    {
        $nested = [];
        $ops = self::flatten(array_values($ops), $nested, 0);

        foreach ($ops as $i => $op) {
            if (! is_array($op) || (is_string($op['op'] ?? null) && in_array($op['op'], self::ALLOWED, true))) {
                continue;
            }
            foreach (['type', 'action', 'operation', 'op_type', 'opType', 'kind', 'name', 'cmd'] as $key) {
                if (is_string($op[$key] ?? null) && in_array($op[$key], self::ALLOWED, true)) {
                    $ops[$i] = ['op' => $op[$key]] + array_diff_key($op, [$key => true, 'op' => true]);

                    continue 2;
                }
            }
            if (count($op) === 1 && is_string($k = array_key_first($op)) && in_array($k, self::ALLOWED, true) && is_array($op[$k])) {
                $ops[$i] = ['op' => $k] + $op[$k];

                continue;
            }
            \Illuminate\Support\Facades\Log::info('ai.modify.op_unrecognised', ['keys' => array_slice(array_keys($op), 0, 8), 'op' => is_scalar($op['op'] ?? null) ? mb_substr((string) $op['op'], 0, 40) : gettype($op['op'] ?? null)]);
        }

        return $ops;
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

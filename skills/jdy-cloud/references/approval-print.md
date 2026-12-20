# 审批流与打印模板

## 审批流（workflow-service，网关 `/api/v1/approval-flows`）

审批流挂在 `flow_form` 栏目上；一个栏目可有多个版本，同一时间只有一个 `active`。

```bash
python scripts/jdy.py approval list 2 11            # 全部版本
python scripts/jdy.py approval current 2 11         # 当前生效（或最新草稿）
python scripts/jdy.py approval get 5 --system-id 2
python scripts/jdy.py approval simple 2 11 --name "主管审批" --approver dept-leader --enable
python scripts/jdy.py approval save 2 11 --file assets/approval-flow.example.json --enable
python scripts/jdy.py approval enable 5 --system-id 2
python scripts/jdy.py approval version 2 11 [--copy-from 5]   # 基于已有版本再开一版
python scripts/jdy.py approval delete 5 --system-id 2
```

### `approval simple` 的审批人来源

| `--approver` | 说明 | 额外参数 |
|---|---|---|
| `dept-leader`（默认） | 发起人所在部门负责人 | `--level 1` 层级（1=直属） |
| `members` | 指定成员 | `--members 2,5`（iam_user_id） |
| `initiator` | 发起人本人 | |
| `member-field` | 表单里的成员字段 | `--member-field <字段 id>` |

`--strategy all|any|sequence`：会签 / 或签 / 依次。
workflow-service 只实现这四种来源，`role`（按角色）会在启用时被拒绝。
启用前校验：成员模式必须有人；dept-leader 必须 level>0；否则 422「还没有配置审批人」。

### 完整审批流 JSON（`approval save`）

```json
{
  "nodes": [
    {
      "id": "appr_1", "type": "approval", "name": "部门审批",
      "approver": {"mode": "deptLeader", "deptLeaderLevel": 1, "members": [], "roles": [],
                   "memberFieldId": "", "memberFieldLabel": "", "memberFieldMulti": false, "strategy": "all"},
      "cc": {"mode": "member", "members": [], "roles": [], "memberFieldId": "", "memberFieldLabel": "", "memberFieldMulti": false},
      "fields": [], "buttons": {}, "signature": {},
      "advanced": {"emptyPolicy": "skip"}
    },
    {
      "id": "cond_1", "type": "condition", "name": "金额判断",
      "branches": [
        {"id": "br_1", "name": "大于 1 万",
         "condition": {"logic": "all", "rules": [{"id": "r1", "fieldId": "f2", "operator": "gt", "value": "10000"}]},
         "children": [{"id": "appr_2", "type": "approval", "name": "总经理审批",
                       "approver": {"mode": "member", "members": [{"id": "1", "name": ""}], "strategy": "all"},
                       "cc": {"mode": "member", "members": []}, "fields": [], "buttons": {}, "signature": {},
                       "advanced": {"emptyPolicy": "skip"}}]},
        {"id": "br_2", "name": "其它", "isDefault": true, "children": []}
      ]
    }
  ],
  "settings": {"revokeRule": "before_approve"}
}
```

- 条件分支：`branches[].condition = {logic: all|any, rules: [{fieldId, operator, value, value2?, includeEmpty?, isSubfield?}]}`，
  子节点放 `children`；必须有一条 `isDefault: true` 的兜底分支，否则无匹配时实例报错。
  `operator`：`eq` `ne` `gt` `gte` `lt` `lte` `between`(value/value2) `contains` `notContains` `in` `notIn`。`fieldId` 用字段的 `code`。
- `approver.mode`：`member` / `memberField` / `initiator` / `deptLeader`（注意是 `member` 不是 `members`）。
- `members[].id` 是字符串形式的 iam_user_id。
- `advanced.emptyPolicy`：审批人为空时 `skip` 跳过 / `admin` 转管理员 / `members` 指定兜底人（`emptyPolicyMembers`）。
- `settings.revokeRule`：`before_approve` 首节点审批前可撤回 / `any` 任意时刻 / `never`。
- 节点 `id` 任意唯一字符串即可。

### 运行时（待办 / 处理）

```bash
python scripts/jdy.py approval todo [--system-id 2] [--status pending|done|cancelled|all] [--task-type approve|cc|resubmit]
python scripts/jdy.py approval mine [--system-id 2] [--status ...]
python scripts/jdy.py approval instance 12 --system-id 2
python scripts/jdy.py approval act 33 --system-id 2 --do approve --comment "同意"
python scripts/jdy.py approval act 33 --system-id 2 --do reject --comment "不同意"
python scripts/jdy.py approval act 33 --system-id 2 --do transfer --assignee 5
python scripts/jdy.py approval act 33 --system-id 2 --do addsign --assignees 5,6 --set sign_mode=after
python scripts/jdy.py approval act 33 --system-id 2 --do rollback --target-node appr_1
python scripts/jdy.py approval revoke 12 --system-id 2 --comment "撤回"
```

不指定 `--system-id` 时脚本会查当前用户可访问的全部系统。
`flow_form` 上 `data create` 即发起审批：返回体 `approval` 字段带实例信息；发起人就是审批人时会自动通过。
5174 上 flow_form 首次提交偶尔会 nginx 504，但实例通常已创建，用 `approval mine` 核对。

## 打印模板（print-service，网关 `/api/v1/print-templates`）

```bash
python scripts/jdy.py print list 2 10
python scripts/jdy.py print get 1 --system-id 2
python scripts/jdy.py print presets                       # 12 个行业预设单据（采购/销售/库存/生产/财务）
python scripts/jdy.py print quick 2 10 --name "设备台账打印" --title "设备台账单" [--fields "设备名称:f1,数量:f2"] [--default]
python scripts/jdy.py print create 2 10 --name "自定义" --file tpl.json
python scripts/jdy.py print update 1 --system-id 2 --name "自定义" --file tpl.json
python scripts/jdy.py print default 1 --system-id 2
python scripts/jdy.py print delete 1 --system-id 2
```

`print quick` 不给 `--fields` 时读取该栏目最新表单定义的主表字段（跳过分割线 / 子表单 / 标签页），生成：
第 1 行标题（A1:F1 合并），从第 3 行起每行两组「标签 | 值」，值单元格绑定字段 `{"type":"field","fieldCode":"f1","fieldLabel":"设备名称"}`。

模板 `data` 结构（前端设计器 TemplateData）：

```json
{
  "cells": [[{"value": "", "style": {}, "merge": null, "binding": null}, ...] ...],   // 50 行 × 20 列
  "rowHeights": [28, ...], "colWidths": [108, ...],
  "merges": [{"r1": 0, "c1": 0, "r2": 0, "c2": 5}],
  "printOptions": {"backgroundEnabled": false, "watermarkEnabled": false, "watermarkText": "内部资料",
                   "watermarkOpacity": 20, "watermarkAngle": -30, "heightMode": "fixed",
                   "repeatHeader": false, "printPurpose": "document"},
  "paper": {"type": "A4", "orientation": "portrait", "margins": {"top": 19.1, "bottom": 19.1, "left": 17.8, "right": 17.8}, "zoom": 1},
  "repeatRows": [], "subformRegions": []
}
```

- 合并：锚点格 `merge: {"rows": 1, "cols": 6}`，被合并格 `merge: {"parent": "0:0"}`（`行:列`，0 基），同时在 `merges` 里登记 `{r1,c1,r2,c2}`。
- 单元格样式：`bold / italic / underline / fontSize / color / fill / align(left|center|right)`。
- 绑定类型：`field`（表单字段）、`system`（系统变量：打印时间、打印人等）、`formula`、`qrcode`、`staticImage`。
- 子表单区域用 `subformRegions`（SubformRegionV2），复杂版式建议让用户在设计器里调整。

# 搭建：系统 → 栏目 → 表单定义 → 发布 → 页面

## 概念

- **系统（system app）**：一套业务应用，如「设备管理」。`system_id` 贯穿所有后续命令。
- **栏目（column）**：系统内的树形节点。`node_type`：
  - `group` 分组（只做目录，不承载数据）
  - `form` 普通表单（录入数据）
  - `flow_form` 审批表单（录入即发起审批，需要配审批流）
  - `dashboard` 仪表盘页
  - `aggregate` 聚合表页
- **表单定义（definition）**：一个栏目的字段 schema，保存在表单引擎，`definition_id` 随每次保存递增版本。
- **发布（publish）**：把栏目和某个 `definition_id` 绑定并设置数据范围。**未发布的表单栏目在前端看不到、也不能录数据。**

## 命令

```bash
# 系统
python scripts/jdy.py system list [--accessible|--designable]
python scripts/jdy.py system create --name "设备管理" [--icon xxx]
python scripts/jdy.py system update 2 --name "设备管理2"
python scripts/jdy.py system delete 2                 # 有表单数据时 409，要先 data delete
python scripts/jdy.py system members 2                # 可见成员
python scripts/jdy.py system set-members 2 --users 2,5

# 栏目
python scripts/jdy.py column tree 2 [--visible]        # 树形（--visible 按当前用户授权裁剪）
python scripts/jdy.py column list 2                    # 扁平
python scripts/jdy.py column add 2 --type group --name "基础资料"
python scripts/jdy.py column add 2 --type form --name "设备台账" --parent-id 9
python scripts/jdy.py column rename 2 10 --name "设备台账(新)"
python scripts/jdy.py column move 2 10 --parent-id 9 [--prev-id 11] [--next-id 12]
python scripts/jdy.py column delete 2 10 / column restore 2 10
python scripts/jdy.py column publish-get 2 10          # 当前发布配置
python scripts/jdy.py column access 2 10               # 当前用户的有效数据权限
```

## 表单定义

### 方式一：字段 DSL（`form quick`）

```bash
python scripts/jdy.py form quick 2 10 --title "设备台账" \
  --fields "设备名称:input_text:required,数量:number,等级:select=高|中|低,负责人:member_picker,购入日期:date_time,备注:textarea" \
  --layout triple --publish --data-scope manage_all
```

DSL 语法：`标签:类型[:required][:code=xxx][=选项1|选项2|...]`，字段之间用英文逗号。
`code` 不写时自动 `f1, f2, ...`；写了就用你给的（英文/数字/下划线，用于数据录入的键）。
返回 `data.definition.id`（definition_id）和 `data.fields[].code`。

字段类型（`form types` 可查）：

| type | 中文 | 默认宽度 | 备注 |
|---|---|---|---|
| input_text | 单行文本 | 1/3 | |
| textarea | 多行文本 | full | |
| number | 数字 | 1/3 | specialSettings.precision 小数位 |
| date_time | 日期时间 | 1/3 | 默认 `YYYY-MM-DD` |
| date_range | 日期范围 | 1/2 | |
| radio / checkbox / select / multi_select | 单选 / 复选 / 下拉 / 下拉多选 | 1/3 | 支持 `=选项1\|选项2`，自动配色 |
| member_picker / member_multi | 成员单选 / 多选 | 1/3 | 值为 iam_user_id |
| department_picker / department_multi | 部门单选 / 多选 | 1/3 | 值为 dept_id |
| select_data | 选择数据（关联其它表单） | 1/3 | 需 `form define` 配 specialSettings |
| subform | 子表单 | full | 子字段用 `form define` 给 `parentId` |
| query | 查询 | full | |
| attachment / image_upload | 附件 / 图片 | 1/3 | |
| rich_text | 富文本 | full | |
| divider | 分割线 | full | 不承载数据 |
| serial_number | 流水号 | 1/3 | 自动编号 |
| tabs | 多标签页 | full | 布局容器 |

### 方式二：完整 schema（`form define`）

```bash
python scripts/jdy.py form define 2 10 --file assets/form-definition.example.json [--title "设备台账"]
```

文件结构（见 `assets/form-definition.example.json`）：

```json
{
  "formSchema": {"title": "...", "layoutMode": "triple", "hiddenFieldPolicy": "recompute_on_hidden",
                 "buttonConfig": {"submit": true, "draft": true}, "fieldCodeSeq": 3},
  "fieldSchema": [
    {"id": "field_x", "parentId": null, "order": 1, "code": "f1", "label": "设备名称", "type": "input_text",
     "typeLabel": "单行文本", "layoutSpan": "1/3", "effectiveSpan": "1/3", "layoutSpanCustomized": false,
     "required": true, "readonly": false, "visible": true, "description": null, "subformWidth": "standard",
     "tabId": null, "specialSettings": {"placeholder": "请输入", "maxLength": 50}}
  ],
  "runtimeState": {"selectedFieldId": null, "visibleFieldCount": 1}
}
```

只给 `fieldSchema` 时脚本会补 `formSchema`。保存后同样要 `column publish --definition-id <id>`。

### 查看现有定义

```bash
python scripts/jdy.py form get 2 10                 # 该栏目最新定义：data.definition.id + data.schema.fieldSchema
python scripts/jdy.py form get 2 10 --definition-id 6
python scripts/jdy.py form data-sources 2           # 可作为 select_data 来源的表单
```

## 发布

```bash
python scripts/jdy.py column publish 2 10 --definition-id 6 --data-scope manage_all --member-scope all
python scripts/jdy.py column publish 2 10 --definition-id 6 --data-scope manage_own --member-scope custom --users 2,5
python scripts/jdy.py column publish-all 2 [--force]   # 把所有有定义但没发布的 form/flow_form 一次发掉
```

`data_scope`：`add_only` 只能新增 | `manage_own` 管自己的 | `manage_dept` 管本部门 | `manage_all` 管全部。
`member_scope`：`all` 全员 | `custom` 指定 `iam_user_ids`。多条 scope 可用 `--json '{"scopes":[...]}'`。

## 页面（仪表盘 / 聚合表）

```bash
python scripts/jdy.py page get 2 12 --kind dashboard            # 草稿
python scripts/jdy.py page save 2 12 --kind dashboard --file dash.json   # body: 整个 schema 对象
python scripts/jdy.py page published 2 12 --kind dashboard
python scripts/jdy.py page query 2 12 --kind dashboard --json '{...}'    # 运行时查询
python scripts/jdy.py page flows 2 12                                     # 可用的数据工厂数据流
```

页面 schema 由前端设计器定义（widgets / layout），保存后也需要 `column publish --definition-id` 才对用户可见。
脚本不生成页面内容；AI 一键生成会连同仪表盘一起产出并发布。

## 推荐顺序与检查点

1. `system create` → 记 `SYSTEM_ID`
2. `column add --type group` → 记 `GROUP_ID`；`column add --type form/flow_form --parent-id GROUP_ID` → 记 `COLUMN_ID`
3. `form quick ... --publish` → 记 `DEFINITION_ID` 与字段 `code`
4. `flow_form` 栏目再 `approval simple ... --enable`
5. `print quick` 按需
6. `column tree --visible` 确认用户视角能看到

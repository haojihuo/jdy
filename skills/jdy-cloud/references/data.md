# 数据：表单实例与数据工厂

## 表单数据（forms-service，网关 `/api/v1/forms/instances`）

所有数据命令都要 `system_id column_id --definition-id`。`definition_id` 从 `column publish-get` 或 `form get` 取。

```bash
python scripts/jdy.py data create 2 10 --definition-id 6 --values '{"f1":"1号锅炉","f2":3,"f3":"高"}' [--draft]
python scripts/jdy.py data create 2 10 --definition-id 6 --file row.json           # 文件里直接是 {code: 值}，或 {root_values:{..}, subform_values:{..}}
python scripts/jdy.py data list   2 10 --definition-id 6 [--page 1 --per-page 20]
python scripts/jdy.py data query  2 10 --definition-id 6 --keyword 锅炉 [--json '{"filters":[...]}']
python scripts/jdy.py data detail 2 10 --definition-id 6 <instance_id>
python scripts/jdy.py data update 2 10 --definition-id 6 <instance_id> --values '{"f2":5}' [--submit]
python scripts/jdy.py data delete 2 10 --definition-id 6 <instance_id>
```

- `instance_id` = 返回体的 `mongo_instance_id`（24 位十六进制）。
- `root_values` 的键是字段 `code`；值类型：文本字符串、数字、日期 `"YYYY-MM-DD"` 或 `"YYYY-MM-DD HH:mm"`、
  单选/下拉给选项 label 字符串、多选给数组、成员给 iam_user_id（整数）、部门给 dept_id、`select_data` 给目标实例 id。
- 流水号（serial_number）不要传，服务端自动生成。
- `flow_form` 栏目 `data create` 会直接发起审批，返回 `approval` 字段。
- Windows PowerShell 下 JSON 里有空格时建议用 `--file`。

### 子表单

```bash
python scripts/jdy.py data subform-list   2 10 --definition-id 6 <instance_id> --field-id parts
python scripts/jdy.py data subform-add    2 10 --definition-id 6 <instance_id> --field-id parts --values '{"part_name":"配件A","part_qty":2}'
python scripts/jdy.py data subform-update 2 10 --definition-id 6 <instance_id> <line_id> --values '{"part_qty":3}'
python scripts/jdy.py data subform-delete 2 10 --definition-id 6 <instance_id> <line_id>
```

`--field-id` 是子表单字段的 **code**（如 `parts`），`line_id` 是 `subform-list` 返回的 `mongo_line_id`。
创建时一次带上子表行：`--file` 里给 `{"root_values": {...}, "subform_values": {"parts": [{"part_name": "滤芯", "part_qty": 2}]}}`。

## 数据工厂（datafactory-service，网关 `/api/v1/data-factory/*`）

数据工厂以「系统」为 app（接口里的 `app_id` 就是 `system_id`）。流程：
**登记数据集 → 保存数据流（input → 处理 → output）→ 发布（物化结果表）→ 运行 / 定时 → 看输出**。

```bash
python scripts/jdy.py flow cube-apps 2                      # 可作数据源的系统
python scripts/jdy.py flow cube-menus 2                     # 系统内可选表单栏目（selectable=true）
python scripts/jdy.py flow cube-fields 2 10                 # 某栏目的字段（field_code / field_type）
python scripts/jdy.py flow dataset-cube 2 10 --name "设备台账数据集"   # → data.source_code 如 cube_2_10
python scripts/jdy.py flow sources 2                        # 已登记数据源

python scripts/jdy.py flow save 2 --file flow.json          # 新建；再次保存同一条带 --flow-id
python scripts/jdy.py flow list 2 / flow quota 2 / flow get 2 17
python scripts/jdy.py flow publish 2 17                     # 建结果表并物化
python scripts/jdy.py flow run 2 17                         # 手动跑一次
python scripts/jdy.py flow logs 2 17
python scripts/jdy.py flow output 2 17 [--page 1 --per-page 50]
python scripts/jdy.py flow schedule 2 17 --preset daily_1   # every_5m|every_10m|every_30m|hourly|daily_1|daily_2|weekly_mon_1|custom(--cron)
python scripts/jdy.py flow schedule 2 17 --disable
python scripts/jdy.py flow delete 2 17                      # 连结果表一起删
```

### 数据流 JSON（`flow save`）

```json
{
  "flow_name": "设备台账同步",
  "nodes": [
    {"client_id": "n_in", "type": "input", "name": "设备台账", "pos_x": 100, "pos_y": 100,
     "config": {"dataset_code": "cube_2_10", "select_field_codes": ["f1", "f2", "f3"]}},
    {"client_id": "n_agg", "type": "aggregate", "name": "按等级汇总", "pos_x": 300, "pos_y": 100,
     "config": {"groups": [{"field_code": "f3", "field_name": "等级", "field_type": "string"}],
                "metrics": [{"field_code": "f2", "field_name": "数量", "agg": "sum", "alias": "数量合计"}]}},
    {"client_id": "n_out", "type": "output", "name": "输出", "pos_x": 500, "pos_y": 100,
     "config": {"output_dataset_name": "设备等级汇总"}}
  ],
  "edges": [
    {"from_client_id": "n_in", "to_client_id": "n_agg"},
    {"from_client_id": "n_agg", "to_client_id": "n_out"}
  ]
}
```

- 节点类型：`input` / `join` / `multi_join` / `union` / `aggregate` / `filter` / `field` / `row_filter` / `dedupe` / `output`。
- 最简单的流只要 `input → output`。
- `input.config.dataset_code` 必须是已登记的数据源 `source_code`；`select_field_codes` 不给则全字段。
- `output.config.output_dataset_name` 是结果数据集名（给仪表盘 / 聚合页用）。
- 已登记的数据源目前没有删除接口。
- 5174 上 `flow save` 偶尔 nginx 504 但已保存成功，用 `flow list` 核对。

### 把数据流接到页面

仪表盘 / 聚合页的数据来源是数据流输出：`page flows 2 12` 列出可用数据流，页面 schema 里引用其 `flow_id` / 输出表。
页面 schema 结构由前端设计器定义，脚本只负责保存（`page save`）与发布（`column publish`）。

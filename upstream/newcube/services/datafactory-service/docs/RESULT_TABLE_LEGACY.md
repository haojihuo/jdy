# 输出结果表（仅 `df_row` JSON）存量治理说明

在开启「服务端推导输出列」之前保存的数据流，物理表可能仅有 `id`、`df_row`（JSON）、`df_created_at`。若需在仪表盘 / 图表中按列聚合，可选用以下方式。

## D1：业务侧重新保存（表可删或空表）

1. 升级至包含推导列与宽表逻辑后的版本。
2. 在可接受 **清空或弃用旧表** 的前提下，为输出节点指定 **新的** `target_table_name`（或删除旧物理表后沿用原名重新保存，仅在环境允许时操作）。
3. 在画布上保存一次；服务端会在 `output_visible_fields` 为空时推导列并创建 **分列 + 可选 `df_row`** 的宽表。

**注意**：[`OutputResultTableProvisioner`](app/Services/Flow/OutputResultTableProvisioner.php) 对**已存在**的表默认不执行 `ALTER`，仅跳过建表；若表结构仍是仅 JSON，仅保存不会自动加列。

## D2：数据库只读视图（不能改业务表）

在列集合 **长期稳定** 的前提下，可为仅 `df_row` 的表建立视图，将固定键展开为列，供报表只读查询，例如：

```sql
CREATE OR REPLACE VIEW v_my_flow_output_flat AS
SELECT
  id,
  JSON_UNQUOTE(JSON_EXTRACT(df_row, '$.column_a')) AS column_a,
  JSON_UNQUOTE(JSON_EXTRACT(df_row, '$.column_b')) AS column_b,
  df_created_at
FROM df_rt_xxx;
```

键名需与实际 JSON 一致；中文或特殊键名须与落库时编码一致。

## D3：在线迁移（接受 ALTER 与回填）

1. 根据业务约定或从 `df_result_table_fields` / 样本 JSON 推断列清单。
2. 对物理表 `ALTER TABLE ... ADD COLUMN`（建议分批、先在副本验证）。
3. 使用 `UPDATE ... SET new_col = JSON_UNQUOTE(JSON_EXTRACT(df_row, '$.key'))` 批量回填；数据量大时按 `id` 分批执行。

执行前务必备份，并在低峰期操作。

## 新表默认行为（参考）

新建宽表在存在分列时，会额外包含可空的 `df_row`，与分列 **双写** 同一样例行，便于低代码读 JSON，同时 BI 可直接用分列。

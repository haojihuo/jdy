# AI 一键生成系统（仅 5174 测试环境）

网关路由 `/api/v1/ai-generator/*` → ai-service。现网 `mp.jdyclouds.com` 没有这组路由，脚本会返回 `AI_NOT_AVAILABLE`（退出码 5）。
先探测：`python scripts/jdy.py ai meta`（返回 `deepseek_configured`、阶段列表、字段类型）。

## 一键（推荐）

```bash
python scripts/jdy.py --timeout 180 ai auto "做一套设备点检：设备台账、日常点检记录（点检人、点检项、结果、异常描述）、异常处理单需要主管审批，要能打印点检记录" \
  --name "设备点检" [--expert-id 2] [--demo-data] [--verbose] [--max-wait 1800]
```

脚本做的事（工作台 studio 模式，全部后台回合 + 轮询）：

1. `POST sessions {intent_text, mode: studio, system_name}` → 会话 id
2. `POST sessions/{id}/clarify` 理解需求 → 等 `is_busy=false`
3. phase 仍是 `drafting` 时 `POST clarify/adopt-recommended {confirm:true}`（最多 3 轮，采用专家推荐答案）
4. phase=`clarified`：没有目录就 `POST outline`；若给了 `--name` 则 `PUT outline {app_name}` 改系统名；`POST confirm`
5. `POST pipeline/start` → 轮询 `GET pipeline/status` 到 `done`；phase=`needs_fix` 时 `POST pipeline/autofix`（最多 2 轮）
6. `POST publish {demo_data}` → 轮询 `GET import?kind=import` 到 `run.finished`
7. **导入只写表单定义不发布**：脚本随后 `column publish-all <system_app_id>` 把所有表单栏目发布出去（`--no-publish-forms` 跳过）

返回：`{session_id, system_app_id, run_status: succeeded|partially_succeeded|failed, errors, forms, log}`。
小系统 1～2 分钟，大系统 5～10 分钟。`--no-generate` 停在目录确认后（可先给用户看目录），`--no-publish` 停在生成完成不导入。

导入产物：目录栏目、表单定义（含字段 code）、审批流（已启用）、打印模板（默认）、跨表关联、以及按需的数据流和仪表盘（页面会被发布）。
生成的系统名以 `--name` 为准，不给则 AI 自拟。

## 分步（想看 / 改中间结果时）

```bash
python scripts/jdy.py ai new "需求描述" --name "系统名" --studio      # 新建会话（不带 --studio 为向导 wizard 模式）
python scripts/jdy.py ai get 5                                      # 会话状态：phase / stage / is_busy / turn / progress
python scripts/jdy.py ai clarify 5 [--supplement "补充说明"]          # 理解需求（异步）
python scripts/jdy.py ai clarify-get 5                              # 澄清问题 + 推荐答案 + 完整度
python scripts/jdy.py ai answer 5 --file answers.json               # 逐题回答 {answers:[{question_id, option_ids|text}]}
python scripts/jdy.py ai adopt 5                                    # 采用推荐答案并确认（--no-confirm 只采纳）
python scripts/jdy.py ai outline 5 / ai outline-get 5               # 规划 / 查看目录
python scripts/jdy.py ai outline-set 5 --file outline.json          # 改目录 {app_name?, columns:[{key,name,node_type,parent_key,purpose,needs_print}], confirm}
python scripts/jdy.py ai confirm 5                                  # 确认当前阶段（目录 → 待生成）
python scripts/jdy.py ai pipeline-start 5 / ai pipeline-status 5    # 生成字段 / 关联 / 审批流 / 打印 / 自检
python scripts/jdy.py ai fields-get 5 frm_xxx / ai fields-set 5 frm_xxx --file fields.json
python scripts/jdy.py ai publish 5 [--demo-data] → ai status 5 --kind import   # 发布并轮询
python scripts/jdy.py column publish-all <system_app_id>            # 发布表单栏目
python scripts/jdy.py ai sessions [--mode studio] / ai delete 5 / ai abandon 5
```

向导（wizard）模式是同步长请求：`clarify → answer → outline → fields → fields-confirm → relations → artifacts → artifacts-confirm → precheck → precheck-confirm → import`，
每步 POST 可能跑 1～3 分钟，用 `--timeout 300`。一键流程不走向导。

## 阶段与状态

| phase（studio） | 含义 |
|---|---|
| drafting | 还在澄清需求 |
| clarified | 需求确认，待规划目录 |
| outlined | 目录确认，待生成 |
| generating | 流水线运行中 |
| needs_fix | 自检发现问题，可 autofix |
| ready | 可发布 |
| published | 已导入企业（`target_system_app_id`） |
| archived | 已放弃 |

`progress.status`：`running` / `done` / `failed`；`turn.status` 为 `running` 时不要再发指令（会 409）。

## 常见情况

- `AI_NOT_AVAILABLE`：当前 base 不是 5174。
- 流水线 `failed`：脚本返回 `AI_PIPELINE_FAILED` 并带 `progress`，可 `ai pipeline-start` 重跑或 `ai abandon`。
- 发布 `partially_succeeded`：看 `errors[]`，通常是某个打印模板 / 数据流失败，系统本身已建好。
- 想把 AI 生成的系统删掉：先清各表单的 `data`（`data list` + `data delete`），再 `system delete`，最后 `ai delete <session>`。
- 同一企业重复生成会创建新系统，不会覆盖；`has_unpublished_changes=true` 时可 `ai publish` 做差异同步。

---
name: jdy-cloud
description: 通过津点云网关 REST 接口（/api/v1）替用户操作津点云低代码平台：创建/查看系统与栏目、定义表单字段并发布、配置审批流与打印模板、录入和查询表单数据、维护企业组织（企业/部门/成员/角色/管理员权限/菜单授权）、运维数据工厂数据流，以及在 5174 测试环境用 AI 一键生成整套系统。当用户提到「津点云」「jdy」「搭建系统/表单/栏目」「发布表单」「审批流」「打印模板」「企业成员/部门」「AI 生成系统」或给出 jdy-cloud.jdyclouds.com / mp.jdyclouds.com 的地址时使用。
allowed-tools: Bash Read
---

# 津点云操作技能（jdy-cloud）

一切操作都通过 `scripts/jdy.py`（Python 3.8+，仅标准库）调用网关 REST 接口完成。
每条命令输出 **一行 JSON**：成功 `{"ok":true,"status":..,"data":..}`，失败 `{"ok":false,"code":"..","message":".."}`。
把 `data` 里的 id 原样带到下一步，不要猜。

## 0. 先确认环境与身份

```bash
python scripts/jdy.py auth me
```

- 凭据只从环境变量读：`JDY_MOBILE`、`JDY_PASSWORD`、`JDY_COMPANY_ID`（可选，账号只有一家企业时自动选）。
- `JDY_BASE_URL` 默认 **5174 测试环境** `https://jdy-cloud.jdyclouds.com`；现网 `https://mp.jdyclouds.com` 必须由用户明确要求才切换，且现网没有 AI 生成能力。
- 没有凭据就停下来向用户要；**绝不**把密码、token 写进任何文件或回复。
- 报 `COMPANY_REQUIRED` 时，用返回的 `companies` 让用户选，再 `auth switch <company_id>`。
- 报 `SUBSCRIPTION_EXPIRED`（403）说明企业套餐到期或被平台锁定，只能读不能写，如实告知用户。

## 1. 搭建一套业务系统（最常用）

顺序固定：**系统 → 栏目 → 表单定义 → 发布 → （审批流 / 打印模板 / 看板）**。

```bash
# 1) 建系统
python scripts/jdy.py system create --name "设备管理"                # → data.id = SYSTEM_ID
# 2) 建栏目：group=分组  form=普通表单  flow_form=审批表单  dashboard=看板  aggregate=聚合表
python scripts/jdy.py column add SYSTEM_ID --type group --name "基础资料"              # → GROUP_ID
python scripts/jdy.py column add SYSTEM_ID --type form --name "设备台账" --parent-id GROUP_ID   # → COLUMN_ID
# 3) 用字段 DSL 一步定义并发布（推荐）
python scripts/jdy.py form quick SYSTEM_ID COLUMN_ID --title "设备台账" \
  --fields "设备名称:input_text:required,数量:number,等级:select=高|中|低,负责人:member_picker,购入日期:date_time" --publish
#    → data.definition.id = DEFINITION_ID；data.fields[].code 是录入数据时的键
```

字段 DSL：`标签:类型[:required][:code=xxx][=选项1|选项2]`，逗号分隔。类型列表见 `python scripts/jdy.py form types`，
常用：`input_text` `textarea` `number` `date_time` `date_range` `select` `multi_select` `radio` `checkbox`
`member_picker` `member_multi` `department_picker` `attachment` `image_upload` `serial_number` `subform`。
需要精细控制（子表单、公式、联动）时用 `form define --file schema.json`，结构见 `assets/form-definition.example.json`。

审批与打印（需要先有已发布的表单）：

```bash
python scripts/jdy.py approval simple SYSTEM_ID FLOW_COLUMN_ID --name "主管审批" --approver dept-leader --enable
#   --approver: dept-leader（默认，--level 1）| members --members 2,3 | initiator | member-field --member-field <字段id>
python scripts/jdy.py print quick SYSTEM_ID COLUMN_ID --name "设备台账打印" --default   # 按表单字段自动生成版式
```

细节与多节点/条件分支审批流 JSON 见 `references/build.md`、`references/approval-print.md`。

## 2. 录入 / 查询表单数据

```bash
python scripts/jdy.py data create SYSTEM_ID COLUMN_ID --definition-id DEFINITION_ID --values '{"f1":"1号锅炉","f2":3}'
python scripts/jdy.py data query  SYSTEM_ID COLUMN_ID --definition-id DEFINITION_ID --keyword 锅炉
python scripts/jdy.py data update SYSTEM_ID COLUMN_ID --definition-id DEFINITION_ID INSTANCE_ID --values '{"f2":5}'
```

`--values` 的键是字段 `code`（`form quick` 返回的 `fields[].code`，或 `form get` 里 `fieldSchema[].code`）。
数据工厂（数据流 / 定时 / 发布到 CUBE 菜单）见 `references/data.md`。

## 3. 企业与组织

```bash
python scripts/jdy.py org depts                       # 部门树（企业只有一个根部门）
python scripts/jdy.py org dept-add --name "质量部"     # 不给 --parent-id 时默认挂在根部门下
python scripts/jdy.py org member-add --mobile 139xxxx --name "张三" --dept-id DEPT_ID --level employee
python scripts/jdy.py org members --keyword 张
python scripts/jdy.py org create-enterprise --name "新企业" --code newco   # 用当前账号再开一家企业
```

管理员权限组、成员菜单授权（只对 employee 生效）、系统可见成员、角色：见 `references/org.md`。

## 4. AI 一键生成整套系统（仅 5174 测试环境）

```bash
python scripts/jdy.py ai meta                                      # 返回 AI_NOT_AVAILABLE 则当前环境不支持
python scripts/jdy.py --timeout 180 ai auto "做一套设备点检：设备台账、点检记录、异常处理（主管审批），要能打印点检单" --name "设备点检"
#   → data.system_app_id 即生成的系统；全程 3～10 分钟，命令会一直轮询直到发布完成
```

需要分步可控（看澄清问题、改目录、改字段）时用 `ai new / clarify / answer / outline / fields / confirm / pipeline-start / publish`，
见 `references/ai-generator.md`。

## 操作守则

- 删除系统、栏目、成员、企业数据等不可逆操作，先复述要删什么并得到用户确认。
- 批量加人、批量改权限前先列出清单让用户看一眼。
- 出错时把 `message` 原文告诉用户，并根据 `code` 处理：`AUTH_*` → 凭据问题；`HTTP_422` → 参数不符合业务规则，读 `detail.errors`；`HTTP_403` → 权限/套餐；`AI_NOT_AVAILABLE` → 换到 5174。
- 任何命令都可用 `raw METHOD /path --json '{..}'` 直接调未封装接口，接口清单见 `references/auth-and-env.md`。

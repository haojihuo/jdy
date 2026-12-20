# 首批平台自营商品（契约 product/15 MZ16，MD 包）

全部是平台自营：`owner_partner_id = 0`、`seller_partner_id = 1`、`sale_mode = RESALE`、副本模式（COPY）、免费或买断、`max_instances = 1`。
没有订阅商品（订阅开关默认关），没有服务商品，也没有伙伴商品。

## 文件

| 位置 | 用途 |
|---|---|
| `market-service/app/Modules/Seed/Data/first-batch.json` | 商品目录（唯一数据源）：编码、标题、类目、标签、SKU、价格、版本号、蓝图文件。随 market-service 部署 |
| `market-service/database/seeders/FirstBatchSeeder.php` | `db:seed` 时建 DRAFT 商品 + SKU + 类目标签 + 组合项（幂等，见下） |
| `market-service/app/Modules/Seed/Console/SeedFirstBatchCommand.php` | `php artisan market:seed-first-batch` |
| `server/seed/market/systems/<slug>.json` | 每个系统商品的**源系统蓝图**：角色、栏目、字段、审批节点、打印模板、看板、发布范围。是平台企业里搭源系统的说明书，也是回环脚本的输入 |
| `server/seed/market/loop/run-loop.php` | 回环：按蓝图搭系统 → 导出 → 机审 G1–G4 → 签名打包 → 验签 → 装进新企业 → 再导出比哈希 → 回滚 |

## 商品清单（14 个：13 个系统 + 1 个组合）

| 编码 | 标题 | 前台类目 | 定价 | 价格（元） | 包含对象 |
|---|---|---|---|---|---|
| com.platform.jxc | 进销存 | 进销存 / 库存仓储 | 买断 | 1999 | 商品档案、供应商、采购入库（两级审批 + 入库单）、销售出库（审批 + 出库单）、库存看板 |
| com.platform.crm | 客户管理 | 客户管理 / 线索与商机 | 买断 | 1599 | 客户档案、跟进记录、商机（审批 + 报备单）、销售看板 |
| com.platform.oa-approval | OA 审批 | 人事行政 / 考勤假期 | 免费 | 0 | 请假、出差、用印三个流程表单 + 打印 + 审批概览 |
| com.platform.hr-roster | 人事花名册 | 人事行政 / 招聘 | 买断 | 999 | 员工档案、转正、离职、人事看板 |
| com.platform.expense | 报销费控 | 财务费控 / 报销费控 | 买断 | 1299 | 费用预算、费用报销（含公式字段）、借款、费用看板 |
| com.platform.equipment-inspection | 设备巡检 | 生产制造 / 设备巡检 | 买断 | 1299 | 设备台账、巡检记录、报修单、设备看板 |
| com.platform.contract | 合同管理 | 客户管理 / 合同回款 | 买断 | 1599 | 相对方、合同审批（三级）、回款记录、合同看板 |
| com.platform.project | 项目管理 | 项目管理 / 任务协作 | 买断 | 1599 | 立项、任务、周报、项目看板 |
| com.platform.workorder | 售后工单 | 客户管理 / 线索与商机 | 买断 | 1299 | 客户档案、服务工单（派单 → 处理）、回访、工单看板 |
| com.platform.visitor | 访客登记 | 人事行政 / 资产与办公 | 免费 | 0 | 访客预约、到访签到、访客统计 |
| com.platform.asset | 固定资产 | 人事行政 / 资产与办公 | 买断 | 999 | 资产台账、领用、报废、资产看板 |
| com.platform.safety-hazard | 安全隐患排查 | 生产制造 / 质量管理 | 买断 | 1299 | 区域档案、隐患登记（两级审批 + 整改通知书）、整改验收、安全看板 |
| com.platform.purchase-request | 采购申请 | 进销存 / 采购 | 买断 | 699 | 采购申请（三级审批）、比价记录、采购看板 |
| com.platform.bundle-jxc-crm | 进销存 + 客户管理 组合 | 进销存、客户管理 | 买断 | 2899 | 同主人组合（SAME_OWNER）：jxc（核心）+ crm，单品合计 3598，折扣 19.4%（硬线 40%） |

价格是起步建议，上架前平台可在商品页改（种子不会覆盖改过的值）。

## 种子做什么、不做什么

- 做：建 DRAFT 商品（`source_type = platform`、`meta.seed` 记蓝图与源系统名）、标准版 SKU、前台类目与标签关联、组合项。
- 幂等：按编码判断；商品已存在就**一个字段都不改**，只补缺的 SKU、类目、标签、组合项（组合项一条都没有时才建）。重跑输出 `inserted=0`。
- 不做：不建版本、不打包、不提审、不上架。DRAFT 商品买家看不到（详情 404）。

## 命令

```
php artisan market:seed-first-batch --dry-run                    # 打印计划，不写库
php artisan market:seed-first-batch [--only=com.platform.jxc,…]  # 建 / 补（同 seeder）
php artisan market:seed-first-batch --package --map=map.json [--only=…] [--dry-run]
```

`--package`：对每个系统商品调 MB 的打包（`Listings::build` → installer `package_export`，带 G1–G4 机审），只产出 DRAFT 版本记录；
版本号已有记录的跳过（幂等）；组合跳过（没有安装包）。`map.json`：

```json
{ "com.platform.jxc": { "system_id": 123, "roles": [{"key": "role:warehouse", "name": "仓管员", "members": [45]}, {"key": "role:finance", "name": "财务", "members": [46]}], "version": "1.0.0" } }
```

`system_id` 是平台企业里的源系统；`roles` 把源系统审批 / 发布范围里用到的成员归到蓝图里的角色键（不归的话机审报成员泄漏，包里不会留源企业成员）。

## 部署后总控上架步骤（本轮未执行，不写线上库）

前置：
1. 26 / 27 已跑：market 迁移 + `db:seed`（FirstBatchSeeder 随之建好 14 个 DRAFT 商品）；installer 有 Ed25519 发布密钥（27 生成或导入）。
2. **平台企业里先有 13 个源系统**：按 `systems/<slug>.json` 搭（或 AI 生成后按蓝图校对）。蓝图里的角色要在平台企业里有对应成员，审批「按角色」节点指定这些成员。
   源系统里不要放真实业务数据、真实手机号 / 身份证（G3 个人信息扫描会进人审）。
3. 写 `map.json`（编码 → 源系统 id + 角色成员）。

执行：
1. `php artisan market:seed-first-batch --package --map=map.json --dry-run` 看计划；去掉 `--dry-run` 实跑。
2. 平台端「商品管理」看每个版本的打包报告（G1–G4 全 pass，G3 warn 要人看）。
3. 补商品素材（图标、截图、详情）后提审 → 平台审核工作台过机审 / 冒烟 / 人审 → 发布上架（双人按现有流程）。
4. 组合 `com.platform.bundle-jxc-crm` 在两个子商品上架后再提审上架。
5. 打开 `MARKET_ENABLED` 的顺序按 M3 §9.4（先自营商品上架，再开闸门 shadow）。

## 回环（/tmp）

```
php server/seed/market/loop/run-loop.php --kit=packages/jdy-tenant-kit [--only=jxc,crm] [--out=summary.json]
```

不连任何数据库与服务：源企业、目标企业都是 SQLite 内存库 + kit 的 EmulatedWriter（与 kit tests/Market 同一底座），签名密钥临时生成、跑完删除。
线上真实服务（forms Mongo、workflow、print 写口）的打包与安装在 installer 侧走，蓝图回环只证明「蓝图 → 包 → 安装 → 再导出」无损、能过机审。

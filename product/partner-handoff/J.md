# J 包交接单（伙伴中心与平台配置前端、共享组件、入口）

## 共享组件已就绪（2026-12-07，其他前端包可以直接用；只读不改，要改写进各自交接单「需要别的包配合」）

目录 `overlay/vueweb/src/components/partner/`，统一从 `@/components/partner` 引入：

```ts
import {
  PartnerStatusTag, PartnerMembershipPicker, PartnerEntitlementTable,
  usePartnerError, handlePartnerError, partnerErrorText,
  membershipStatusMeta, holdFlagMeta, MEMBERSHIP_STATUS, HOLD_FLAGS, STAFF_ROLES, FLOW_PURPOSES, CAPABILITIES,
} from '@/components/partner';
```

| 组件 / 函数 | 用法 | 说明 |
|---|---|---|
| `PartnerStatusTag` | `<PartnerStatusTag status="GRACE" :flags="m.flags" />`；只显示标记 `<PartnerStatusTag :flags="['ARREARS']" />`；主体状态 `kind="subject"` | Z14 全部 10 个状态 + 7 个限制标记的中文名与颜色，悬停有一句话说明；P4/P6 旧叫法（`CERT_EXPIRED`、`PENALTY_APPEAL`……）自动映射。`plain` 关 tooltip |
| `PartnerMembershipPicker` | `<PartnerMembershipPicker v-model="membershipId" capability="CAP_DELEGATE_BUILD" @loaded="list => …" />` | 身份选择器：只列未终结、具备该能力的身份；非 ACTIVE/GRACE 或有限制标记的禁用；只有一个可用时自动选中；不传 `:memberships` 时自己读 `/partner/me` |
| `PartnerEntitlementTable` | 套餐配置：`:items="plan.entitlements"`；身份用量：`:usage="membership.entitlements"`；可传 `:entitlement-keys`、`:meters`（billing 计量项）、`only="PARTNER"` | 分两块：伙伴专属 p_*（类型、值/上限/已用）与企业资源加成（A 类计量项 + 合并方式 相加/取大/取小/覆盖/取或）。-1 显示「不限」 |
| `usePartnerError()` → `{ handlePartnerError, partnerErrorText }` | `try {…} catch (e) { handlePartnerError(e, '提交失败'); }` | 契约 §2 全部码：`ELIGIBILITY_NOT_MET` 弹窗逐条门槛（要求/实际/去完成 `guide_url`）；`PARTNER_QUOTA_EXCEEDED` 弹窗显示上限/已用 + 「升级伙伴套餐」（跳 `partner-center_memberships?membership=&key=`）；`CAPABILITY_DENIED` 弹窗说明缺的能力或拦住的标记；billing 码（`QUOTA_EXCEEDED` 等）交给已上线的额度不足对话框；其余码 toast 中文。返回 true = 已弹窗。只要文案用 `partnerErrorText(e)`；`{silent:true}` 只弹窗不 toast |
| `partner-dict.ts` | 状态/标记/主体类型/资质/团队分工/用途/能力（24 项）/p_* 权益/合并方式/礼包/违约账单状态的中文与颜色 | 能力、p_* 以后端字典接口为准，这里是兜底 |
| `usePartnerEntry()` | 首页卡片、头像下拉用的入口状态（是否伙伴、能否申请、能否进伙伴中心） | `/partner/me` 60 秒缓存 |
| `partner-routes.ts` | **全部 §8 routeKey 的路由 meta**（标题、图标、requiresServerMenu、详情页 hideInMenu+activeMenu） | 77 补丁合并进 `router/routes/index.ts`；**其他包不用再写 routes.ts**。`partner-join`、`delegate-enter` 不打 requiresServerMenu |

接口与类型：`service/api/partner-core.ts`（`PartnerApiError`、`fetchPartnerMe` 等）、`typings/partner-core.d.ts`（`Api.PartnerCore.*`，如 `Membership`、`HoldFlag`、`MembershipStatus`）。


## 做了什么

全部在 `overlay/` 下新建（白名单内），共 38 个文件（34 个页面与组件 + api + typings + 77 补丁 + 本交接单）：

- 共享组件 `components/partner/`：index.ts、partner-dict.ts、partner-status-tag.vue、partner-membership-picker.vue、partner-entitlement-table.vue、use-partner-error.ts、partner-error-dialog.vue、use-partner-entry.ts、partner-home-card.vue、partner-routes.ts、partner-page.scss
- 接口与类型：`service/api/partner-core.ts`、`typings/partner-core.d.ts`
- 伙伴端：`views/partner-center/overview`（身份卡、横幅、待办、通知、评分）、`memberships`（+modules/membership-card.vue：自动续费、撤销降级、待付订单直接开收银台、续费/升级/降级/加身份/退出跳 `partner-join?purpose=&membership=`、权益用量、变更记录、礼包、历史身份）、`wallets`（类型化钱包卡、应缴进度、充值/补缴 → `POST /partner/wallets/{code}/topup` 拿订单号 → 复用 `billing-checkout.vue`（orderNo 模式）、违约账单冻结/待缴/申诉入口、流水分页）、`team`（成员选择器添加、分工多选、移出；伙伴事务管理员只有超管能指派）
- 平台端：`views/platform-manage/partner-roles`（能力分组勾选+风险、硬约束提示、入驻资质（主体类型+所需资质）、角色关系、默认流程、发布影响对话框）、`partner-plans`（价格周期、宽限/暂停/停用、保证金/预存款、A 类加成+合并方式、B 类 p_*、礼包、门槛集与 7 个用途流程；下拉来自 `/admin/flow/*`，未就绪可手填 code）、`partner-wallet-types`（25 项属性分组、禁止组合校验、使用中锁字段、示例填充）、`partner-list`（列表筛选 + `?id=` 详情：身份卡与操作、手动标记、强制退出/清退（双人）、钱包与违约账单、礼包、审计时间线、待复核单、「新增违约账单」跳 `platform-manage_partner-complaints?partner=<id>&action=penalty`）、`partner-reports`（6 个标签、KPI、条形、表格、CSV 导出）
- 入口补丁 `overlay/patches.d/77-partner-entry.mjs`：router/routes/index.ts 合并 partnerRoutePatches；头像下拉（费用中心之后）「合作伙伴中心 / 成为合作伙伴」；首页审批卡片下插 `<PartnerHomeCard />`。

## 怎么验证的

服务器 `/tmp/jdy2-partner-J/`：rsync `/opt/jdy2/vueweb`（软链 node_modules）+ 现网 patch-upstream 与 patches.d，叠上 J 的文件和 77：
- `node overlay/patch-upstream.mjs --vueweb …`：77 共 7 处「已打上」；再跑一遍全部「已打过」（幂等）。
- `vite build`：Build successful（仅叠 J 的副本，以及叠全部 overlay（含 C/D/E/F 等所有 partner-* 文件）的副本）。
- `vue-tsc --noEmit`：本副本基线 524 行 `error TS`、其中 `src/` 下 170 行（未叠 partner 文件，同一份 /opt 副本；D 报的 168 为其副本口径）。叠全部 overlay 后仍为 524 / src 170，与基线 diff 只差 `router/routes/patch.ts` 3 条同样错误的行号偏移（补丁插行所致），无新增；`partner-core.ts`、`partner-routes.ts`、`partner-flow.ts` 均 0 个错误（D 报的 partner-core 3 个错误已修，是 A 对齐后新增的两处类型断言；F 报的 partner-routes:24 activeMenu 在第一轮已用 `as never` 修掉，F 用的是旧副本）。注意：两个 vue-tsc 并行跑会 OOM，需单跑或 `NODE_OPTIONS=--max-old-space-size=6144`。
- 用完已删除 `/tmp/jdy2-partner-J`。
- 2026-12-07 第二轮：对齐 A 实际接口后按同法重跑（结果即上两行）。

## 与 A 实际接口的对齐（2026-12-07，以 `partner-service/routes/modules/core.php` 与控制器为准）

改动都在 `service/api/partner-core.ts` 的 normalize / 请求体转换里，页面只做了必要的跟随：
- `/me`：非伙伴 200 + `subject:null`（不再依赖 404）；`can_join` → `can_apply`；身份能力用 `effective_capabilities`；企业级权益快照 `{key:{name,type,value,used}}` 挂到各身份上（value 当上限）。
- `GET /memberships/{id}` 拆 `{membership, entitlements, open_change}`，`open_change` → `pending_change`；身份卡片对生效中 / 宽限期身份挂载即取详情，用它判断能否升降级、显示「撤销变更」。
- 钱包流水直接读 billing 企业端 `GET /api/v1/billing/typed-wallets/{code}/transactions?page&page_size`（`change_cents/title/bucket/memo/biz_no` 映射到页面）；罚金列表按 A 的 receivables 字段归一；「补缴」一律走保证金 SHORTFALL 充值，不走收银台（H 的约定）。
- 礼包发放记录 `item_code` → `bundle_item_code`；团队读 `members[]`，添加 / 调整都带 `display_name`；超管才能指派 / 撤销的分工改为 **伙伴事务管理员 + 财务**（A 的 ownerOnly）。
- 角色类型：读 `subject_types_list`、`qualifications_map`；关系按 id 存，前端按编码选、保存时换成 id 另调 `PUT /admin/role-types/{id}/relations {items}`；修改不带 `code`；publish-impact 的 `added/removed` 映射。
- 套餐：**礼包按 `gift_bundle_id` 引用**。编辑器「礼包」页可选已有礼包或新建本套餐专用礼包；保存时先 `POST/PUT /admin/gift-bundles`（整体替换礼包项）拿到 id 再存套餐，礼包被别的套餐共用时页面提醒「改了会一起生效」；清空礼包项 = 不送。`flows` 只绑 A 支持的 onboarding/renew/upgrade/exit（界面键 onboard），加身份 / 降级 / 恢复的流程走 B 的 `/admin/flow/bindings`；权益值整数走 `value`（布尔 1/0），枚举 / 字符串走 `value_str`；修改不带 `code/role_type_id`；`deposit_wallet_code` 为空时不发。新增 `publishAdminPlan`。
- 伙伴列表：查询参数改名 `role_type_code/plan_code/expires_from/expires_to`；详情 `timeline + audit` 合并为事件、`admin_requests` → 复核单（`requested_by` → 发起人）、billing 原样钱包归一。复核意见字段为 `note`。
- 身份操作：恢复必须填新到期日 `expires_at`（对话框加日期）；A 的延期、恢复是单人操作（字典里 dual 改为 false），双人的只有解冻、强制退出 / 清退、合规强制发布。
- 报表：A 返回 `pending:true` 时显示「该报表的数据由对应业务模块提供，尚未接入」。

## 与契约不一致的地方及理由

1. 路由 meta 集中在 `components/partner/partner-routes.ts`（覆盖 §8 全部 routeKey），由 77 合并：`views/partner-center/routes.ts` 等模块级文件不在任何包白名单。隐藏详情页（`service-provider_profile`、`service-provider_delegation-review`）按 I.md 不加 requiresServerMenu、activeMenu 挂父菜单；`partner-join`、`delegate-enter` 不加。其他包不用再写 meta（写了也只是后者覆盖）。
2. 续费：契约说跳 `partner-join?purpose=renew`；另外当身份带 `pending_order_no`（自动续费扣款失败时系统已建单）时直接开收银台付款，不再走流程。
3. 退出前先弹确认框写明 Z4 资金规则，再跳 `partner-join?purpose=exit`；退出按钮只给超管（P6 B.3.2）。
4. 钱包类型示例 DEPOSIT 的退出方式按 Z4/D10 用「冻结 90 天后转入企业余额」（P1 原为原路退回）。
5. 套餐页的流程绑定从 7 个用途收窄到 A 支持的 4 个（见上）。

## 需要别的包配合

**A（已按实际接口对齐，剩下的小差异）：**
- 身份列表里没有 `pending_order_no`、`current_flow_instance_no`：自动续费失败后的待付订单、进行中流程目前要靠 C 的 `partner-join` 自己查；A 若在 membership 上带这两个字段，卡片会直接用。
- 罚金 receivables 的字段名前端按 `penalty_no|order_no|no / amount_cents / unpaid_cents|arrears_cents|outstanding_cents / reason|title|memo / status / appeal_until|appeal_ends_at` 兼容，A 或 H 定了请告知。
- `GET /admin/reviews` 不支持按主体筛（前端在详情里用 `admin_requests` 代替），也没有发起人姓名（只显示 id）。

**B：** `GET /partner/admin/flow/flows`（`{code|flow_code, name, purpose}`）与 `GET /partner/admin/flow/condition-sets` 做下拉；未就绪时前端可手填 code。

**C：** `partner-join` 认 query `purpose`（onboard/add_role/upgrade/downgrade/renew/exit）、`membership`、`instance`（进行中的流程实例）。

**E：** `GET /partner/score/summary` → `{score, tier, tags[]}`（概览评分卡，可选）；`partner-center_score` 认 `?tab=appeals&penalty=<no>`（违约账单申诉入口）。

**H：** 钱包类型页沿用 `/billing/admin/wallet-types`（H.md 已确认兼容 J 的平铺字段与别名，未改）；收银台 orderNo 模式付 `PARTNER_FEE/WALLET_TOPUP`。

**I：** 菜单白名单里需有 J 的 9 个 routeKey；头像下拉与首页卡片的显示判断用 `/partner/me`，不依赖 menu-context。

## 已知问题

- 报表 6 个标签里 A 只实现了 funnel、revenue，其余等各包挂接。
- 礼包被多个套餐共用时，在任一套餐里改礼包项会影响全部引用它的套餐（页面已提醒）；新建的专用礼包编码自动生成（`套餐编码_G+随机串`）。
- 判断超管用 `authStore.userInfo.identity === 'super_admin' || isOwner`；服务端给 `can_apply` 时以服务端为准。
- 菜单图标借用现有 `menu-*` 图标（I 包可另行挑选）。

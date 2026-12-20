# 津点云 · 应用市场与商业化 —— 设计规范（给并行设计师）

> 设计语言：**午夜极光 Midnight Aurora** —— 墨黑底 + 靛紫/青蓝极光渐变 + 鎏金点缀，玻璃拟态、发光描边、大圆角、充足留白、电影感大图。
> 一切视觉以 `assets/ds.css` + `assets/ds.js` 为唯一来源。先打开看：
>
> - 设计系统展示页：<http://localhost:5174/design/assets/style-guide.html>（所有组件实例，可切主题）
> - 样板页（照着这个水准做）：<http://localhost:5174/design/market/index.html>
> - 总目录：<http://localhost:5174/design/index.html>（按约定文件名创建页面后自动变「已完成」）

---

## 1. 硬性技术约束

- 纯静态 HTML + CSS + 原生 JS，**不引用任何外部 CDN / 字体 / 图片**，断网必须能看。
- 不要修改 `assets/ds.css`、`assets/ds.js`（缺组件先在本页 `<style>` 里写，文件头注释说明，由设计系统负责人合并）。
- 不要改动 `prototype/web/` 下 `design/` 以外的任何文件。
- 文件名与目录固定（见总目录），一个页面一个 HTML，页面私有样式写在本页 `<style>`，私有脚本写在页尾 `<script>`。
- 以 **1440 宽**为主设计，必须在 1280 ~ 1920 下不破版（`.wrap` 已自适应：1200 / 1320 / 1480）。

## 2. 主题分工

| 业务线 | 目录 | 主题 | `<html>` 写法 |
| --- | --- | --- | --- |
| 应用市场（商城前台） | `market/` | 暗色奢华 | `<html lang="zh-CN" data-theme="dark">` |
| 企业控制台 | `console/` | 亮色精致 | `<html lang="zh-CN" data-theme="light">` |
| 平台管理后台 | `platform/` | 亮色精致 | `data-theme="light"` |
| 合作伙伴控台 | `partner/` | 亮色精致 | `data-theme="light"` |

颜色**只用变量**（`var(--bg-1)`、`var(--tx-2)`、`var(--brand)`、`var(--line)`…），这样组件自动适配两套主题。压在深色封面图/Hero 上的文字可直接用 `#fff` / `rgba(255,255,255,.66)`。

## 3. 页面骨架模板

### 3.1 商城前台页（market/*.html）

```html
<!DOCTYPE html>
<html lang="zh-CN" data-theme="dark">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>页面名 · 津点云应用市场</title>
<link rel="stylesheet" href="../assets/ds.css" />
<style>/* 仅本页私有布局样式 */</style>
</head>
<body>
<div class="aurora"></div>               <!-- 顶部极光背景，首屏氛围必备 -->

<main class="page">                      <!-- .page 自动让出吸顶顶栏高度 -->
  <section class="wrap" style="padding-top:24px">
    <nav class="crumb"><a href="index.html">应用市场</a><i data-icon="chevron-right"></i><span>当前页</span></nav>
  </section>

  <section class="wrap section reveal">  <!-- .section = 上间距 56；.reveal = 滚动浮现 -->
    <div class="sec-head">
      <div><h2 class="sec-title">分区标题</h2><p class="sec-sub">一句话说明</p></div>
      <a class="sec-more" href="#">查看全部<i data-icon="chevron-right"></i></a>
    </div>
    <div class="grid g-4" id="list"></div>
  </section>
</main>

<script src="../assets/ds.js"></script>
<script>
  DS.mountNav({ active: 'system' });     // home | system | ai | solution | hardware | service | promo；详情页可加 solid:true
  DS.mountFooter();
  document.getElementById('list').innerHTML = [ /* 数据 */ ].map(DS.card).join('');
</script>
</body>
</html>
```

### 3.2 企业控制台页（console/*.html，左侧栏 + 顶栏 + 内容）

```html
<!DOCTYPE html>
<html lang="zh-CN" data-theme="light">
<head>…<link rel="stylesheet" href="../assets/ds.css" /></head>
<body>
<div class="app">
  <aside class="side" id="ds-side"></aside>
  <div class="app-main">
    <header class="app-top" id="ds-top"></header>
    <main class="app-body"><div class="inner">

      <div class="page-head">
        <div><h1 class="page-title">企业钱包</h1><p class="page-desc">余额可用于购买系统包、AI 工具用量与硬件</p></div>
        <div class="row gap-3"><button class="btn btn-secondary"><i data-icon="download"></i>导出明细</button><button class="btn btn-primary"><i data-icon="plus"></i>充值</button></div>
      </div>

      <div class="grid g-4 mb-6">        <!-- KPI 行 -->
        <div class="kpi kpi-hero">…</div><div class="kpi">…</div>
      </div>

      <div class="table-wrap">           <!-- 表格卡 -->
        <div class="table-tool">…筛选…</div>
        <table class="table">…</table>
      </div>

    </div></main>
  </div>
</div>
<script src="../assets/ds.js"></script>
<script>
  DS.mountApp({ kind: 'console', active: 'wallet', crumb: ['企业钱包'] });
  // active 取文件名：apps | orders | wallet | plan | invoice | contract
</script>
</body>
</html>
```

### 3.3 平台后台 / 伙伴控台（platform/*.html、partner/index.html）

骨架与 3.2 完全相同，只改挂载参数：

```js
DS.mountApp({ kind: 'platform', active: 'dashboard', crumb: ['运营驾驶舱'] });
// active：dashboard | products | orders | finance | invoice | partners | marketing | customer
// 平台侧栏菜单统一配置在 ds.js 的 MENUS.platform（按 product/07-平台管理.md 的 M00~M14 一级菜单），页面不要再自行改写侧栏；
// 未设计的菜单项标「规划中」，点击 toast。企业控制台侧栏底部自带「回到平台主站」（DS.home = http://localhost:5174/home）。
DS.mountApp({ kind: 'partner', active: 'index', crumb: ['服务商工作台'] });
```

后台页信息密度可略高（`.table` 默认行高即可），但卡片圆角、留白、KPI 风格必须与控制台一致。

## 4. 组件用法速查

> 完整实例与类名都在 style-guide.html，直接复制 HTML。以下是最常用的。

### 声明式（写属性，ds.js 自动渲染；动态插入 HTML 后调用 `DS.hydrate(容器)`）

| 写法 | 效果 |
| --- | --- |
| `<i data-icon="cart"></i>` | 内联 SVG 图标（80+，名称见 style-guide，点击可复制） |
| `<div class="cover" data-cover="system" data-hue="rose" data-icon="camera"></div>` | 封面艺术图。`data-cover`: system / ai / solution / hardware / aiico / plain；`data-hue`: indigo violet blue cyan teal emerald amber orange rose pink slate gold；硬件加 `data-device`: terminal sensor gateway helmet camera badge；方案加 `data-icons="a,b,c"`；横幅背景加 `data-wide` |
| `<span data-price="2980" data-orig="3980" data-unit="/年" data-coupon data-size="lg"></span>` | 价格（划线价、券后标、尺寸 sm/lg/xl；0 显示「免费」） |
| `<span data-stars="4.8"></span>` | 评分星 |
| `<span data-vlogo="安盾数科" class="vlogo-lg"></span>` | 服务商 logo 块（按名称稳定取色） |
| `<div class="kpi" data-spark="3,5,4,8" data-spark-color="#34d399">` | KPI 卡右下角迷你趋势线 |
| `<span data-countdown="86400"></span>` | 倒计时（秒） |
| `<b data-count-to="12860">0</b>` | 进入视口数字滚动 |
| `<div class="tabs" data-tabs><a class="tab active" data-tab="p1">` + `<div class="tab-pane active" id="p1">` | Tab 切换 |
| `<button data-open="#m1">` / `<button data-close>` | 打开 / 关闭弹窗、抽屉（`.mask > .modal` 或 `.mask.drawer-mask > .drawer`） |
| `<button data-toast="已加入购物车" data-toast-type="ok">` | Toast（ok / err / warn / info） |
| 父级加 `data-group`，子级 `.opt` / `.chip` | 单选高亮 |
| `class="reveal"`（可加 `style="--d:.1s"`） | 滚动浮现动效 |

### JS API

```js
DS.icon('wallet')                                  // 返回 svg 字符串
DS.cover({ type:'hardware', hue:'cyan', device:'terminal', wide:true })
DS.card({ type:'system', title, desc, price, orig, unit:'/年', coupon:true, rating:4.9,
          installs:'3,268 家企业安装', vendor:'津点云官方', tags:['official','hot'],
          hue:'rose', icon:'camera', reason:'同行业 87% 企业在用', chips:['…'], href:'system.html' })
          // type: system | ai | hardware | solution    tags: official hot new vendor hw ai solution service
DS.tag('official') / DS.tag('hot', { solid:true, text:'TOP 1' })
DS.price(2980, { orig:3980, unit:'/年', coupon:true, size:'lg' })
DS.stars(4.8)   DS.vlogo('安盾数科', 'vlogo-lg')   DS.spark([3,5,4,8], '#34d399')
DS.toast('支付成功', 'ok')   DS.open('#m1')   DS.close('#m1')   DS.fmt(12860) // "12,860"
```

### 常用类

- **布局**：`.wrap` `.section` `.grid .g-2/3/4/5/6/8/12` `.col-3…12` `.row .col .between .gap-3 .f-1 .ml-auto` `.mt-1…9`
- **容器**：`.card` `.card-pad` `.card-hd/.card-bd` `.card-hover`（悬浮上浮） `.card-glow`（发光描边，重点模块） `.glass`
- **按钮**：`.btn` + `.btn-primary / secondary / outline / ghost / gold / hot / white / glass / danger / text`；尺寸 `.btn-xs/sm/lg/xl`；`.btn-round` `.btn-block` `.btn-icon` `.is-loading`；分段 `.btn-group`
- **表单**：`.field > .label + .input/.select/.textarea + .help`；`.input-wrap`（带图标/后缀）；`.search(.search-lg)`；`.check .radio .switch .stepper`；`.opt`（选项卡片）；`.form-grid` `.form-row` `.desc-list`
- **标签**：`.tag` + `.tag-official/hot/new/vendor/hw/ai/solution/service`（身份） / `.tag-ok/warn/err/info/mute/brand`（状态）；`.tag-solid`（压图） `.tag-lg` `.tag-round` `.tag-glass`；`.status.status-ok…`；`.badge-num`；`.chip`
- **标题/导航**：`.sec-head > .sec-title(.gold/.hot/.cyan/.sec-title-sm) + .sec-sub + .sec-more`；`.tabs/.tab`、`.tabs-pill`；`.crumb`；`.pager`；`.steps/.step(.done/.active)`、`.steps-inline`
- **数据**：`.kpi(.kpi-hero)` + `.kpi-label/.kpi-ico/.kpi-value/.kpi-foot/.trend.up|down`；`.progress(.ok/.warn/.err/.gold/.progress-sm/lg)`；`.ring`；`.table-wrap > .table-tool + .table`；`.cell-prod`；`.timeline/.tl-item`；`.rank`；`.stat-big`
- **反馈**：`.mask > .modal(.modal-sm/lg)`、`.mask.drawer-mask > .drawer`；`.alert(.alert-ok/warn/err)`；`.tooltip[data-tip]`；`.dropdown`；`.empty`；`.sk`（骨架）
- **营销**：`.coupon(.gold/.brand/.cyan/.used)`；`.countdown`；`.banner(.banner-brand/.banner-gold)`；`.hero`（见市场首页）；`.ico-tile`、`.cat-tile`；`.quote`；`.logo-wall`
- **文字**：`.t-display/.t-h1…h5/.t-body/.t-sm/.t-xs/.t-over`；颜色 `.t-1…4 .t-brand .t-ok .t-warn .t-err .t-gold .t-price`；`.t-grad` `.t-grad-gold`；`.num`（数字字体）；`.ellipsis` `.clamp-2`

## 5. 命名约定

- 通用组件类无前缀、短横线命名，修饰用 `-` 连接（`.btn-primary`），块内元素用 `块-元素`（`.pcard-title`），变体用 `--`（`.pcard--ai`），状态用 `.is-*` / `.active` / `.done` / `.open`。
- 页面私有类请加页面缩写前缀避免撞名：如 `cart-`、`ck-`（checkout）、`wal-`（wallet）、`pf-`（platform）。
- 元素 id 仅用于 JS 挂载；`ds-` 前缀的 id（`ds-side`、`ds-top`）为系统保留。
- 页面间跳转一律用相对路径，并使用约定文件名（见总目录），保证整套原型可点通。

## 6. 统一演示数据（请保持一致，别各编各的）

- 当前企业：**滨海新材料科技有限公司**（简称 滨海新材料科技，化工制造 · 320 人），当前用户 **王海涛（超级管理员）**，手机 138****6620，统一社会信用代码 91120116MA06X8KD3R。
- 套餐：**专业版 · 年付**，2026-09-01 开通，**2027-08-31 到期**（演示日 2026-12-06，剩余 268 天），¥9,800/年 + 成员包 50 人 × 2（¥5,000），席位 82 / 200，业务系统 9 / 10。套餐体系为 免费版 / 基础版 / 专业版 / 旗舰版 / 私有化（没有「企业版」）。
- 企业钱包（购买前）：现金 **¥26,680.00** + 赠送金 **¥1,780.00** = 可用 **¥28,460.00**，另冻结 ¥2,480.00。市场前台 / 控制台顶栏余额显示 **¥28,460**。
- 演示订单（cart → checkout → cashier → success）：交易号 JD20261206000318，4 个子订单，应付 **¥18,198.00** = 赠送金 ¥1,200.00（单笔抵扣上限）+ 现金 ¥16,998.00。支付后余额 = 现金 ¥9,682.00 + 赠送金 ¥580.00 = **¥10,262.00**（success 页顶栏显示 ¥10,262，`DS.mountNav({ paid:true })`）。
- 购物车：6 件，全站角标统一为 **6**。
- 以上数值的唯一来源是 `ds.js` 里的 `DS.org`（顶栏、侧栏、套餐卡都读它），页面**不要**再给 `mountNav` 传 `cart` / `balance` 覆盖。
- 服务商：**津点云官方**、**安盾数科**（安全生产 · 金牌）、**明策软件**（财务供应链 · 金牌）、**海拓物联**（硬件伙伴）、**智衡咨询**（实施服务）。
- 核心商品与价格：隐患随手拍 ¥2,980/年（划线 3,980）、设备巡检与点检 ¥3,600/年、作业许可 ¥4,800/年、合同管理 ¥2,680/年、客户 CRM ¥3,980/年、采购管理 ¥3,280/年、费用报销 ¥1,980/年；AI：合同智能审查 ¥0.80/次、发票识别 ¥0.05/张、会议纪要 ¥9.90/小时、数据洞察 ¥199/月；硬件：巡检终端 P60 ¥2,399、环境传感器 E20 ¥680、工业网关 G500 ¥1,980、智能安全帽 H3 ¥1,299；方案：化工安全生产双重预防 ¥39,800/年起。
- 订单号格式 `JD20261206000318`；日期用 2026 年 12 月前后；金额千分位、保留两位小数。
- 平台运营：周岚（超级管理员）；伙伴控台以「安盾数科 · 李思远」视角。

## 7. 质量红线（任何一条不过即返工）

1. **不许出现浏览器默认样式**：默认蓝色链接、默认按钮/输入框/下拉、默认滚动条抖动、默认 `<table>` 边框。
2. **不许出现纯灰占位块 / 空白图**：所有图位用 `DS.cover` 或自绘内联 SVG；头像用 `.avatar`，服务商用 `.vlogo`。
3. **不许未对齐**：同一行基线对齐；卡片等高（网格内用 flex 撑满，价格行 `margin-top:auto` 贴底）；间距只用 4 的倍数（`--s-*`）。
4. **不许 lorem / 「测试数据 1」**：每页都要有足量、真实可信的中文业务数据（表格 ≥ 6 行，列表 ≥ 8 项），数字之间要自洽。
5. **每页必须有微交互**：hover / active / focus 状态齐全；至少包含 Tab 切换、弹窗或抽屉、Toast 反馈中的两种；关键流程按钮要有结果反馈。
6. **层级克制**：每屏只 1 个渐变主按钮；强调色（鎏金、热销红）每屏不超过 2 处；大面积留白优先于塞满。
7. **状态完整**：列表要考虑空状态（`.empty`）、加载（`.sk`）、异常提示（`.alert`）；流程页要画出成功与失败分支。
8. **两种宽度自检**：1280 与 1920 下截图检查，无横向滚动条、无文字溢出、无换行错位。
9. **离线自检**：断网打开页面，控制台无 404、无报错。
10. 暗色页首屏必须有氛围层（`.aurora` 或宽幅封面 Banner），避免「一片死黑」；亮色页卡片用白底 + 极细描边 + 柔和阴影，避免「一片死白」。

## 8. 交付自检命令

```bash
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:5174/design/market/你的页面.html   # 应为 200
```

打开 <http://localhost:5174/design/index.html>，对应卡片应自动变为「已完成」并可点击进入。

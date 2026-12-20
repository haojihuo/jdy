# 自定义页面：怎么写一个页面

这份是给写页面的人和 AI 看的。一个页面 = **一份数据清单**（JSON，说明这个页面要读什么）+ **一个 Vue 单文件**（界面）。
两样一起存成一版，服务端检查、编译，过了才能发布。

改了 `toolchain/runtime/sdk.js`、`toolchain/runtime/kit/`、`toolchain/lib/rules.mjs`、`app/Page/Manifest/` 要同步改这份。

---

## 1. 页面在哪跑、能做什么

- 页面跑在一个**隔离的框架**里：连不了网、读不到平台的登录状态和本地存储、打不开别的网站、不能弹窗。
  要数据、要平台做事，只有一条路：`sdk`。
- 页面**只能读数据清单里登记过的东西**。清单没写的表单、字段、筛选参数，页面要不到。
- 这一期页面**只读**：不能新增、修改、删除数据，不能调 AI 小工具（`sdk.run()` 会回 `NOT_YET`）。
- 谁能打开页面，由栏目的「发布」范围定（和表单栏目一样）。**能打开页面，不等于能看表单里的全部数据**：
  - 记录：每个人只拿得到自己在来源表单里有权限看的；设计器里隐藏的字段，没有设计权限的人拿到的是 `null`，也不能拿它筛选、排序。
  - 数据流：结果不区分每条是谁的，要对它用到的每一张表单都有全部数据权限才给，否则是 `PAGE_SOURCE_DENIED`。
  - 总条数 `total`：清单最外层的 `data_scope` 定。`viewer`（新页面缺省）按查看人；`all` 按全部数据——只在查询不带 `page` 时，
    带了 `page`（翻页的列表）仍然是查看人自己的条数。`all` 时，整个结果都经过分组汇总的数据流也对所有能打开页面的人公开。
    筛选条件太细、能推出个别人时，`total` 退回查看人自己的，同时带 `limited: true` 和 `notice`（平台会自己显示这句话）。
  - 以前做的页面没有 `data_scope`，按 `all`。`data_scope` 由管理员在「清单」页选，页面助手和模板改不了。

---

## 2. 数据清单

```json
{
  "sources": [
    {
      "key": "hazards",
      "from": { "form": [4, 185] },
      "fields": ["hazard_no", "location", "risk_level", "reporter", "report_time", "photos"],
      "where": [{ "field": "risk_level", "in": ["较大", "重大"] }],
      "params": {
        "keyword": { "like": ["location", "description"] },
        "level": { "eq": "risk_level" },
        "sort": ["report_time"]
      },
      "sort": { "field": "report_time", "dir": "desc" },
      "page_size": 20
    },
    { "key": "areas", "from": { "flow": 27 } }
  ]
}
```

### 2.1 数据源 `sources[]`

| 键 | 必填 | 说明 |
|---|---|---|
| `key` | 是 | 数据源的名字，页面里用它取数。小写字母开头，只能有小写字母、数字、下划线，最长 32 个字符。一份清单里不能重名。 |
| `from` | 是 | 从哪读。表单：`{"form": [系统号, 栏目号]}`；数据流（数据工厂的输出）：`{"flow": 数据流号}` 或 `{"flow": [系统号, 数据流号]}`。**只能是页面所在的这个系统里的**。 |
| `fields` | 表单必填 | 要哪些字段。表单写字段的编号（如 `hazard_no`）；数据流写 `c_0`、`c_1`…（第几列），不写就是全部列。 |
| `where` | 否 | 固定条件，页面改不了。见 §2.3。 |
| `params` | 否 | 页面可以传的参数。见 §2.2。 |
| `sort` | 否 | 缺省排序：`{"field": 字段, "dir": "asc" | "desc"}`。 |
| `page_size` | 否 | 一页多少条，1～100，缺省 20。 |

上限：一份清单 20 个数据源；一个数据源 60 个字段、10 条固定条件、12 个参数；清单 64 KB。

**字段名从哪来**：`GET /api/v1/pages/catalog?system_id=4&column_id=<页面的栏目号>` 列出这个系统里能读的表单栏目；
再带 `&form=185` 或 `&flow=27` 回这一个的字段 `[{name, label, type}]`（`type`：`text` / `number` / `date` / `member` / `department` / `file`）。
数据流的列名是 `c_0`、`c_1`… 这种按位置编的号，**看 `label` 才知道是什么**；数据流的列调了先后，页面要跟着改。
表单的子表里的列这一期读不了。

### 2.2 参数 `params`

页面取数时能传什么，要先在这里登记：

| 写法 | 意思 |
|---|---|
| `"level": {"eq": "risk_level"}` | 页面传 `level`，按「`risk_level` 等于它」筛 |
| `"keyword": {"like": "location"}` | 按「`location` 里含有它」筛 |
| `"keyword": {"like": ["location", "description"]}` | 几个字段里有一个含有它就算（最多 8 个字段） |
| `"sort": ["report_time", "rectify_deadline"]` | 页面可以按这几个字段排序（`sort` 是固定的名字） |

不用登记就能传的只有：`page`（第几页，最多 500）、`page_size`（最多 100）、`sort`（字段名，前面加 `-` 是从大到小）、`order`（`asc` / `desc`）。
传了没登记的参数，取数直接回错（`QueryRejected`）。参数的值是空字符串、`null` 时这个条件不生效。一个值最长 100 个字。

### 2.3 固定条件 `where`

```json
{ "field": "risk_level", "eq": "重大" }
{ "field": "risk_level", "in": ["较大", "重大"] }
{ "field": "location", "like": "车间" }
{ "field": "rectify_amount", "gte": 1000 }
{ "field": "rectifier", "not_empty": true }
```

能用的比较：`eq`、`ne`、`in`、`like`、`gt`、`gte`、`lt`、`lte`、`empty`、`not_empty`。几条之间是「并且」。

### 2.4 当前访问者 `$me`

固定条件的值可以写「现在打开页面的这个人」，服务端替换，页面改不了：

| 写法 | 意思 | 字段要是 |
|---|---|---|
| `"$me"` | 这个人 | 成员字段 |
| `"$me.dept"` | 他的部门 | 部门字段 |
| `"$me.name"` | 他的姓名 | 文字字段 |
| `"$me.dept_name"` | 他的部门名称 | 文字字段 |

只能配 `eq`、`ne`。例：`{"field": "rectifier", "eq": "$me"}` = 只看整改人是自己的。

### 2.5 动作 `actions`

这一期没有。清单里写了 `actions`（非空）会被拒绝。

---

## 3. 页面源码

一个 Vue 3 单文件，三块：

```vue
<template> … </template>
<script setup> … </script>
<style scoped> … </style>
```

- `<template>` 必须有；`<script setup>` 可以写 `lang="ts"`；`<style>` 只能是普通 CSS，建议写 `scoped`。
- 只能从这四个地方引入：`vue`、`echarts`、`page-sdk`、`page-kit`。
- 组件库（§5）的组件**不用引入**，模板里直接写 `<PgCard>`。
- 源码最大 300 KB。

### 3.1 不能用的写法（存的时候会查出来，告诉你第几行）

| 不能写 | 改成 |
|---|---|
| `fetch`、`XMLHttpRequest`、`WebSocket`、`EventSource`、`sendBeacon`、`RTCPeerConnection` | 取数用 `sdk.query()` / `useQuery()`；定时更新用 `sdk.autoRefresh()` 或 `useQuery(…, { refresh })` |
| `window`、`globalThis`、`self`、`document`、`navigator` | 界面用模板和组件库；别的事找 `sdk` |
| `localStorage`、`sessionStorage`、`indexedDB` | 页面里存不了东西 |
| `eval`、`new Function`、`import()` | 不能现拼代码、现加载模块 |
| `innerHTML`、`outerHTML`、`insertAdjacentHTML`、模板里的 `v-html` | 文字用 `{{ }}`，要换行、加粗用标签和样式 |
| `Worker`、`SharedWorker` | 没有后台线程 |
| 模板里的 `<script>`、`<iframe>`、`<object>`、`<embed>`、`<link>`、`<meta>`、`<base>`、`<form>`、`<style>` | — |
| `src`、`href` 等写站外地址或 `javascript:` | 图片只能是平台文件服务里的（用 `sdk.images()`）或 `data:` 小图 |
| 样式里的 `@import`、`url(外面的地址)` | 背景用颜色、渐变 |
| `sdk.query(变量)`、`useQuery(变量)`、`sdk.open({ source: 变量 })` | 数据源的名字要直接写成字符串，而且清单里要有 |
| `sdk.open({ column: 185, record: row._id })`、`sdk.open({ record: row._id })` | 打开一条记录写 `sdk.open({ source: '数据源名字', record: row._id })`，不写栏目号 |

这些名字不管写成变量、属性还是方括号里的字符串（`obj['fetch']`）都算。
就算绕过了检查，浏览器那一层也会拦（页面所在的框架不许连任何地方）——所以别试，试了只是页面坏掉。

---

## 4. SDK

```js
import { sdk, useQuery } from 'page-sdk';
```

所有要找平台的方法都回 Promise。出错时抛 `PageError`，带 `code` 和 `message`（中文，可以直接给人看）。
平台 30 秒没回应是 `TIMEOUT`。

### 4.1 取数

**`sdk.query(name, params?)`** → `{ items, total, page, page_size, has_more, updated_at }`

- `name`：清单里数据源的名字（直接写字符串）。
- `params`：清单里登记过的参数，外加 `page`、`page_size`、`sort`、`order`。
- `items`：一行一个对象，键是清单 `fields` 里的字段名。表单的每一行另外带 `_id`（记录编号）、`_created_at`、`_updated_at`。
- `updated_at`：数据流上一次算出结果的时间；表单是 `null`。
- 字段的值：文字、数字就是文字、数字；日期是 `"2026-12-03 08:50:00"` 这样的字符串；成员、部门是 `{id, name}`（多选是数组）；图片、附件是数组。
  **显示的时候一律过一下 `sdk.text()` / `sdk.number()` / `sdk.date()` / `sdk.images()`**，不要自己猜里面的样子。

**`useQuery(name, params?, options?)`** → `{ data, items, total, loading, error, reload }`（组件里用，省事）

```js
const keyword = ref('');
const page = ref(1);
const { items, total, loading, error, reload } = useQuery(
  'hazards',
  () => ({ keyword: keyword.value, page: page.value }),   // 普通对象、ref、函数都行
  { refresh: 30 },                                        // 每 30 秒自己再取一次（最少 10 秒）；不写不自动取
);
```

- `items`、`total`、`loading` 是 ref；`error` 是出错时的中文说明（没错是 `null`）；`data` 是整个返回。
- 参数里用到的值变了会自动重新取（隔 250 毫秒，连着改只取最后一次）。
- `options.immediate: false` 时不马上取，等调 `reload()`。

**`sdk.fields(name)`** → `[{ name, label, type }]`：这个数据源有哪些字段（表头可以用 `label`）。

### 4.2 访问者、页面

- **`sdk.me()`** → `{ user_id, member_id, name, dept_id, dept_name }`
- **`sdk.page()`** → `{ id, name, system_id, column_id }`

### 4.3 让平台做事

- **`sdk.open(target)`** → `{ opened: true }` 或 `{ opened: false, reason }`。页面只说**数据源的名字**，它读的是哪个栏目由平台按数据清单去认，页面里不用写、也不该写栏目号。
  - **`sdk.open({ source: 'hazards', record: row._id })`**：打开这个数据源里的一条记录——平台上弹出这条记录的**只读查看窗口**（和在表单栏目里点「查看」是同一个）。`record` 写这一行的 `_id`。
  - **`sdk.open({ source: 'hazards' })`**：跳到这个数据源读的那个栏目。
  - **`sdk.open({ column: 187 })`**：跳到本系统的另一个栏目（不是数据源的，比如一个仪表盘）。只有这种情况才写栏目号。
  - `source` 要直接写成字符串、清单里要有，而且只能是**表单**的数据源（数据流的行不是记录，没有可以打开的东西，写了回 `PAGE_OPEN_INVALID`）。
  - **能看到页面上这一行，不等于能打开这条记录**：查看窗口按打开的人自己对那张表单的权限来。没有权限、记录已经不在了，平台会给他一句提示，
    `sdk.open` 回 `{ opened: false, reason }`、**不抛错**，页面不用再提示。`reason`：`no_access`（没有查看权限）、`missing`（记录不在了）、
    `preview`（设计时的预览里不跳到别的栏目；打开记录在预览里是可以的）、`failed` / `unresolved`（暂时打不开）。
  - 早先的写法 `sdk.open({ column, record })` 存的时候会被查出来（`open-record-source`），改成上面第一种。
- **`sdk.toast(message, type = 'info')`**：弹一条提示。`type`：`success` / `warning` / `error` / `info`。
- **`sdk.confirm(message, { title, ok, cancel })`** → `true` / `false`
- **`sdk.fullscreen(on?)`** → 现在是不是全屏。不带参数是切换。
- **`sdk.autoRefresh(fn, seconds = 30)`** → 停止的函数。最少 10 秒；页面不在眼前时不做，回到眼前补一次；在组件里用，组件卸载时自己停。
- **`sdk.on('refresh', fn)`** → 取消的函数。用户点了平台上的「刷新」。
- **`sdk.run()`**：这一期没有，回 `NOT_YET`。

### 4.4 把值变成能显示的东西（不找平台，直接回）

- **`sdk.text(value)`**：成员、部门显示名字，多个用顿号连起来，空的是空字符串。
- **`sdk.number(value)`**：变成数字，不是数字回 0。
- **`sdk.date(value, fmt = 'YYYY-MM-DD')`**：`fmt` 里可以用 `YYYY MM DD HH mm ss`。
- **`sdk.images(value)`** → `[{ url, name }]`：图片、附件字段的值。`url` 直接放进 `<img :src>`。

---

## 5. 组件库（`page-kit`）

模板里直接用，不用引入。颜色、圆角、间距都跟平台一致，**优先用它们，不要自己从头写卡片、表格**。

| 组件 | 入参 | 插槽 / 事件 |
|---|---|---|
| `PgPage` | `title`、`subtitle` | 缺省插槽 = 内容；`#actions` = 标题右边的按钮 |
| `PgGrid` | `cols`（一行几格，缺省 3）、`gap`（缺省 16）、`min`（一格最窄多少，缺省 220，放不下自动换行） | 缺省插槽 |
| `PgCard` | `title`、`sub`、`span`（占几格，缺省 1）、`flush`（内容贴边，放表格时用） | 缺省插槽；`#extra` = 标题右边 |
| `PgStat` | `label`、`value`、`unit`、`hint`、`tone`（`default` / `primary` / `success` / `warning` / `danger`）、`span` | 缺省插槽 = 代替 `hint` |
| `PgTable` | `columns`（`[{ key, label, width, align, type }]`，`type`：`text` / `number` / `date` / `datetime`）、`rows`、`rowKey`（缺省 `_id`）、`loading`、`empty`、`height`、`total`、`page`（`v-model:page`）、`pageSize` | `@row-click="(row, index)"`；`#cell-<key>="{ row, value, index }"` 自己画某一列。`total` 大于 `pageSize` 时下面出翻页。 |
| `PgRank` | `items`（`[{ name, value }]`）、`unit`、`limit`（缺省 10）、`empty` | — |
| `PgChart` | `option`（ECharts 的 option；`null` 或没有数据时显示 `empty`）、`height`（缺省 280）、`empty` | — |
| `PgFilterBar` | — | 缺省插槽 = 筛选项；`#actions` = 右边的按钮 |
| `PgInput` | `v-model`、`label`、`placeholder`、`width` | `@enter` |
| `PgSelect` | `v-model`、`options`（字符串数组，或 `[{ label, value }]`）、`label`、`placeholder`、`clearable`（缺省 `true`）、`width` | — |
| `PgButton` | `type`（`default` / `primary` / `text`）、`small`、`disabled` | `@click` |
| `PgTag` | `tone`（同 `PgStat`） | 缺省插槽 |
| `PgEmpty` | `text` | — |

图表直接写 ECharts 的 option；颜色、字体、边距不写就用页面的主题。要自己建图表实例也可以 `import * as echarts from 'echarts'`，但 `PgChart` 已经管好了大小变化和销毁。

**样式变量**（自己写样式时用，不要写死颜色）：
`--pg-primary`、`--pg-primary-soft`、`--pg-success`、`--pg-success-soft`、`--pg-warning`、`--pg-warning-soft`、`--pg-danger`、`--pg-danger-soft`、
`--pg-text`（正文）、`--pg-text-2`（次要）、`--pg-text-3`（提示）、`--pg-line`（分隔线）、`--pg-bg`（页面底色）、`--pg-card`（卡片底色）、`--pg-hover`、
`--pg-radius`（8px）、`--pg-gap`（16px）、`--pg-font`。

---

## 6. 一个完整的例子

读一张表单（隐患上报与治理）和两条数据流（明细、按区域统计）：五个数字、两张图、一张能搜能筛能翻页的列表。
这就是开发服务器上系统 4 里「隐患治理大屏（自定义页面演示）」那个页面，源文件在 `jdy2/apps/yinhuan/page_demo/`。

**清单**

```json
{
  "sources": [
    {
      "key": "hazards",
      "from": { "form": [4, 185] },
      "fields": ["hazard_no", "location", "area", "category", "risk_level", "description",
                 "reporter", "report_time", "rectifier", "rectify_deadline", "photos"],
      "params": {
        "keyword": { "like": ["location", "description"] },
        "level": { "eq": "risk_level" },
        "area": { "eq": "area" },
        "sort": ["report_time", "rectify_deadline"]
      },
      "sort": { "field": "report_time", "dir": "desc" },
      "page_size": 8
    },
    {
      "key": "detail",
      "from": { "flow": 25 },
      "fields": ["c_0", "c_5", "c_8", "c_21", "c_22", "c_23", "c_24", "c_28"],
      "page_size": 100
    },
    { "key": "areas", "from": { "flow": 27 }, "page_size": 50 }
  ]
}
```

数据流 25 的列：`c_8` 风险等级、`c_21` 治理阶段、`c_22` 是否关闭、`c_23` 是否逾期、`c_28` 统计时间；
数据流 27 的列：`c_0` 所属区域、`c_1` 隐患数、`c_2` 已关闭、`c_4` 逾期未整改。

**源码**

```vue
<template>
  <PgPage title="隐患治理大屏" :subtitle="subtitle">
    <template #actions>
      <PgButton small @click="reloadAll">刷新</PgButton>
      <PgButton small type="primary" @click="toggleFull">{{ full ? '退出全屏' : '全屏' }}</PgButton>
    </template>

    <PgGrid :cols="5" :min="150">
      <PgStat label="隐患总数" :value="stats.total" unit="条" tone="primary" />
      <PgStat label="已关闭" :value="stats.closed" unit="条" tone="success" :hint="`关闭率 ${stats.rate}`" />
      <PgStat label="治理中" :value="stats.open" unit="条" tone="warning" />
      <PgStat label="逾期未整改" :value="stats.overdue" unit="条" tone="danger" />
      <PgStat label="重大隐患" :value="stats.major" unit="条" tone="danger" hint="风险等级为「重大」" />
    </PgGrid>

    <PgGrid :cols="3" :min="280">
      <PgCard title="各区域隐患" sub="隐患数 / 已关闭 / 逾期未整改" :span="2">
        <PgChart :option="areaOption" :height="300" empty="还没有隐患" />
      </PgCard>
      <PgCard title="治理阶段">
        <PgChart :option="stageOption" :height="300" empty="还没有隐患" />
      </PgCard>
    </PgGrid>

    <PgCard title="隐患清单" :sub="`共 ${total} 条`" flush>
      <template #extra>
        <span class="who">{{ me.name ? `${me.name}，你好` : '' }}</span>
      </template>
      <div class="bar">
        <PgFilterBar>
          <PgInput v-model="keyword" label="搜索" placeholder="位置、描述里的字" :width="220" />
          <PgSelect v-model="level" label="风险等级" :options="['一般', '较大', '重大']" :width="120" />
          <PgSelect v-model="area" label="所属区域" :options="areaNames" :width="150" />
          <PgSelect v-model="sort" label="排序" :options="sortOptions" :clearable="false" :width="170" />
          <template #actions>
            <PgButton small type="text" @click="reset">清空筛选</PgButton>
          </template>
        </PgFilterBar>
      </div>
      <PgTable
        v-model:page="page"
        :columns="columns"
        :rows="items"
        :loading="loading"
        :total="total"
        :page-size="8"
        empty="没有符合条件的隐患"
        @row-click="openRecord"
      >
        <template #cell-risk_level="{ value }">
          <PgTag :tone="levelTone(value)">{{ sdk.text(value) || '—' }}</PgTag>
        </template>
        <template #cell-photos="{ value }">
          <span class="thumbs">
            <img v-for="p in sdk.images(value).slice(0, 2)" :key="p.url" :src="p.url" :alt="p.name" class="thumb" />
            <span v-if="!sdk.images(value).length" class="none">无</span>
          </span>
        </template>
      </PgTable>
      <p v-if="error" class="err">{{ error }}</p>
    </PgCard>
  </PgPage>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { sdk, useQuery } from 'page-sdk';

const me = reactive({ name: '' });
sdk.me().then((who) => {
  me.name = who.name;
});

// 两条数据流：每 60 秒自己更新一次
const detail = useQuery('detail', {}, { refresh: 60 });
const areas = useQuery('areas', {}, { refresh: 60 });

const stats = computed(() => {
  const rows = detail.items.value;
  const total = rows.length;
  const closed = rows.filter((r) => sdk.text(r.c_22) === '已关闭').length;
  const overdue = rows.filter((r) => sdk.text(r.c_23) === '是').length;
  const major = rows.filter((r) => sdk.text(r.c_8) === '重大').length;
  return { total, closed, open: total - closed, overdue, major, rate: total ? `${Math.round((closed / total) * 100)}%` : '—' };
});

const subtitle = computed(() => {
  const first = detail.items.value[0];
  const at = first ? sdk.text(first.c_28) : '';
  return at ? `统计数据每 10 分钟重算一次，上一次是 ${at}（服务器时间）` : '统计数据每 10 分钟重算一次';
});

const areaNames = computed(() => areas.items.value.map((r) => sdk.text(r.c_0)).filter((s) => s));

const areaOption = computed(() => {
  const rows = areas.items.value;
  if (!rows.length) return null;
  return {
    tooltip: { trigger: 'axis' },
    legend: { top: 0 },
    xAxis: { type: 'category', data: rows.map((r) => sdk.text(r.c_0)) },
    yAxis: { type: 'value', minInterval: 1 },
    series: [
      { name: '隐患数', type: 'bar', barMaxWidth: 28, data: rows.map((r) => sdk.number(r.c_1)) },
      { name: '已关闭', type: 'bar', barMaxWidth: 28, data: rows.map((r) => sdk.number(r.c_2)) },
      { name: '逾期未整改', type: 'bar', barMaxWidth: 28, data: rows.map((r) => sdk.number(r.c_4)) },
    ],
  };
});

const STAGES = ['待分派', '待整改', '待验证', '待复核', '已关闭'];
const stageOption = computed(() => {
  const rows = detail.items.value;
  if (!rows.length) return null;
  const data = STAGES.map((name) => ({ name, value: rows.filter((r) => sdk.text(r.c_21) === name).length })).filter(
    (d) => d.value > 0,
  );
  return {
    legend: { bottom: 0 },
    series: [
      { type: 'pie', radius: ['42%', '72%'], center: ['50%', '44%'], label: { position: 'inside', formatter: '{c}', color: '#fff' }, data },
    ],
  };
});

// 隐患清单：筛选项变了自动重新取
const keyword = ref('');
const level = ref('');
const area = ref('');
const sort = ref('-report_time');
const page = ref(1);
const sortOptions = [
  { label: '上报时间 新 → 旧', value: '-report_time' },
  { label: '上报时间 旧 → 新', value: 'report_time' },
  { label: '整改期限 近 → 远', value: 'rectify_deadline' },
];

// 筛选项一变，回到第一页
watch([keyword, level, area, sort], () => {
  page.value = 1;
});

const { items, total, loading, error, reload } = useQuery(
  'hazards',
  () => ({ keyword: keyword.value, level: level.value, area: area.value, sort: sort.value, page: page.value }),
  { refresh: 60 },
);

const columns = [
  { key: 'hazard_no', label: '隐患编号', width: 150 },
  { key: 'location', label: '隐患位置' },
  { key: 'area', label: '所属区域', width: 110 },
  { key: 'category', label: '类别', width: 100 },
  { key: 'risk_level', label: '风险等级', width: 90, align: 'center' },
  { key: 'reporter', label: '上报人', width: 100 },
  { key: 'report_time', label: '上报时间', width: 150, type: 'datetime' },
  { key: 'rectifier', label: '整改人', width: 100 },
  { key: 'rectify_deadline', label: '整改期限', width: 110, type: 'date' },
  { key: 'photos', label: '现场照片', width: 110 },
];

function levelTone(value) {
  const name = sdk.text(value);
  if (name === '重大') return 'danger';
  if (name === '较大') return 'warning';
  return 'default';
}

function reset() {
  keyword.value = '';
  level.value = '';
  area.value = '';
}

function openRecord(row) {
  // 只说数据源的名字，平台自己认它是哪个栏目；这个人没有那张表单的查看权限时平台会提示，这里不用管
  sdk.open({ source: 'hazards', record: row._id });
}

function reloadAll() {
  detail.reload();
  areas.reload();
  reload();
  sdk.toast('已刷新', 'success');
}

const full = ref(false);
async function toggleFull() {
  full.value = await sdk.fullscreen();
}
</script>

<style scoped>
.bar {
  padding: 12px 16px;
  border-bottom: 1px solid var(--pg-line);
}
.who {
  color: var(--pg-text-3);
  font-size: 13px;
}
.thumbs {
  display: inline-flex;
  gap: 4px;
  align-items: center;
}
.thumb {
  width: 36px;
  height: 36px;
  object-fit: cover;
  border-radius: 4px;
  border: 1px solid var(--pg-line);
}
.none {
  color: var(--pg-text-3);
}
.err {
  margin: 0;
  padding: 10px 16px;
  color: var(--pg-danger);
  font-size: 13px;
}
</style>
```

几个容易错的地方，例子里都有：

1. 表格的行是原样的值，**成员、图片、日期要过 `sdk.text()` / `sdk.images()`**，或者让 `PgTable` 的列 `type: 'date'` 自己处理；
2. 筛选项变了要**自己把页码拨回 1**；
3. 图表没有数据时 `option` 给 `null`，`PgChart` 会显示空状态，不要画一张空图；
4. 统计数字从数据流里算，不要把表单全部翻一遍来数（表单一次最多 100 条）；
5. 模板里可以直接写 `sdk.text(…)`（`sdk` 在 `<script setup>` 里引入了就能用）。

---

## 7. 检查和编译的结果长什么样

存一版（`POST /api/v1/pages/{页面号}/versions`）或者只查不存（`POST /api/v1/pages/check`），送 `{ manifest, source }`：

- 清单有问题：HTTP 422，`code = PAGE_MANIFEST_INVALID`，`errors: [{ path, message }]`，
  如 `{"path": "sources[0]（hazards）.fields[3]", "message": "表单里没有字段 xxx"}`。
- 源码有问题：版本照样存下来，`build_status = "failed"`，`build_errors: [{ line, column, rule, message }]`，
  如 `{"line": 199, "column": 3, "rule": "forbidden-api", "message": "不能用 fetch：不能自己发请求，取数用 sdk.query()"}`。
  一次把问题都列出来，按行号排。`rule`：`structure`（块的写法）、`syntax`（语法）、`import`（引入了不让引的东西）、`dynamic-import`、
  `forbidden-api`、`global-access`、`forbidden-tag`、`external-url`、`v-html`、`style`、`unknown-source`（数据源的名字清单里没有）、
  `compile` / `bundle`（编译、打包出错）。
- 都没问题：`build_status = "ok"`，可以发布。

`/pages/check` 回 `{ ok, manifest_errors, build_errors, sources }`，不留版本，给「写完先自己查一遍」用。

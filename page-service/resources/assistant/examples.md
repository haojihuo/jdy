下面两个范例是照上面的开发说明写的、能编译通过的页面。里面的系统号、栏目号、数据流号、字段名都是举例，**做的时候一律以 `get_fields` 看到的为准**。

## 范例一：数据大屏（读数据流出数字和图，读表单出最新动态）

要点：数字和图从数据流来（全量、算好的）；表单只拿最近几条做动态；定时自己更新；没数据时图表给 `null`。

清单：

```json
{
  "sources": [
    { "key": "by_dept", "from": { "flow": 31 }, "fields": ["c_0", "c_1", "c_2"], "page_size": 50 },
    {
      "key": "latest",
      "from": { "form": [7, 210] },
      "fields": ["title", "dept", "level", "created_on"],
      "sort": { "field": "created_on", "dir": "desc" },
      "page_size": 8
    }
  ]
}
```

（数据流 31 的列：`c_0` 部门、`c_1` 工单数、`c_2` 已完成数。）

源码：

```vue
<template>
  <PgPage title="工单看板" :subtitle="updatedAt ? `统计更新于 ${updatedAt}` : ''">
    <template #actions>
      <PgButton small type="primary" @click="toggleFull">{{ full ? '退出全屏' : '全屏' }}</PgButton>
    </template>

    <PgGrid :cols="3" :min="200">
      <PgStat label="工单总数" :value="sum.total" unit="张" tone="primary" />
      <PgStat label="已完成" :value="sum.finished" unit="张" tone="success" :hint="`完成率 ${sum.rate}`" />
      <PgStat label="未完成" :value="sum.total - sum.finished" unit="张" tone="warning" />
    </PgGrid>

    <PgGrid :cols="3" :min="300">
      <PgCard title="各部门工单" sub="工单数 / 已完成" :span="2">
        <PgChart :option="deptOption" :height="320" empty="还没有工单" />
      </PgCard>
      <PgCard title="工单最多的部门">
        <PgRank :items="rank" unit="张" :limit="8" empty="还没有工单" />
      </PgCard>
    </PgGrid>

    <PgCard title="最新工单" :sub="`共 ${latest.total.value} 张，显示最近 8 张`" flush>
      <PgTable :columns="columns" :rows="latest.items.value" :loading="latest.loading.value" empty="还没有工单">
        <template #cell-level="{ value }">
          <PgTag :tone="sdk.text(value) === '紧急' ? 'danger' : 'default'">{{ sdk.text(value) || '—' }}</PgTag>
        </template>
      </PgTable>
      <p v-if="latest.error.value" class="err">{{ latest.error.value }}</p>
    </PgCard>
  </PgPage>
</template>

<script setup>
import { computed, ref } from 'vue';
import { sdk, useQuery } from 'page-sdk';

// 数据流是定时算出来的，60 秒看一次够了
const byDept = useQuery('by_dept', {}, { refresh: 60 });
const latest = useQuery('latest', {}, { refresh: 60 });

const updatedAt = computed(() => (byDept.data.value && byDept.data.value.updated_at) || '');

const sum = computed(() => {
  const rows = byDept.items.value;
  const total = rows.reduce((n, r) => n + sdk.number(r.c_1), 0);
  const finished = rows.reduce((n, r) => n + sdk.number(r.c_2), 0);
  return { total, finished, rate: total ? `${Math.round((finished / total) * 100)}%` : '—' };
});

const deptOption = computed(() => {
  const rows = byDept.items.value;
  if (!rows.length) return null; // 没数据时给 null，PgChart 显示空状态
  return {
    tooltip: { trigger: 'axis' },
    legend: { top: 0 },
    xAxis: { type: 'category', data: rows.map((r) => sdk.text(r.c_0)) },
    yAxis: { type: 'value', minInterval: 1 },
    series: [
      { name: '工单数', type: 'bar', barMaxWidth: 28, data: rows.map((r) => sdk.number(r.c_1)) },
      { name: '已完成', type: 'bar', barMaxWidth: 28, data: rows.map((r) => sdk.number(r.c_2)) },
    ],
  };
});

const rank = computed(() =>
  byDept.items.value
    .map((r) => ({ name: sdk.text(r.c_0), value: sdk.number(r.c_1) }))
    .sort((a, b) => b.value - a.value),
);

const columns = [
  { key: 'title', label: '工单' },
  { key: 'dept', label: '部门', width: 140 },
  { key: 'level', label: '紧急程度', width: 100, align: 'center' },
  { key: 'created_on', label: '提交时间', width: 160, type: 'datetime' },
];

const full = ref(false);
async function toggleFull() {
  full.value = await sdk.fullscreen();
}
</script>

<style scoped>
.err {
  margin: 0;
  padding: 10px 16px;
  color: var(--pg-danger);
  font-size: 13px;
}
</style>
```

## 范例二：个人自助页（每个人只看到自己的）

要点：「只看自己的」写在清单的 `where` 里（`"$me"`，字段要是成员字段），服务器加、页面去不掉；每个身份（我提交的 / 我负责的）一个数据源；数字用查询结果的 `total`，不要数当前这一页；筛选项变了把页码拨回 1。

清单：

```json
{
  "sources": [
    {
      "key": "mine",
      "from": { "form": [7, 210] },
      "fields": ["title", "level", "status", "handler", "created_on", "deadline"],
      "where": [{ "field": "submitter", "eq": "$me" }],
      "params": { "status": { "eq": "status" }, "keyword": { "like": ["title"] } },
      "sort": { "field": "created_on", "dir": "desc" },
      "page_size": 10
    },
    {
      "key": "todo",
      "from": { "form": [7, 210] },
      "fields": ["title", "level", "status", "submitter", "deadline"],
      "where": [{ "field": "handler", "eq": "$me" }, { "field": "status", "ne": "已完成" }],
      "sort": { "field": "deadline", "dir": "asc" },
      "page_size": 10
    }
  ]
}
```

源码：

```vue
<template>
  <PgPage :title="me.name ? `${me.name}的工单` : '我的工单'" subtitle="只显示和你自己有关的工单">
    <PgGrid :cols="2" :min="220">
      <PgStat label="我提交的" :value="mine.total.value" unit="张" tone="primary" />
      <PgStat label="等我处理的" :value="todo.total.value" unit="张" :tone="todo.total.value ? 'warning' : 'success'" />
    </PgGrid>

    <PgCard title="等我处理的" :sub="`共 ${todo.total.value} 张，按期限从近到远`" flush>
      <PgTable
        v-model:page="todoPage"
        :columns="todoColumns"
        :rows="todo.items.value"
        :loading="todo.loading.value"
        :total="todo.total.value"
        :page-size="10"
        empty="没有等你处理的工单"
      />
      <p v-if="todo.error.value" class="err">{{ todo.error.value }}</p>
    </PgCard>

    <PgCard title="我提交的" flush>
      <div class="bar">
        <PgFilterBar>
          <PgInput v-model="keyword" label="搜索" placeholder="工单标题" :width="220" />
          <PgSelect v-model="status" label="状态" :options="['待处理', '处理中', '已完成']" :width="130" />
        </PgFilterBar>
      </div>
      <PgTable
        v-model:page="minePage"
        :columns="mineColumns"
        :rows="mine.items.value"
        :loading="mine.loading.value"
        :total="mine.total.value"
        :page-size="10"
        empty="你还没有提交过工单"
      >
        <template #cell-status="{ value }">
          <PgTag :tone="statusTone(value)">{{ sdk.text(value) || '—' }}</PgTag>
        </template>
      </PgTable>
      <p v-if="mine.error.value" class="err">{{ mine.error.value }}</p>
    </PgCard>
  </PgPage>
</template>

<script setup>
import { reactive, ref, watch } from 'vue';
import { sdk, useQuery } from 'page-sdk';

const me = reactive({ name: '' });
sdk.me().then((who) => {
  me.name = who.name;
});

const todoPage = ref(1);
const todo = useQuery('todo', () => ({ page: todoPage.value }), { refresh: 60 });

const keyword = ref('');
const status = ref('');
const minePage = ref(1);
// 筛选项一变，回到第一页
watch([keyword, status], () => {
  minePage.value = 1;
});
const mine = useQuery('mine', () => ({ keyword: keyword.value, status: status.value, page: minePage.value }));

const todoColumns = [
  { key: 'title', label: '工单' },
  { key: 'level', label: '紧急程度', width: 100 },
  { key: 'submitter', label: '提交人', width: 120 },
  { key: 'deadline', label: '处理期限', width: 120, type: 'date' },
];
const mineColumns = [
  { key: 'title', label: '工单' },
  { key: 'status', label: '状态', width: 100, align: 'center' },
  { key: 'handler', label: '处理人', width: 120 },
  { key: 'created_on', label: '提交时间', width: 160, type: 'datetime' },
  { key: 'deadline', label: '处理期限', width: 120, type: 'date' },
];

function statusTone(value) {
  const name = sdk.text(value);
  if (name === '已完成') return 'success';
  if (name === '处理中') return 'primary';
  return 'warning';
}
</script>

<style scoped>
.bar {
  padding: 12px 16px;
  border-bottom: 1px solid var(--pg-line);
}
.err {
  margin: 0;
  padding: 10px 16px;
  color: var(--pg-danger);
  font-size: 13px;
}
</style>
```

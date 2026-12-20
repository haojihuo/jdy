<script setup lang="ts">
import { reactive, ref } from 'vue';
import { ElButton, ElCard, ElDatePicker, ElTabPane, ElTabs } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import ReportPanel from './modules/report-panel.vue';

/**
 * 平台端「伙伴报表」（routeKey platform-manage_partner-reports，契约 §8）：
 * 入驻漏斗、名录曝光、合作转化、委托交付、评分分布、收入，统一走 GET /api/v1/partner/admin/reports/{kind}?from&to
 * → {kpis, columns, rows}。标签页懒加载：第一次点开才请求，之后切换保留结果，改日期范围时已打开的一起刷新。
 */
defineOptions({ name: 'PlatformManagePartnerReports' });

const TABS = [
  { kind: 'funnel', title: '入驻漏斗' },
  { kind: 'directory', title: '名录曝光' },
  { kind: 'coop', title: '合作转化' },
  { kind: 'delegation', title: '委托交付' },
  { kind: 'score', title: '评分分布' },
  { kind: 'revenue', title: '收入' },
];

function ymd(d: Date): string {
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

const today = new Date();
const range = ref<[string, string]>([ymd(new Date(today.getTime() - 29 * 86_400_000)), ymd(today)]);
/** 实际生效的范围（点「查询」或改日期后才更新，避免日期选择器半选时触发请求） */
const applied = reactive({ from: range.value[0], to: range.value[1] });

const active = ref('funnel');
const opened = reactive<Record<string, boolean>>({ funnel: true });
const panels = ref<Record<string, InstanceType<typeof ReportPanel> | null>>({});

function onTab(name: string | number) {
  opened[String(name)] = true;
}

function onRange(v: [string, string] | null) {
  if (!v) return;
  applied.from = v[0];
  applied.to = v[1];
}

function refresh() {
  panels.value[active.value]?.reload();
}

function setPanel(kind: string, el: unknown) {
  panels.value[kind] = (el as InstanceType<typeof ReportPanel> | null) ?? null;
}
</script>

<template>
  <div class="partner-reports-page">
    <ElCard class="card-wrapper" shadow="never">
      <div class="page-head">
        <div>
          <h1 class="page-title">伙伴报表</h1>
          <p class="page-subtitle">入驻、名录、合作、委托、评分与收入的汇总；金额单位为元，明细可导出 CSV。</p>
        </div>
        <div class="page-head__right">
          <ElDatePicker
            v-model="range"
            type="daterange"
            value-format="YYYY-MM-DD"
            :clearable="false"
            start-placeholder="开始"
            end-placeholder="结束"
            @change="onRange"
          />
          <ElButton :icon="Refresh" @click="refresh">刷新</ElButton>
        </div>
      </div>

      <ElTabs v-model="active" @tab-change="onTab">
        <ElTabPane v-for="t in TABS" :key="t.kind" :label="t.title" :name="t.kind">
          <ReportPanel
            v-if="opened[t.kind]"
            :ref="(el: unknown) => setPanel(t.kind, el)"
            :kind="t.kind"
            :title="t.title"
            :from="applied.from"
            :to="applied.to"
          />
        </ElTabPane>
      </ElTabs>
    </ElCard>
  </div>
</template>

<style scoped>
.page-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}

.page-head__right {
  display: flex;
  align-items: center;
  gap: 10px;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.page-subtitle {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
</style>

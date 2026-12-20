<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { ElButton, ElEmpty, ElSkeleton, ElTable, ElTableColumn } from 'element-plus';
import { Download } from '@element-plus/icons-vue';
import axios from 'axios';
import { formatCents } from '@/components/billing/billing-format';
import { handlePartnerError } from '@/components/partner';
import { PartnerApiError, fetchAdminReport } from '@/service/api/partner-core';

/**
 * 单个报表标签页：KPI 卡片 + 首个数值列的横向条形图（纯 CSS，免引图表库）+ 明细表 + 导出 CSV。
 * 报表接口由各包后端分别提供（入驻漏斗 B、名录曝光 / 合作 D、委托 F、评分 E、收入 A 汇总 billing），
 * 上线有先后：接口 404 / 未就绪时只显示空状态，不弹错（避免平台管理员一打开就是一串报错）。
 */
defineOptions({ name: 'PartnerReportPanel' });

const props = defineProps<{ kind: string; title: string; from: string; to: string }>();

const loading = ref(false);
const report = ref<Api.PartnerCore.Report | null>(null);
const unavailable = ref(false);

function isNotReady(e: unknown): boolean {
  if (e instanceof PartnerApiError) return e.status === 404 || e.status === 503 || e.code === 'UPSTREAM_UNAVAILABLE';
  if (axios.isAxiosError(e)) {
    const s = e.response?.status;
    return !s || s === 404 || s === 501 || s === 502 || s === 503;
  }
  return false;
}

/** 报表由其它业务包提供、尚未接入（A 返回 pending=true） */
const pending = ref(false);

async function load() {
  loading.value = true;
  unavailable.value = false;
  pending.value = false;
  try {
    const r = await fetchAdminReport(props.kind, { from: props.from, to: props.to });
    pending.value = Boolean(r?.pending);
    report.value = {
      kpis: Array.isArray(r?.kpis) ? r.kpis : [],
      columns: Array.isArray(r?.columns) ? r.columns : [],
      rows: Array.isArray(r?.rows) ? r.rows : [],
    };
  } catch (e) {
    report.value = null;
    unavailable.value = true;
    if (!isNotReady(e)) handlePartnerError(e, `${props.title}加载失败`);
  } finally {
    loading.value = false;
  }
}

onMounted(load);
watch(() => [props.from, props.to], load);

const isEmpty = computed(() => !report.value || (!report.value.kpis.length && !report.value.rows.length));

function cellText(col: { key: string; money?: boolean }, v: unknown): string {
  if (v === null || v === undefined || v === '') return '—';
  if (col.money && Number.isFinite(Number(v))) return formatCents(Number(v));
  if (typeof v === 'number') return v.toLocaleString('zh-CN');
  return String(v);
}

function kpiText(k: Api.PartnerCore.ReportKpi): string {
  if (k.value === null || k.value === undefined) return '—';
  if (k.money && Number.isFinite(Number(k.value))) return formatCents(Number(k.value));
  if (typeof k.value === 'number') return `${k.value.toLocaleString('zh-CN')}${k.unit ?? ''}`;
  return `${k.value}${k.unit ?? ''}`;
}

/** 条形图：取第一个全是数字的列 */
const barColumn = computed(() => {
  const r = report.value;
  if (!r) return null;
  return r.columns.find((c) => r.rows.length > 0 && r.rows.every((row) => Number.isFinite(Number(row.values?.[c.key] ?? NaN)))) ?? null;
});

const bars = computed(() => {
  const r = report.value;
  const col = barColumn.value;
  if (!r || !col) return [];
  const vals = r.rows.map((row) => Number(row.values[col.key]));
  const max = Math.max(...vals, 0);
  return r.rows.slice(0, 20).map((row, i) => ({
    label: row.label,
    value: vals[i],
    text: cellText(col, vals[i]),
    width: max > 0 ? Math.max(2, Math.round((vals[i] / max) * 100)) : 0,
  }));
});

const tableData = computed(() => (report.value?.rows ?? []).map((row) => ({ label: row.label, ...row.values })));

function csvCell(v: unknown): string {
  const s = v === null || v === undefined ? '' : String(v);
  return /[",\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
}

/** 前端按当前表格导出（金额列导出为元，便于表格软件计算）；加 BOM 让 Excel 认出 UTF-8 */
function exportCsv() {
  const r = report.value;
  if (!r) return;
  const head = ['项目', ...r.columns.map((c) => (c.money ? `${c.name}（元）` : c.name))];
  const lines = [head.map(csvCell).join(',')];
  for (const row of r.rows) {
    const cells = [row.label, ...r.columns.map((c) => {
      const v = row.values[c.key];
      return c.money && Number.isFinite(Number(v)) ? (Number(v) / 100).toFixed(2) : v;
    })];
    lines.push(cells.map(csvCell).join(','));
  }
  const blob = new Blob([`﻿${lines.join('\n')}`], { type: 'text/csv;charset=utf-8' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `伙伴报表-${props.title}-${props.from}至${props.to}.csv`;
  a.click();
  setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}

defineExpose({ reload: load });
</script>

<template>
  <div class="rp">
    <ElSkeleton v-if="loading && !report" :rows="6" animated />
    <ElEmpty v-else-if="pending" description="该报表的数据由对应业务模块提供，尚未接入" />
    <ElEmpty v-else-if="unavailable || isEmpty" description="报表接口未就绪或暂无数据">
      <ElButton @click="load">重新加载</ElButton>
    </ElEmpty>

    <template v-else-if="report">
      <div v-if="report.kpis.length" class="rp-kpis">
        <div v-for="k in report.kpis" :key="k.key" class="rp-kpi">
          <span class="rp-kpi__name">{{ k.name }}</span>
          <strong class="rp-kpi__value">{{ kpiText(k) }}</strong>
        </div>
      </div>

      <section v-if="bars.length && barColumn" class="rp-bars">
        <h4 class="rp-title">{{ barColumn.name }}</h4>
        <div v-for="b in bars" :key="b.label" class="rp-bar">
          <span class="rp-bar__label" :title="b.label">{{ b.label }}</span>
          <div class="rp-bar__track"><i :style="{ width: `${b.width}%` }" /></div>
          <span class="rp-bar__value">{{ b.text }}</span>
        </div>
      </section>

      <div class="rp-table-head">
        <h4 class="rp-title">明细</h4>
        <ElButton size="small" :icon="Download" :disabled="!report.rows.length" @click="exportCsv">导出 CSV</ElButton>
      </div>
      <ElTable v-loading="loading" :data="tableData" border stripe size="small" empty-text="暂无明细">
        <ElTableColumn prop="label" label="项目" min-width="160" fixed="left" />
        <ElTableColumn v-for="c in report.columns" :key="c.key" :label="c.name" min-width="120" align="right">
          <template #default="{ row }">{{ cellText(c, row[c.key]) }}</template>
        </ElTableColumn>
      </ElTable>
    </template>
  </div>
</template>

<style scoped>
.rp-kpis {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
  gap: 12px;
  margin-bottom: 18px;
}

.rp-kpi {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 14px 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-fill-color-lighter);
}

.rp-kpi__name {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.rp-kpi__value {
  font-size: 20px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.rp-title {
  margin: 0 0 8px;
  font-size: 14px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.rp-bars {
  margin-bottom: 18px;
}

.rp-bar {
  display: grid;
  grid-template-columns: 160px 1fr 110px;
  align-items: center;
  gap: 10px;
  padding: 3px 0;
  font-size: 13px;
}

.rp-bar__label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--el-text-color-regular);
}

.rp-bar__track {
  height: 10px;
  overflow: hidden;
  border-radius: 99px;
  background: var(--el-fill-color);
}

.rp-bar__track i {
  display: block;
  height: 100%;
  border-radius: inherit;
  background: var(--el-color-primary);
}

.rp-bar__value {
  text-align: right;
  color: var(--el-text-color-primary);
}

.rp-table-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}

.rp-table-head .rp-title {
  margin: 0;
}
</style>

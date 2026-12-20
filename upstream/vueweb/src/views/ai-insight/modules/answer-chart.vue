<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ElButton, ElIcon, ElTooltip } from 'element-plus';
import * as echarts from 'echarts';
import { Download } from '@element-plus/icons-vue';
import type { MarkdownTable } from '../utils/markdown';
import { toNumber } from '../utils/markdown';
import { type CellFormat, cellNumber, formatCell } from '../utils/format';
import { jdy2EscapeHtml as esc } from '@/utils/jdy2-safe-url';

/**
 * 回答里的图。两种来源：
 *  - jdy:chart 块（服务端已把第 N 步的数据塞进 data，并选好 type）：bar / line / pie / hbar / stacked；
 *  - 老式回答没有块时，从 Markdown 表格里抠出来的 table（自动判断折线 / 柱状）。
 */
export type ChartType = 'bar' | 'line' | 'pie' | 'hbar' | 'stacked';

export interface ChartBlock {
  title?: string;
  step?: number;
  type?: ChartType;
  verified?: boolean;
  truncated?: boolean;
  error?: string;
  data?: { columns: string[]; formats?: CellFormat[]; rows: unknown[][] };
  source?: { form?: string; time?: string; scope?: string };
}

const props = defineProps<{ table?: MarkdownTable; block?: ChartBlock }>();

const el = ref<HTMLDivElement | null>(null);
let chart: echarts.ECharts | null = null;

const PALETTE = ['#4f6bff', '#8b5cf6', '#10b981', '#f59e0b', '#ef4444', '#06b6d4', '#ec4899', '#84cc16'];

interface Prepared {
  categories: string[];
  series: Array<{ name: string; data: number[]; format: CellFormat }>;
  type: ChartType;
}

const prepared = computed<Prepared | null>(() => {
  if (props.block?.data) {
    const { columns, rows, formats } = props.block.data;
    const categories = rows.map((r) => String(r[0] ?? ''));
    const series = columns
      .map((name, i) => ({ name, i, format: (formats?.[i] ?? 'number') as CellFormat }))
      .filter((c) => c.i > 0 && c.format !== 'text')
      .map((c) => ({ name: c.name, format: c.format, data: rows.map((r) => cellNumber(r[c.i]) ?? 0) }));
    if (!series.length || !categories.length) return null;
    return { categories, series, type: props.block.type ?? 'bar' };
  }
  if (props.table) {
    const idxs = props.table.columns
      .map((_, i) => i)
      .filter((i) => i > 0 && props.table!.rows.every((r) => toNumber(r[i] ?? '') !== null));
    const categories = props.table.rows.map((r) => (r[0] ?? '').replace(/\*\*/g, ''));
    const series = idxs.map((i) => ({
      name: props.table!.columns[i].replace(/\*\*/g, ''),
      format: 'number' as CellFormat,
      data: props.table!.rows.map((r) => toNumber(r[i] ?? '') ?? 0),
    }));
    const isTime = categories.every((c) => /^\d{4}([-/.]\d{1,2}){0,2}|^\d{1,2}月|^Q[1-4]|季度|^W\d|周$/.test(c));
    return { categories, series, type: isTime || categories.length > 12 ? 'line' : 'bar' };
  }
  return null;
});

const title = computed(() => props.block?.title ?? '');

const height = computed(() => {
  if (!prepared.value) return 240;
  if (prepared.value.type === 'hbar') return Math.min(520, Math.max(200, 28 * prepared.value.categories.length + 40));
  if (prepared.value.type === 'pie') return 280;
  return 260;
});

function valueFormatter(format: CellFormat) {
  return (v: unknown) => formatCell(v, format);
}

function buildOption(p: Prepared): echarts.EChartsOption {
  const multi = p.series.length > 1;
  const base: echarts.EChartsOption = {
    color: PALETTE,
    tooltip: { trigger: p.type === 'pie' ? 'item' : 'axis', confine: true },
    legend: multi || p.type === 'pie' ? { top: 0, type: 'scroll', textStyle: { fontSize: 11 } } : undefined,
  };

  if (p.type === 'pie') {
    const s = p.series[0];
    return {
      ...base,
      tooltip: { trigger: 'item', 
        // R2-10：ECharts 的 tooltip 默认按 HTML 渲染，回调返回值直接进 innerHTML；分类名 / 系列名是业务数据，必须转义
        formatter: (params: any) =>
          `${esc(params.name)}<br/>${esc(s.name)}：${esc(formatCell(params.value, s.format))}（${esc(params.percent)}%）`,
      },
      series: [
        {
          type: 'pie',
          radius: ['42%', '70%'],
          center: ['50%', '56%'],
          avoidLabelOverlap: true,
          itemStyle: { borderRadius: 4, borderColor: '#fff', borderWidth: 2 },
          label: { formatter: '{b}\n{d}%', fontSize: 11 },
          data: p.categories.map((name, i) => ({ name, value: s.data[i] })),
        },
      ],
    };
  }

  const horizontal = p.type === 'hbar';
  // 横向条形图时类目轴和数值轴互换，ECharts 的 XAXisOption / YAXisOption 类型互不兼容，这里放宽
  const categoryAxis: Record<string, unknown> = {
    type: 'category',
    data: horizontal ? [...p.categories].reverse() : p.categories,
    axisLabel: horizontal
      ? { fontSize: 11, width: 90, overflow: 'truncate' }
      : { interval: p.categories.length > 14 ? 'auto' : 0, rotate: p.categories.length > 8 ? 30 : 0, fontSize: 11 },
    axisTick: { alignWithLabel: true },
  };
  const valueAxis: Record<string, unknown> = {
    type: 'value',
    splitLine: { lineStyle: { type: 'dashed' } },
    axisLabel: { fontSize: 11, formatter: (v: number) => (Math.abs(v) >= 10000 ? `${v / 10000}万` : String(v)) },
  };

  const kind: 'bar' | 'line' = p.type === 'line' ? 'line' : 'bar';
  return {
    ...base,
    grid: { left: 8, right: 16, top: multi ? 36 : 16, bottom: 8, containLabel: true },
    xAxis: (horizontal ? valueAxis : categoryAxis) as echarts.EChartsOption['xAxis'],
    yAxis: (horizontal ? categoryAxis : valueAxis) as echarts.EChartsOption['yAxis'],
    series: p.series.map((s) => ({
      name: s.name,
      type: kind,
      stack: p.type === 'stacked' ? 'total' : undefined,
      data: horizontal ? [...s.data].reverse() : s.data,
      smooth: kind === 'line',
      symbolSize: 6,
      barMaxWidth: horizontal ? 18 : 36,
      itemStyle: kind === 'bar' ? { borderRadius: horizontal ? [0, 4, 4, 0] : [4, 4, 0, 0] } : undefined,
      areaStyle: kind === 'line' && !multi ? { opacity: 0.08 } : undefined,
      tooltip: { valueFormatter: valueFormatter(s.format) },
      label:
        (horizontal || p.categories.length <= 8) && !multi
          ? { show: true, position: horizontal ? 'right' : 'top', fontSize: 11, formatter: (params: any) => formatCell(params.value, s.format) }
          : undefined,
    })),
  };
}

function render() {
  if (!el.value || !prepared.value) return;
  if (!chart) chart = echarts.init(el.value);
  chart.setOption(buildOption(prepared.value), true);
  chart.resize();
}

function resize() {
  chart?.resize();
}

function exportPng() {
  if (!chart) return;
  const url = chart.getDataURL({ type: 'png', pixelRatio: 2, backgroundColor: '#fff' });
  const a = document.createElement('a');
  a.href = url;
  a.download = `${(title.value || '图表').replace(/[\\/:*?"<>|]/g, '_')}.png`;
  a.click();
}

onMounted(() => {
  render();
  window.addEventListener('resize', resize);
});

watch(prepared, render, { deep: true });
watch(height, () => setTimeout(resize));

onBeforeUnmount(() => {
  window.removeEventListener('resize', resize);
  chart?.dispose();
  chart = null;
});
</script>

<template>
  <div v-if="prepared" class="ai-insight-chart">
    <div v-if="title || block" class="ai-insight-chart__head">
      <div class="ai-insight-chart__title">
        <span>{{ title || '图表' }}</span>
        <span v-if="block?.verified" class="ai-insight-chart__verified">已核对</span>
      </div>
      <ElTooltip content="导出图片" placement="top">
        <ElButton text size="small" class="ai-insight-chart__export" @click="exportPng">
          <ElIcon><Download /></ElIcon>
        </ElButton>
      </ElTooltip>
    </div>
    <div ref="el" class="ai-insight-chart__canvas" :style="{ height: `${height}px` }" />
    <div v-if="block?.truncated" class="ai-insight-chart__note">组数较多，只画了前 {{ prepared.categories.length }} 组</div>
  </div>
  <div v-else-if="block?.error" class="ai-insight-chart ai-insight-chart--empty">{{ block.error }}</div>
</template>

<style scoped lang="scss">
.ai-insight-chart {
  margin: 10px 0 12px;
  padding: 10px 12px 6px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-bg-color);
}

.ai-insight-chart--empty {
  padding: 10px 12px;
  color: var(--el-text-color-placeholder);
  font-size: 12.5px;
}

.ai-insight-chart__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 4px;
}

.ai-insight-chart__title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13.5px;
  font-weight: 600;
  color: #1f2a44;
}

.ai-insight-chart__verified {
  padding: 1px 6px;
  border-radius: 999px;
  background: #e6f7f0;
  color: #0f9d75;
  font-size: 11px;
  font-weight: 500;
}

.ai-insight-chart__export {
  color: var(--el-text-color-secondary);
}

.ai-insight-chart__canvas {
  width: 100%;
}

.ai-insight-chart__note {
  margin-top: 2px;
  color: var(--el-text-color-placeholder);
  font-size: 11.5px;
}
</style>

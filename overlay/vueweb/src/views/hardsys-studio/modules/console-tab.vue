<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElButton, ElEmpty, ElTag } from 'element-plus';
import { type HsSearchLogRow, type HsUsage, fetchHsSearchLog, fetchHsUsage } from '@/service/api/hardsys';
import { formatPoints } from '@/service/api/ai-quota';
import type { PmState } from '../composables/use-pm';

/**
 * 右栏「控制台」：实时日志（研究 / 提问门 / 错误）、搜索词日志（可核对里面没有客户数据）、费用与用量（阶段 × 模型）。
 */
const props = defineProps<{ systemId: number; pm: PmState }>();

const view = ref<'log' | 'search' | 'usage'>('log');
const searchLog = ref<HsSearchLogRow[]>([]);
const usage = ref<HsUsage | null>(null);
const loading = ref(false);
const logRef = ref<HTMLElement | null>(null);
const follow = ref(true);

const logs = computed(() => props.pm.logs.value);
watch(
  () => logs.value.length,
  () => {
    if (!follow.value) return;
    nextTick(() => {
      const el = logRef.value;
      if (el) el.scrollTop = el.scrollHeight;
    });
  },
);

async function loadSearch() {
  loading.value = true;
  try {
    searchLog.value = (await fetchHsSearchLog(props.systemId)).items;
  } finally {
    loading.value = false;
  }
}
async function loadUsage() {
  loading.value = true;
  try {
    usage.value = await fetchHsUsage(props.systemId);
  } finally {
    loading.value = false;
  }
}
watch(view, (v) => {
  if (v === 'search') loadSearch();
  if (v === 'usage') loadUsage();
});

const levelType: Record<string, 'info' | 'warning' | 'danger' | 'success'> = { info: 'info', warn: 'warning', error: 'danger', debug: 'info' };
function fmtMs(ms: number) {
  const s = Math.round(ms / 1000);
  return s < 60 ? `${s}s` : `${Math.floor(s / 60)}m${s % 60}s`;
}
function fmtK(n: number) {
  return n >= 1000 ? `${(n / 1000).toFixed(1)}k` : String(n);
}
const sceneRows = computed(() => Object.entries(usage.value?.by_scene ?? {}).map(([k, v]) => ({ key: k, label: usage.value?.scene_labels?.[k] ?? k, points: v })));
const quotaText = computed(() => {
  const q = usage.value?.quota;
  if (!q) return '';
  if (q.unlimited || !q.enforced) return `企业本月已用 ${formatPoints(q.used ?? 0)} 点（不限额）`;
  return `企业本月已用 ${formatPoints(q.used)} / ${formatPoints(q.limit)} 点，剩 ${formatPoints(Math.max(0, q.remaining))} 点${q.resets_at_label ? `，${q.resets_at_label}重置` : ''}`;
});
</script>

<template>
  <div class="h-full flex flex-col">
    <div class="shrink-0 flex items-center gap-6px border-b border-#ebeef5 px-12px py-8px">
      <ElButton size="small" :type="view === 'log' ? 'primary' : 'default'" text bg @click="view = 'log'">日志 {{ logs.length }}</ElButton>
      <ElButton size="small" :type="view === 'search' ? 'primary' : 'default'" text bg @click="view = 'search'">搜索词</ElButton>
      <ElButton size="small" :type="view === 'usage' ? 'primary' : 'default'" text bg @click="view = 'usage'">费用与用量</ElButton>
      <span class="flex-1" />
      <ElButton v-if="view === 'log'" size="small" text @click="follow = !follow">{{ follow ? '停止跟随' : '跟随' }}</ElButton>
      <ElButton v-else size="small" text :loading="loading" @click="view === 'search' ? loadSearch() : loadUsage()">刷新</ElButton>
    </div>

    <div v-if="view === 'log'" ref="logRef" class="min-h-0 flex-1 overflow-y-auto bg-#1e1f22 px-12px py-8px font-mono text-12px leading-20px text-#d4d4d4">
      <div v-if="!logs.length" class="py-20px text-center text-#6b6f76">这里会实时显示 PM 的工作日志（研究 / 提问门 / 预算 / 错误）。页面打开前的日志不回放。</div>
      <div v-for="l in logs" :key="l.id" class="flex gap-8px">
        <span class="shrink-0 text-#6b6f76">{{ l.at?.slice(11, 19) }}</span>
        <span class="shrink-0 w-44px" :class="l.level === 'error' ? 'text-#f56c6c' : l.level === 'warn' ? 'text-#e6a23c' : l.level === 'debug' ? 'text-#6b6f76' : 'text-#67c23a'">{{ l.level }}</span>
        <span class="break-all">{{ l.text }}</span>
      </div>
    </div>

    <div v-else-if="view === 'search'" v-loading="loading" class="min-h-0 flex-1 overflow-y-auto px-12px py-8px">
      <div class="mb-6px text-12px text-#909399">搜索词只含公开术语；带「已剔除」的是 PM 原词里出现了企业名 / 人名 / 部门名 / 手机号等，发出前已去掉。</div>
      <ElEmpty v-if="!searchLog.length" description="还没有检索" />
      <table v-else class="hs-table">
        <thead><tr><th style="width: 70px">时间</th><th>搜索词</th><th style="width: 54px">结果</th><th style="width: 120px">各引擎</th></tr></thead>
        <tbody>
          <tr v-for="r in searchLog" :key="r.id">
            <td class="text-#909399">{{ r.created_at?.slice(11, 19) }}</td>
            <td>{{ r.query }} <ElTag v-if="r.scrubbed" size="small" type="warning" effect="plain">已剔除</ElTag></td>
            <td>{{ r.results }}</td>
            <td class="text-#909399">
              <span v-for="(n, k) in r.per_provider ?? {}" :key="k" class="mr-6px">{{ k }} {{ n }}</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div v-else v-loading="loading" class="min-h-0 flex-1 overflow-y-auto px-12px py-8px">
      <ElEmpty v-if="!usage" description="加载中" />
      <template v-else>
        <div class="mb-10px grid grid-cols-5 gap-8px text-center">
          <div class="rounded-8px bg-#ecf5ff p-8px"><div class="text-16px font-600 text-#409eff">{{ formatPoints(usage.total.points) }}</div><div class="text-11px text-#909399">本会话 AI 点数</div></div>
          <div class="rounded-8px bg-#f7f8fa p-8px"><div class="text-16px font-600">{{ usage.total.calls }}</div><div class="text-11px text-#909399">模型调用</div></div>
          <div class="rounded-8px bg-#f7f8fa p-8px"><div class="text-16px font-600">{{ fmtK(usage.total.prompt_tokens) }} / {{ fmtK(usage.total.completion_tokens) }}</div><div class="text-11px text-#909399">tokens 入 / 出</div></div>
          <div class="rounded-8px bg-#f7f8fa p-8px"><div class="text-16px font-600">{{ usage.searches }}</div><div class="text-11px text-#909399">检索（剔除 {{ usage.searches_scrubbed }}）</div></div>
          <div class="rounded-8px bg-#f7f8fa p-8px"><div class="text-16px font-600">{{ fmtMs(usage.elapsed_s * 1000) }}</div><div class="text-11px text-#909399">已用时长</div></div>
        </div>
        <div class="mb-6px text-12px text-#909399">
          这套系统累计 {{ formatPoints(usage.system.points) }} 点 / {{ usage.system.calls }} 次调用<span v-if="usage.system.unbilled">（{{ usage.system.unbilled }} 次未记账，会自动补报）</span>
          <template v-if="sceneRows.length"> · 本会话：<span v-for="(s, i) in sceneRows" :key="s.key">{{ i ? '，' : '' }}{{ s.label }} {{ formatPoints(s.points) }} 点</span></template>
        </div>
        <div v-if="quotaText" class="mb-6px text-12px" :class="usage.quota?.exhausted ? 'text-#f56c6c' : usage.quota?.warn ? 'text-#e6a23c' : 'text-#909399'">
          {{ quotaText }} · 1 点 ≈ 1,000 token，推理模型加权，和平台其它 AI 功能共用同一额度
        </div>
        <div class="mb-6px text-12px text-#909399">
          保险丝：检索 ≤ {{ usage.budget.max_searches }} · 时长 ≤ {{ usage.budget.max_minutes }} 分钟 · tokens ≤ {{ fmtK(usage.budget.max_tokens) }} · 循环 ≤ {{ usage.budget.max_loops }}
        </div>
        <table class="hs-table">
          <thead><tr><th>阶段</th><th>模型</th><th>次数</th><th>入 / 出 / 思考 tokens</th><th>点数</th><th>耗时</th><th>错误</th></tr></thead>
          <tbody>
            <tr v-for="r in usage.by_stage" :key="`${r.stage}-${r.model}`">
              <td>{{ r.stage }}</td>
              <td class="font-mono">{{ r.model }}</td>
              <td>{{ r.calls }}</td>
              <td>{{ fmtK(r.prompt_tokens) }} / {{ fmtK(r.completion_tokens) }} / {{ fmtK(r.reasoning_tokens) }}</td>
              <td>{{ formatPoints(r.points) }}</td>
              <td>{{ fmtMs(r.duration_ms) }}</td>
              <td :class="r.errors ? 'text-#f56c6c' : ''">{{ r.errors }}</td>
            </tr>
          </tbody>
        </table>
      </template>
    </div>
  </div>
</template>

<style scoped>
.hs-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}
.hs-table th,
.hs-table td {
  border-bottom: 1px solid #ebeef5;
  padding: 5px 6px;
  text-align: left;
  vertical-align: top;
}
.hs-table th {
  color: #909399;
  font-weight: 500;
}
</style>

<script setup lang="ts">
import { computed } from 'vue';
import { ElTable, ElTableColumn, ElTag } from 'element-plus';
import { FIELD_LABEL, fmtAt, shortJson } from './log-center-dict';

/**
 * 系统运行各页签的列表（X1 LG4 / LG5 的 sys/top、jobs、job-runs、health、sync）：按前 20 行出现过的键自动出列，最多 14 列。
 * 认识的键给中文名；ok / exit_code / level 着色；时间类字段统一格式。
 */
defineOptions({ name: 'LogGenericTable' });

const props = defineProps<{ items: Array<Record<string, any>>; loading?: boolean; empty?: string }>();

const SYS_LABEL: Record<string, string> = {
  bucket: '时间段',
  service: '服务',
  signature: '指纹',
  count: '次数',
  sample: '样例（已脱敏）',
  first_at: '首次',
  last_at: '最近',
  job: '任务',
  started_at: '开始',
  ended_at: '结束',
  exit_code: '退出码',
  duration: '耗时',
  duration_ms: '耗时（ms）',
  lines: '输出行数',
  error_sample: '错误样例',
  target: '检查项',
  ok: '结果',
  latency_ms: '延迟（ms）',
  path: '接口',
  p95_ms: 'P95（ms）',
  avg_ms: '平均（ms）',
  max_ms: '最大（ms）',
  key: '日志',
  title: '名称',
  updated_at: '更新时间',
  file_key: '日志文件',
  runs: '次数',
  fails: '失败',
  max_duration_ms: '最长耗时（ms）',
  last_exit_code: '最近退出码',
  last_fail_at: '最近失败',
  last_fail_exit_code: '失败退出码',
  last_fail_sample: '失败样例',
  run_user: '运行用户',
  check_kind: '检查类型',
  value: '值',
  source_key: '来源',
  last_id: '游标',
  rows_total: '累计行数',
  last_run_at: '最近运行',
  last_ok_at: '最近成功',
  last_error: '最近错误',
  error_at: '出错时间',
  hour: '小时',
};

const TIME_KEYS = new Set(['at', 'bucket', 'first_at', 'last_at', 'started_at', 'ended_at', 'updated_at', 'created_at', 'last_fail_at', 'last_run_at', 'last_ok_at', 'error_at']);

const columns = computed(() => {
  const keys: string[] = [];
  props.items.slice(0, 20).forEach((row) => {
    Object.keys(row ?? {}).forEach((k) => {
      if (!keys.includes(k) && k !== 'at_utc') keys.push(k);
    });
  });
  return keys.slice(0, 14).map((k) => ({ key: k, label: SYS_LABEL[k] ?? FIELD_LABEL[k] ?? k }));
});

function text(k: string, v: unknown): string {
  if (v === null || v === undefined || v === '') return '—';
  if (TIME_KEYS.has(k) && typeof v === 'string') return fmtAt(v);
  if (typeof v === 'object') return shortJson(v, 200);
  return String(v);
}

function tagType(k: string, v: unknown): 'success' | 'danger' | 'warning' | 'info' | null {
  if (k === 'ok') return v === true || v === 1 || v === '1' ? 'success' : 'danger';
  if ((k === 'exit_code' || k === 'last_exit_code') && v !== null && v !== undefined) return Number(v) === 0 ? 'success' : 'danger';
  if (k === 'level') return String(v).toLowerCase().includes('err') || String(v).toLowerCase() === 'critical' ? 'danger' : 'warning';
  return null;
}
</script>

<template>
  <ElTable v-loading="Boolean(loading)" :data="items" size="small" border stripe :empty-text="empty || '暂无数据'">
    <ElTableColumn v-for="col in columns" :key="col.key" :label="col.label" min-width="110" show-overflow-tooltip>
      <template #default="{ row }">
        <ElTag v-if="tagType(col.key, row[col.key])" size="small" :type="tagType(col.key, row[col.key]) || 'info'">
          {{ col.key === 'ok' ? (tagType(col.key, row[col.key]) === 'success' ? '正常' : '异常') : text(col.key, row[col.key]) }}
        </ElTag>
        <span v-else>{{ text(col.key, row[col.key]) }}</span>
      </template>
    </ElTableColumn>
  </ElTable>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElIcon } from 'element-plus';
import { ArrowDown } from '@element-plus/icons-vue';
import type { AiInsightEvidence } from '@/service/api/ai-insight';

/**
 * 「依据」：这次回答查了哪些表、什么条件、拿到了什么。默认折叠成一行，点开看明细。
 * 让用户能核对数字从哪来，而不是只能信或不信。
 */
const props = defineProps<{ evidence: AiInsightEvidence[]; scopeLabel?: string | null }>();

const open = ref(false);

const forms = computed(() => {
  const names = new Set<string>();
  props.evidence.forEach((e) => {
    const m = /「(.+?)」/.exec(e.title);
    if (m) names.add(m[1]);
  });
  return [...names];
});

function describe(args: Record<string, unknown>): string {
  const parts: string[] = [];
  const time = args.time as { start?: string; end?: string } | undefined;
  if (time?.start) parts.push(`${time.start} ~ ${time.end ?? time.start}`);
  const metrics = args.metrics as
    | Array<{ field?: string; aggregation?: string; name?: string }>
    | undefined;
  if (metrics?.length)
    parts.push(metrics.map((m) => `${m.name ?? m.field}(${m.aggregation ?? 'sum'})`).join('、'));
  const metric = args.metric as { field?: string; aggregation?: string } | undefined;
  if (metric?.field)
    parts.push(
      `${metric.field}(${metric.aggregation ?? ''}) ${args.mode === 'last_year' ? '同比' : '环比'}`,
    );
  const dims = args.dimensions as Array<{ field?: string } | string> | undefined;
  if (dims?.length)
    parts.push(`按 ${dims.map((d) => (typeof d === 'string' ? d : d.field)).join('、')}`);
  const filters = args.filters as
    | Array<{ field?: string; operator?: string; value?: unknown }>
    | undefined;
  if (filters?.length) {
    parts.push(
      filters
        .map(
          (f) =>
            `${f.field} ${f.operator} ${Array.isArray(f.value) ? f.value.join(',') : String(f.value ?? '')}`,
        )
        .join('；'),
    );
  }
  const fields = args.fields as string[] | undefined;
  if (fields?.length) parts.push(`字段 ${fields.join('、')}`);
  return parts.join(' / ') || '—';
}
</script>

<template>
  <div v-if="evidence.length || scopeLabel" class="ai-evidence" :class="{ 'is-open': open }">
    <button type="button" class="ai-evidence__head" @click="open = !open">
      <span class="ai-evidence__title">依据</span>
      <span class="ai-evidence__meta">
        <template v-if="evidence.length">
          {{ evidence.length }} 次查询
          <template v-if="forms.length">：{{ forms.join('、') }}</template>
        </template>
        <template v-if="scopeLabel">· {{ scopeLabel }}</template>
      </span>
      <ElIcon class="ai-evidence__chevron" :size="12"><ArrowDown /></ElIcon>
    </button>
    <ol v-show="open" class="ai-evidence__list">
      <li v-for="(e, i) in evidence" :key="i" class="ai-evidence__item">
        <div class="ai-evidence__row">
          <span class="ai-evidence__form">{{ e.title.replace(/^正在/, '') }}</span>
          <span v-if="e.summary" class="ai-evidence__summary">→ {{ e.summary }}</span>
        </div>
        <div class="ai-evidence__args">{{ describe(e.args) }}</div>
      </li>
    </ol>
  </div>
</template>

<style scoped lang="scss">
.ai-evidence {
  margin-top: 10px;
  padding-top: 8px;
  border-top: 1px dashed var(--el-border-color-lighter);
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ai-evidence__head {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 0;
  border: 0;
  background: none;
  color: inherit;
  cursor: pointer;

  &:hover {
    color: var(--el-text-color-regular);
  }
}

.ai-evidence__title {
  font-weight: 500;
}

.ai-evidence__meta {
  color: var(--el-text-color-placeholder);
}

.ai-evidence__chevron {
  transition: transform 0.2s;

  .is-open & {
    transform: rotate(180deg);
  }
}

.ai-evidence__list {
  margin: 8px 0 0;
  padding-left: 18px;
}

.ai-evidence__item + .ai-evidence__item {
  margin-top: 6px;
}

.ai-evidence__row {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.ai-evidence__form {
  color: var(--el-text-color-regular);
}

.ai-evidence__summary {
  color: var(--el-text-color-placeholder);
}

.ai-evidence__args {
  color: var(--el-text-color-placeholder);
  word-break: break-all;
}
</style>

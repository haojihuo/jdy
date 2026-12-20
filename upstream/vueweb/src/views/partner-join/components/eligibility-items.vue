<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElIcon, ElProgress, ElTag } from 'element-plus';
import { CircleCheckFilled, CircleCloseFilled } from '@element-plus/icons-vue';
import { displayValue, formatTime } from '@/service/api/partner-flow';
import { safeOpenUrl } from '@/utils/jdy2-safe-url';

/**
 * 门槛逐条进度（P2 §2.3 求值结果）：✓/✗、当前值 / 目标、数据截至时间、「去完成」。
 * OR 分组整体算一条，展开显示子项；企业端申请页和平台审核页（门槛快照）共用。
 */
defineOptions({ name: 'PartnerEligibilityItems' });

const props = defineProps<{
  result: Api.PartnerFlow.EvalResult | null | undefined;
  /** 显示「去完成」按钮（审核页里看快照时不显示） */
  showGuide?: boolean;
  compact?: boolean;
}>();

const router = useRouter();

const items = computed(() => props.result?.items ?? []);

/** 顶部总进度 = 已满足叶子数 / 叶子总数（OR 分组算 1 个） */
const summary = computed(() => {
  const r = props.result;
  if (!r) return { met: 0, total: 0, pct: 0 };
  const total = r.total_count ?? items.value.length;
  const met = r.met_count ?? items.value.filter((i) => i.met).length;
  return { met, total, pct: total ? Math.round((met / total) * 100) : 100 };
});

function pct(item: Api.PartnerFlow.EvalItem): number {
  if (typeof item.progress === 'number') return Math.round(Math.max(0, Math.min(1, item.progress)) * 100);
  return item.met ? 100 : 0;
}

function hasNumbers(item: Api.PartnerFlow.EvalItem) {
  return item.target !== undefined && item.target !== null && typeof item.current !== 'boolean';
}

function canGuide(item: Api.PartnerFlow.EvalItem) {
  return props.showGuide && !item.met && Boolean(item.guide?.route || item.guide?.url);
}

function go(item: Api.PartnerFlow.EvalItem) {
  const g = item.guide;
  if (!g) return;
  if (g.url) {
    safeOpenUrl(g.url);
    return;
  }
  const r = g.route ?? '';
  if (r.startsWith('/')) {
    router.push(r);
  } else if (r && router.hasRoute(r)) {
    router.push({ name: r as never });
  }
}
</script>

<template>
  <div class="ei" :class="{ 'is-compact': compact }">
    <div v-if="result" class="ei-summary">
      <ElProgress :percentage="summary.pct" :stroke-width="8" :status="result.passed ? 'success' : undefined" class="ei-summary__bar" />
      <span class="ei-summary__text">已满足 {{ summary.met }} / {{ summary.total }}</span>
      <span v-if="result.evaluated_at" class="ei-muted">计算于 {{ formatTime(result.evaluated_at) }}</span>
    </div>
    <div v-if="!items.length" class="ei-muted ei-none">{{ result ? '无门槛条件，可直接申请' : '暂无门槛数据' }}</div>

    <ul class="ei-list">
      <li v-for="(item, i) in items" :key="i" class="ei-item" :class="{ 'is-met': item.met }">
        <ElIcon class="ei-icon" :class="item.met ? 'is-ok' : 'is-bad'">
          <CircleCheckFilled v-if="item.met" />
          <CircleCloseFilled v-else />
        </ElIcon>
        <div class="ei-body">
          <div class="ei-line">
            <span class="ei-label">{{ item.label }}</span>
            <ElTag v-if="item.group" size="small" effect="plain" :type="item.group === 'OR' ? 'warning' : 'info'">
              {{ item.group === 'OR' ? '满足其一' : '全部满足' }}
            </ElTag>
            <span v-if="hasNumbers(item)" class="ei-value">{{ displayValue(item.current) }} / {{ displayValue(item.target) }}</span>
            <ElButton v-if="canGuide(item)" link type="primary" size="small" class="ei-go" @click="go(item)">去完成</ElButton>
          </div>
          <ElProgress v-if="hasNumbers(item) && !compact" :percentage="pct(item)" :show-text="false" :stroke-width="4" class="ei-bar" />
          <div v-if="item.guide?.text && !item.met && !compact" class="ei-muted">{{ item.guide.text }}</div>
          <div v-if="item.source_time && !compact" class="ei-muted">数据截至 {{ formatTime(item.source_time) }}</div>
          <ul v-if="item.items?.length" class="ei-sub">
            <li v-for="(sub, j) in item.items" :key="j" class="ei-sub__item">
              <ElIcon :class="sub.met ? 'is-ok' : 'is-bad'">
                <CircleCheckFilled v-if="sub.met" />
                <CircleCloseFilled v-else />
              </ElIcon>
              <span>{{ sub.label }}</span>
              <span v-if="hasNumbers(sub)" class="ei-value">{{ displayValue(sub.current) }} / {{ displayValue(sub.target) }}</span>
              <ElButton v-if="canGuide(sub)" link type="primary" size="small" @click="go(sub)">去完成</ElButton>
            </li>
          </ul>
        </div>
      </li>
    </ul>
  </div>
</template>

<style scoped>
.ei-summary {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 8px;
}

.ei-summary__bar {
  flex: 1;
}

.ei-summary__text {
  font-size: 13px;
  font-weight: 600;
  white-space: nowrap;
}

.ei-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ei-none {
  padding: 6px 0;
}

.ei-list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.ei-item {
  display: flex;
  gap: 8px;
  padding: 8px 0;
  border-top: 1px dashed var(--el-border-color-lighter);
}

.ei-item:first-child {
  border-top: none;
}

.is-compact .ei-item {
  padding: 4px 0;
}

.ei-icon {
  margin-top: 2px;
  font-size: 16px;
}

.is-ok {
  color: var(--el-color-success);
}

.is-bad {
  color: var(--el-color-danger);
}

.ei-body {
  flex: 1;
  min-width: 0;
}

.ei-line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.ei-label {
  font-size: 13px;
}

.ei-value {
  font-size: 12px;
  color: var(--el-text-color-regular);
  font-variant-numeric: tabular-nums;
}

.ei-go {
  margin-left: auto;
}

.ei-bar {
  margin: 4px 0 2px;
}

.ei-sub {
  margin: 4px 0 0;
  padding: 0 0 0 4px;
  list-style: none;
}

.ei-sub__item {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 2px 0;
  font-size: 12px;
}
</style>

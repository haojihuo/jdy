<script setup lang="ts">
import { computed } from 'vue';
import { ElStep, ElSteps } from 'element-plus';
import { REVIEW_STAGES, STAGE_STATUS, metaOf } from './seller-dict';

/**
 * 版本审核进度（契约 §7.3：机审 → 试装 → 升级演练 → 查重 → 人审 → 签名）。
 * stages 来自后端版本详情；没给的阶段按版本 review_status 推断显示。
 */
defineOptions({ name: 'ReviewStages' });

const props = withDefaults(
  defineProps<{ stages?: Api.MarketPartner.ReviewStage[] | null; reviewStatus?: string | null; isFirst?: boolean }>(),
  { stages: null, reviewStatus: null, isFirst: false },
);

const STATUS_TO_STAGE: Record<string, number> = {
  MACHINE_REVIEW: 0,
  SMOKE_INSTALL: 1,
  UPGRADE_DRILL: 2,
  MANUAL_REVIEW: 4,
  APPROVED: 5,
  SIGNING: 5,
  RELEASED: 6,
  SUPERSEDED: 6,
};

const list = computed(() =>
  REVIEW_STAGES.filter((s) => !(props.isFirst && s.key === 'upgrade_drill')).map((s) => {
    const got = props.stages?.find((x) => x.key === s.key);
    return { ...s, status: got?.status ?? null, finished_at: got?.finished_at ?? null };
  }),
);

const active = computed(() => {
  const failed = list.value.findIndex((s) => s.status === 'FAILED');
  if (failed >= 0) return failed;
  const running = list.value.findIndex((s) => s.status === 'RUNNING' || s.status === 'PENDING');
  if (running >= 0 && list.value.some((s) => s.status)) return running;
  const idx = STATUS_TO_STAGE[String(props.reviewStatus ?? '')];
  if (idx === undefined) return 0;
  const key = REVIEW_STAGES[Math.min(idx, REVIEW_STAGES.length - 1)]?.key;
  const pos = list.value.findIndex((s) => s.key === key);
  return idx >= 6 ? list.value.length : Math.max(0, pos);
});

const failed = computed(() => list.value.some((s) => s.status === 'FAILED') || props.reviewStatus === 'REJECTED');

function stepStatus(i: number, s: { status: string | null }) {
  if (s.status === 'FAILED') return 'error';
  if (s.status === 'PASSED' || s.status === 'SKIPPED' || i < active.value) return 'success';
  if (i === active.value) return failed.value ? 'error' : 'process';
  return 'wait';
}
</script>

<template>
  <ElSteps :active="active" align-center finish-status="success" class="review-stages">
    <ElStep
      v-for="(s, i) in list"
      :key="s.key"
      :title="s.name"
      :description="s.status ? metaOf(STAGE_STATUS, s.status).label : s.desc"
      :status="stepStatus(i, s)"
    />
  </ElSteps>
</template>

<style scoped lang="scss">
.review-stages :deep(.el-step__description) {
  padding: 0 6px;
  font-size: 12px;
}
</style>

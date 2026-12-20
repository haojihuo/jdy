<script setup lang="ts">
import { computed } from 'vue';
import { ElDescriptions, ElDescriptionsItem, ElTag } from 'element-plus';
import { PUBLISH_STATUS_META, formatTime, isTaskRunning } from './review-utils';
import TaskProgress from './task-progress.vue';
import PublishReport from './publish-report.vue';

/**
 * 最近一次发布：状态、发布时间、回滚截止、报告。
 * 发布 / 回滚任务还在跑时直接挂进度条（与发布对话框同一个组件），刷新页面后也能接着看。
 */
defineOptions({ name: 'DelegationReviewLatestPublishCard' });

const props = defineProps<{
  record: Api.PartnerSandbox.PublishRecord;
  /** 页面刚发起的回滚任务 id（记录里的 rollback_task 可能还没刷新出来） */
  rollbackTaskId?: number | null;
}>();

const emit = defineEmits<{
  'task-finished': [];
}>();

const meta = computed(() => PUBLISH_STATUS_META[props.record.status] ?? { label: props.record.status, tag: 'info' as const });

/** 正在跑的任务：回滚优先（页面刚发起的 > 记录里的），其次是发布任务 */
const runningTask = computed<{ id: number; title: string } | null>(() => {
  if (props.rollbackTaskId) return { id: props.rollbackTaskId, title: '回滚进度' };
  const rb = props.record.rollback_task;
  if (rb && (isTaskRunning(rb.status) || props.record.status === 'ROLLING_BACK')) return { id: rb.id, title: '回滚进度' };
  const t = props.record.task;
  if (t && (isTaskRunning(t.status) || props.record.status === 'PUBLISHING')) return { id: t.id, title: '发布进度' };
  return null;
});

const rollbackExpired = computed(() => {
  const until = props.record.rollback_until;
  if (!until) return false;
  const d = new Date(until).getTime();
  return Number.isFinite(d) && d < Date.now();
});
</script>

<template>
  <section class="dr-latest">
    <header class="dr-latest__head">
      <div>
        <h3>最近一次发布</h3>
        <p>发布记录 #{{ record.id }} · 提交 #{{ record.submission_id }}</p>
      </div>
      <ElTag v-if="record.can_rollback" type="warning" effect="plain" round>验收期内，可在页面顶部回滚</ElTag>
    </header>

    <ElDescriptions :column="3" size="small" border class="dr-latest__desc">
      <ElDescriptionsItem label="状态">
        <ElTag :type="meta.tag" size="small" round>{{ meta.label }}</ElTag>
      </ElDescriptionsItem>
      <ElDescriptionsItem label="发布时间">{{ formatTime(record.published_at) }}</ElDescriptionsItem>
      <ElDescriptionsItem label="可回滚至">
        <span :class="{ 'is-expired': rollbackExpired }">{{ formatTime(record.rollback_until) }}</span>
        <small v-if="rollbackExpired" class="is-expired">（已过验收期）</small>
      </ElDescriptionsItem>
    </ElDescriptions>

    <div v-if="runningTask" class="dr-latest__task">
      <TaskProgress :task-id="runningTask.id" :title="runningTask.title" @finished="emit('task-finished')" />
    </div>

    <div v-if="record.report" class="dr-latest__report">
      <h4>{{ record.status === 'ROLLED_BACK' || record.status === 'ROLLBACK_INCOMPLETE' ? '回滚报告' : '发布报告' }}</h4>
      <PublishReport :report="record.report" />
    </div>
  </section>
</template>

<style scoped lang="scss">
@use './review.scss' as *;

.dr-latest {
  @include dr-card;

  padding: 16px 18px;

  &__head {
    @include dr-section-head;

    p {
      margin-top: 2px;
    }
  }

  &__task,
  &__report {
    margin-top: 14px;
  }

  h4 {
    margin: 0 0 6px;
    font-size: 13px;
    font-weight: 600;
    color: var(--el-text-color-regular);
  }

  .is-expired {
    color: var(--el-text-color-placeholder);
  }
}

@media (max-width: 768px) {
  .dr-latest__desc :deep(.el-descriptions__table) {
    table-layout: fixed;
  }
}
</style>

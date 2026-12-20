<script setup lang="ts">
import { ElIcon } from 'element-plus';
import { CircleCheck, CircleClose, Loading } from '@element-plus/icons-vue';
import type { AiInsightStep } from '@/service/api/ai-insight';

/**
 * 查询步骤：「正在查询 生产日报」这种一行一步的进度。
 * 跑完的步骤带结果摘要（如「2 组」「500」），失败的带原因；都是给用户信心的东西，字号比正文小。
 */
defineProps<{ steps: AiInsightStep[]; compact?: boolean }>();
</script>

<template>
  <ul v-if="steps.length" class="ai-steps" :class="{ 'is-compact': compact }">
    <li
      v-for="(step, i) in steps"
      :key="step.index ?? i"
      class="ai-steps__item"
      :class="`is-${step.status}`"
    >
      <ElIcon class="ai-steps__icon" :size="13">
        <Loading v-if="step.status === 'running'" class="is-loading" />
        <CircleClose v-else-if="step.status === 'failed'" />
        <CircleCheck v-else />
      </ElIcon>
      <span class="ai-steps__title">
        {{ step.status === 'running' ? step.title : step.title.replace(/^正在/, '已') }}
      </span>
      <span v-if="step.status === 'done' && step.summary" class="ai-steps__meta">
        {{ step.summary }}
      </span>
      <span
        v-else-if="step.status === 'failed' && step.error"
        class="ai-steps__meta ai-steps__meta--error"
        :title="step.error"
      >
        {{ step.error.length > 40 ? `${step.error.slice(0, 40)}…` : step.error }}
      </span>
      <span
        v-if="step.status !== 'running' && step.duration_ms !== undefined"
        class="ai-steps__time"
      >
        {{
          step.duration_ms < 1000
            ? `${step.duration_ms}ms`
            : `${(step.duration_ms / 1000).toFixed(1)}s`
        }}
      </span>
    </li>
  </ul>
</template>

<style scoped lang="scss">
.ai-steps {
  margin: 6px 0 4px;
  padding: 0;
  list-style: none;
  font-size: 12px;
  color: var(--el-text-color-secondary);

  &.is-compact {
    margin: 2px 0;
  }
}

.ai-steps__item {
  display: flex;
  align-items: center;
  gap: 6px;
  min-height: 22px;

  &.is-running .ai-steps__icon {
    color: var(--el-color-primary);
  }

  &.is-done .ai-steps__icon {
    color: var(--el-color-success);
  }

  &.is-failed .ai-steps__icon {
    color: var(--el-color-warning);
  }
}

.ai-steps__icon {
  flex-shrink: 0;
}

.ai-steps__title {
  white-space: nowrap;
}

.ai-steps__meta {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--el-text-color-placeholder);

  &--error {
    color: var(--el-color-warning);
  }
}

.ai-steps__time {
  margin-left: auto;
  padding-left: 8px;
  font-variant-numeric: tabular-nums;
  color: var(--el-text-color-placeholder);
}
</style>

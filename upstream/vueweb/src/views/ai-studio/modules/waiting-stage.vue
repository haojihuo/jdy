<script setup lang="ts">
import { computed } from 'vue';
import { ElIcon } from 'element-plus';
import { CircleCheck, CircleClose, Loading } from '@element-plus/icons-vue';
import type { AiStudioPipelineProgress } from '@/service/api/ai-studio';
import { plainText } from '../composables/plain-words';

defineOptions({ name: 'AiStudioWaitingStage' });

const props = defineProps<{
  /** 正在生成：骨架要流光，标题要说它在干什么 */
  busy: boolean;
  activityLabel: string;
  progressText: string;
  /** 还等着用户在左边做的那件事 */
  hint: string;
  /** 后台流水线的进度；刷新页面回来时靠它告诉用户「跑到哪了」 */
  progress?: AiStudioPipelineProgress | null;
}>();

const title = computed(() => {
  if (props.busy) return plainText(props.progressText || props.activityLabel || '正在生成');
  return '单据做好后会出现在这里';
});

/** 流水线跑着时的总进度；没在跑就不画 */
const percent = computed(() => {
  const p = props.progress;
  if (!p || !props.busy) return null;
  if (p.status !== 'running' && p.status !== 'queued') return null;
  return Math.max(0, Math.min(100, p.percent ?? 0));
});

const currentItem = computed(() => (props.busy ? props.progress?.current_item ?? '' : ''));

/** 流水线固定的四格；后台已经跑过的用进度里的状态，没到的标 pending */
const PIPELINE_STAGES: Array<{ stage: string; label: string }> = [
  { stage: 'fields', label: '设计每张单据要填的内容' },
  { stage: 'relations', label: '把单据之间连起来' },
  { stage: 'artifacts', label: '设置审批、打印和统计' },
  { stage: 'precheck', label: '自检' },
];

const stageRows = computed(() => {
  const progress = props.progress;
  if (!progress || !props.busy) return [];

  const byStage = new Map(progress.stages.map((s) => [s.stage, s.status]));

  return PIPELINE_STAGES.map((item) => ({
    ...item,
    status: byStage.get(item.stage) ?? (progress.stage === item.stage ? 'running' : 'pending'),
  }));
});

/** 骨架的每一行宽度写死，比随机数稳定 —— 随机宽度每次重渲染都在抖 */
const FIELD_ROWS: Array<{ label: number; control: number; span: 1 | 2 }> = [
  { label: 52, control: 100, span: 1 },
  { label: 40, control: 100, span: 1 },
  { label: 64, control: 100, span: 1 },
  { label: 46, control: 100, span: 1 },
  { label: 58, control: 100, span: 2 },
  { label: 44, control: 100, span: 1 },
  { label: 70, control: 100, span: 1 },
];
</script>

<template>
  <div class="waiting-stage h-full min-h-0 flex overflow-hidden">
    <div class="min-w-0 flex flex-col flex-1 items-center overflow-y-auto p-6">
      <div class="max-w-560px w-full">
        <div class="mb-1 flex items-center gap-2">
          <span v-if="busy" class="waiting-stage__spinner" />
          <span class="text-15px font-600">{{ title }}</span>
        </div>
        <p class="m-0 mb-5 text-13px text-[var(--el-text-color-secondary)] leading-relaxed">
          {{ busy ? '生成在后台进行，刷新页面、关掉再回来都不会打断它。做好的单据、审批、打印样式和统计会陆续出现在这里。' : hint }}
        </p>

        <!-- 总进度：和对话区、顶栏同一个数 -->
        <div v-if="percent !== null" class="waiting-stage__progress mb-4">
          <div class="mb-1 flex items-center justify-between text-12px">
            <span class="text-[var(--el-text-color-secondary)]">{{ currentItem ? `刚做好：${currentItem}` : '总进度' }}</span>
            <span class="waiting-stage__percent">{{ percent }}%</span>
          </div>
          <div class="waiting-stage__track">
            <div class="waiting-stage__fill" :style="{ width: `${percent}%` }" />
          </div>
        </div>

        <!-- 阶段清单：刷新页面回来的人最想知道的是「跑到哪了、还剩几步」 -->
        <ol v-if="stageRows.length" class="waiting-stage__stages m-0 mb-4 list-none p-0">
          <li
            v-for="row in stageRows"
            :key="row.stage"
            class="waiting-stage__stage flex items-center gap-2 text-13px"
            :class="`is-${row.status}`"
          >
            <ElIcon :size="14" class="shrink-0">
              <CircleCheck v-if="row.status === 'done'" />
              <CircleClose v-else-if="row.status === 'failed' || row.status === 'aborted'" />
              <Loading v-else-if="row.status === 'running'" class="waiting-stage__loading" />
              <span v-else class="waiting-stage__dot" />
            </ElIcon>
            <span>{{ row.label }}</span>
          </li>
        </ol>

        <div class="waiting-stage__card rd-10px p-5">
          <span
            class="waiting-stage__bar waiting-stage__bar--title mb-4"
            :class="{ 'is-live': busy }"
          />

          <div class="waiting-stage__grid">
            <div
              v-for="(row, index) in FIELD_ROWS"
              :key="index"
              class="waiting-stage__field"
              :class="{ 'is-wide': row.span === 2 }"
            >
              <span
                class="waiting-stage__bar"
                :class="{ 'is-live': busy }"
                :style="{ width: `${row.label}px` }"
              />
              <span class="waiting-stage__control" :class="{ 'is-live': busy }" />
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.waiting-stage {
  background: var(--el-bg-color-page);
}

.waiting-stage__card {
  border: 1px solid var(--ai-line);
  background: var(--el-bg-color);
  box-shadow: var(--ai-shadow);
}

.waiting-stage__grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px 20px;
}

.waiting-stage__field {
  display: flex;
  flex-direction: column;
  gap: 8px;

  &.is-wide {
    grid-column: span 2;
  }
}

.waiting-stage__bar,
.waiting-stage__control {
  display: block;
  border-radius: 4px;
  background: var(--el-fill-color);
}

.waiting-stage__bar {
  height: 9px;
}

.waiting-stage__bar--title {
  width: 34%;
  height: 14px;
}

.waiting-stage__control {
  height: 30px;
  border-radius: 6px;
}

/* 生成中才流光。空着等人说话的时候流光会让人以为它在忙 */
.is-live {
  background: linear-gradient(
    90deg,
    var(--el-fill-color) 25%,
    var(--el-fill-color-light) 37%,
    var(--el-fill-color) 63%
  );
  background-size: 400% 100%;
  animation: waiting-shimmer 1.4s ease-in-out infinite;
}

.waiting-stage__percent {
  color: var(--el-color-primary);
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.waiting-stage__track {
  height: 6px;
  overflow: hidden;
  border-radius: 3px;
  background: var(--el-fill-color);
}

.waiting-stage__fill {
  height: 100%;
  border-radius: 3px;
  background: linear-gradient(90deg, #409eff 0%, #6a7cff 60%, #8b5cf6 100%);
  transition: width 0.6s cubic-bezier(0.22, 1, 0.36, 1);
}

.waiting-stage__stages {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.waiting-stage__stage {
  color: var(--el-text-color-placeholder);

  &.is-done {
    color: var(--el-color-success);
  }

  &.is-running {
    color: var(--el-color-primary);
    font-weight: 600;
  }

  &.is-failed,
  &.is-aborted {
    color: var(--el-color-danger);
  }
}

.waiting-stage__dot {
  display: block;
  width: 8px;
  height: 8px;
  margin: 3px;
  border: 1.5px solid currentcolor;
  border-radius: 50%;
}

.waiting-stage__loading {
  animation: waiting-spin 1s linear infinite;
}

.waiting-stage__spinner {
  width: 13px;
  height: 13px;
  border: 2px solid var(--el-color-primary-light-7);
  border-top-color: var(--el-color-primary);
  border-radius: 50%;
  animation: waiting-spin 0.7s linear infinite;
}

@keyframes waiting-shimmer {
  from {
    background-position: 100% 50%;
  }

  to {
    background-position: 0 50%;
  }
}

@keyframes waiting-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>

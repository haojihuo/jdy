<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { ElButton, ElIcon, ElProgress, ElTag } from 'element-plus';
import { CircleCheckFilled, CircleCloseFilled, InfoFilled, WarningFilled } from '@element-plus/icons-vue';
import { fetchTaskProgress } from '@/service/api/partner-sandbox';
import { TASK_STATUS_META, formatTime, isTaskRunning } from './review-utils';

/**
 * 安装器任务进度（发布 / 回滚共用）：每 1.5 秒轮询 /tasks/{id}?after_seq=，日志按 seq 增量追加。
 *
 * 为什么增量：发布一个大系统可能有上千条步骤日志，每次拉全量既慢又会让列表闪动。
 * 网络抖动时不立刻放弃：连续失败 5 次才停止轮询并提示，任务本身在服务端照常跑。
 */
defineOptions({ name: 'DelegationReviewTaskProgress' });

const props = defineProps<{ taskId: number; title?: string }>();

const emit = defineEmits<{ finished: [task: Api.PartnerSandbox.TaskProgress] }>();

const POLL_MS = 1500;
const MAX_FAILS = 5;

const task = ref<Api.PartnerSandbox.TaskProgress | null>(null);
const logs = ref<Api.PartnerSandbox.TaskLog[]>([]);
const nextSeq = ref(0);
const fails = ref(0);
const lost = ref(false);
const logBox = ref<HTMLElement>();
let timer: number | null = null;
let disposed = false;

const status = computed(() => task.value?.status ?? 'PENDING');
const meta = computed(() => TASK_STATUS_META[status.value] ?? TASK_STATUS_META.PENDING);
const percent = computed(() => {
  const p = Number(task.value?.progress ?? 0);
  if (status.value === 'SUCCEEDED') return 100;
  return Math.max(0, Math.min(100, Number.isFinite(p) ? Math.round(p) : 0));
});

function stop() {
  if (timer !== null) window.clearTimeout(timer);
  timer = null;
}

async function tick() {
  timer = null;
  try {
    const res = await fetchTaskProgress(props.taskId, nextSeq.value);
    if (disposed) return;
    fails.value = 0;
    task.value = res;
    // 以本地最后一条 seq 去重：后端偶尔重复返回边界那一条
    const lastSeq = logs.value.length ? logs.value[logs.value.length - 1].seq : -1;
    const fresh = (res.logs ?? []).filter((l) => l.seq > lastSeq);
    if (fresh.length) {
      logs.value.push(...fresh);
      await nextTick();
      if (logBox.value) logBox.value.scrollTop = logBox.value.scrollHeight;
    }
    if (typeof res.next_seq === 'number') nextSeq.value = res.next_seq;
    if (isTaskRunning(res.status)) {
      timer = window.setTimeout(tick, POLL_MS);
    } else {
      emit('finished', res);
    }
  } catch {
    if (disposed) return;
    fails.value += 1;
    if (fails.value >= MAX_FAILS) {
      lost.value = true;
      return;
    }
    timer = window.setTimeout(tick, POLL_MS * 2);
  }
}

function start() {
  stop();
  task.value = null;
  logs.value = [];
  nextSeq.value = 0;
  fails.value = 0;
  lost.value = false;
  tick();
}

function retry() {
  fails.value = 0;
  lost.value = false;
  tick();
}

watch(() => props.taskId, start, { immediate: true });

onBeforeUnmount(() => {
  disposed = true;
  stop();
});

const LOG_ICON = { info: InfoFilled, warning: WarningFilled, error: CircleCloseFilled } as const;
</script>

<template>
  <div class="dr-task">
    <div class="dr-task__head">
      <span class="dr-task__title">{{ title || '任务进度' }} <small>#{{ taskId }}</small></span>
      <ElTag
        size="small"
        round
        :type="status === 'SUCCEEDED' ? 'success' : isTaskRunning(status) ? 'primary' : status === 'COMPENSATED' ? 'warning' : 'danger'"
      >
        <ElIcon v-if="status === 'SUCCEEDED'"><CircleCheckFilled /></ElIcon>
        {{ meta.label }}
      </ElTag>
    </div>
    <ElProgress
      :percentage="percent"
      :status="meta.progress || undefined"
      :stroke-width="10"
      :indeterminate="status === 'PENDING'"
      :duration="2"
    />
    <p v-if="task?.error" class="dr-task__error">{{ task.error }}</p>
    <p v-if="lost" class="dr-task__error">
      进度暂时获取不到（任务仍在服务端执行）。
      <ElButton link type="primary" size="small" @click="retry">重试</ElButton>
    </p>
    <ol v-if="logs.length" ref="logBox" class="dr-task__logs">
      <li v-for="l in logs" :key="l.seq" :class="`is-${l.level}`">
        <ElIcon><component :is="LOG_ICON[l.level] ?? InfoFilled" /></ElIcon>
        <time>{{ formatTime(l.at) }}</time>
        <b v-if="l.step">{{ l.step }}</b>
        <span>{{ l.msg }}</span>
      </li>
    </ol>
  </div>
</template>

<style scoped lang="scss">
.dr-task {
  &__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 10px;
  }

  &__title {
    font-size: 14px;
    font-weight: 600;

    small {
      font-weight: 400;
      color: var(--el-text-color-placeholder);
    }
  }

  &__error {
    margin: 8px 0 0;
    font-size: 12px;
    color: var(--el-color-danger);
  }

  &__logs {
    max-height: 260px;
    margin: 12px 0 0;
    padding: 8px 10px;
    overflow: auto;
    border-radius: 10px;
    background: var(--el-fill-color-light);
    list-style: none;
    font-size: 12px;
    line-height: 1.8;

    li {
      display: flex;
      align-items: baseline;
      gap: 8px;

      .el-icon {
        flex: none;
        align-self: center;
        color: var(--el-color-info);
      }

      time {
        flex: none;
        color: var(--el-text-color-placeholder);
        font-variant-numeric: tabular-nums;
      }

      b {
        flex: none;
        font-weight: 500;
        color: var(--el-text-color-regular);
      }

      span {
        word-break: break-all;
      }

      &.is-warning .el-icon,
      &.is-warning span {
        color: var(--el-color-warning);
      }

      &.is-error .el-icon,
      &.is-error span {
        color: var(--el-color-danger);
      }
    }
  }
}
</style>

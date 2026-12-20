<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElIcon, ElProgress } from 'element-plus';
import { CircleCheckFilled, CircleCloseFilled, Loading, WarningFilled } from '@element-plus/icons-vue';
import { fetchMarketTask } from '@/service/api/market';
import MarketStatusTag from '@/components/market/market-status-tag.vue';
import { isTaskFinal, isTaskOk, taskStatusMeta } from '@/components/market/market-dict';
import { formatDateTime } from '@/components/market/market-utils';

/**
 * 安装 / 升级 / 回滚 / 修复 / 卸载任务进度（MA GET /market/tasks/{id}?after_seq= 代理 MI，MZ14）。
 * 每 1.5 秒拉一次增量事件；组合安装显示子任务；结束后 emit done。离开页面任务照常在后台跑，回来再看即可。
 */
defineOptions({ name: 'MarketTaskProgress' });

const props = defineProps<{ taskId: string; title?: string }>();
const emit = defineEmits<{ done: [task: Api.Market.Task] }>();

const task = ref<Api.Market.Task | null>(null);
const events = ref<Api.Market.TaskEvent[]>([]);
const failCount = ref(0);
let timer: ReturnType<typeof setTimeout> | null = null;
let lastSeq = 0;
let stopped = false;

function stop() {
  stopped = true;
  if (timer) clearTimeout(timer);
  timer = null;
}

async function tick() {
  if (stopped || !props.taskId) return;
  try {
    const t = await fetchMarketTask(props.taskId, lastSeq);
    failCount.value = 0;
    const fresh = (t.events ?? []).filter((e) => e.seq > lastSeq);
    if (fresh.length) {
      events.value = [...events.value, ...fresh].slice(-300);
      lastSeq = Math.max(lastSeq, ...fresh.map((e) => e.seq));
    }
    if (typeof t.last_seq === 'number') lastSeq = Math.max(lastSeq, t.last_seq);
    task.value = t;
    if (isTaskFinal(t.status)) {
      stop();
      emit('done', t);
      return;
    }
  } catch {
    failCount.value += 1;
  }
  if (!stopped) timer = setTimeout(tick, failCount.value > 3 ? 5000 : 1500);
}

watch(
  () => props.taskId,
  (id) => {
    stop();
    task.value = null;
    events.value = [];
    lastSeq = 0;
    if (!id) return;
    stopped = false;
    tick();
  },
  { immediate: true },
);

onBeforeUnmount(stop);

const status = computed(() => task.value?.status ?? 'running');
const final = computed(() => isTaskFinal(status.value));
const ok = computed(() => isTaskOk(status.value));
const percent = computed(() => {
  if (ok.value) return 100;
  const p = Number(task.value?.progress ?? 0);
  if (p > 0) return Math.min(99, Math.round(p <= 1 ? p * 100 : p));
  return Math.min(95, events.value.length * 6);
});
const progressStatus = computed(() => (final.value ? (ok.value ? 'success' : 'exception') : undefined));
const lastMsg = computed(() => events.value[events.value.length - 1]?.msg ?? '正在排队…');
/** 结束后给客户看的一句话：后台的状态码（INSTALL_FAILED、SUCCEEDED）不直接露出来 */
const finalMsg = computed(() => {
  if (ok.value) return '已完成';
  const e = task.value?.error ?? '';
  return e && !/^[A-Z_]+$/.test(e) ? e : '没有完成，装了一半的内容已清理';
});
</script>

<template>
  <div class="mtpg">
    <div class="mtpg__head">
      <ElIcon class="mtpg__icon" :class="{ spin: !final }">
        <CircleCheckFilled v-if="final && ok" class="is-ok" />
        <CircleCloseFilled v-else-if="final" class="is-bad" />
        <Loading v-else />
      </ElIcon>
      <div class="mtpg__title">
        <b>{{ title ?? task?.title ?? '正在处理' }}</b>
        <span class="mk-muted">{{ final ? finalMsg : lastMsg }}</span>
      </div>
      <MarketStatusTag :meta="taskStatusMeta(status)" />
    </div>
    <ElProgress :percentage="percent" :status="progressStatus" :stroke-width="10" />
    <p v-if="failCount > 3" class="mtpg__warn">
      <ElIcon><WarningFilled /></ElIcon>
      暂时拿不到进度，任务仍在后台进行，稍后刷新看看
    </p>

    <ul v-if="task?.children?.length" class="mtpg__children">
      <li v-for="c in task.children" :key="c.task_id">
        <span>{{ c.title ?? c.task_id }}</span>
        <MarketStatusTag :meta="taskStatusMeta(c.status)" />
      </li>
    </ul>

    <details class="mtpg__log" :open="final && !ok">
      <summary>处理日志（{{ events.length }}）</summary>
      <ol>
        <li v-for="e in events" :key="e.seq" :class="`is-${e.level ?? 'info'}`">
          <time>{{ e.at ? formatDateTime(e.at) : '' }}</time>
          <span v-if="e.step" class="mtpg__step">{{ e.step }}</span>
          {{ e.msg }}
        </li>
      </ol>
    </details>
  </div>
</template>

<style scoped lang="scss">
.mtpg {
  display: flex;
  flex-direction: column;
  gap: 12px;

  &__head {
    display: flex;
    align-items: center;
    gap: 12px;
  }

  &__icon {
    font-size: 30px;
    color: var(--el-color-primary);

    &.spin {
      animation: mtpg-spin 1.2s linear infinite;
    }

    .is-ok {
      color: var(--el-color-success);
    }

    .is-bad {
      color: var(--el-color-danger);
    }
  }

  &__title {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 2px;
    min-width: 0;

    .mk-muted {
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }
  }

  &__warn {
    display: flex;
    align-items: center;
    gap: 4px;
    margin: 0;
    font-size: 12px;
    color: var(--el-color-warning);
  }

  &__children {
    margin: 0;
    padding: 0;
    list-style: none;

    li {
      display: flex;
      justify-content: space-between;
      padding: 6px 0;
      border-bottom: 1px solid var(--el-border-color-extra-light);
      font-size: 13px;
    }
  }

  &__log {
    font-size: 12px;

    summary {
      cursor: pointer;
      color: var(--el-text-color-secondary);
    }

    ol {
      max-height: 240px;
      overflow: auto;
      margin: 8px 0 0;
      padding: 8px 12px;
      border-radius: 8px;
      list-style: none;
      background: var(--el-fill-color-lighter);
    }

    li {
      padding: 2px 0;

      &.is-warn {
        color: var(--el-color-warning);
      }

      &.is-error {
        color: var(--el-color-danger);
      }
    }

    time {
      margin-right: 6px;
      color: var(--el-text-color-placeholder);
    }
  }

  &__step {
    margin-right: 4px;
    padding: 0 4px;
    border-radius: 3px;
    background: var(--el-fill-color);
  }
}

@keyframes mtpg-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { isTaskSendScheduleExpired } from './repeat-schedule';
import { formatBeijingNow } from './send-time';
import { type PushTaskStatusKey, resolveOneShotStatusDisplay } from './one-shot-status';

defineOptions({ name: 'SendTimePastHint' });

const props = withDefaults(
  defineProps<{
    value?: string;
    repeatCycle?: string;
    repeatSendTime?: string;
    repeatWeekday?: number;
    repeatMonthDay?: number;
    repeatEndDate?: string;
    repeatEndWeek?: string;
    repeatEndMonth?: string;
    compact?: boolean;
    taskStatus?: string;
    /** 企业 B/C 传入后不裁定已过期 */
    remindType?: string;
    readCount?: number;
    /** 未传入表示尚未查完发送记录，不能据此裁定已过期 */
    sendRecordCount?: number;
    immediateSentCount?: number;
  }>(),
  {
    value: undefined,
    repeatCycle: undefined,
    repeatSendTime: undefined,
    repeatWeekday: undefined,
    repeatMonthDay: undefined,
    repeatEndDate: undefined,
    repeatEndWeek: undefined,
    repeatEndMonth: undefined,
    compact: false,
    taskStatus: undefined,
    remindType: undefined,
    readCount: 0,
    sendRecordCount: undefined,
    immediateSentCount: 0,
  },
);

const tick = ref(0);
let timer: ReturnType<typeof setInterval> | undefined;

onMounted(() => {
  timer = setInterval(() => {
    tick.value += 1;
  }, 30_000);
});

onUnmounted(() => {
  if (timer) clearInterval(timer);
});

const statusDisplay = computed(() => {
  // eslint-disable-next-line no-void -- 依赖 tick 触发过期提示刷新
  void tick.value;
  const status = (props.taskStatus || 'unknown') as PushTaskStatusKey;
  return resolveOneShotStatusDisplay({
    taskStatus: status,
    repeatCycle: props.repeatCycle,
    fixedSendTime: props.value,
    sendTime: props.value,
    remindType: props.remindType,
    readCount: props.readCount,
    sendRecordCount: props.sendRecordCount,
    immediateSentCount: props.immediateSentCount,
  });
});

const visible = computed(() => {
  // eslint-disable-next-line no-void -- 依赖 tick 触发过期提示刷新
  void tick.value;
  if (props.repeatCycle && props.repeatCycle !== '不重复') {
    return isTaskSendScheduleExpired({
      repeatCycle: props.repeatCycle,
      repeatSendTime: props.repeatSendTime,
      repeatWeekday: props.repeatWeekday,
      repeatMonthDay: props.repeatMonthDay,
      repeatEndDate: props.repeatEndDate,
      repeatEndWeek: props.repeatEndWeek,
      repeatEndMonth: props.repeatEndMonth,
    });
  }
  // 仅「已过期」在时间列副文案；已发送/待发送不重复写
  return statusDisplay.value.timeHint === 'expired';
});

const nowLabel = computed(() => {
  // eslint-disable-next-line no-void -- 依赖 tick 触发过期提示刷新
  void tick.value;
  return formatBeijingNow('YYYY-MM-DD HH:mm');
});

const text = computed(() => {
  if (props.repeatCycle && props.repeatCycle !== '不重复') {
    return '重复已结束';
  }
  if (statusDisplay.value.timeHint === 'expired') {
    return props.compact ? '已过期' : '已过期，请复用重建';
  }
  return '';
});

const title = computed(() => {
  if (!visible.value) return undefined;
  if (props.repeatCycle && props.repeatCycle !== '不重复') {
    return `重复发送已结束（北京时间 ${nowLabel.value}），不会再触发`;
  }
  if (statusDisplay.value.timeHint === 'expired') {
    return `设定时间已过且未发出（北京时间 ${nowLabel.value}），不会再发送；如需发送请复用新建`;
  }
  return undefined;
});
</script>

<template>
  <p
    v-if="visible && text"
    class="message-push-send-time-past-hint"
    :class="{ 'message-push-send-time-past-hint--compact': compact }"
    :title="title"
  >
    {{ text }}
  </p>
</template>

<style scoped lang="scss">
.message-push-send-time-past-hint {
  margin: 4px 0 0;
  color: #d48806;
  font-size: 12px;
  line-height: 18px;
  white-space: nowrap;

  &--compact {
    white-space: nowrap;
  }
}
</style>

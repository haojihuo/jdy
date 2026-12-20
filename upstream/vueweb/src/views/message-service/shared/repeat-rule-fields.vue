<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import SendTimeHint from './send-time-hint.vue';
import TipCircle from './tip-circle.vue';
import {
  disabledBeijingPastDate,
  disabledBeijingPastDateTime,
  fixedSendTimeShortcuts,
  isFixedSendTimeImmediate,
  refreshFixedSendTimeToNow,
  shouldTreatAsImmediateCreate,
  toFixedSendTimeString,
} from './send-time';
import {
  REPEAT_CYCLE_OPTIONS,
  REPEAT_MONTH_DAY_OPTIONS,
  REPEAT_WEEKDAY_OPTIONS,
  isRepeatCycleActive,
} from './repeat-rule';

defineOptions({ name: 'RepeatRuleFields' });

const props = withDefaults(
  defineProps<{
    showFixedSendTime?: boolean;
  }>(),
  {
    showFixedSendTime: false,
  },
);

const repeatCycle = defineModel<string>('repeatCycle', { required: true });
const fixedSendTime = defineModel<string>('fixedSendTime');
const repeatSendTime = defineModel<string>('repeatSendTime', { required: true });
const repeatWeekday = defineModel<number>('repeatWeekday', { required: true });
const repeatMonthDay = defineModel<number>('repeatMonthDay', { required: true });
const repeatEndDate = defineModel<string>('repeatEndDate', { required: true });
const repeatEndWeek = defineModel<string>('repeatEndWeek', { required: true });
const repeatEndMonth = defineModel<string>('repeatEndMonth', { required: true });

const showRepeatScheduleFields = computed(() => isRepeatCycleActive(repeatCycle.value));
const showFixedSendTimeField = computed(
  () => !showRepeatScheduleFields.value && props.showFixedSendTime,
);
/** 29/30/31 在部分月份不存在；调度按「无此日则本月跳过」 */
const showMonthDaySkipHint = computed(
  () => repeatCycle.value === '每月' && (repeatMonthDay.value ?? 0) >= 29,
);
const monthDaySkipTip = computed(
  () => `部分月份没有 ${repeatMonthDay.value} 号（含 2 月、小月）时，该月跳过，不会改到月末。`,
);

const fixedSendDefaultTime = new Date();
const fixedSendShortcuts = fixedSendTimeShortcuts();
/**
 * 选了「当前分钟 / 此刻」后：分钟翻过时自动刷成现在，避免界面还停在 10:30、实际已 10:31。
 * 用户改成未来时间后关闭该意图。
 */
const keepImmediateSynced = ref(false);
let immediateSyncTimer: ReturnType<typeof setInterval> | null = null;

function syncImmediateIntentFromValue(value: string) {
  keepImmediateSynced.value = Boolean(value) && shouldTreatAsImmediateCreate(value);
}

function tickImmediateSendTime() {
  if (!keepImmediateSynced.value || !showFixedSendTimeField.value) return;
  const current = String(fixedSendTime.value || '').trim();
  if (!current) return;
  if (isFixedSendTimeImmediate(current)) return;
  // 仍在滑点窗口内或刚过点：刷到当前分钟，保证「此刻发送」可用
  if (shouldTreatAsImmediateCreate(current) || keepImmediateSynced.value) {
    fixedSendTime.value = refreshFixedSendTimeToNow();
  }
}

function handleFixedSendTimeChange(value: string | Date | null) {
  if (value === null || value === undefined || value === '') {
    fixedSendTime.value = '';
    keepImmediateSynced.value = false;
    return;
  }
  const next = toFixedSendTimeString(value);
  fixedSendTime.value = next;
  syncImmediateIntentFromValue(next);
}

watch(repeatCycle, (cycle) => {
  if (isRepeatCycleActive(cycle)) keepImmediateSynced.value = false;
});

onMounted(() => {
  syncImmediateIntentFromValue(String(fixedSendTime.value || '').trim());
  immediateSyncTimer = setInterval(tickImmediateSendTime, 15_000);
});

onBeforeUnmount(() => {
  if (immediateSyncTimer) {
    clearInterval(immediateSyncTimer);
    immediateSyncTimer = null;
  }
});
</script>

<template>
  <ElRow :gutter="16" class="message-push-repeat-row">
    <ElCol :span="8">
      <ElFormItem label="重复规则">
        <ElRadioGroup v-model="repeatCycle" class="message-push-repeat-row__options">
          <ElRadioButton v-for="item in REPEAT_CYCLE_OPTIONS" :key="item" :value="item">
            {{ item }}
          </ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>
    </ElCol>
    <ElCol v-if="showFixedSendTimeField" :span="16">
      <ElFormItem label="固定发送时间" prop="fixedSendTime" required>
        <ElDatePicker
          :model-value="fixedSendTime"
          type="datetime"
          placeholder="请选择发送时间"
          value-format="YYYY-MM-DD HH:mm"
          format="YYYY/MM/DD HH:mm"
          class="message-push-repeat-panel__end-input"
          :disabled-date="disabledBeijingPastDate"
          :disabled-time="disabledBeijingPastDateTime"
          :default-time="fixedSendDefaultTime"
          :shortcuts="fixedSendShortcuts"
          @update:model-value="handleFixedSendTimeChange"
        />
        <SendTimeHint />
      </ElFormItem>
    </ElCol>
    <ElCol v-if="showRepeatScheduleFields" :span="8">
      <ElFormItem required>
        <template #label>
          <span class="message-push-repeat-panel__label">
            发送时间
            <TipCircle v-if="showMonthDaySkipHint" :content="monthDaySkipTip" :width="260" />
          </span>
        </template>
        <div
          v-if="repeatCycle === '每周' || repeatCycle === '每月'"
          class="message-push-repeat-panel__send"
        >
          <ElSelect
            v-if="repeatCycle === '每周'"
            v-model="repeatWeekday"
            class="message-push-repeat-panel__weekday"
          >
            <ElOption
              v-for="item in REPEAT_WEEKDAY_OPTIONS"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </ElSelect>
          <ElSelect v-else v-model="repeatMonthDay" class="message-push-repeat-panel__month-day">
            <ElOption
              v-for="item in REPEAT_MONTH_DAY_OPTIONS"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </ElSelect>
          <ElTimePicker
            v-model="repeatSendTime"
            class="message-push-repeat-panel__time"
            format="HH:mm"
            value-format="HH:mm"
            placeholder="请选择时间"
            :clearable="false"
          />
        </div>
        <ElTimePicker
          v-else
          v-model="repeatSendTime"
          class="message-push-repeat-panel__full-input"
          format="HH:mm"
          value-format="HH:mm"
          placeholder="请选择时间"
          :clearable="false"
        />
      </ElFormItem>
    </ElCol>
    <ElCol v-if="showRepeatScheduleFields" :span="8" class="message-push-repeat-row__end">
      <ElFormItem label="结束时间" required>
        <ElDatePicker
          v-if="repeatCycle === '每天'"
          v-model="repeatEndDate"
          type="date"
          placeholder="请选择结束日期"
          value-format="YYYY-MM-DD"
          format="YYYY/MM/DD"
          class="message-push-repeat-panel__end-input"
          :disabled-date="disabledBeijingPastDate"
        />
        <ElDatePicker
          v-else-if="repeatCycle === '每周'"
          v-model="repeatEndWeek"
          type="week"
          placeholder="请选择结束周"
          value-format="YYYY-MM-DD"
          format="YYYY 年第 ww 周"
          class="message-push-repeat-panel__end-input"
          :disabled-date="disabledBeijingPastDate"
        />
        <ElDatePicker
          v-else-if="repeatCycle === '每月'"
          v-model="repeatEndMonth"
          type="month"
          placeholder="请选择结束月份"
          value-format="YYYY-MM"
          format="YYYY年MM月"
          class="message-push-repeat-panel__end-input"
          :disabled-date="disabledBeijingPastDate"
        />
      </ElFormItem>
    </ElCol>
  </ElRow>
</template>

<style scoped lang="scss">
.message-push-repeat-row {
  margin-top: 0;
  margin-bottom: 10px;
  width: 100%;
  align-items: flex-start;

  :deep(.el-col) {
    min-width: 0;
    display: flex;
    flex-direction: column;
  }

  :deep(.el-form-item) {
    display: flex;
    width: 100%;
    margin-bottom: 0;
    flex-direction: column;
  }

  :deep(.el-form-item__label) {
    margin-bottom: 4px;
    padding: 0;
    color: #606266;
    font-size: 13px;
    font-weight: 500;
    line-height: 20px;
  }

  :deep(.el-form-item__content) {
    width: 100%;
    line-height: normal;
    min-height: 34px;
    align-items: flex-start;
  }

  :deep(.message-push-repeat-row__options.el-radio-group) {
    display: flex;
    flex-wrap: nowrap;
    width: 100%;
    max-width: 100%;
  }

  :deep(.message-push-repeat-row__options .el-radio-button) {
    flex: 1 1 0;
    min-width: 0;
  }

  :deep(.message-push-repeat-row__options .el-radio-button__inner) {
    width: 100%;
    padding: 8px 4px;
    font-size: 12px;
    line-height: 16px;
  }

  :deep(.message-push-repeat-row__end .el-date-editor),
  :deep(.el-form-item__content > .el-date-editor) {
    width: 100%;
  }
}

.message-push-repeat-panel__send {
  display: flex;
  width: 100%;
  gap: 8px;
}

.message-push-repeat-panel__weekday,
.message-push-repeat-panel__month-day {
  flex: 0 0 96px;
  min-width: 96px;
}

.message-push-repeat-panel__time,
.message-push-repeat-panel__full-input,
.message-push-repeat-panel__end-input {
  flex: 1 1 auto;
  width: 100%;
  min-width: 0;
}

.message-push-repeat-panel__label {
  display: inline-flex;
  align-items: center;
}

:deep(.message-push-repeat-panel__full-input.el-date-editor),
:deep(.message-push-repeat-panel__end-input.el-date-editor),
:deep(.message-push-repeat-panel__time.el-date-editor) {
  width: 100%;
}

:deep(.message-push-repeat-panel__full-input .el-input__wrapper),
:deep(.message-push-repeat-panel__end-input .el-input__wrapper),
:deep(.message-push-repeat-panel__time .el-input__wrapper) {
  width: 100%;
}
</style>

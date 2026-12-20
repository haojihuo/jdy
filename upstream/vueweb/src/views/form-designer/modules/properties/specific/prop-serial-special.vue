<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  ElButton,
  ElDialog,
  ElInput,
  ElOption,
  ElPopover,
  ElRadio,
  ElRadioGroup,
  ElSelect,
} from 'element-plus';
import { VueDraggable } from 'vue-draggable-plus';
import type { FieldSchema } from '../../../types/schema';
import PropertyNumberInput from '../shared/property-number-input.vue';
import PropertySwitch from '../shared/property-switch.vue';
import {
  type SerialRule,
  ensureSerialSettings,
  getSerialResetSummary,
  previewCustomDateFormat,
  renderSerialRuleSummary,
  validateSerialCustomDateFormat,
} from '../../../utils/serial-display';

defineOptions({ name: 'PropSerialSpecial' });

const props = defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
}>();

ensureSerialSettings(props.field);

const rules = computed<SerialRule[]>({
  get: () => {
    const raw = props.field.specialSettings.rules;
    return Array.isArray(raw) ? (raw as SerialRule[]) : [];
  },
  set: (list) => props.updateValue('specialSettings.rules', list),
});

const activeRuleId = computed({
  get: () => String(props.field.specialSettings.activeRuleId ?? ''),
  set: (v: string) => props.updateValue('specialSettings.activeRuleId', v),
});

watch(
  () => rules.value.length,
  () => {
    if (!activeRuleId.value) activeRuleId.value = rules.value[0]?.id || '';
  },
  { immediate: true },
);

const activeRule = computed(
  () => rules.value.find((r) => r.id === activeRuleId.value) || rules.value[0] || null,
);

const counterDialogOpen = ref(false);
const dateDialogOpen = ref(false);
const literalDialogOpen = ref(false);

const showAddMenu = computed({
  get: () => Boolean(props.field.specialSettings.showAddMenu),
  set: (v: boolean) => props.updateValue('specialSettings.showAddMenu', v),
});

function removeRule(id: string): void {
  rules.value = rules.value.filter((r) => r.id !== id);
  if (activeRuleId.value === id) activeRuleId.value = rules.value[0]?.id || '';
}

function addRule(kind: 'date' | 'literal'): void {
  const id = `${kind}_${Date.now()}`;
  const next: SerialRule =
    kind === 'date'
      ? { id, type: 'date', formatMode: 'custom', preset: 'yyyy', customFormat: 'yyyyMMdd' }
      : { id, type: 'literal', value: '' };
  rules.value = [...rules.value, next];
  activeRuleId.value = id;
  showAddMenu.value = false;
  if (kind === 'date') dateDialogOpen.value = true;
  if (kind === 'literal') literalDialogOpen.value = true;
}

function updateActiveRule(patch: Partial<SerialRule>): void {
  const r = activeRule.value;
  if (!r) return;
  rules.value = rules.value.map((item) =>
    item.id === r.id ? ({ ...item, ...patch } as SerialRule) : item,
  );
}

const dateTempMode = ref<'preset' | 'custom'>('custom');
const dateTempPreset = ref<'yyyy' | 'yyyyMM' | 'yyyyMMdd' | string>('yyyy');
const dateTempCustom = ref('yyyyMMdd');
const literalTempValue = ref('');

watch(
  () => dateDialogOpen.value,
  (open) => {
    if (!open) return;
    const r = activeRule.value;
    if (!r || r.type !== 'date') return;
    dateTempMode.value = (r.formatMode === 'preset' ? 'preset' : 'custom') as any;
    dateTempPreset.value = String(r.preset || 'yyyy') as any;
    dateTempCustom.value = String(r.customFormat || 'yyyyMMdd');
  },
);

/** 当前弹窗编辑的固定字符规则；未确认就关闭且内容仍为空时移除，避免拼出多余分隔符 */
let editingLiteralId = '';
let literalConfirmed = false;

watch(
  () => literalDialogOpen.value,
  (open) => {
    if (!open) {
      const editing = rules.value.find((r) => r.id === editingLiteralId);
      if (!literalConfirmed && editing?.type === 'literal' && !String(editing.value ?? '').trim()) {
        removeRule(editing.id);
      }
      editingLiteralId = '';
      return;
    }
    const r = activeRule.value;
    if (!r || r.type !== 'literal') return;
    editingLiteralId = r.id;
    literalConfirmed = false;
    literalTempValue.value = String(r.value || '');
  },
);

const literalError = computed(() =>
  String(literalTempValue.value ?? '').trim() ? '' : '请输入固定字符',
);

const dateCustomError = computed(() =>
  dateTempMode.value === 'custom' ? validateSerialCustomDateFormat(dateTempCustom.value) : '',
);

function confirmDateFormat(): void {
  if (dateCustomError.value) return;
  updateActiveRule({
    formatMode: dateTempMode.value,
    preset: dateTempPreset.value,
    customFormat: dateTempCustom.value.trim(),
  } as any);
  dateDialogOpen.value = false;
}

function confirmLiteral(): void {
  if (literalError.value) return;
  literalConfirmed = true;
  updateActiveRule({ value: String(literalTempValue.value || '') } as any);
  literalDialogOpen.value = false;
}

async function onClickRule(rule: SerialRule): Promise<void> {
  activeRuleId.value = rule.id;
  if (rule.type === 'counter') {
    counterDialogOpen.value = true;
    return;
  }
  if (rule.type === 'date') {
    dateDialogOpen.value = true;
    return;
  }
  literalDialogOpen.value = true;
}

// 保留 activeRule.value 作为真实值来源；弹框内用 literalTempValue 做“取消/确定”交互

const counterDigits = computed({
  get: () => (activeRule.value?.type === 'counter' ? Number(activeRule.value.digits ?? 5) : 5),
  set: (v: number | undefined) => updateActiveRule({ digits: Math.max(1, Number(v ?? 5)) } as any),
});
const counterFixedDigits = computed({
  get: () => (activeRule.value?.type === 'counter' ? activeRule.value.fixedDigits !== false : true),
  set: (v: boolean) => updateActiveRule({ fixedDigits: v } as any),
});
const counterResetCycle = computed({
  get: () =>
    activeRule.value?.type === 'counter' ? String(activeRule.value.resetCycle ?? 'none') : 'none',
  set: (v: string) => updateActiveRule({ resetCycle: v } as any),
});
const counterInitialValue = computed({
  get: () =>
    activeRule.value?.type === 'counter' ? Number(activeRule.value.initialValue ?? 1) : 1,
  set: (v: number | undefined) =>
    updateActiveRule({ initialValue: Math.max(1, Number(v ?? 1)) } as any),
});

// date 相关编辑已迁移到 dateTemp* 临时态 + confirmDateFormat()

const resetSummary = computed(() => getSerialResetSummary(props.field));
</script>

<template>
  <div class="serial-special">
    <div class="serial-special__title">流水号规则</div>
    <div class="serial-rule-list">
      <VueDraggable
        v-model="rules"
        class="serial-rule-draggable"
        :animation="180"
        handle=".serial-handle"
      >
        <div
          v-for="rule in rules"
          :key="rule.id"
          class="serial-rule-item"
          :class="{ active: activeRuleId === rule.id }"
          @click="onClickRule(rule)"
        >
          <span class="serial-handle">⋮⋮</span>
          <span class="serial-divider"></span>
          <div class="serial-rule-main">
            <span class="serial-link">{{ renderSerialRuleSummary(rule).left }}</span>
            <span :class="{ 'serial-placeholder': renderSerialRuleSummary(rule).rightPlaceholder }">
              {{ renderSerialRuleSummary(rule).right }}
            </span>
          </div>
          <span class="serial-divider"></span>
          <span class="serial-trash" @click.stop="removeRule(rule.id)">🗑</span>
        </div>
      </VueDraggable>

      <ElPopover
        v-model:visible="showAddMenu"
        trigger="click"
        placement="bottom-start"
        :teleported="true"
        popper-class="serial-menu-popper"
        :show-arrow="false"
      >
        <template #reference>
          <div class="serial-rule-add">＋ 添加</div>
        </template>
        <div class="serial-menu">
          <button type="button" @click="addRule('date')">提交日期</button>
          <button type="button" @click="addRule('literal')">固定字符</button>
          <button type="button" class="serial-menu__btn serial-menu__btn--disabled" disabled>
            表单字段
          </button>
        </div>
      </ElPopover>
    </div>

    <div class="serial-special__title">流水号重置</div>
    <div class="serial-summary">{{ resetSummary }}</div>

    <ElDialog v-model="counterDialogOpen" title="自动计数" width="560px" destroy-on-close>
      <div class="serial-dialog">
        <div class="serial-dialog__row">
          <div class="serial-dialog__label">位数</div>
          <PropertyNumberInput v-model="counterDigits" :min="1" :max="20" />
        </div>
        <div class="serial-dialog__row switch">
          <div class="serial-dialog__label">固定长度</div>
          <PropertySwitch v-model="counterFixedDigits" />
        </div>
        <div class="serial-dialog__row">
          <div class="serial-dialog__label">重置周期</div>
          <ElSelect v-model="counterResetCycle" class="w-full">
            <ElOption label="不自动重置" value="none" />
            <ElOption label="每天重置" value="day" />
            <ElOption label="每月重置" value="month" />
            <ElOption label="每年重置" value="year" />
          </ElSelect>
        </div>
        <div class="serial-dialog__row">
          <div class="serial-dialog__label">起始值</div>
          <PropertyNumberInput v-model="counterInitialValue" :min="1" />
        </div>
      </div>
      <template #footer>
        <ElButton @click="counterDialogOpen = false">关闭</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="dateDialogOpen" title="日期格式设置" width="720px" destroy-on-close>
      <div class="date-format">
        <ElRadioGroup v-model="dateTempMode" class="date-format__group">
          <div class="date-format__item">
            <div class="date-format__head">
              <ElRadio label="preset">预定义格式</ElRadio>
            </div>
            <div class="date-format__control">
              <ElSelect
                v-model="dateTempPreset"
                class="w-full"
                :disabled="dateTempMode !== 'preset'"
              >
                <ElOption label="2015" value="yyyy" />
                <ElOption label="201501" value="yyyyMM" />
                <ElOption label="20150101" value="yyyyMMdd" />
              </ElSelect>
            </div>
          </div>

          <div class="date-format__item">
            <div class="date-format__head">
              <ElRadio label="custom">自定义格式</ElRadio>
            </div>
            <div class="date-format__control">
              <ElInput
                v-model="dateTempCustom"
                :disabled="dateTempMode !== 'custom'"
                placeholder="yyyyMMdd"
              />
              <div v-if="dateCustomError" class="date-format__tip date-format__tip--error">
                {{ dateCustomError }}
              </div>
              <div v-else class="date-format__tip">
                格式预览: {{ previewCustomDateFormat(dateTempCustom) }}
              </div>
            </div>
          </div>
        </ElRadioGroup>
      </div>
      <template #footer>
        <ElButton @click="dateDialogOpen = false">取消</ElButton>
        <ElButton type="primary" :disabled="Boolean(dateCustomError)" @click="confirmDateFormat">
          确定
        </ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="literalDialogOpen" title="固定字符" width="560px" destroy-on-close>
      <div class="serial-dialog">
        <div class="serial-dialog__row">
          <div class="serial-dialog__label">固定字符</div>
          <ElInput v-model="literalTempValue" placeholder="请输入内容" />
          <div v-if="literalError" class="serial-dialog__tip serial-dialog__tip--error">
            {{ literalError }}
          </div>
        </div>
      </div>
      <template #footer>
        <ElButton @click="literalDialogOpen = false">取消</ElButton>
        <ElButton type="primary" :disabled="Boolean(literalError)" @click="confirmLiteral">
          确定
        </ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
$props-border-strong: #d8def0;
$props-border: #e7eaf5;

.serial-special {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 12px;
  margin-bottom: 4px;
}

.serial-special__title {
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.serial-rule-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.serial-rule-draggable {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.serial-rule-item,
.serial-rule-add {
  min-height: 56px;
  padding: 0 14px;
  border-radius: 12px;
  border: 1px solid $props-border-strong;
  background: #fff;
  display: flex;
  align-items: center;
  gap: 14px;
}

.serial-rule-item {
  cursor: pointer;
}

.serial-rule-item.active {
  border-color: #5f6fff;
  box-shadow: 0 0 0 2px rgba(95, 111, 255, 0.12);
}

.serial-handle,
.serial-trash {
  color: #7b8697;
  font-size: 18px;
  flex-shrink: 0;
  cursor: pointer;
}

.serial-divider {
  width: 1px;
  align-self: stretch;
  background: $props-border;
}

.serial-rule-main {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  cursor: pointer;
}

.serial-link {
  color: #2563eb;
  cursor: pointer;
  white-space: nowrap;
}

.serial-placeholder {
  color: #98a1bf;
}

.serial-rule-add {
  justify-content: center;
  font-size: 16px;
  cursor: pointer;
}

.serial-menu button {
  width: 100%;
  height: 48px;
  border: none;
  background: #fff;
  text-align: left;
  padding: 0 18px;
  color: #4d5578;
  cursor: pointer;
}

.serial-menu button:hover {
  background: #f8fafc;
}

.serial-menu__btn--disabled {
  color: #c0c7d1 !important;
  cursor: not-allowed !important;
}

.serial-menu-popper {
  padding: 0 !important;
  border: none !important;
  background: transparent !important;
  box-shadow: none !important;
}

.serial-menu-popper :deep(.el-popper__arrow) {
  display: none;
}

.serial-summary {
  font-size: 14px;
  line-height: 1.8;
  color: #4d5578;
}

.serial-dialog {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.serial-dialog__row {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.serial-dialog__label {
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.serial-dialog__tip {
  font-size: 12px;
  color: #909399;
}

.serial-dialog__tip--error {
  color: var(--el-color-danger);
}

.date-format {
  padding: 8px 2px;
}

.date-format__group {
  display: flex;
  flex-direction: column;
  gap: 20px;
  justify-content: flex-start;
  align-items: flex-start;
}

.date-format__item {
  display: flex;
  flex-direction: column;
  gap: 10px;
  width: 100%;
}

.date-format__head {
  display: flex;
  align-items: center;
}

.date-format__control {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding-left: 28px;
}

.date-format__tip {
  font-size: 12px;
  color: #909399;
}

.date-format__tip--error {
  color: var(--el-color-danger);
}

.date-format :deep(.el-radio) {
  margin-right: 0;
}

.date-format :deep(.el-radio__label) {
  font-size: 14px;
  font-weight: 600;
  color: #303133;
}

.date-format :deep(.el-radio__inner) {
  width: 18px;
  height: 18px;
}

.date-format :deep(.el-radio__inner::after) {
  width: 10px;
  height: 10px;
}

// .date-format :deep(.el-input__wrapper),
// .date-format :deep(.el-select__wrapper) {
//   min-height: 44px;
//   border-radius: 12px;
// }
</style>

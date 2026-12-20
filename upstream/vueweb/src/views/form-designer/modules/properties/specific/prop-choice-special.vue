<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElDialog, ElInput } from 'element-plus';
import type { FieldSchema } from '../../../types/schema';
import { choiceCustomDefaultUpdates } from '../../../utils/default-value-utils';
import {
  applyBatchChoiceLabels,
  createChoiceOption,
  moveChoiceOption,
  nextDefaultChoiceLabel,
  readRetiredChoiceValues,
  renameChoiceOptionLabel,
  retireChoiceValues,
} from '../../../utils/relation-attribute-utils';
import PropertySegment from '../shared/property-segment.vue';
import PropertySwitch from '../shared/property-switch.vue';
import PropertyTextInput from '../shared/property-text-input.vue';

defineOptions({ name: 'PropChoiceSpecial' });

type OptionItem = { label: string; value?: string; color?: string };

const props = defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
}>();

const isSelectLike = computed(
  () => props.field.type === 'select' || props.field.type === 'multi_select',
);
const isRadioLike = computed(() => props.field.type === 'radio' || props.field.type === 'checkbox');

const enableOptionColor = computed({
  get: () => Boolean(props.field.specialSettings.enableOptionColor),
  set: (v: boolean) => props.updateValue('specialSettings.enableOptionColor', v),
});

const direction = computed({
  get: () => String(props.field.specialSettings.direction ?? 'vertical'),
  set: (v: string) => props.updateValue('specialSettings.direction', v),
});

const placeholder = computed({
  get: () => String(props.field.specialSettings.placeholder ?? '请选择'),
  set: (v: string) => props.updateValue('specialSettings.placeholder', v),
});

const options = computed<OptionItem[]>({
  get: () => {
    const raw = props.field.specialSettings.options;
    if (Array.isArray(raw)) return raw as OptionItem[];
    return [];
  },
  set: (list) => props.updateValue('specialSettings.options', list),
});

const retiredValues = computed<string[]>({
  get: () => readRetiredChoiceValues(props.field.specialSettings.retiredOptionValues),
  set: (list) => props.updateValue('specialSettings.retiredOptionValues', list),
});

const defaultColors = ['#ef4444', '#f59e0b', '#22c55e', '#3b82f6', '#a855f7', '#14b8a6'];
function getDefaultOptionColor(index: number): string {
  return defaultColors[index % defaultColors.length] || '#3b82f6';
}

function setOptionLabel(index: number, label: string): void {
  const list = [...options.value];
  const current = list[index];
  if (!current) return;
  list[index] = renameChoiceOptionLabel(current, label);
  options.value = list;
}

function setOptionColor(index: number, color: string): void {
  const list = [...options.value];
  if (!list[index]) return;
  list[index] = { ...list[index], color };
  options.value = list;
}

function moveOption(index: number, offset: -1 | 1): void {
  options.value = moveChoiceOption(
    options.value,
    { from: index, to: index + offset },
    getDefaultOptionColor,
  );
}

function syncChoiceCustomDefault(nextOptions: OptionItem[]): void {
  const updates = choiceCustomDefaultUpdates({
    fieldType: props.field.type,
    specialSettings: props.field.specialSettings,
    options: nextOptions,
  });
  if (updates) {
    for (const [key, value] of Object.entries(updates)) {
      props.updateValue(`specialSettings.${key}`, value);
    }
  }
}

function removeOption(index: number): void {
  const list = [...options.value];
  const removed = list.splice(index, 1);
  retiredValues.value = retireChoiceValues(retiredValues.value, removed);
  options.value = list;
  syncChoiceCustomDefault(list);
}

function addOption(): void {
  const list = [...options.value];
  const label = nextDefaultChoiceLabel(list, retiredValues.value);
  list.push({ label, color: getDefaultOptionColor(list.length) });
  options.value = list;
}

function addOtherOption(): void {
  const list = [...options.value];
  if (list.some((o) => String(o.label || '').trim() === '其他')) return;
  const option = createChoiceOption('其他', { options: list, retired: retiredValues.value });
  list.push({ ...option, color: getDefaultOptionColor(list.length) });
  options.value = list;
}

const batchDialogOpen = ref(false);
const batchDraft = ref('');

function openBatch(): void {
  batchDraft.value = options.value.map((o) => String(o.label || '')).join('\n');
  batchDialogOpen.value = true;
}

function applyBatch(): void {
  const labels = String(batchDraft.value || '')
    .split('\n')
    .map((v) => v.trim())
    .filter(Boolean);
  const next = applyBatchChoiceLabels(
    options.value,
    { labels, retired: retiredValues.value },
    getDefaultOptionColor,
  );
  retiredValues.value = next.retired;
  options.value = next.options;
  syncChoiceCustomDefault(next.options);
  batchDialogOpen.value = false;
}
</script>

<template>
  <div class="choice-special">
    <div class="choice-special__head">
      <div class="choice-special__head-label">选项</div>
      <div class="choice-special__color-switch">
        <span class="choice-special__color-text">彩色</span>
        <PropertySwitch v-model="enableOptionColor" />
      </div>
    </div>

    <div class="choice-special__list">
      <div v-for="(opt, idx) in options" :key="idx" class="choice-special__row">
        <span class="choice-special__marker" :class="props.field.type"></span>
        <ElInput
          :model-value="String(opt.label || '')"
          class="choice-special__input"
          placeholder="显示文本"
          @update:model-value="setOptionLabel(idx, String($event || ''))"
        />
        <div class="choice-special__color" :class="{ off: !enableOptionColor }">
          <span
            class="choice-special__dot"
            :style="{ background: String(opt.color || getDefaultOptionColor(idx)) }"
          ></span>
          <input
            v-if="enableOptionColor"
            class="choice-special__color-input"
            type="color"
            :value="String(opt.color || getDefaultOptionColor(idx))"
            @input="setOptionColor(idx, ($event.target as HTMLInputElement).value)"
          />
        </div>
        <div class="choice-special__move">
          <ElButton
            text
            size="small"
            title="上移"
            :disabled="idx === 0"
            @click="moveOption(idx, -1)"
          >
            ↑
          </ElButton>
          <ElButton
            text
            size="small"
            title="下移"
            :disabled="idx === options.length - 1"
            @click="moveOption(idx, 1)"
          >
            ↓
          </ElButton>
        </div>
        <ElButton text type="danger" class="choice-special__remove" @click="removeOption(idx)">
          🗑
        </ElButton>
      </div>
    </div>

    <div class="choice-special__actions">
      <ElButton link type="primary" @click="addOption">添加选项</ElButton>
      <ElButton link type="primary" @click="addOtherOption">添加其他选项</ElButton>
      <ElButton link type="primary" @click="openBatch" data-ai="choice.batch">批量编辑</ElButton>
    </div>

    <div v-if="isSelectLike" class="choice-special__placeholder">
      <div class="choice-special__label">占位提示</div>
      <PropertyTextInput v-model="placeholder" placeholder="请选择" />
    </div>

    <div v-if="isRadioLike" class="choice-special__direction">
      <div class="choice-special__label">排列方式</div>
      <PropertySegment
        v-model="direction"
        :options="[
          { label: '纵向', value: 'vertical' },
          { label: '横向', value: 'horizontal' },
        ]"
      />
    </div>

    <ElDialog v-model="batchDialogOpen" title="批量编辑选项" width="520px" destroy-on-close>
      <ElInput v-model="batchDraft" type="textarea" :rows="10" placeholder="每行一个选项" />
      <template #footer>
        <ElButton @click="batchDialogOpen = false">取消</ElButton>
        <ElButton type="primary" @click="applyBatch">确定</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.choice-special {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.choice-special__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.choice-special__head-label {
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.choice-special__color-switch {
  display: flex;
  align-items: center;
  gap: 10px;
}

.choice-special__color-text {
  font-size: 13px;
  color: #606266;
}

.choice-special__list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.choice-special__row {
  display: grid;
  grid-template-columns: 18px 1fr 44px 48px 44px;
  gap: 10px;
  align-items: center;
}

.choice-special__move {
  display: flex;
  align-items: center;

  :deep(.el-button) {
    min-width: 0;
    margin-left: 0;
    padding: 0 4px;
  }
}

.choice-special__marker {
  width: 14px;
  height: 14px;
  border-radius: 50%;
  border: 2px solid #c0c4cc;
  display: inline-block;
}
.choice-special__marker.checkbox {
  border-radius: 4px;
}

.choice-special__input {
  :deep(.el-input__wrapper) {
    border-radius: 6px;
    box-shadow: 0 0 0 1px $props-border inset;
  }
}

.choice-special__color {
  display: flex;
  align-items: center;
  gap: 6px;
  justify-content: flex-end;
}
.choice-special__color.off {
  visibility: hidden;
}

.choice-special__dot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
}

.choice-special__color-input {
  width: 18px;
  height: 18px;
  padding: 0;
  border: none;
  background: transparent;
}

.choice-special__actions {
  display: flex;
  gap: 14px;
}

.choice-special__label {
  margin: 6px 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}
</style>

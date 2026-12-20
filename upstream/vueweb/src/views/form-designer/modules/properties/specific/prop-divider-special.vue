<script setup lang="ts">
import { computed, watch } from 'vue';
import { ElColorPicker, ElOption, ElSelect } from 'element-plus';
import { useThemeStore } from '@/store/modules/theme';
import type { FieldSchema } from '../../../types/schema';
import DesignerDivider from '../../canvas/designer-divider.vue';
import { getDividerAlignments, resolveDividerAlign } from '../../../utils/divider-alignment';
import { resolveDividerTitleColor } from '../../../utils/divider-color';

defineOptions({ name: 'PropDividerSpecial' });
const themeStore = useThemeStore();

const props = defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
}>();

const STYLE_TYPE_OPTIONS = [
  'jd-line-01',
  'jd-dashed-02',
  'jd-solid-03',
  'jd-heavy-04',
  'jd-left-border-08',
  'jd-gradient-slash-09',
  'jd-arrow-10',
  'jd-center-decor-11',
  'jd-ribbon-12',
  'jd-diamond-13',
] as const;

const styleType = computed({
  get: () => String(props.field.specialSettings.styleType ?? 'jd-line-01'),
  set: (v: string) => props.updateValue('specialSettings.styleType', v),
});

function buildPreviewField(value: string) {
  return {
    title: '字段标题',
    specialSettings: {
      styleType: value,
      lineColor: props.field.specialSettings.lineColor,
      titleColor: props.field.specialSettings.titleColor,
      marginTop: 0,
      marginBottom: 0,
    },
  };
}

const lineColor = computed({
  get: () => String(props.field.specialSettings.lineColor || themeStore.themeColors.info),
  set: (v: string | null) => props.updateValue('specialSettings.lineColor', v || ''),
});

const titleColor = computed({
  get: () => resolveDividerTitleColor(styleType.value, props.field.specialSettings.titleColor),
  set: (v: string | null) => props.updateValue('specialSettings.titleColor', v || ''),
});

const allowedAlignments = computed(() => getDividerAlignments(styleType.value));
const alignmentHint = computed(() => {
  if (allowedAlignments.value.length === 3) return '';
  if (allowedAlignments.value.length === 2) return '当前样式仅支持左对齐和居中，右对齐不可选。';
  return allowedAlignments.value[0] === 'center'
    ? '当前样式仅支持居中，左对齐和右对齐不可选。'
    : '当前样式仅支持左对齐，居中和右对齐不可选。';
});
const align = computed({
  get: () => resolveDividerAlign(styleType.value, props.field.specialSettings.align),
  set: (v: string) =>
    props.updateValue('specialSettings.align', resolveDividerAlign(styleType.value, v)),
});

watch(
  () => [props.field, styleType.value, props.field.specialSettings.align] as const,
  () => {
    if (props.field.specialSettings.align !== align.value) {
      props.updateValue('specialSettings.align', align.value);
    }
  },
  { immediate: true },
);

const marginTop = computed({
  get: () => Number(props.field.specialSettings.marginTop ?? 8),
  set: (v: number) => props.updateValue('specialSettings.marginTop', Number(v || 0)),
});

const marginBottom = computed({
  get: () => Number(props.field.specialSettings.marginBottom ?? 8),
  set: (v: number) => props.updateValue('specialSettings.marginBottom', Number(v || 0)),
});
</script>

<template>
  <div class="divider-special">
    <div class="divider-special__title">分割线样式配置</div>

    <div class="divider-special__block">
      <div class="divider-special__label">样式类型</div>
      <ElSelect
        v-model="styleType"
        class="divider-special__select divider-special__select--preview"
        popper-class="divider-style-popper"
      >
        <template #label="{ value }">
          <div class="divider-style-preview divider-style-preview--trigger">
            <DesignerDivider :field="buildPreviewField(String(value))" />
          </div>
        </template>
        <ElOption v-for="opt in STYLE_TYPE_OPTIONS" :key="opt" :label="opt" :value="opt">
          <div class="divider-style-preview">
            <DesignerDivider :field="buildPreviewField(opt)" />
          </div>
        </ElOption>
      </ElSelect>
    </div>

    <div class="divider-special__group">颜色配置</div>
    <div class="divider-special__block">
      <div class="divider-special__label">主题配色</div>
      <div class="divider-special__hint">
        默认跟随框架信息色，应用于线条、背景、胶囊、斜纹等装饰元素（标题文字除外）
      </div>
      <ElColorPicker
        v-model="lineColor"
        class="divider-special__color"
        show-alpha
        color-format="hex"
      />
    </div>

    <div class="divider-special__block">
      <div class="divider-special__label">标题颜色</div>
      <ElColorPicker
        v-model="titleColor"
        class="divider-special__color"
        show-alpha
        color-format="hex"
      />
    </div>

    <div class="divider-special__group">布局配置</div>
    <div class="divider-special__block">
      <div class="divider-special__label">对齐方式</div>
      <ElSelect v-model="align" class="divider-special__select">
        <ElOption label="左对齐" value="left" :disabled="!allowedAlignments.includes('left')">
          <span>左对齐</span>
          <span v-if="!allowedAlignments.includes('left')">（不可选）</span>
        </ElOption>
        <ElOption label="居中" value="center" :disabled="!allowedAlignments.includes('center')">
          <span>居中</span>
          <span v-if="!allowedAlignments.includes('center')">（不可选）</span>
        </ElOption>
        <ElOption label="右对齐" value="right" :disabled="!allowedAlignments.includes('right')">
          <span>右对齐</span>
          <span v-if="!allowedAlignments.includes('right')">（不可选）</span>
        </ElOption>
      </ElSelect>
      <div
        v-if="alignmentHint"
        class="divider-special__hint divider-special__hint--alignment"
        role="status"
      >
        {{ alignmentHint }}
      </div>
    </div>

    <div class="divider-special__block divider-special__block--row">
      <div class="divider-special__half">
        <div class="divider-special__label">上边距</div>
        <input v-model.number="marginTop" class="divider-special__number" type="number" min="0" />
      </div>
      <div class="divider-special__half">
        <div class="divider-special__label">下边距</div>
        <input
          v-model.number="marginBottom"
          class="divider-special__number"
          type="number"
          min="0"
        />
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.divider-special {
  display: flex;
  flex-direction: column;
  gap: 16px;
  width: 100%;
  margin-bottom: 4px;
}
.divider-special__title {
  margin: 0;
  font-size: 13px;
  font-weight: 700;
  color: #1f2937;
}
.divider-special__group {
  margin: -2px 0 -6px;
  font-size: 12px;
  font-weight: 600;
  color: #606266;
}
.divider-special__label {
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}
.divider-special__hint {
  margin: -4px 0 8px;
  font-size: 12px;
  font-weight: 400;
  line-height: 1.4;
  color: #909399;
}
.divider-special__hint--alignment {
  margin: 8px 0 0;
  line-height: 1.6;
  white-space: normal;
  overflow-wrap: anywhere;
}
.divider-special__select {
  width: 100%;
  :deep(.el-select__wrapper) {
    min-height: 36px;
    border-radius: 6px;
    box-shadow: 0 0 0 1px $props-border inset;
  }
}

.divider-special__select--preview {
  :deep(.el-select__wrapper) {
    min-height: 44px;
    padding: 4px 12px;
  }
  :deep(.el-select__selected-item) {
    width: 100%;
  }
  :deep(.el-select__placeholder) {
    width: 100%;
  }
}

.divider-style-preview {
  width: 100%;
  pointer-events: none;
  :deep(.designer-divider) {
    margin-top: 0 !important;
    margin-bottom: 0 !important;
    min-height: 32px;
  }
  :deep(.designer-divider__title) {
    min-height: 28px;
    font-size: 13px;
  }
}

.divider-style-preview--trigger {
  :deep(.designer-divider) {
    min-height: 30px;
  }
}
.divider-special__color {
  width: 100%;
  :deep(.el-color-picker__trigger) {
    width: 100%;
    height: 36px;
    border-radius: 6px;
    border-color: $props-border;
  }
}

.divider-special__block--row {
  display: flex;
  gap: 10px;
}

.divider-special__half {
  flex: 1;
  min-width: 0;
}

.divider-special__number {
  width: 100%;
  height: 36px;
  padding: 0 10px;
  border: 1px solid $props-border;
  border-radius: 6px;
  background: #fff;
  color: #303133;
  outline: none;
}
</style>

<style lang="scss">
.divider-style-popper.el-popper {
  .el-select-dropdown__item {
    height: auto;
    line-height: 1.2;
    padding: 8px 14px;
  }
  .el-select-dropdown__item .divider-style-preview {
    width: 100%;
  }
  .el-select-dropdown__item .designer-divider {
    margin-top: 0 !important;
    margin-bottom: 0 !important;
  }
}
</style>

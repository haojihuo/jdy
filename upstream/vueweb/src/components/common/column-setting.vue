<script setup lang="ts">
import { Setting } from '@element-plus/icons-vue';
import { VueDraggable } from 'vue-draggable-plus';
import type { ColumnSettingItem } from '@/hooks/common/column-setting';

defineOptions({ name: 'ColumnSetting' });

const visible = defineModel<boolean>('visible', { default: false });
const border = defineModel<boolean>('border', { default: false });
const items = defineModel<ColumnSettingItem[]>('items', { required: true });
const checkAll = defineModel<boolean>('checkAll', { default: false });

withDefaults(
  defineProps<{
    width?: number;
    title?: string;
    borderLabel?: string;
    borderDesc?: string;
    showBorderToggle?: boolean;
    showFixedToggle?: boolean;
    draggable?: boolean;
    checkAllDesc?: string;
    triggerDisabled?: boolean;
    triggerText?: string;
    popperClass?: string;
  }>(),
  {
    width: 268,
    title: '列表设置',
    borderLabel: '列表框',
    borderDesc: '开启后显示表格边框',
    showBorderToggle: true,
    showFixedToggle: true,
    draggable: true,
    checkAllDesc: '一键显示或隐藏全部列',
    triggerDisabled: false,
    triggerText: '列表设置',
    popperClass: 'column-setting-popover',
  },
);

const emit = defineEmits<{
  show: [];
  hide: [];
  apply: [];
  cancel: [];
  checkedChange: [key: string, checked: boolean];
  fixedChange: [key: string, fixed: boolean];
}>();

function handleShow() {
  emit('show');
}

function handleHide() {
  emit('hide');
}

function handleCheckedChange(key: string, checked: boolean) {
  emit('checkedChange', key, checked);
}

function handleFixedChange(key: string, fixed: boolean) {
  emit('fixedChange', key, fixed);
}

function handleApply() {
  emit('apply');
}

function handleCancel() {
  emit('cancel');
}
</script>

<template>
  <ElPopover
    v-model:visible="visible"
    trigger="click"
    placement="bottom-end"
    :width="width"
    :popper-class="popperClass"
    @show="handleShow"
    @hide="handleHide"
  >
    <template #reference>
      <slot name="reference">
        <ElButton class="column-setting-trigger" :icon="Setting" :disabled="triggerDisabled">
          {{ triggerText }}
        </ElButton>
      </slot>
    </template>

    <div class="column-setting-panel">
      <div class="column-setting-panel__header">
        <span class="column-setting-panel__title">{{ title }}</span>
      </div>

      <div class="column-setting-panel__fixed-top">
        <div v-if="showBorderToggle" class="column-setting-section column-setting-section--display">
          <label class="column-setting-row">
            <ElCheckbox v-model="border">{{ borderLabel }}</ElCheckbox>
            <span class="column-setting-row__desc">{{ borderDesc }}</span>
          </label>
        </div>

        <div class="column-setting-section column-setting-section--check-all">
          <label class="column-setting-row">
            <ElCheckbox v-model="checkAll">全选</ElCheckbox>
            <span class="column-setting-row__desc">{{ checkAllDesc }}</span>
          </label>
        </div>
      </div>

      <div class="column-setting-list">
        <VueDraggable
          v-model="items"
          item-key="key"
          :animation="150"
          :disabled="!draggable"
          handle=".column-setting-row__drag"
          class="column-setting-draggable"
        >
          <div
            v-for="item in items"
            :key="item.key"
            class="column-setting-row column-setting-row--draggable"
            :class="{ 'column-setting-row--draggable-disabled': !draggable }"
          >
            <span class="column-setting-row__drag" aria-hidden="true">
              <i v-for="dot in 6" :key="dot" />
            </span>
            <ElCheckbox
              :model-value="item.checked"
              @change="(val) => handleCheckedChange(item.key, Boolean(val))"
            >
              {{ item.label }}
            </ElCheckbox>
            <div v-if="showFixedToggle" class="column-setting-fixed-col">
              <ElCheckbox
                class="column-setting-row__fixed"
                :model-value="item.fixed"
                :disabled="!item.checked"
                @change="(val) => handleFixedChange(item.key, Boolean(val))"
              >
                固定
              </ElCheckbox>
            </div>
          </div>
        </VueDraggable>
      </div>

      <div class="column-setting-actions">
        <ElButton size="small" @click="handleCancel">取消</ElButton>
        <ElButton size="small" type="primary" @click="handleApply">应用</ElButton>
      </div>
    </div>
  </ElPopover>
</template>

<style lang="scss">
@import '@/styles/column-setting.scss';
</style>

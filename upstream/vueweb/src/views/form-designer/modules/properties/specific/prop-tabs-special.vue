<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSchema } from '../../../types/schema';
import PropertySwitch from '../shared/property-switch.vue';

defineOptions({ name: 'PropTabsSpecial' });

type TabItem = { id: string; label: string };

const props = defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
}>();

const enableCustomColor = computed({
  get: () => Boolean(props.field.specialSettings.enableCustomColor),
  set: (v: boolean) => props.updateValue('specialSettings.enableCustomColor', v),
});

const customColor = computed({
  get: () => String(props.field.specialSettings.customColor ?? '#5F6FFF'),
  set: (v: string) => props.updateValue('specialSettings.customColor', v),
});

const tabs = computed<TabItem[]>({
  get: () => {
    const raw = props.field.specialSettings.tabs;
    return Array.isArray(raw) && raw.length
      ? (raw as TabItem[])
      : [{ id: 'tab_1', label: '标签页1' }];
  },
  set: (list: TabItem[]) => props.updateValue('specialSettings.tabs', list),
});

function setTabLabel(index: number, label: string): void {
  const list = [...tabs.value];
  if (!list[index]) return;
  list[index] = { ...list[index], label };
  tabs.value = list;
}

function duplicateTab(index: number): void {
  const list = [...tabs.value];
  const base = list[index];
  if (!base) return;
  const next: TabItem = {
    id: `tab_${Date.now()}`,
    label: base.label || `标签页${list.length + 1}`,
  };
  list.splice(index + 1, 0, next);
  tabs.value = list;
}

function removeTab(index: number): void {
  const list = [...tabs.value];
  if (list.length <= 1) return;
  list.splice(index, 1);
  tabs.value = list;
}

function addTab(): void {
  const list = [...tabs.value];
  list.push({ id: `tab_${Date.now()}`, label: `标签页${list.length + 1}` });
  tabs.value = list;
}
</script>

<template>
  <div class="tabs-special">
    <div class="tabs-special__switch-row">
      <span class="tabs-special__label">自定义颜色</span>
      <PropertySwitch v-model="enableCustomColor" />
    </div>

    <div v-if="enableCustomColor" class="tabs-special__block">
      <input
        class="tabs-special__color"
        type="color"
        :value="customColor"
        @input="customColor = ($event.target as HTMLInputElement).value"
      />
    </div>

    <div class="tabs-special__block">
      <div class="tabs-special__title">多标签显示</div>
      <div class="tabs-special__list">
        <div v-for="(tab, idx) in tabs" :key="tab.id" class="tabs-special__row">
          <span class="tabs-special__handle">⋮⋮</span>
          <input
            class="tabs-special__input"
            :value="tab.label"
            @input="setTabLabel(idx, ($event.target as HTMLInputElement).value)"
          />
          <button type="button" class="tabs-special__icon" @click="duplicateTab(idx)">⧉</button>
          <button
            type="button"
            class="tabs-special__icon"
            :disabled="tabs.length <= 1"
            @click="removeTab(idx)"
          >
            🗑
          </button>
        </div>
        <div class="tabs-special__add" @click="addTab">＋ 添加标签页</div>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.tabs-special {
  display: flex;
  flex-direction: column;
  gap: 16px;
  width: 100%;
  margin-bottom: 4px;
}

.tabs-special__switch-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 12px;
  border: 1px solid $props-border;
  border-radius: 8px;
  background: #fff;
}

.tabs-special__label {
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.tabs-special__color {
  width: 100%;
  height: 36px;
  padding: 0;
  border: 1px solid $props-border;
  border-radius: 6px;
  background: #fff;
}

.tabs-special__title {
  margin: 0 0 10px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.tabs-special__list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.tabs-special__row {
  display: grid;
  grid-template-columns: 28px 1fr 36px 36px;
  align-items: center;
  gap: 8px;
  border: 1px solid $props-border;
  border-radius: 10px;
  padding: 10px 12px;
  background: #fff;
}

.tabs-special__handle {
  color: #94a3b8;
}

.tabs-special__input {
  width: 100%;
  height: 34px;
  border: 1px solid $props-border;
  border-radius: 8px;
  padding: 0 10px;
  outline: none;
}

.tabs-special__icon {
  border: none;
  background: transparent;
  cursor: pointer;
  opacity: 0.9;

  &:disabled {
    cursor: not-allowed;
    opacity: 0.28;
  }
}

.tabs-special__add {
  padding: 10px 12px;
  border: 1px dashed $props-border;
  border-radius: 10px;
  color: #5b7cf2;
  cursor: pointer;
  user-select: none;
}
</style>

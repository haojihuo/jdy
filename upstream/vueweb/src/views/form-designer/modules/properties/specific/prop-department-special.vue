<script setup lang="ts">
import { computed } from 'vue';
import { ElOption, ElSelect } from 'element-plus';
import type { FieldSchema } from '../../../types/schema';
import PropertyNumberInput from '../shared/property-number-input.vue';
import PropertySwitch from '../shared/property-switch.vue';
import PropertyTextInput from '../shared/property-text-input.vue';

defineOptions({ name: 'PropDepartmentSpecial' });

const props = defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
}>();

const isMulti = computed(() => props.field.type === 'department_multi');
const isSingle = computed(() => props.field.type === 'department_picker');

const buttonText = computed({
  get: () => String(props.field.specialSettings.buttonText ?? '选择部门'),
  set: (v: string) => props.updateValue('specialSettings.buttonText', v),
});

const scope = computed({
  get: () => String(props.field.specialSettings.scope ?? 'all'),
  set: (v: string) => props.updateValue('specialSettings.scope', v),
});

const maxCount = computed({
  get: () => Number(props.field.specialSettings.maxCount ?? 50),
  set: (v: number | undefined) => props.updateValue('specialSettings.maxCount', Number(v ?? 50)),
});

const allowSelectParent = computed({
  get: () => props.field.specialSettings.allowSelectParent !== false,
  set: (v: boolean) => props.updateValue('specialSettings.allowSelectParent', v),
});

const defaultCurrentDepartment = computed({
  get: () => Boolean(props.field.specialSettings.defaultCurrentDepartment),
  set: (v: boolean) => props.updateValue('specialSettings.defaultCurrentDepartment', v),
});
</script>

<template>
  <div class="org-special">
    <div class="org-special__block">
      <div class="org-special__label">按钮文案</div>
      <PropertyTextInput v-model="buttonText" placeholder="选择部门" />
    </div>

    <div class="org-special__block">
      <div class="org-special__label">可选范围</div>
      <ElSelect v-model="scope" class="org-special__select">
        <ElOption label="全部部门" value="all" />
        <ElOption label="当前部门" value="current" />
        <ElOption label="当前部门及下级" value="current_and_sub" />
      </ElSelect>
    </div>

    <div v-if="isMulti" class="org-special__block">
      <div class="org-special__label">最多可选部门数</div>
      <PropertyNumberInput v-model="maxCount" :min="1" :max="500" />
    </div>

    <div class="org-special__switch-row">
      <span class="org-special__switch-label">允许选择上级部门</span>
      <PropertySwitch v-model="allowSelectParent" />
    </div>

    <div v-if="isSingle" class="org-special__block">
      <div class="org-special__switch-row">
        <span class="org-special__switch-label">默认当前部门</span>
        <PropertySwitch v-model="defaultCurrentDepartment" />
      </div>
      <p class="org-special__tip">开启后，将自动带出当前登录账号所属部门。</p>
    </div>
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.org-special {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 16px;
  margin-bottom: 4px;
}

.org-special__block {
  width: 100%;
}

.org-special__label {
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.org-special__select {
  width: 100%;

  :deep(.el-select__wrapper) {
    min-height: 36px;
    border-radius: 6px;
    box-shadow: 0 0 0 1px $props-border inset;
  }

  :deep(.el-select__wrapper.is-focused) {
    box-shadow: 0 0 0 1px var(--el-color-primary) inset;
  }
}

.org-special__switch-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 12px;
  border: 1px solid $props-border;
  border-radius: 8px;
  background: #fff;
}

.org-special__switch-label {
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.org-special__tip {
  margin: 8px 0 0;
  font-size: 12px;
  line-height: 1.5;
  color: #909399;
}
</style>

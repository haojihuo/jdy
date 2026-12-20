<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import type { SubformTableConfig } from '../types';
import { listSubformContainers } from '../utils/subform-containers';

defineOptions({ name: 'SubformModeDialog' });

const props = defineProps<{
  fields: PersistedFieldSchema[];
}>();

const visible = defineModel<boolean>({ required: true });

const emit = defineEmits<{
  confirm: [mode: 'single', tables: SubformTableConfig[]];
}>();

const selectedSingle = ref('');

const subformFields = computed(() => listSubformContainers(props.fields));

watch(visible, (v) => {
  if (v) {
    selectedSingle.value = subformFields.value[0]?.id ?? '';
  }
});

function canConfirm(): boolean {
  return Boolean(selectedSingle.value);
}

function onConfirm(): void {
  const sf = subformFields.value.find((f) => f.id === selectedSingle.value);
  if (!sf) return;
  const table: SubformTableConfig = {
    subformFieldId: sf.id,
    subformFieldCode: sf.code,
    subformLabel: sf.label,
    isPrimary: true,
  };
  emit('confirm', 'single', [table]);
  visible.value = false;
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="添加子表单区域"
    width="420px"
    :show-fullscreen="false"
    :close-on-click-modal="false"
  >
    <div class="select-step">
      <p class="step-hint">选择要放入打印区域的子表单（一个区域只绑定一个子表）：</p>
      <ElSelect v-model="selectedSingle" style="width: 100%" placeholder="选择子表单">
        <ElOption v-for="sf in subformFields" :key="sf.id" :label="sf.label" :value="sf.id" />
      </ElSelect>
      <p class="step-tip">创建后为「表头 + 1 行数据样板」，打印时按明细条数自动扩行。</p>
    </div>

    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :disabled="!canConfirm()" @click="onConfirm">确定</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.step-hint {
  margin-bottom: 12px;
  font-size: 14px;
  color: var(--el-text-color-regular);
}

.step-tip {
  margin-top: 12px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>

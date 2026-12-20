<script setup lang="ts">
import { WarningFilled } from '@element-plus/icons-vue';

defineProps<{ modelValue: boolean }>();

const emit = defineEmits<{
  'update:modelValue': [boolean];
  save: [];
  discard: [];
  stay: [];
}>();

function setVisible(v: boolean): void {
  emit('update:modelValue', v);
}
</script>

<template>
  <ElDialog
    :model-value="modelValue"
    width="440px"
    align-center
    append-to-body
    class="unsaved-guard"
    @update:model-value="setVisible"
    @close="emit('stay')"
  >
    <template #header>
      <div class="unsaved-guard__title">
        <ElIcon class="unsaved-guard__icon"><WarningFilled /></ElIcon>
        <span>流程设计有修改，是否保存？</span>
      </div>
    </template>

    <p class="unsaved-guard__msg">您修改了流程设计但没有保存，是否要保存并离开？</p>

    <template #footer>
      <div class="unsaved-guard__footer">
        <ElLink type="primary" :underline="false" @click="emit('stay')">返回流程设计</ElLink>
        <div class="unsaved-guard__right">
          <ElButton @click="emit('discard')">不保存</ElButton>
          <ElButton type="primary" @click="emit('save')">保存并离开</ElButton>
        </div>
      </div>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.unsaved-guard__title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 16px;
  font-weight: 600;
}

.unsaved-guard__icon {
  font-size: 20px;
  color: var(--el-color-warning);
}

.unsaved-guard__msg {
  margin: 0;
  font-size: 14px;
  line-height: 1.6;
  color: var(--el-text-color-regular);
}

.unsaved-guard__footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.unsaved-guard__right {
  display: flex;
  gap: 12px;
}
</style>

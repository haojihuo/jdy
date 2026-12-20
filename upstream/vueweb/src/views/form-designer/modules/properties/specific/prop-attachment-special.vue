<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSchema } from '../../../types/schema';
import PropertyNumberInput from '../shared/property-number-input.vue';
import PropertyTextInput from '../shared/property-text-input.vue';

defineOptions({ name: 'PropAttachmentSpecial' });

const props = defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
}>();

const buttonText = computed({
  get: () => String(props.field.specialSettings.buttonText ?? '上传附件'),
  set: (v: string) => props.updateValue('specialSettings.buttonText', v),
});
const placeholder = computed({
  get: () => String(props.field.specialSettings.placeholder ?? '上传附件'),
  set: (v: string) => props.updateValue('specialSettings.placeholder', v),
});
const maxCount = computed({
  get: () => Number(props.field.specialSettings.maxCount ?? 9),
  set: (v: number | undefined) => props.updateValue('specialSettings.maxCount', Number(v ?? 9)),
});
const maxSizeMB = computed({
  get: () => Number(props.field.specialSettings.maxSizeMB ?? 20),
  set: (v: number | undefined) => props.updateValue('specialSettings.maxSizeMB', Number(v ?? 20)),
});
const allowedTypes = computed({
  get: () => String(props.field.specialSettings.allowedTypes ?? '.pdf,.doc,.docx,.xls,.xlsx,.zip'),
  set: (v: string) => props.updateValue('specialSettings.allowedTypes', v),
});
</script>

<template>
  <div class="file-special">
    <div class="file-special__block">
      <div class="file-special__label">按钮文案</div>
      <PropertyTextInput v-model="buttonText" placeholder="上传附件" />
    </div>
    <div class="file-special__block">
      <div class="file-special__label">占位提示</div>
      <PropertyTextInput v-model="placeholder" placeholder="上传附件" />
    </div>
    <div class="file-special__block">
      <div class="file-special__label">最大上传数量</div>
      <PropertyNumberInput v-model="maxCount" :min="1" :max="99" />
    </div>
    <div class="file-special__block">
      <div class="file-special__label">单文件大小上限(MB)</div>
      <PropertyNumberInput v-model="maxSizeMB" :min="1" :max="1024" />
    </div>
    <div class="file-special__block">
      <div class="file-special__label">允许格式</div>
      <PropertyTextInput v-model="allowedTypes" placeholder=".pdf,.doc,.docx,.xls,.xlsx,.zip" />
      <p class="file-special__tip">多个格式用英文逗号分隔</p>
    </div>
  </div>
</template>

<style scoped lang="scss">
.file-special {
  display: flex;
  flex-direction: column;
  gap: 16px;
  width: 100%;
  margin-bottom: 4px;
}
.file-special__label {
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}
.file-special__tip {
  margin: 8px 0 0;
  font-size: 12px;
  color: #909399;
}
</style>

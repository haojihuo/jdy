<script setup lang="ts">
import { ArrowLeft } from '@element-plus/icons-vue';
import Jdy2RulesButton from '../jdy2-rules/rules-button.vue'; // jdy2-z2: rules button import

defineOptions({ name: 'DesignerHeader' });

const props = defineProps<{
  title: string;
  editingName: boolean;
  nameDraft: string;
  hasUnsavedChanges: boolean;
  saving: boolean;
  isEditMode: boolean;
  setNameInputRef: (el: unknown) => void;
}>();

const emit = defineEmits<{
  back: [];
  'update:nameDraft': [value: string];
  startRename: [];
  commitRename: [];
  titleKeydown: [event: Event | KeyboardEvent];
  showFullSchema: [];
  showPreview: [];
  clearCanvas: [];
  saveDraft: [];
}>();
</script>

<template>
  <header
    class="flex shrink-0 flex-wrap items-center gap-x-12px gap-y-8px border-b border-[var(--el-border-color-lighter)] border-solid px-16px py-12px"
  >
    <ElButton class="cube-subview-back-btn shrink-0" data-ai="designer.back" @click="emit('back')">
      <ElIcon class="mr-4px">
        <ArrowLeft />
      </ElIcon>
      返回栏目配置
    </ElButton>

    <div
      class="designer-header__name min-w-0 flex flex-1 items-center gap-6px text-14px text-[var(--el-text-color-primary)]"
    >
      <span
        v-if="!props.editingName"
        class="designer-header__title min-w-0 cursor-text truncate rounded-4px px-6px py-2px font-600 outline-none hover:bg-[var(--el-fill-color)]"
        data-ai="designer.title"
        :title="`${props.title || '未命名表单'}（单击修改名称）`"
        @click.stop="emit('startRename')"
      >
        {{ props.title || '未命名表单' }}
      </span>
      <ElInput
        v-else
        :ref="props.setNameInputRef"
        :model-value="props.nameDraft"
        class="max-w-full shrink !w-220px"
        size="small"
        maxlength="80"
        clearable
        @update:model-value="emit('update:nameDraft', String($event ?? ''))"
        @blur="emit('commitRename')"
        @keydown="emit('titleKeydown', $event)"
        @keyup.enter.prevent="emit('commitRename')"
      />
      <span v-if="props.hasUnsavedChanges" class="designer-dirty-indicator">
        <i class="designer-dirty-dot"></i>
        未保存
      </span>
    </div>

    <div class="flex shrink-0 flex-wrap items-center gap-8px">
      <Jdy2RulesButton />
      <ElButton @click="emit('showFullSchema')" data-ai-human="designer.schema">完整 Schema</ElButton>
      <ElButton @click="emit('showPreview')">预览</ElButton>
      <ElButton type="danger" plain data-ai-human="designer.clear" @click="emit('clearCanvas')">清空画布</ElButton>
      <ElButton type="primary" :loading="props.saving" data-ai="designer.save" @click="emit('saveDraft')">
        <template v-if="props.saving">保存中...</template>
        <template v-else-if="props.hasUnsavedChanges">
          {{ props.isEditMode ? '保存修改' : '保存' }}
          <span class="designer-save-star">*</span>
        </template>
        <template v-else>{{ props.isEditMode ? '保存修改' : '保存' }}</template>
      </ElButton>
    </div>
  </header>
</template>

<style scoped lang="scss">
.designer-header__name {
  flex-basis: 180px;
  max-width: 100%;
}

.designer-header__title {
  flex: 0 1 auto;
  max-width: 100%;
}

.designer-dirty-indicator {
  display: inline-flex;
  flex: 0 0 auto;
  white-space: nowrap;
  line-height: 18px;
  align-items: center;
  gap: 6px;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 12px;
  color: #d97706;
  background: #fff7ed;
  border: 1px solid #fed7aa;
}

.designer-dirty-dot {
  flex-shrink: 0;
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #f59e0b;
}

.designer-save-star {
  color: #ef4444;
  margin-left: 1px;
}
</style>

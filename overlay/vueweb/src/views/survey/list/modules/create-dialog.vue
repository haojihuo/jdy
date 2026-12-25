<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElButton, ElDialog, ElIcon, ElInput, ElMessage } from 'element-plus';
import { Document, Grid, Upload } from '@element-plus/icons-vue';
import { createSurvey, surveyErrorMessage } from '@/service/api/survey';

/** 新建问卷：空白（输入标题直接进编辑器）、去模板中心挑一个，或从 Excel 导入题目 */
const props = defineProps<{ modelValue: boolean; canImport?: boolean }>();
const emit = defineEmits<{
  (e: 'update:modelValue', v: boolean): void;
  (e: 'created', id: number): void;
  (e: 'templates'): void;
  (e: 'import'): void;
}>();

const title = ref('');
const creating = ref(false);

watch(
  () => props.modelValue,
  (v) => {
    if (v) title.value = '';
  },
);

async function createBlank() {
  creating.value = true;
  try {
    const s = await createSurvey({ title: title.value.trim() || '未命名问卷' });
    emit('update:modelValue', false);
    emit('created', s.id);
  } catch (e) {
    ElMessage.error(surveyErrorMessage(e, '创建失败'));
  } finally {
    creating.value = false;
  }
}
</script>

<template>
  <ElDialog
    :model-value="modelValue"
    title="新建问卷"
    width="560px"
    append-to-body
    destroy-on-close
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="create">
      <div class="create__card">
        <div class="create__icon create__icon--blank"><ElIcon :size="26"><Document /></ElIcon></div>
        <div class="create__body">
          <div class="create__name">空白问卷</div>
          <div class="create__desc">从零开始，拖拽题型自由搭建</div>
          <ElInput v-model="title" placeholder="问卷标题（可稍后修改）" maxlength="200" class="mt-10px" @keyup.enter="createBlank" />
        </div>
        <ElButton type="primary" :loading="creating" @click="createBlank">创建</ElButton>
      </div>
      <div class="create__card create__card--link" @click="emit('templates')">
        <div class="create__icon create__icon--tpl"><ElIcon :size="26"><Grid /></ElIcon></div>
        <div class="create__body">
          <div class="create__name">从模板创建</div>
          <div class="create__desc">满意度 / 报名 / 员工调研 / 产品反馈 / 培训测评 / 意见征集…</div>
        </div>
        <ElButton>去挑选</ElButton>
      </div>
      <div v-if="canImport" class="create__card create__card--link" @click="emit('import')">
        <div class="create__icon create__icon--excel"><ElIcon :size="26"><Upload /></ElIcon></div>
        <div class="create__body">
          <div class="create__name">从 Excel 导入</div>
          <div class="create__desc">按模板填好题目，一次导进来</div>
        </div>
        <ElButton>去导入</ElButton>
      </div>
    </div>
  </ElDialog>
</template>

<style scoped lang="scss">
.create {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.create__card {
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 12px;
  transition: border-color 0.15s, box-shadow 0.15s;

  &--link {
    cursor: pointer;
  }
  &:hover {
    border-color: var(--el-color-primary-light-5);
    box-shadow: 0 4px 16px rgb(79 107 255 / 10%);
  }
}
.create__icon {
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  width: 52px;
  height: 52px;
  border-radius: 14px;
  color: #fff;

  &--blank {
    background: linear-gradient(135deg, #4f6bff, #8b5cf6);
  }
  &--tpl {
    background: linear-gradient(135deg, #0ea5a4, #22c55e);
  }
  &--excel {
    background: linear-gradient(135deg, #15803d, #65a30d);
  }
}
.create__body {
  flex: 1;
  min-width: 0;
}
.create__name {
  font-size: 15px;
  font-weight: 600;
}
.create__desc {
  margin-top: 2px;
  font-size: 12.5px;
  color: var(--el-text-color-secondary);
}
</style>

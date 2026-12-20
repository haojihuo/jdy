<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElInput } from 'element-plus';

/**
 * 通用双审组件：提交复核弹窗。业务页在 submit 回调里调自己的提交接口，成功后关窗并刷新 AdminReviewPanel。
 * 默认插槽放业务自己的选项（例如灰度范围）。
 */
const props = withDefaults(
  defineProps<{ title?: string; effect?: string | null; loading?: boolean; noteRequired?: boolean }>(),
  { title: '提交复核', effect: null, loading: false, noteRequired: true },
);
const emit = defineEmits<{ submit: [note: string] }>();
const visible = defineModel<boolean>({ required: true });

const note = ref('');
const error = ref('');

watch(visible, v => {
  if (v) {
    note.value = '';
    error.value = '';
  }
});

function submit() {
  const text = note.value.trim();
  if (props.noteRequired && text === '') {
    error.value = '请写明这次修改的原因，复核人据此判断';
    return;
  }
  if (text.length > 500) {
    error.value = '不超过 500 字';
    return;
  }
  emit('submit', text);
}
</script>

<template>
  <ElDialog v-model="visible" :title="title" width="560px" append-to-body :close-on-click-modal="false">
    <ElAlert type="info" :closable="false" class="mb-3" title="需要另一位平台管理员复核通过才会生效；复核前当前配置照常生效。">
      <template v-if="effect" #default>{{ effect }}</template>
    </ElAlert>
    <slot />
    <div class="mt-2 mb-1 text-13px">修改说明{{ noteRequired ? '（必填）' : '（可选）' }}</div>
    <ElInput v-model="note" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="为什么要改、试跑结果如何" />
    <div v-if="error" class="mt-1 text-12px text-[var(--el-color-danger)]">{{ error }}</div>
    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="loading" @click="submit">提交复核</ElButton>
    </template>
  </ElDialog>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElInput } from 'element-plus';
import { reasonError } from './page-admin-view';

/**
 * 平台后台 X5：L2 二次确认（方案 A4 §2.4「影响全体企业的改动：二次确认并写原因」）。
 * 列出这次要改什么、写原因（2–200 字）、再点确认；确认后 emit('confirm', 原因)，调用方把 {confirm: true, reason} 带给接口。
 * 原因会随审计记录写进日志中心。
 */
defineOptions({ name: 'L2ConfirmDialog' });

const props = withDefaults(
  defineProps<{
    title: string;
    lines?: string[];
    warning?: string;
    confirmText?: string;
    loading?: boolean;
    danger?: boolean;
  }>(),
  { lines: () => [], warning: '', confirmText: '确认修改', loading: false, danger: false },
);
const emit = defineEmits<{ confirm: [reason: string] }>();
const visible = defineModel<boolean>({ default: false });

const reason = ref('');
const touched = ref(false);
const err = computed(() => reasonError(reason.value));

watch(visible, (v) => {
  if (v) {
    reason.value = '';
    touched.value = false;
  }
});

function submit() {
  touched.value = true;
  if (err.value) return;
  emit('confirm', reason.value.trim());
}
</script>

<template>
  <ElDialog v-model="visible" :title="props.title" width="520px" :close-on-click-modal="false" append-to-body>
    <div class="grid gap-3">
      <ElAlert type="warning" :closable="false" show-icon title="这项改动影响所有企业，提交后写入审计日志。" />
      <ul v-if="props.lines.length" class="m-0 list-disc pl-5 text-13px leading-6">
        <li v-for="line in props.lines" :key="line">{{ line }}</li>
      </ul>
      <ElAlert v-if="props.warning" type="error" :closable="false" :title="props.warning" />
      <div>
        <div class="mb-1 text-13px">原因（必填，2–200 字）</div>
        <ElInput v-model="reason" type="textarea" :rows="3" maxlength="200" show-word-limit placeholder="例如：试点企业名单扩大到 3 家" @blur="touched = true" />
        <div v-if="touched && err" class="mt-1 text-12px text-[var(--el-color-danger)]">{{ err }}</div>
      </div>
    </div>
    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton :type="props.danger ? 'danger' : 'primary'" :loading="props.loading" @click="submit">{{ props.confirmText }}</ElButton>
    </template>
  </ElDialog>
</template>

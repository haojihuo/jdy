<script setup lang="ts">
import { ref, watch } from 'vue';
import type { FormInstance, FormRules } from 'element-plus';
import { InfoFilled } from '@element-plus/icons-vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import RichTextEditor from '@/views/form-designer/modules/canvas/rich-text-editor.vue';

defineOptions({ name: 'WechatPublishDialog' });

export interface WechatPublishForm {
  title: string;
  content: string;
}

const visible = defineModel<boolean>({ required: true });
const formModel = defineModel<WechatPublishForm>('form', { required: true });

defineProps<{
  title: string;
  formRules: FormRules<WechatPublishForm>;
  richTextMinHeight: number;
  saving?: boolean;
}>();

const emit = defineEmits<{
  submit: [];
}>();

const formRef = ref<FormInstance>();

async function validateForm() {
  if (!formRef.value) return false;
  try {
    await formRef.value.validate();
    return true;
  } catch {
    return false;
  }
}

function closeDialog() {
  visible.value = false;
}

async function handleSubmit() {
  const valid = await validateForm();
  if (!valid) return;
  emit('submit');
}

watch(visible, (open) => {
  if (!open) {
    formRef.value?.clearValidate();
  }
});
</script>

<template>
  <StandardDialog v-model="visible" :title="title" width="1100px" top="6vh">
    <div class="wechat-message-dialog-form">
      <div class="wechat-message-dialog-form__alert">
        <ElIcon class="wechat-message-dialog-form__alert-icon"><InfoFilled /></ElIcon>
        <span class="wechat-message-dialog-form__alert-title">填写说明</span>
        <span class="wechat-message-dialog-form__alert-dot">·</span>
        <span class="wechat-message-dialog-form__alert-item">
          请完善字段信息后保存，带
          <span class="wechat-message-dialog-form__alert-asterisk">*</span>
          的字段建议优先填写。
        </span>
      </div>
      <div class="wechat-message-dialog-form__shell">
        <ElForm
          ref="formRef"
          :model="formModel"
          :rules="formRules"
          label-position="top"
          class="wechat-message-dialog-form__form"
        >
          <ElFormItem label="信息标题" prop="title" required>
            <ElInput
              v-model="formModel.title"
              placeholder="请输入信息标题"
              maxlength="64"
              show-word-limit
            />
          </ElFormItem>
          <ElFormItem
            label="信息内容"
            prop="content"
            required
            class="wechat-message-dialog-form__richtext-item"
          >
            <RichTextEditor
              v-model="formModel.content"
              class="wechat-message-dialog-form__richtext"
              placeholder="请输入信息内容"
              :min-height="richTextMinHeight"
              :show-toolbar="true"
            />
          </ElFormItem>
        </ElForm>
      </div>
    </div>

    <template #footer>
      <ElButton @click="closeDialog">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="handleSubmit">确定</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use '../wechat-dialog.scss';
</style>

<script setup lang="ts">
import { ref, watch } from 'vue';
import type { FormInstance, FormRules } from 'element-plus';
import { InfoFilled } from '@element-plus/icons-vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import RichTextEditor from '@/views/form-designer/modules/canvas/rich-text-editor.vue';

defineOptions({ name: 'WechatReceiveDialog' });

export interface WechatReceiveForm {
  sourceUser: string;
  userNickname: string;
  content: string;
}

const visible = defineModel<boolean>({ required: true });
const formModel = defineModel<WechatReceiveForm>('form', { required: true });

defineProps<{
  title: string;
  formRules: FormRules<WechatReceiveForm>;
  richTextMinHeight: number;
  sentAt?: string;
  userAvatar?: string;
  saving?: boolean;
  readonly?: boolean;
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

function resolveAvatarFallback(nickname: string) {
  return nickname.trim().slice(0, 1) || '?';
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
      <div v-if="!readonly" class="wechat-message-dialog-form__alert">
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
          :rules="readonly ? undefined : formRules"
          label-position="top"
          class="wechat-message-dialog-form__form"
        >
          <ElFormItem label="用户昵称" prop="userNickname" :required="!readonly">
            <div v-if="readonly" class="wechat-receive-dialog__user">
              <ElAvatar :size="40" :src="userAvatar" class="wechat-receive-dialog__user-avatar">
                {{ resolveAvatarFallback(formModel.userNickname) }}
              </ElAvatar>
              <span class="wechat-receive-dialog__user-name">{{ formModel.userNickname }}</span>
            </div>
            <ElInput
              v-else
              v-model="formModel.userNickname"
              placeholder="请输入用户昵称"
              maxlength="64"
            />
          </ElFormItem>
          <ElFormItem label="来源用户" prop="sourceUser" :required="!readonly">
            <ElInput
              v-model="formModel.sourceUser"
              placeholder="请输入来源用户"
              maxlength="64"
              :disabled="readonly"
            />
          </ElFormItem>
          <ElFormItem v-if="readonly && sentAt" label="发送时间">
            <ElInput :model-value="sentAt" disabled />
          </ElFormItem>
          <ElFormItem
            label="消息内容"
            prop="content"
            :required="!readonly"
            class="wechat-message-dialog-form__richtext-item"
          >
            <RichTextEditor
              v-if="!readonly"
              v-model="formModel.content"
              class="wechat-message-dialog-form__richtext"
              placeholder="请输入消息内容"
              :min-height="richTextMinHeight"
              :show-toolbar="true"
            />
            <div
              v-else
              class="wechat-receive-dialog__content-view"
              data-jdy2="jdy2-audit: Z-029 plain text"
              style="white-space: pre-wrap; word-break: break-word"
            >{{ formModel.content || '-' }}</div>
          </ElFormItem>
        </ElForm>
      </div>
    </div>

    <template #footer>
      <ElButton @click="closeDialog">{{ readonly ? '关闭' : '取消' }}</ElButton>
      <ElButton v-if="!readonly" type="primary" :loading="saving" @click="handleSubmit">
        确定
      </ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use '../wechat-dialog.scss';

.wechat-receive-dialog__content-view {
  width: 100%;
  min-height: 120px;
  padding: 12px 14px;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  background: #fafafa;
  color: #1d2129;
  font-size: 14px;
  line-height: 1.6;
  word-break: break-word;
}

.wechat-receive-dialog__user {
  display: inline-flex;
  align-items: center;
  gap: 12px;
}

.wechat-receive-dialog__user-avatar {
  flex-shrink: 0;
}

.wechat-receive-dialog__user-name {
  color: #1d2129;
  font-size: 14px;
}
</style>

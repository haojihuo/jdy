<script setup lang="ts">
import { ref, watch } from 'vue';
import type { FormInstance, FormRules, UploadFile } from 'element-plus';
import { InfoFilled } from '@element-plus/icons-vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import RichTextEditor from '@/views/form-designer/modules/canvas/rich-text-editor.vue';

defineOptions({ name: 'WechatAutoReplyDialog' });

export interface WechatAutoReplyForm {
  replyKeyword: string;
  title: string;
  description: string;
  linkUrl: string;
  imageUrl: string;
  content: string;
}

const visible = defineModel<boolean>({ required: true });
const formModel = defineModel<WechatAutoReplyForm>('form', { required: true });

defineProps<{
  title: string;
  formRules: FormRules<WechatAutoReplyForm>;
  richTextMinHeight: number;
  saving?: boolean;
}>();

const emit = defineEmits<{
  submit: [];
}>();

const formRef = ref<FormInstance>();
let imageObjectUrl = '';

function handleImageChange(uploadFile: UploadFile) {
  const raw = uploadFile.raw;
  if (!raw) return;
  if (imageObjectUrl) URL.revokeObjectURL(imageObjectUrl);
  imageObjectUrl = URL.createObjectURL(raw);
  formModel.value.imageUrl = imageObjectUrl;
}

function clearImage() {
  if (imageObjectUrl) URL.revokeObjectURL(imageObjectUrl);
  imageObjectUrl = '';
  formModel.value.imageUrl = '';
}

function revokeImageObjectUrl() {
  if (imageObjectUrl) {
    URL.revokeObjectURL(imageObjectUrl);
    imageObjectUrl = '';
  }
}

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
    revokeImageObjectUrl();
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
          <ElFormItem label="关键词" prop="replyKeyword" required>
            <ElInput
              v-model="formModel.replyKeyword"
              placeholder="请输入关键词"
              maxlength="64"
              show-word-limit
            />
          </ElFormItem>
          <ElFormItem label="标题" prop="title" required>
            <ElInput
              v-model="formModel.title"
              placeholder="请输入标题"
              maxlength="64"
              show-word-limit
            />
          </ElFormItem>
          <ElFormItem label="描述" prop="description" required>
            <ElInput
              v-model="formModel.description"
              type="textarea"
              :rows="3"
              placeholder="请输入描述"
              maxlength="200"
              show-word-limit
            />
          </ElFormItem>
          <ElFormItem label="链接地址" prop="linkUrl">
            <ElInput v-model="formModel.linkUrl" placeholder="请输入链接地址" />
          </ElFormItem>
          <ElFormItem label="消息图片" prop="imageUrl">
            <div class="wechat-auto-reply-dialog-form__image-block">
              <ElInput
                v-model="formModel.imageUrl"
                placeholder="请输入可公网访问的图片 URL（图文回复用）"
              />
              <div class="wechat-auto-reply-dialog-form__image-upload">
                <ElUpload
                  :show-file-list="false"
                  :auto-upload="false"
                  accept="image/*"
                  :on-change="handleImageChange"
                >
                  <div
                    v-if="formModel.imageUrl"
                    class="wechat-auto-reply-dialog-form__image-preview"
                  >
                    <img :src="formModel.imageUrl" alt="" />
                    <span>本地预览</span>
                  </div>
                  <ElButton v-else type="primary" plain>本地预览</ElButton>
                </ElUpload>
                <ElButton v-if="formModel.imageUrl" text type="danger" @click="clearImage">
                  清除
                </ElButton>
              </div>
              <p class="wechat-auto-reply-dialog-form__image-tip">
                本地选择仅作预览，不会上传；请填写 http(s) 图片地址以便微信拉取。
              </p>
            </div>
          </ElFormItem>
          <ElFormItem
            label="消息内容"
            prop="content"
            class="wechat-message-dialog-form__richtext-item"
          >
            <RichTextEditor
              v-model="formModel.content"
              class="wechat-message-dialog-form__richtext"
              placeholder="请输入消息内容"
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

.wechat-auto-reply-dialog-form__image-block {
  display: flex;
  flex-direction: column;
  gap: 10px;
  width: 100%;
}

.wechat-auto-reply-dialog-form__image-upload {
  display: flex;
  align-items: center;
  gap: 12px;
}

.wechat-auto-reply-dialog-form__image-tip {
  margin: 0;
  color: #6b7280;
  font-size: 12px;
  line-height: 1.5;
}

.wechat-auto-reply-dialog-form__image-preview {
  position: relative;
  width: 88px;
  height: 88px;
  overflow: hidden;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  cursor: pointer;

  img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }

  span {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgb(0 0 0 / 40%);
    color: #fff;
    font-size: 12px;
    opacity: 0;
    transition: opacity 0.2s;
  }

  &:hover span {
    opacity: 1;
  }
}
</style>

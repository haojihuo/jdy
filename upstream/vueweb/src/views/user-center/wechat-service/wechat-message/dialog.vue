<script setup lang="ts">
import { ref, watch } from 'vue';
import type { FormInstance, FormRules, UploadFile } from 'element-plus';
import { ElMessage } from 'element-plus';
import { InfoFilled } from '@element-plus/icons-vue';
import { fetchOssFileAccessUrl, uploadOssFile } from '@/service/api/oss';
import StandardDialog from '@/components/common/standard-dialog.vue';
import RichTextEditor from '@/views/form-designer/modules/canvas/rich-text-editor.vue';

defineOptions({ name: 'WechatMessageDialog' });

const COVER_UPLOAD_BIZ = 'weixin-message-cover';

export interface WechatMessageForm {
  title: string;
  description: string;
  linkUrl: string;
  imageUrl: string;
  content: string;
}

const visible = defineModel<boolean>({ required: true });
const formModel = defineModel<WechatMessageForm>('form', { required: true });

defineProps<{
  title: string;
  formRules: FormRules<WechatMessageForm>;
  richTextMinHeight: number;
  saving?: boolean;
}>();

const emit = defineEmits<{
  submit: [];
}>();

const formRef = ref<FormInstance>();
const coverUploading = ref(false);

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

async function handleCoverChange(uploadFile: UploadFile) {
  const raw = uploadFile.raw;
  if (!raw) return;
  if (!raw.type.startsWith('image/')) {
    ElMessage.warning('请上传图片文件');
    return;
  }
  if (raw.size > 1024 * 1024) {
    ElMessage.warning('封面图需小于 1MB');
    return;
  }

  coverUploading.value = true;
  try {
    const record = await uploadOssFile(raw, COVER_UPLOAD_BIZ, { visibility: 'public' });
    const url = record.access_url || (await fetchOssFileAccessUrl(record.id));
    if (!url) {
      throw new Error('未获取到封面访问地址');
    }
    formModel.value.imageUrl = url;
    formRef.value?.clearValidate('imageUrl');
    ElMessage.success('封面上传成功');
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '封面上传失败');
  } finally {
    coverUploading.value = false;
  }
}

function clearCover() {
  formModel.value.imageUrl = '';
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
          的字段建议优先填写。群发前请先保存草稿。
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
          <ElFormItem label="消息标题" prop="title" required>
            <ElInput
              v-model="formModel.title"
              placeholder="请输入消息标题"
              maxlength="64"
              show-word-limit
            />
          </ElFormItem>
          <ElFormItem label="消息描述" prop="description" required>
            <ElInput
              v-model="formModel.description"
              type="textarea"
              :rows="3"
              placeholder="请输入消息描述"
              maxlength="200"
              show-word-limit
            />
          </ElFormItem>
          <ElFormItem label="链接地址" prop="linkUrl" required>
            <ElInput v-model="formModel.linkUrl" placeholder="请输入链接地址" />
          </ElFormItem>
          <ElFormItem label="封面图" prop="imageUrl" required>
            <div class="wechat-message-dialog-form__cover">
              <ElUpload
                :show-file-list="false"
                :auto-upload="false"
                accept="image/*"
                :disabled="coverUploading || saving"
                :on-change="handleCoverChange"
              >
                <ElButton type="primary" plain :loading="coverUploading">上传封面</ElButton>
              </ElUpload>
              <div v-if="formModel.imageUrl" class="wechat-message-dialog-form__cover-preview">
                <img :src="formModel.imageUrl" alt="封面预览" />
                <ElButton
                  text
                  type="danger"
                  :disabled="coverUploading || saving"
                  @click="clearCover"
                >
                  清除
                </ElButton>
              </div>
              <p class="wechat-message-dialog-form__cover-tip">
                支持 jpg/png，建议小于 1MB；上传后将用于微信全员图文群发封面。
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
              placeholder="请输入消息内容（群发正文，可空则使用描述）"
              :min-height="richTextMinHeight"
              :show-toolbar="true"
            />
          </ElFormItem>
        </ElForm>
      </div>
    </div>

    <template #footer>
      <ElButton @click="closeDialog">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="handleSubmit">保存草稿</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use '../wechat-dialog.scss';

.wechat-message-dialog-form__cover {
  display: flex;
  flex-direction: column;
  gap: 10px;
  width: 100%;
}

.wechat-message-dialog-form__cover-preview {
  display: flex;
  align-items: flex-start;
  gap: 12px;

  img {
    width: 160px;
    max-height: 120px;
    object-fit: cover;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 8px;
  }
}

.wechat-message-dialog-form__cover-tip {
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.5;
}
</style>

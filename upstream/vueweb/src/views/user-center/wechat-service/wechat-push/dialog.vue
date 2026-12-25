<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import type { FormInstance, FormRules, UploadFile } from 'element-plus';
import { InfoFilled } from '@element-plus/icons-vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { WECHAT_TEMPLATE_MESSAGE_VISIBLE } from '../wechat-features';

defineOptions({ name: 'WechatPushDialog' });

export type WechatPushMode = 'customer_service' | 'template';

export interface WechatPushUserOption {
  id: string;
  nickname: string;
  avatar: string;
  lastInteractAt?: string | null;
  within48h?: boolean;
}

export interface WechatPushForm {
  pushMode: WechatPushMode;
  targetUserIds: string[];
  title: string;
  linkUrl: string;
  imageUrl: string;
  content: string;
}

const visible = defineModel<boolean>({ required: true });
const formModel = defineModel<WechatPushForm>('form', { required: true });

const props = defineProps<{
  title: string;
  formRules: FormRules<WechatPushForm>;
  pushUserOptions: WechatPushUserOption[];
  recipientsLoading?: boolean;
  saving?: boolean;
}>();

const emit = defineEmits<{
  submit: [];
  'search-recipients': [keyword: string];
}>();

const formRef = ref<FormInstance>();
const recipientKeyword = ref('');
/** 打开的是以前的模板消息记录：模板消息隐藏后，这一项仍要显示，不然选中项是空的 */
const openedAsTemplate = ref(false);
let imageObjectUrl = '';
let searchTimer: ReturnType<typeof setTimeout> | null = null;

const filteredPushUserOptions = computed(() => {
  const kw = recipientKeyword.value.trim().toLowerCase();
  if (!kw) return props.pushUserOptions;
  return props.pushUserOptions.filter((user) => {
    const name = user.nickname.toLowerCase();
    const id = user.id.toLowerCase();
    return name.includes(kw) || id.includes(kw);
  });
});

function isCustomerServiceBlocked(user: WechatPushUserOption) {
  return formModel.value.pushMode === 'customer_service' && user.within48h === false;
}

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

function pruneBlockedTargets() {
  if (formModel.value.pushMode !== 'customer_service') return;
  const allowed = new Set(
    props.pushUserOptions.filter((user) => user.within48h !== false).map((user) => user.id),
  );
  formModel.value.targetUserIds = formModel.value.targetUserIds.filter((id) => allowed.has(id));
}

function scheduleRecipientSearch(keyword: string) {
  if (searchTimer) clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    if (!visible.value) return;
    emit('search-recipients', keyword.trim());
  }, 300);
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
  pruneBlockedTargets();
  const valid = await validateForm();
  if (!valid) return;
  emit('submit');
}

watch(
  () => formModel.value.pushMode,
  () => {
    pruneBlockedTargets();
  },
);

watch(recipientKeyword, (value) => {
  scheduleRecipientSearch(value);
});

watch(visible, (open) => {
  if (!open) {
    formRef.value?.clearValidate();
    revokeImageObjectUrl();
    recipientKeyword.value = '';
    if (searchTimer) {
      clearTimeout(searchTimer);
      searchTimer = null;
    }
  } else {
    openedAsTemplate.value = formModel.value.pushMode === 'template';
    emit('search-recipients', '');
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
          <ElFormItem label="推送模式" prop="pushMode" required>
            <div class="wechat-push-dialog-form__push-mode">
              <ElRadioGroup v-model="formModel.pushMode">
                <ElRadio value="customer_service">客服消息</ElRadio>
                <ElRadio v-if="WECHAT_TEMPLATE_MESSAGE_VISIBLE" value="template">模板消息(使用订单完成通知模板)</ElRadio>
                <ElRadio v-else-if="openedAsTemplate" value="template">模板消息（以前的记录）</ElRadio>
              </ElRadioGroup>
              <p
                v-if="formModel.pushMode === 'customer_service'"
                class="wechat-push-dialog-form__mode-tip"
              >
                客服消息需用户 48 小时内与公众号有互动；超时用户已禁用勾选{{ WECHAT_TEMPLATE_MESSAGE_VISIBLE ? '，可改用模板消息' : '' }}。
              </p>
              <p v-else-if="WECHAT_TEMPLATE_MESSAGE_VISIBLE" class="wechat-push-dialog-form__mode-tip">
                模板消息不受 48 小时限制，但需在「微信配置」中填写有效模板
                ID；标题/内容会映射到订单完成通知模板字段。
              </p>
            </div>
          </ElFormItem>
          <ElFormItem label="推送用户" prop="targetUserIds" required>
            <div class="wechat-push-dialog-form__users">
              <ElInput
                v-model="recipientKeyword"
                clearable
                placeholder="搜索昵称 / 备注 / openid"
                class="wechat-push-dialog-form__user-search"
              />
              <ElCheckboxGroup
                v-model="formModel.targetUserIds"
                v-loading="recipientsLoading"
                class="wechat-push-dialog-form__user-group"
              >
                <ElCheckbox
                  v-for="user in filteredPushUserOptions"
                  :key="user.id"
                  :value="user.id"
                  :disabled="isCustomerServiceBlocked(user)"
                  class="wechat-push-dialog-form__user-checkbox"
                >
                  <ElAvatar
                    :size="48"
                    :src="user.avatar"
                    class="wechat-push-dialog-form__user-avatar"
                  >
                    {{ user.nickname.slice(0, 1) }}
                  </ElAvatar>
                  <span class="wechat-push-dialog-form__user-name">{{ user.nickname }}</span>
                  <span
                    class="wechat-push-dialog-form__user-badge"
                    :class="
                      user.within48h === false
                        ? 'is-stale'
                        : user.within48h
                          ? 'is-fresh'
                          : 'is-unknown'
                    "
                  >
                    {{ user.within48h === false ? '超48h' : user.within48h ? '48h内' : '互动未知' }}
                  </span>
                </ElCheckbox>
              </ElCheckboxGroup>
              <p v-if="!filteredPushUserOptions.length" class="wechat-push-dialog-form__user-empty">
                暂无匹配粉丝，请确认公众号已有互动或调整搜索词。
              </p>
            </div>
          </ElFormItem>
          <ElFormItem label="标题" prop="title" required>
            <ElInput
              v-model="formModel.title"
              placeholder="请输入"
              maxlength="64"
              show-word-limit
            />
          </ElFormItem>
          <ElFormItem label="链接地址" prop="linkUrl">
            <ElInput v-model="formModel.linkUrl" placeholder="请输入" />
          </ElFormItem>
          <ElFormItem label="消息图片" prop="imageUrl">
            <div class="wechat-push-dialog-form__image-block">
              <ElInput v-model="formModel.imageUrl" placeholder="请输入可公网访问的图片 URL" />
              <div class="wechat-push-dialog-form__image-upload">
                <ElUpload
                  :show-file-list="false"
                  :auto-upload="false"
                  accept="image/*"
                  :on-change="handleImageChange"
                >
                  <ElButton type="primary" plain>本地预览</ElButton>
                </ElUpload>
                <div v-if="formModel.imageUrl" class="wechat-push-dialog-form__image-preview">
                  <img :src="formModel.imageUrl" alt="" />
                  <ElButton text type="danger" @click="clearImage">清除</ElButton>
                </div>
              </div>
              <p class="wechat-push-dialog-form__image-tip">
                本地选择仅作预览；客服图文推送请填写 http(s) 图片地址。
              </p>
            </div>
          </ElFormItem>
          <ElFormItem label="消息内容" prop="content" required>
            <ElInput
              v-model="formModel.content"
              type="textarea"
              :rows="5"
              placeholder="请输入消息内容"
              maxlength="500"
              show-word-limit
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

.wechat-push-dialog-form__users {
  display: flex;
  flex-direction: column;
  gap: 12px;
  width: 100%;
}

.wechat-push-dialog-form__user-search {
  max-width: 320px;
}

.wechat-push-dialog-form__user-group {
  display: flex;
  flex-wrap: wrap;
  gap: 16px 20px;
  width: 100%;
  min-height: 72px;
}

.wechat-push-dialog-form__user-checkbox {
  display: inline-grid;
  grid-template-columns: auto auto;
  grid-template-rows: auto auto auto;
  align-items: center;
  height: auto;
  margin-right: 0;
  column-gap: 8px;
  row-gap: 4px;

  :deep(.el-checkbox__input) {
    grid-column: 1;
    grid-row: 1;
    align-self: center;
  }

  :deep(.el-checkbox__label) {
    display: contents;
  }
}

.wechat-push-dialog-form__user-avatar {
  grid-column: 2;
  grid-row: 1;
}

.wechat-push-dialog-form__user-name {
  grid-column: 2;
  grid-row: 2;
  max-width: 84px;
  overflow: hidden;
  color: #4e5969;
  font-size: 12px;
  line-height: 1.4;
  text-align: center;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.wechat-push-dialog-form__user-badge {
  grid-column: 2;
  grid-row: 3;
  justify-self: center;
  padding: 0 6px;
  border-radius: 4px;
  font-size: 11px;
  line-height: 18px;

  &.is-fresh {
    color: #067647;
    background: #ecfdf3;
  }

  &.is-stale {
    color: #b42318;
    background: #fef3f2;
  }

  &.is-unknown {
    color: #667085;
    background: #f2f4f7;
  }
}

.wechat-push-dialog-form__user-empty {
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 20px;
}

.wechat-push-dialog-form__push-mode {
  display: flex;
  flex-direction: column;
  width: 100%;
  gap: 8px;
}

.wechat-push-dialog-form__mode-tip {
  display: block;
  width: 100%;
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 20px;
}

.wechat-push-dialog-form__image-block {
  display: flex;
  flex-direction: column;
  gap: 10px;
  width: 100%;
}

.wechat-push-dialog-form__image-upload {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 12px;
}

.wechat-push-dialog-form__image-tip {
  margin: 0;
  color: #6b7280;
  font-size: 12px;
  line-height: 1.5;
}

.wechat-push-dialog-form__image-preview {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 8px;

  img {
    width: 88px;
    height: 88px;
    object-fit: cover;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
  }
}
</style>

<script setup lang="ts">
import { computed } from 'vue';
import { useWechatEditAccess } from '../use-wechat-access';

const canEdit = useWechatEditAccess();

defineOptions({ name: 'WechatMenuCenter' });

const MAX_NAME_LENGTH = 16;
const MAX_URL_LENGTH = 255;
const MAX_KEY_LENGTH = 128;

interface WechatMenuFormModel {
  id: string;
  name: string;
  level: 1 | 2;
  parentId: string | null;
  type: 'none' | 'link' | 'click';
  url: string;
  key: string;
  sort: number;
  enabled: boolean;
}

const formModel = defineModel<WechatMenuFormModel>('formModel', { required: true });

const props = defineProps<{
  selectedId: string | null;
  parentName: string | null;
  saving: boolean;
  maxSort: number;
}>();

const emit = defineEmits<{
  save: [];
  reset: [];
}>();

const levelText = computed(() => {
  if (formModel.value.level === 1) return '一级菜单';
  if (props.parentName) return `二级菜单 (隶属于: ${props.parentName})`;
  return '二级菜单';
});
</script>

<template>
  <section class="wechat-menu-page__panel wechat-menu-page__panel--form">
    <header class="wechat-menu-page__panel-head">
      <h4 class="wechat-menu-page__panel-title">菜单配置</h4>
    </header>

    <div class="wechat-menu-page__panel-body">
      <div v-if="!selectedId" class="wechat-menu-form__empty">请在左侧选择菜单项进行配置</div>

      <ElForm
        v-else
        :disabled="!canEdit"
        class="wechat-menu-form"
        label-width="120px"
        label-position="left"
      >
        <div class="wechat-menu-form__section">
          <div class="wechat-menu-form__section-title">基础信息</div>

          <ElFormItem label="菜单名称" required>
            <ElInput
              v-model="formModel.name"
              placeholder="请输入菜单名称"
              :maxlength="MAX_NAME_LENGTH"
              show-word-limit
            />
          </ElFormItem>

          <ElFormItem label="菜单层级">
            <ElInput :model-value="levelText" disabled />
          </ElFormItem>
        </div>

        <div class="wechat-menu-form__section">
          <div class="wechat-menu-form__section-title">行为配置</div>

          <ElFormItem label="菜单类型" required>
            <ElRadioGroup v-model="formModel.type">
              <ElRadio value="none">无事件</ElRadio>
              <ElRadio value="link">跳转URL</ElRadio>
              <ElRadio value="click">点击事件</ElRadio>
            </ElRadioGroup>
          </ElFormItem>

          <ElFormItem v-if="formModel.type === 'link'" label="菜单链接" required>
            <ElInput
              v-model="formModel.url"
              type="textarea"
              :rows="2"
              placeholder="请输入菜单链接"
              :maxlength="MAX_URL_LENGTH"
              show-word-limit
            />
          </ElFormItem>

          <ElFormItem
            v-if="formModel.type === 'link' || formModel.type === 'click'"
            label="KEY值"
            :required="formModel.type === 'click'"
          >
            <ElInput
              v-model="formModel.key"
              placeholder="请输入KEY值"
              :maxlength="MAX_KEY_LENGTH"
              show-word-limit
            />
          </ElFormItem>
        </div>

        <div class="wechat-menu-form__section">
          <div class="wechat-menu-form__section-title">系统配置</div>

          <ElFormItem label="排序" required>
            <ElInputNumber
              v-model="formModel.sort"
              :min="1"
              :max="props.maxSort"
              controls-position="right"
            />
          </ElFormItem>

          <ElFormItem label="启用状态">
            <ElSwitch v-model="formModel.enabled" active-text="启用" inline-prompt />
          </ElFormItem>
        </div>
      </ElForm>
    </div>

    <footer v-if="selectedId" class="wechat-menu-form__foot">
      <ElButton @click="emit('reset')">重置</ElButton>
      <ElButton :disabled="!canEdit" type="primary" :loading="saving" @click="emit('save')">
        保存
      </ElButton>
    </footer>
  </section>
</template>

<style scoped lang="scss">
.wechat-menu-page__panel {
  display: flex;
  min-width: 0;
  min-height: 0;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--wcm-border);
  border-radius: var(--wcm-radius);
  background: var(--wcm-card);
  box-shadow: none;
}

.wechat-menu-page__panel--preview {
  width: var(--wcm-preview-col-width);
  min-width: var(--wcm-preview-col-width);
  max-width: var(--wcm-preview-col-width);
  flex-shrink: 0;
}

.wechat-menu-page__panel--tree .wechat-menu-page__panel-body,
.wechat-menu-page__panel--form .wechat-menu-page__panel-body {
  overflow-x: hidden;
  overflow-y: auto;
}

.wechat-menu-page__panel--preview .wechat-menu-page__panel-body {
  display: flex;
  min-height: 0;
  flex-direction: column;
  overflow: hidden;
}

.wechat-menu-page__panel-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  height: 44px;
  padding: 0 16px;
  border-bottom: 1px solid var(--wcm-border);
  background: var(--wcm-panel-head-bg);
}

.wechat-menu-page__panel-title {
  margin: 0;
  color: var(--wcm-text);
  font-size: 14px;
  font-weight: 500;
  line-height: 22px;
}

.wechat-menu-page__panel-body {
  min-height: 0;
  flex: 1;
  overflow: auto;
  background: var(--wcm-card);
}

.wechat-menu-page__panel-head :deep(.el-button.is-link) {
  height: auto;
  padding: 0;
  border: none;
  color: var(--wcm-accent);
  font-size: 13px;
  font-weight: 400;
  box-shadow: none;

  &.is-disabled {
    color: var(--wcm-text-placeholder);
  }
}

// ---- 表单 ----
.wechat-menu-form {
  padding: 16px;

  :deep(.el-form-item) {
    margin-bottom: 12px;

    &:last-child {
      margin-bottom: 0;
    }
  }

  :deep(.el-form-item__label) {
    align-items: center;
    width: 120px !important;
    height: 32px;
    padding-right: 12px;
    color: var(--wcm-text-secondary);
    font-size: 13px;
    line-height: 32px;
  }

  :deep(.el-form-item__content) {
    max-width: 100%;
    font-size: 13px;
    line-height: 32px;
  }

  :deep(.el-input__wrapper) {
    height: 32px;
    min-height: 32px;
    padding-top: 0;
    padding-bottom: 0;
    border-radius: var(--wcm-radius);
    box-shadow: 0 0 0 1px var(--wcm-border) inset;
  }

  :deep(.el-textarea__inner) {
    border-radius: var(--wcm-radius);
    box-shadow: 0 0 0 1px var(--wcm-border) inset;
  }

  :deep(.el-input__wrapper.is-focus),
  :deep(.el-textarea__inner:focus) {
    box-shadow: 0 0 0 1px var(--wcm-accent) inset;
  }

  :deep(.el-input.is-disabled .el-input__wrapper) {
    background: var(--wcm-bg);
    box-shadow: 0 0 0 1px var(--wcm-border) inset;
  }

  :deep(.el-input__inner),
  :deep(.el-textarea__inner) {
    color: var(--wcm-text);
    font-size: 13px;
  }

  :deep(.el-input-number) {
    width: 120px;

    .el-input__wrapper {
      height: 32px;
      min-height: 32px;
    }
  }

  :deep(.el-radio) {
    margin-right: 24px;
    height: 32px;
  }

  :deep(.el-radio__label) {
    color: var(--wcm-text);
    font-size: 13px;
  }

  :deep(.el-radio__input.is-checked .el-radio__inner) {
    border-color: var(--wcm-accent);
    background: var(--wcm-accent);
  }

  :deep(.el-radio__input.is-checked + .el-radio__label) {
    color: var(--wcm-text);
  }

  :deep(.el-switch.is-checked .el-switch__core) {
    border-color: var(--wcm-accent);
    background-color: var(--wcm-accent);
  }
}

.wechat-menu-form__section {
  padding-bottom: 16px;

  & + & {
    padding-top: 16px;
    border-top: 1px solid var(--wcm-border);
  }
}

.wechat-menu-form__section-title {
  position: relative;
  margin: 0 0 12px;
  padding-left: 10px;
  color: var(--wcm-text);
  font-size: 14px;
  font-weight: 500;
  line-height: 22px;

  &::before {
    position: absolute;
    top: 4px;
    bottom: 4px;
    left: 0;
    width: 3px;
    border-radius: 1px;
    background: var(--wcm-accent);
    content: '';
  }
}

.wechat-menu-form__empty {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 220px;
  color: var(--wcm-text-secondary);
  font-size: 13px;
}

.wechat-menu-form__foot {
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  gap: 12px;
  padding: 12px 16px;
  border-top: 1px solid var(--wcm-border);
  background: var(--wcm-card);

  :deep(.el-button) {
    min-width: 88px;
    height: 32px;
    border-radius: var(--wcm-radius);
    font-size: 13px;
    box-shadow: none;
  }

  :deep(.el-button--default) {
    border-color: var(--wcm-border);
    color: var(--wcm-text);
    background: var(--wcm-card);
  }

  :deep(.el-button--primary) {
    border-color: var(--wcm-accent);
    background: var(--wcm-accent);
  }
}
</style>

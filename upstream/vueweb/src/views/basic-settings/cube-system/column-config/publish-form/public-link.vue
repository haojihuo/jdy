<script setup lang="ts">
import { computed, reactive, watch } from 'vue';
import { ElMessage } from 'element-plus';
import QRCode from 'qrcode';
import type { ColumnPublishKind } from '../types';

defineOptions({ name: 'PublishFormPublicLink' });

const props = withDefaults(
  defineProps<{
    kind?: ColumnPublishKind;
    nodeId?: string;
    columnId?: number;
  }>(),
  {
    kind: 'form',
    nodeId: '',
    columnId: 0,
  },
);

const qrCodeDialogVisible = defineModel<boolean>('qrCodeDialogVisible', { default: false });
const qrCodeDataUrl = defineModel<string>('qrCodeDataUrl', { default: '' });
const qrCodeGenerating = defineModel<boolean>('qrCodeGenerating', { default: false });

const publicLinkConfig = reactive({
  enabled: false,
  passwordEnabled: false,
  accessPassword: '',
  expireEnabled: false,
  expireDate: '' as string,
});

const linkMeta = computed(() => {
  if (props.kind === 'aggregate') {
    return {
      title: '聚合页访问链接',
      desc: '生成聚合页访问入口，用户可通过链接或二维码进入查看。',
      addressLabel: '聚合页访问地址',
      enabledText: '已生成聚合页访问链接',
      disabledText: '未生成聚合页访问链接',
      qrTitle: '聚合页访问二维码',
      pathPrefix: 'aggregate',
    };
  }
  if (props.kind === 'dashboard') {
    return {
      title: '仪表盘访问链接',
      desc: '生成仪表盘访问入口，用户可通过链接或二维码进入查看。',
      addressLabel: '仪表盘访问地址',
      enabledText: '已生成仪表盘访问链接',
      disabledText: '未生成仪表盘访问链接',
      qrTitle: '仪表盘访问二维码',
      pathPrefix: 'dashboard',
    };
  }
  return {
    title: '表单填写链接',
    desc: '生成表单填写入口，用户可通过链接或二维码进入服务号填写。',
    addressLabel: '表单填写地址',
    enabledText: '已生成表单填写链接',
    disabledText: '未生成表单填写链接',
    qrTitle: '表单填写二维码',
    pathPrefix: 'form',
  };
});

const fillLinkUrl = computed(() => {
  if (!publicLinkConfig.enabled) return '';
  const nodeKey = props.nodeId.trim() || String(props.columnId || 'xxxx');
  const origin = typeof location !== 'undefined' ? location.origin : 'https://xxx';
  return `${origin}/${linkMeta.value.pathPrefix}/${nodeKey}`;
});

function resetPublicLinkConfig() {
  publicLinkConfig.enabled = false;
  publicLinkConfig.passwordEnabled = false;
  publicLinkConfig.accessPassword = '';
  publicLinkConfig.expireEnabled = false;
  publicLinkConfig.expireDate = '';
}

watch(
  () => publicLinkConfig.passwordEnabled,
  (enabled) => {
    if (!enabled) publicLinkConfig.accessPassword = '';
  },
);

watch(
  () => publicLinkConfig.expireEnabled,
  (enabled) => {
    if (!enabled) publicLinkConfig.expireDate = '';
  },
);

async function copyFillLink(): Promise<void> {
  if (!fillLinkUrl.value) {
    ElMessage.warning('请先生成访问链接');
    return;
  }
  try {
    await navigator.clipboard.writeText(fillLinkUrl.value);
    ElMessage.success('复制成功');
  } catch {
    ElMessage.error('复制失败，请手动复制');
  }
}

async function openQrCodeDialog(): Promise<void> {
  if (!fillLinkUrl.value) {
    ElMessage.warning('请先生成访问链接');
    return;
  }

  qrCodeDialogVisible.value = true;
  qrCodeGenerating.value = true;
  qrCodeDataUrl.value = '';

  try {
    qrCodeDataUrl.value = await QRCode.toDataURL(fillLinkUrl.value, {
      width: 240,
      margin: 2,
    });
  } catch {
    ElMessage.error('二维码生成失败');
    qrCodeDialogVisible.value = false;
  } finally {
    qrCodeGenerating.value = false;
  }
}

defineExpose({ resetPublicLinkConfig, publicLinkConfig, fillLinkUrl });
</script>

<template>
  <div class="publish-public-link">
    <div class="publish-public-link__content">
      <h3 class="publish-public-link__title">{{ linkMeta.title }}</h3>
      <p class="publish-public-link__desc">{{ linkMeta.desc }}</p>

      <section class="publish-public-link__section publish-public-link__section--no-divider">
        <h4 class="publish-public-link__section-title">{{ linkMeta.addressLabel }}</h4>
        <div class="publish-public-link__switch-row">
          <ElSwitch v-model="publicLinkConfig.enabled" />
          <span
            class="publish-public-link__switch-status"
            :class="{ 'is-enabled': publicLinkConfig.enabled }"
          >
            {{ publicLinkConfig.enabled ? linkMeta.enabledText : linkMeta.disabledText }}
          </span>
        </div>

        <div class="publish-public-link__link-slot">
          <div
            class="publish-public-link__link-panel"
            :class="{ 'is-filled': publicLinkConfig.enabled }"
          >
            <template v-if="!publicLinkConfig.enabled">
              <p class="publish-public-link__empty-link-desc">
                点击上方开关生成链接，生成后可复制链接或二维码分享。
              </p>
            </template>
            <template v-else>
              <p class="publish-public-link__link-label">访问地址</p>
              <div class="publish-public-link__link-row">
                <ElInput
                  class="publish-public-link__link-input"
                  :model-value="fillLinkUrl"
                  readonly
                />
                <ElButton type="primary" plain @click="copyFillLink">复制链接</ElButton>
                <ElButton plain @click="openQrCodeDialog">二维码</ElButton>
              </div>
            </template>
          </div>
        </div>
      </section>

      <section class="publish-public-link__section">
        <h4 class="publish-public-link__section-title">填写限制</h4>
        <div class="publish-public-link__restriction-list">
          <div class="publish-public-link__restriction-item">
            <ElCheckbox v-model="publicLinkConfig.passwordEnabled">凭密码访问</ElCheckbox>
            <div
              v-if="publicLinkConfig.passwordEnabled"
              class="publish-public-link__restriction-field"
            >
              <span class="publish-public-link__restriction-label">访问密码</span>
              <ElInput
                v-model="publicLinkConfig.accessPassword"
                class="publish-public-link__restriction-input"
                maxlength="32"
                placeholder="请输入访问密码"
                clearable
              />
            </div>
          </div>

          <div class="publish-public-link__restriction-item">
            <ElCheckbox v-model="publicLinkConfig.expireEnabled">
              <span>自定义有效期</span>
              <span
                v-if="!publicLinkConfig.expireEnabled"
                class="publish-public-link__checkbox-hint"
              >
                当前永久有效
              </span>
            </ElCheckbox>
            <div
              v-if="publicLinkConfig.expireEnabled"
              class="publish-public-link__restriction-field"
            >
              <span class="publish-public-link__restriction-label">有效期至</span>
              <ElDatePicker
                v-model="publicLinkConfig.expireDate"
                class="publish-public-link__restriction-date"
                type="date"
                placeholder="年 / 月 / 日"
                value-format="YYYY-MM-DD"
                clearable
              />
            </div>
          </div>
        </div>
      </section>
    </div>

    <ElDialog
      v-model="qrCodeDialogVisible"
      :title="linkMeta.qrTitle"
      width="360px"
      append-to-body
      destroy-on-close
      align-center
    >
      <div v-loading="qrCodeGenerating" class="publish-public-link__qr-dialog">
        <img
          v-if="qrCodeDataUrl"
          :src="qrCodeDataUrl"
          :alt="linkMeta.qrTitle"
          class="publish-public-link__qr-image"
        />
        <p class="publish-public-link__qr-url">{{ fillLinkUrl }}</p>
      </div>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
.publish-public-link {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  width: 100%;
  min-height: 0;
  overflow: hidden;
}

.publish-public-link__content {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-height: 0;
  padding: 24px 32px 16px;
  overflow-x: hidden;
  overflow-y: auto;
}

.publish-public-link__title {
  margin: 0 0 20px;
  color: var(--el-text-color-primary);
  font-size: 16px;
  font-weight: 600;
  line-height: 1.4;
}

.publish-public-link__desc {
  margin: 0 0 16px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.5;
}

.publish-public-link__section {
  padding: 16px 0;
  border-bottom: 1px solid var(--el-border-color-lighter);

  &:last-of-type {
    border-bottom: none;
  }

  &.publish-public-link__section--no-divider {
    border-bottom: none;
  }
}

.publish-public-link__section-title {
  margin: 0 0 12px;
  color: var(--el-text-color-primary);
  font-size: 14px;
  font-weight: 600;
  line-height: 1.4;
}

.publish-public-link__switch-row {
  display: flex;
  align-items: center;
  gap: 12px;
}

.publish-public-link__switch-status {
  color: var(--el-text-color-primary);
  font-size: 14px;
  font-weight: 500;
  line-height: 1.5;

  &.is-enabled {
    color: var(--el-color-primary);
  }
}

.publish-public-link__link-slot {
  margin-top: 12px;
}

.publish-public-link__link-panel {
  display: flex;
  flex-direction: column;
  justify-content: center;
  box-sizing: border-box;
  height: 104px;
  padding: 16px 20px;
  border: 1px dashed var(--el-border-color);
  border-radius: 8px;
  background: var(--el-fill-color-blank);

  &:not(.is-filled) {
    align-items: center;
  }
}

.publish-public-link__empty-link-desc {
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 13px;
  line-height: 1.6;
  text-align: center;
}

.publish-public-link__link-label {
  margin: 0 0 8px;
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 1.5;
}

.publish-public-link__link-row {
  display: flex;
  align-items: center;
  gap: 12px;
}

.publish-public-link__link-row :deep(.el-button) {
  flex-shrink: 0;
  box-sizing: border-box;
  height: 32px;
  padding-top: 0;
  padding-bottom: 0;
  line-height: 30px;
}

.publish-public-link__link-input {
  flex: 1;
  min-width: 0;

  :deep(.el-input__wrapper) {
    box-sizing: border-box;
    height: 32px;
  }
}

.publish-public-link__restriction-list {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.publish-public-link__restriction-item {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.publish-public-link__restriction-field {
  display: flex;
  align-items: center;
  gap: 12px;
  padding-left: 24px;
}

.publish-public-link__restriction-label {
  flex: 0 0 72px;
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 32px;
  text-align: right;
}

.publish-public-link__restriction-input,
.publish-public-link__restriction-date {
  flex: 1;
  width: 100%;
  max-width: 360px;
}

.publish-public-link__checkbox-hint {
  margin-left: 8px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  font-weight: 400;
}

.publish-public-link__qr-dialog {
  display: flex;
  flex-direction: column;
  align-items: center;
  min-height: 280px;
  padding: 8px 0 4px;
}

.publish-public-link__qr-image {
  display: block;
  width: 240px;
  height: 240px;
}

.publish-public-link__qr-url {
  margin: 16px 0 0;
  max-width: 100%;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.5;
  text-align: center;
  word-break: break-all;
}
</style>

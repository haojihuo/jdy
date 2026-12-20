<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { fetchWechatBindStatus } from '@/service/api/auth';
import {
  WECHAT_BIND_MESSAGE_TYPE,
  buildWechatOpenBindRedirectUri,
  isWechatOpenMessageOrigin,
  jdy2AcceptWechatOpenMessage, // jdy2-audit: Z-066 import
  mountWechatOpenPlatformQr,
} from '@/utils/wechat-open-platform';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'WechatBindDialog' });

const visible = defineModel<boolean>('visible', { required: true });

const emit = defineEmits<{
  success: [code: string];
}>();

const props = withDefaults(
  defineProps<{
    loading?: boolean;
  }>(),
  { loading: false },
);

const QR_CONTAINER_ID = 'wechat_bind_qr_container';
const loadError = ref('');
const qrLoading = ref(false);
const backendConfigError = ref('');
const redirectUriHint = buildWechatOpenBindRedirectUri();

function onBindMessage(event: MessageEvent) {
  // jdy2-audit: Z-066 listener —— state 和消息来源（二维码 iframe）对不上的一律不处理
  if (!jdy2AcceptWechatOpenMessage('bind', event)) return;
  if (!isWechatOpenMessageOrigin(event.origin)) {
    return;
  }

  const data = event.data as { type?: string; code?: string } | null;
  if (!data || data.type !== WECHAT_BIND_MESSAGE_TYPE || !data.code) {
    return;
  }

  emit('success', data.code);
}

async function renderQr() {
  loadError.value = '';
  backendConfigError.value = '';
  qrLoading.value = true;
  await nextTick();

  try {
    const status = await fetchWechatBindStatus();
    if (!status.open_platform.secret_configured) {
      backendConfigError.value =
        '服务端未配置 WECHAT_OPEN_APP_SECRET，请在 users-service/.env 填入开放平台网站应用 AppSecret 后重启服务。';
      return;
    }
    await mountWechatOpenPlatformQr(QR_CONTAINER_ID, 'bind');
  } catch (error) {
    loadError.value = error instanceof Error ? error.message : '二维码加载失败';
  } finally {
    qrLoading.value = false;
  }
}

watch(visible, (open) => {
  if (open) {
    renderQr().catch(() => undefined);
  }
});

onMounted(() => {
  window.addEventListener('message', onBindMessage);
});

onBeforeUnmount(() => {
  window.removeEventListener('message', onBindMessage);
});
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="绑定微信"
    width="420px"
    :show-fullscreen="false"
    align-center
    :close-on-click-modal="false"
    :close-on-press-escape="!props.loading"
    class="wechat-bind-dialog"
  >
    <div v-loading="props.loading" class="wechat-bind-dialog__body">
      <p class="wechat-bind-dialog__tip">请使用微信扫描下方二维码，在手机上确认后即可完成绑定。</p>

      <div v-if="loadError" class="wechat-bind-dialog__error">
        {{ loadError }}
      </div>

      <div v-if="backendConfigError" class="wechat-bind-dialog__error">
        {{ backendConfigError }}
      </div>

      <div v-loading="qrLoading" class="wechat-bind-dialog__qr">
        <div :id="QR_CONTAINER_ID" class="wechat-bind-dialog__qr-inner" />
      </div>

      <p class="wechat-bind-dialog__redirect-hint">
        开放平台授权回调地址须为：
        <code>{{ redirectUriHint }}</code>
      </p>
    </div>
  </StandardDialog>
</template>

<style scoped lang="scss">
.wechat-bind-dialog__body {
  min-height: 320px;
}

.wechat-bind-dialog__tip {
  margin: 0 0 16px;
  font-size: 14px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.wechat-bind-dialog__error {
  margin-bottom: 12px;
  font-size: 13px;
  color: var(--el-color-danger);
}

.wechat-bind-dialog__qr {
  display: flex;
  justify-content: center;
  min-height: 300px;
}

.wechat-bind-dialog__qr-inner {
  display: flex;
  justify-content: center;
  width: 100%;
}

.wechat-bind-dialog__redirect-hint {
  margin: 12px 0 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
  word-break: break-all;
}

.wechat-bind-dialog__redirect-hint code {
  font-size: 12px;
  color: var(--el-color-primary);
}
</style>

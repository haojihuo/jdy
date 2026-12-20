<script setup lang="ts">
import { computed, onActivated, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { getToken } from '@/store/modules/auth/shared';
import { useAuthStore } from '@/store/modules/auth';

// KeepAlive include 匹配的是路由 name，必须与 basic-settings_qr-code 一致
// eslint-disable-next-line vue/component-definition-name-casing -- 需与 route.name / KeepAlive include 一致
defineOptions({ name: 'basic-settings_qr-code' });

// 二维码项目地址按环境配置，Token 不拼接到 URL，继续通过 postMessage 传递。
// 需替换对应环境的 .env 地址。
const iframeUrl = import.meta.env.VITE_QRSTUDIO_IFRAME_URL;
const iframeRef = ref<HTMLIFrameElement | null>(null);
const authStore = useAuthStore();

/** iframe 文档未 load */
const frameLoading = ref(Boolean(iframeUrl));
/** 已 load，等待子页 CHILD_READY / 鉴权握手 */
const handshakePending = ref(false);
const loadFailed = ref(false);
const loadHint = ref('正在加载中…');
let loadTimer: ReturnType<typeof setTimeout> | null = null;
let handshakeTimer: ReturnType<typeof setTimeout> | null = null;

const HOST_MESSAGE = {
  CHILD_READY: 'QRSTUDIO_CHILD_READY',
  HOST_AUTH: 'QRSTUDIO_HOST_AUTH',
  HOST_AUTH_CLEAR: 'QRSTUDIO_HOST_AUTH_CLEAR',
  /** 页签切回：子页只刷业务数据，不重建 Token */
  HOST_RESUME: 'QRSTUDIO_HOST_RESUME',
} as const;

const showOverlay = computed(
  () => Boolean(iframeUrl) && (frameLoading.value || handshakePending.value || loadFailed.value),
);

function clearTimers() {
  if (loadTimer) {
    clearTimeout(loadTimer);
    loadTimer = null;
  }
  if (handshakeTimer) {
    clearTimeout(handshakeTimer);
    handshakeTimer = null;
  }
}

function getIframeOrigin() {
  if (!iframeUrl) {
    return null;
  }
  return new URL(iframeUrl, window.location.href).origin;
}

/** localhost / 127.0.0.1 互认，避免 CHILD_READY origin 校验过严 */
function isSameHostOrigin(a: string, b: string) {
  try {
    const left = new URL(a);
    const right = new URL(b);
    if (left.protocol !== right.protocol || left.port !== right.port) return false;
    const loopbacks = new Set(['localhost', '127.0.0.1', '[::1]', '::1']);
    if (loopbacks.has(left.hostname) && loopbacks.has(right.hostname)) return true;
    return left.hostname === right.hostname;
  } catch {
    return a === b;
  }
}

function getAuthMessage() {
  const token = String(authStore.token || getToken()).trim();
  if (!token) return null;

  return {
    type: HOST_MESSAGE.HOST_AUTH,
    version: 1,
    token,
    companyId: authStore.userInfo.companyId,
    userId: authStore.userInfo.userId,
  };
}

function sendToIframe(message: Record<string, unknown>) {
  const targetOrigin = getIframeOrigin();
  if (!targetOrigin) return;

  const iframeWindow = iframeRef.value?.contentWindow;
  if (!iframeWindow) return;

  // iframe 尚未导航到目标 Origin 时（仍是 about:blank / 继承宿主 Origin）不要发，避免控制台 targetOrigin 报错
  try {
    const childOrigin = iframeWindow.location.origin;
    if (!isSameHostOrigin(childOrigin, targetOrigin)) return;
  } catch {
    // 跨域已导航到二维码页时读 location 会抛错，此时可以安全 postMessage
  }

  iframeWindow.postMessage(message, targetOrigin);
}

function sendAuthToIframe() {
  const message = getAuthMessage();
  if (message) {
    sendToIframe(message);
  } else {
    sendToIframe({ type: HOST_MESSAGE.HOST_AUTH_CLEAR, version: 1 });
  }
}

function sendResumeToIframe() {
  sendToIframe({ type: HOST_MESSAGE.HOST_RESUME, version: 1 });
}

function markReady() {
  clearTimers();
  frameLoading.value = false;
  handshakePending.value = false;
  loadFailed.value = false;
}

function onIframeLoad() {
  frameLoading.value = false;
  handshakePending.value = true;
  loadHint.value = '正在加载中…';
  sendAuthToIframe();
  // 子页若未发 CHILD_READY，也不要一直挡着；短延时后露出页面
  if (handshakeTimer) clearTimeout(handshakeTimer);
  handshakeTimer = setTimeout(() => {
    handshakePending.value = false;
  }, 1200);
}

function isFromQrStudio(event: MessageEvent) {
  const iframeWindow = iframeRef.value?.contentWindow;
  const expected = getIframeOrigin();
  if (!expected) return false;

  return (
    (event.origin === expected || isSameHostOrigin(event.origin, expected)) &&
    event.source === iframeWindow &&
    event.data?.version === 1 &&
    typeof event.data?.type === 'string'
  );
}

function handleIframeMessage(event: MessageEvent) {
  if (!isFromQrStudio(event)) return;
  if (event.data.type === HOST_MESSAGE.CHILD_READY) {
    sendAuthToIframe();
    markReady();
  }
}

function retryLoad() {
  if (!iframeUrl || !iframeRef.value) return;
  loadFailed.value = false;
  frameLoading.value = true;
  handshakePending.value = false;
  loadHint.value = '正在加载中…';
  clearTimers();
  loadTimer = setTimeout(() => {
    if (frameLoading.value) {
      frameLoading.value = false;
      loadFailed.value = true;
      loadHint.value = '加载超时，请确认服务已启动后重试';
    }
  }, 20000);
  iframeRef.value.src = iframeUrl;
}

onMounted(() => {
  window.addEventListener('message', handleIframeMessage);
  if (iframeUrl) {
    loadTimer = setTimeout(() => {
      if (frameLoading.value) {
        frameLoading.value = false;
        loadFailed.value = true;
        loadHint.value = '加载超时，请确认服务已启动后重试';
      }
    }, 20000);
  }
});

// 切回页签：iframe 仍在，复用 Token；通知子页刷新列表即可
onActivated(() => {
  sendAuthToIframe();
  sendResumeToIframe();
  // 仅在已经 ready（无遮罩等待）时保持露出；首次挂载仍由 onMounted + iframe load / CHILD_READY 管
  if (!frameLoading.value && !handshakePending.value && !loadFailed.value) {
    markReady();
  }
});

watch(
  () => [authStore.token, authStore.userInfo.companyId, authStore.userInfo.userId],
  () => sendAuthToIframe(),
);

onBeforeUnmount(() => {
  clearTimers();
  // 切页签走 deactivate，不会进这里；真正关页签/登出销毁时才卸监听。
  // Token 清理由 watch(token→空) 发 HOST_AUTH_CLEAR，不在切页时误清。
  window.removeEventListener('message', handleIframeMessage);
});
</script>

<template>
  <div class="qr-embed">
    <iframe
      v-if="iframeUrl"
      id="basicSettingsQrCodeIframe"
      ref="iframeRef"
      class="qr-embed__frame"
      :class="{ 'qr-embed__frame--ready': !showOverlay }"
      :src="iframeUrl"
      title="二维码设置"
      @load="onIframeLoad"
    />

    <div v-if="showOverlay" class="qr-embed__overlay" role="status" aria-live="polite">
      <template v-if="!loadFailed">
        <div class="qr-embed__spinner" aria-hidden="true" />
        <div class="qr-embed__text">{{ loadHint }}</div>
      </template>
      <template v-else>
        <div class="qr-embed__text">{{ loadHint }}</div>
        <button type="button" class="qr-embed__retry" @click="retryLoad">重试</button>
      </template>
    </div>

    <div v-if="!iframeUrl" class="qr-embed__empty">未配置二维码地址</div>
  </div>
</template>

<style scoped lang="scss">
.qr-embed {
  position: relative;
  height: 100%;
  min-height: 360px;
  overflow: hidden;
  background: #f8f9fa;
}

.qr-embed__frame {
  display: block;
  width: 100%;
  height: 100%;
  border: 0;
  opacity: 0;
  transition: opacity 0.2s ease;

  &--ready {
    opacity: 1;
  }
}

.qr-embed__overlay {
  position: absolute;
  inset: 0;
  z-index: 2;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  background: #f8f9fa;
}

.qr-embed__spinner {
  width: 28px;
  height: 28px;
  border-radius: 50%;
  border: 2px solid #e5e7eb;
  border-top-color: #64748b;
  animation: qr-spin 0.75s linear infinite;
}

.qr-embed__text {
  font-size: 13px;
  color: #64748b;
  line-height: 1.4;
}

.qr-embed__retry {
  padding: 6px 14px;
  border: 1px solid #d1d5db;
  border-radius: 6px;
  background: #fff;
  color: #374151;
  font-size: 13px;
  cursor: pointer;

  &:hover {
    background: #f3f4f6;
  }
}

.qr-embed__empty {
  height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 13px;
  color: #94a3b8;
}

@keyframes qr-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>

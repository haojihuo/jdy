<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ElButton, ElMessage, ElResult, ElSkeleton } from 'element-plus';
import { createHsSession, fetchHsMenu, hsErrorMessage } from '@/service/api/hardsys';
import { useThemeStore } from '@/store/modules/theme';
import { useTabStore } from '@/store/modules/tab';
import { useHardsysStore } from '@/store/modules/hardsys';
import { createHsFrameChannel, hsFrameSandbox } from '../frame-sandbox';

/**
 * 写死系统运行页：一个 iframe 装一套沙箱里的系统。
 *
 *  1. 向控制面要一次性入场码（POST /api/v1/hardsys/systems/{id}/session）→ enter_url
 *  2. iframe 载入 enter_url；控制面校验后种 HttpOnly cookie 并 302 到 /hs/{slug}/
 *  3. 之后 iframe 内所有请求由 nginx auth_request 问控制面放行，前端不再参与
 *  4. postMessage：子页 hs:ready → 发主题色；hs:title → 改页签标题；hs:session-expired → 重新换码
 *
 * iframe 与主站同源（都在 5174），所以消息只认 window.location.origin。
 */
defineOptions({ name: 'HardsysView' });

const route = useRoute();
const themeStore = useThemeStore();
const tabStore = useTabStore();
const hardsysStore = useHardsysStore();

const systemId = computed(() => {
  const raw = route.query.systemId;
  const n = Number(Array.isArray(raw) ? raw[0] : raw);
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : 0;
});

const frameRef = ref<HTMLIFrameElement | null>(null);
// jdy2-audit: Z-025 沙箱开关和消息源判断见 ../frame-sandbox.ts
const frameChannel = createHsFrameChannel(frameRef);
const src = ref('');
const loading = ref(false);
const error = ref<string | null>(null);
const errorCode = ref<string | null>(null);
const systemName = ref('');
let reissuing = false;

async function resolveName() {
  if (!systemId.value) return;
  let item = hardsysStore.byId(systemId.value);
  if (!item) {
    try {
      const menu = await fetchHsMenu();
      item = menu.items.find((s) => s.id === systemId.value);
    } catch {
      // 名字拿不到就用默认标题
    }
  }
  if (item) {
    systemName.value = item.name;
    tabStore.setTabLabel(item.name);
  }
}

async function enter() {
  if (!systemId.value) {
    error.value = '缺少 systemId';
    errorCode.value = null;
    return;
  }
  loading.value = true;
  error.value = null;
  errorCode.value = null;
  try {
    const session = await createHsSession(systemId.value);
    // enter_url 是同源相对路径（/hs/{slug}/_hs/enter?code=...）；加时间戳避免浏览器复用上一次的 302
    src.value = `${session.enter_url}${session.enter_url.includes('?') ? '&' : '?'}_t=${Date.now()}`;
  } catch (err) {
    error.value = hsErrorMessage(err, '打开系统失败');
    const data = (err as { response?: { data?: { code?: string } } })?.response?.data;
    errorCode.value = data?.code ?? null;
  } finally {
    loading.value = false;
  }
}

function postToFrame(msg: Record<string, unknown>) {
  frameChannel.post(msg);
}

function sendTheme() {
  postToFrame({
    type: 'hs:theme',
    theme: { primary: themeStore.themeColors.primary, dark: themeStore.darkMode },
  });
}

async function onMessage(ev: MessageEvent) {
  if (!frameChannel.accepts(ev)) return;
  const data = ev.data as { type?: string; title?: string; level?: string; message?: string } | undefined;
  if (!data || typeof data.type !== 'string' || !data.type.startsWith('hs:')) return;

  switch (data.type) {
    case 'hs:ready':
      sendTheme();
      break;
    case 'hs:title':
      if (data.title) {
        tabStore.setTabLabel(systemName.value ? `${systemName.value} · ${data.title}` : data.title);
      }
      break;
    case 'hs:toast':
      if (data.message) {
        const level = (['success', 'warning', 'error', 'info'] as const).includes(data.level as never)
          ? (data.level as 'success' | 'warning' | 'error' | 'info')
          : 'info';
        ElMessage({ type: level, message: data.message });
      }
      break;
    case 'hs:session-expired':
      if (!reissuing) {
        reissuing = true;
        try {
          await enter();
        } finally {
          reissuing = false;
        }
      }
      break;
    default:
      break;
  }
}

onMounted(() => {
  window.addEventListener('message', onMessage);
  void resolveName();
  void enter();
});

onBeforeUnmount(() => {
  window.removeEventListener('message', onMessage);
});

watch(systemId, () => {
  src.value = '';
  systemName.value = '';
  void resolveName();
  void enter();
});

watch(
  () => [themeStore.themeColors.primary, themeStore.darkMode],
  () => {
    if (src.value) sendTheme();
  },
);
</script>

<template>
  <div class="hs-view h-full w-full flex flex-col overflow-hidden bg-white">
    <div v-if="error" class="h-full flex items-center justify-center">
      <ElResult
        :icon="errorCode === 'HS_NOT_DEPLOYED' ? 'warning' : 'error'"
        :title="errorCode === 'HS_NOT_DEPLOYED' ? '系统尚未部署' : errorCode === 'HS_NOT_VISIBLE' ? '没有访问权限' : '打开失败'"
        :sub-title="error"
      >
        <template #extra>
          <ElButton type="primary" @click="enter">重试</ElButton>
        </template>
      </ElResult>
    </div>
    <template v-else>
      <div v-if="loading && !src" class="p-24px">
        <ElSkeleton :rows="8" animated />
      </div>
      <iframe
        v-if="src"
        ref="frameRef"
        class="hs-frame h-full w-full flex-1 border-0"
        :src="src"
        :sandbox="hsFrameSandbox"
        :title="systemName || '写死系统'"
        allow="clipboard-read; clipboard-write"
        referrerpolicy="same-origin"
      />
    </template>
  </div>
</template>

<style scoped>
.hs-view {
  min-height: 0;
}
.hs-frame {
  display: block;
  min-height: 0;
}
</style>

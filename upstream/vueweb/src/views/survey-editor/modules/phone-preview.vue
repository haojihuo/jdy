<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ElButton, ElIcon } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import type { SurveySchema, SurveySettings } from '@/service/api/survey';

/**
 * 手机实时预览：iframe 加载 H5 的 /s/preview 页面，H5 就绪后发 `survey-preview-ready`，
 * 这里把当前 schema / settings 通过 postMessage 推过去（去抖 300ms）。
 */
const props = defineProps<{ schema: SurveySchema; settings: SurveySettings; previewUrl: string }>();

const frame = ref<HTMLIFrameElement | null>(null);
const ready = ref(false);
const key = ref(0);
let timer: ReturnType<typeof setTimeout> | null = null;
// jdy2-audit: Z-173 预览地址解析不出来时不再退回 '*'：宁可不发不听，也不把问卷内容广播给任意窗口。
// 相对地址按本站解析（previewUrl 正常是本站 /s/preview）。
let targetOrigin = '';

try {
  const parsed = new URL(props.previewUrl, window.location.origin);
  targetOrigin = parsed.protocol === 'http:' || parsed.protocol === 'https:' ? parsed.origin : '';
} catch {
  targetOrigin = '';
}

function post() {
  if (!targetOrigin) return;
  if (!ready.value || !frame.value?.contentWindow) return;
  frame.value.contentWindow.postMessage(
    { type: 'survey-preview', schema: JSON.parse(JSON.stringify(props.schema)), settings: JSON.parse(JSON.stringify(props.settings)) },
    targetOrigin,
  );
}

function schedule() {
  if (timer) clearTimeout(timer);
  timer = setTimeout(post, 300);
}

function onMessage(ev: MessageEvent) {
  if (!targetOrigin || ev.origin !== targetOrigin) return;
  // 只认自己这个 iframe 发来的就绪消息，别的窗口（哪怕同源）冒充不了
  if (!frame.value || ev.source !== frame.value.contentWindow) return;
  if (ev.data?.type === 'survey-preview-ready') {
    ready.value = true;
    post();
  }
}

watch(() => [props.schema, props.settings], schedule, { deep: true });

onMounted(() => window.addEventListener('message', onMessage));
onBeforeUnmount(() => {
  window.removeEventListener('message', onMessage);
  if (timer) clearTimeout(timer);
});

function reload() {
  ready.value = false;
  key.value += 1;
}
</script>

<template>
  <div class="pp">
    <div class="pp__bar">
      <span>手机预览</span>
      <ElButton text size="small" :icon="Refresh" @click="reload">重新加载</ElButton>
    </div>
    <div class="pp__phone">
      <div class="pp__notch" />
      <iframe :key="key" ref="frame" class="pp__frame" :src="targetOrigin ? previewUrl : 'about:blank'" title="手机预览" />
      <div v-if="!ready" class="pp__loading">
        <ElIcon class="is-loading"><Refresh /></ElIcon>
        <span>正在加载预览…</span>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.pp {
  display: flex;
  flex-direction: column;
  height: 100%;
  padding: 12px;
  background: var(--el-fill-color-light);
}
.pp__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
  font-size: 12.5px;
  color: var(--el-text-color-secondary);
}
.pp__phone {
  position: relative;
  flex: 1;
  width: 320px;
  max-height: 660px;
  margin: 0 auto;
  overflow: hidden;
  border: 8px solid #1f2430;
  border-radius: 34px;
  background: #fff;
  box-shadow: 0 20px 50px rgb(15 23 42 / 25%);
}
.pp__notch {
  position: absolute;
  top: 0;
  left: 50%;
  width: 110px;
  height: 20px;
  border-radius: 0 0 14px 14px;
  background: #1f2430;
  transform: translateX(-50%);
  z-index: 2;
}
.pp__frame {
  display: block;
  width: 100%;
  height: 100%;
  border: none;
}
.pp__loading {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 8px;
  background: #fff;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
</style>

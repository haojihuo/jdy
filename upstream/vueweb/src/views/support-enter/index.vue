<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElButton, ElResult } from 'element-plus';
import { isSupportMode, ownStaffToken } from '@/components/support-view/support-session';
import { SUPPORT_ERROR_KEY, SUPPORT_PENDING_KEY } from '@/components/support-view/support-boot';

/**
 * Y3 代查看进入页（一级单页、blank 布局、隐藏；constant 路由）。由平台「代查看 → 进入」在新标签页打开：/support-enter?code=<一次性进入码>。
 * 1. 先把 code 从地址栏抹掉；2. 把进入码交给下一次页面加载（sessionStorage，support-boot.ts 取走即删）；3. 整页跳首页，
 *    main.ts 启动前用员工本人登录态换只读 token（只放内存）。员工本人的 localStorage 登录态全程不被改动。
 * ?ended=expired|exit|failed：会话已结束时落在这里，只显示说明。
 */
defineOptions({ name: 'SupportEnter' });

const route = useRoute();
type Stage = 'working' | 'need-login' | 'error' | 'ended' | 'no-code';
const stage = ref<Stage>('working');
const errorText = ref('');
const endedReason = computed(() => String(route.query.ended ?? ''));
const base = (() => {
  const b = (import.meta.env.VITE_BASE_URL as string | undefined) || '/';
  return b.endsWith('/') ? b : `${b}/`;
})();

function run() {
  if (endedReason.value === 'failed') {
    let msg = '';
    try {
      msg = window.sessionStorage.getItem(SUPPORT_ERROR_KEY) || '';
      window.sessionStorage.removeItem(SUPPORT_ERROR_KEY);
    } catch {
      // 读不到就用默认说明
    }
    errorText.value = msg || '进入码无效或已过期（60 秒有效、只能用一次），请回到「代查看」重新点「进入」';
    stage.value = 'error';
    return;
  }
  if (endedReason.value) {
    stage.value = 'ended';
    return;
  }
  if (isSupportMode()) {
    window.location.replace(base);
    return;
  }
  const code = typeof route.query.code === 'string' ? route.query.code.trim() : '';
  if (!code || !/^[A-Za-z0-9_-]{32,64}$/.test(code)) {
    stage.value = 'no-code';
    return;
  }
  try {
    window.history.replaceState(window.history.state, '', `${base}support-enter`);
  } catch {
    // 不影响换取
  }
  if (!ownStaffToken((import.meta.env.VITE_STORAGE_PREFIX as string | undefined) || '')) {
    stage.value = 'need-login';
    return;
  }
  try {
    window.sessionStorage.setItem(SUPPORT_PENDING_KEY, code);
  } catch {
    errorText.value = '浏览器禁用了会话存储，无法进入代查看';
    stage.value = 'error';
    return;
  }
  window.location.replace(base);
}

function closeTab() {
  window.close();
}

function goLogin() {
  window.location.replace(`${base}login`);
}

onMounted(run);
</script>

<template>
  <div class="sv-enter">
    <div class="sv-enter__card">
      <div v-if="stage === 'working'" class="sv-enter__working">
        <div class="sv-enter__spinner" />
        <div class="mt-16px text-16px font-medium">正在进入只读代查看…</div>
        <div class="mt-6px text-13px text-#909399">将在本标签页以只读身份打开客户企业，不影响您其他标签页的登录</div>
      </div>
      <ElResult v-else-if="stage === 'need-login'" icon="warning" title="请先登录您自己的账号" sub-title="代查看需要您本人已在本浏览器登录平台后台。">
        <template #extra>
          <ElButton type="primary" @click="goLogin">去登录</ElButton>
        </template>
      </ElResult>
      <ElResult v-else-if="stage === 'error'" icon="error" title="无法进入代查看" :sub-title="errorText">
        <template #extra>
          <ElButton type="primary" @click="closeTab">关闭标签页</ElButton>
        </template>
      </ElResult>
      <ElResult
        v-else-if="stage === 'ended'"
        icon="info"
        title="代查看已结束"
        :sub-title="endedReason === 'exit' ? '您已结束代查看，本标签页的只读身份已失效。' : '只读会话已到期、被客户撤销授权或已被结束。如需继续，请重新申请。'"
      >
        <template #extra>
          <ElButton type="primary" @click="closeTab">关闭标签页</ElButton>
        </template>
      </ElResult>
      <ElResult v-else icon="warning" title="链接不完整" sub-title="请从平台后台「代查看」点「进入」打开。" />
    </div>
  </div>
</template>

<style scoped>
.sv-enter {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 100vh;
  background: linear-gradient(135deg, #fef2f2 0%, #f8fafc 60%);
}
.sv-enter__card {
  width: 520px;
  max-width: calc(100vw - 32px);
  padding: 32px 24px;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 12px 32px rgb(15 23 42 / 8%);
}
.sv-enter__working {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 24px 0;
  text-align: center;
}
.sv-enter__spinner {
  width: 40px;
  height: 40px;
  border: 3px solid #fecaca;
  border-top-color: #dc2626;
  border-radius: 50%;
  animation: sv-spin 0.9s linear infinite;
}
@keyframes sv-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>

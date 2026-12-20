<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElButton, ElResult } from 'element-plus';
import { isDelegateMode, ownLoginToken } from '@/components/delegation/delegate-session';
import { DELEGATE_ERROR_KEY, DELEGATE_PENDING_KEY } from '@/components/delegation/delegate-boot';

/**
 * 委托进入页（一级单页、blank 布局、隐藏，契约 §8 delegate-enter）。
 *
 * 由「委托工作台 → 进入」在新标签页打开：/delegate-enter?code=<一次性进入码>。
 * 1. 先把 code 从地址栏抹掉（不留在历史记录里；它 60 秒有效、只能用一次、绑定本人，抹掉是多一层保险）；
 * 2. W4：把进入码（连同 d / t / via 这几个「刷新后怎么重新进入」的非密钥参数）交给下一次页面加载，整页跳首页；
 * 3. main.ts 启动前 delegate-boot.ts 取走并删掉这条交接，用伙伴本人的登录态换委托 token —— token 只放内存，不落任何存储。
 * 伙伴本人的 localStorage 登录态全程不被改动，其他标签页不受影响。
 *
 * ?ended=expired|exit|failed：委托会话已结束（token 到期 / 被收回 / 主动退出 / 换取或刷新恢复失败）时落在这里，只显示说明。
 */
defineOptions({ name: 'DelegateEnter' });

const route = useRoute();

type Stage = 'working' | 'need-login' | 'error' | 'ended' | 'no-code';
const stage = ref<Stage>('working');
const errorText = ref('');

const endedReason = computed(() => String(route.query.ended ?? ''));

const base = (() => {
  const b = (import.meta.env.VITE_BASE_URL as string | undefined) || '/';
  return b.endsWith('/') ? b : `${b}/`;
})();

function stripCodeFromUrl() {
  try {
    window.history.replaceState(window.history.state, '', `${base}delegate-enter`);
  } catch {
    // 不影响换取
  }
}

function q(name: string): string {
  const v = route.query[name];
  return typeof v === 'string' ? v.trim() : '';
}

function run() {
  if (endedReason.value === 'failed') {
    let msg = '';
    try {
      msg = window.sessionStorage.getItem(DELEGATE_ERROR_KEY) || '';
      window.sessionStorage.removeItem(DELEGATE_ERROR_KEY);
    } catch {
      // 读不到就用默认说明
    }
    errorText.value = msg || '进入码无效或已过期（60 秒有效、只能用一次），请回到委托工作台重新点「进入」';
    stage.value = 'error';
    return;
  }
  if (endedReason.value) {
    stage.value = 'ended';
    return;
  }
  const code = typeof route.query.code === 'string' ? route.query.code.trim() : '';
  if (isDelegateMode()) {
    // 本标签页已经在委托中（比如刷新了这个地址）：直接回首页
    window.location.replace(base);
    return;
  }
  if (!code) {
    stage.value = 'no-code';
    return;
  }
  stripCodeFromUrl();
  if (!ownLoginToken((import.meta.env.VITE_STORAGE_PREFIX as string | undefined) || '')) {
    stage.value = 'need-login';
    return;
  }
  const id = Number(q('d'));
  const target = q('t') === 'production' ? 'production' : 'sandbox';
  const via = q('via') === 'preview' ? 'preview' : 'workbench';
  try {
    window.sessionStorage.setItem(
      DELEGATE_PENDING_KEY,
      JSON.stringify({ code, reentry: id > 0 ? { via, delegation_id: id, target } : null }),
    );
  } catch {
    errorText.value = '浏览器禁用了会话存储，无法进入委托模式';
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

function goWorkbench() {
  window.location.replace(`${base}partner-center/delegations`);
}

onMounted(run);
</script>

<template>
  <div class="dlg-enter">
    <div class="dlg-enter__card">
      <div v-if="stage === 'working'" class="dlg-enter__working">
        <div class="dlg-enter__spinner" />
        <div class="mt-16px text-16px font-medium">正在进入委托…</div>
        <div class="mt-6px text-13px text-#909399">将在本标签页以委托身份打开客户企业，不影响您其他标签页的登录</div>
      </div>
      <ElResult v-else-if="stage === 'need-login'" icon="warning" title="请先登录您自己的账号" sub-title="委托进入需要您本人已在本浏览器登录。登录后回到委托工作台重新点「进入」。">
        <template #extra>
          <ElButton type="primary" @click="goLogin">去登录</ElButton>
        </template>
      </ElResult>
      <ElResult v-else-if="stage === 'error'" icon="error" title="无法进入委托" :sub-title="errorText">
        <template #extra>
          <ElButton type="primary" @click="goWorkbench">回到委托工作台</ElButton>
          <ElButton @click="closeTab">关闭标签页</ElButton>
        </template>
      </ElResult>
      <ElResult
        v-else-if="stage === 'ended'"
        icon="info"
        title="委托会话已结束"
        :sub-title="endedReason === 'exit' ? '您已退出委托，本标签页的委托身份已失效。' : '委托身份已到期或已被收回（委托暂停、终止、成员调整都会立即收回）。如需继续，请回到委托工作台重新进入。'"
      >
        <template #extra>
          <ElButton type="primary" @click="closeTab">关闭标签页</ElButton>
          <ElButton @click="goWorkbench">回到委托工作台</ElButton>
        </template>
      </ElResult>
      <ElResult v-else icon="warning" title="链接不完整" sub-title="请从「合作伙伴中心 · 委托工作台」点「进入」打开。">
        <template #extra>
          <ElButton type="primary" @click="goWorkbench">去委托工作台</ElButton>
        </template>
      </ElResult>
    </div>
  </div>
</template>

<style scoped>
.dlg-enter {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 100vh;
  background: linear-gradient(135deg, #fff7ed 0%, #f8fafc 60%);
}
.dlg-enter__card {
  width: 520px;
  max-width: calc(100vw - 32px);
  padding: 32px 24px;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 12px 32px rgb(15 23 42 / 8%);
}
.dlg-enter__working {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 24px 0;
  text-align: center;
}
.dlg-enter__spinner {
  width: 40px;
  height: 40px;
  border: 3px solid #fed7aa;
  border-top-color: #ea580c;
  border-radius: 50%;
  animation: dlg-spin 0.9s linear infinite;
}
@keyframes dlg-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>

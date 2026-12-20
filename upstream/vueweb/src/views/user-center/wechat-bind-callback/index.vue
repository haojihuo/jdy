<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import {
  postWechatOpenOAuthMessage,
  validateWechatOpenOAuthState,
} from '@/utils/wechat-open-platform';

defineOptions({ name: 'UserCenterWechatBindCallback' });

const route = useRoute();
const status = ref<'loading' | 'success' | 'error'>('loading');
const message = ref('正在处理微信授权…');

onMounted(() => {
  const code = String(route.query.code ?? '').trim();
  const state = String(route.query.state ?? '').trim();

  if (!code || !state) {
    status.value = 'error';
    message.value = '缺少授权参数，请关闭后重新扫码';
    return;
  }

  if (!validateWechatOpenOAuthState('bind', state)) {
    status.value = 'error';
    message.value = '授权校验失败，请返回个人中心重新发起绑定';
    return;
  }

  const payload = { code, state };
  postWechatOpenOAuthMessage('bind', payload);

  if (window.parent && window.parent !== window) {
    status.value = 'success';
    message.value = '扫码成功，正在完成绑定…';
    return;
  }

  if (window.opener) {
    status.value = 'success';
    message.value = '扫码成功，正在完成绑定…';
    return;
  }

  status.value = 'error';
  message.value = '无法通知主页面，请返回个人中心重试';
});
</script>

<template>
  <div class="wechat-bind-callback">
    <p class="wechat-bind-callback__message" :class="`is-${status}`">
      {{ message }}
    </p>
  </div>
</template>

<style scoped lang="scss">
.wechat-bind-callback {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 100vh;
  padding: 24px;
  background: #fff;
}

.wechat-bind-callback__message {
  margin: 0;
  font-size: 15px;
  line-height: 1.6;
  color: var(--el-text-color-primary);
  text-align: center;
}

.wechat-bind-callback__message.is-error {
  color: var(--el-color-danger);
}

.wechat-bind-callback__message.is-success {
  color: var(--el-color-success);
}
</style>

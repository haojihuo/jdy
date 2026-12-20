<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { confirmWeixinMemberBind, extractWeixinErrorMessage } from '@/service/api/weixin';

defineOptions({ name: 'UserCenterWeixinOaBindCallback' });

/** Unicode escapes keep Windows Write encoding stable */
const t = {
  loading: '\u6B63\u5728\u5B8C\u6210\u4F01\u4E1A\u670D\u52A1\u53F7\u7ED1\u5B9A\u2026',
  missingParams:
    '\u7F3A\u5C11\u6388\u6743\u53C2\u6570\uFF0C\u8BF7\u91CD\u65B0\u626B\u7801\u7ED1\u5B9A',
  success:
    '\u4F01\u4E1A\u670D\u52A1\u53F7\u7ED1\u5B9A\u6210\u529F\uFF0C\u53EF\u5173\u95ED\u6B64\u9875',
  failed: '\u4F01\u4E1A\u670D\u52A1\u53F7\u7ED1\u5B9A\u5931\u8D25',
};

const route = useRoute();
const status = ref<'loading' | 'success' | 'error'>('loading');
const message = ref(t.loading);

onMounted(async () => {
  const code = String(route.query.code ?? '').trim();
  const state = String(route.query.state ?? '').trim();

  if (!code || !state) {
    status.value = 'error';
    message.value = t.missingParams;
    return;
  }

  try {
    await confirmWeixinMemberBind(code, state);
    status.value = 'success';
    message.value = t.success;
  } catch (error) {
    status.value = 'error';
    message.value = extractWeixinErrorMessage(error, t.failed);
  }
});
</script>

<template>
  <div class="weixin-oa-bind-callback">
    <p class="weixin-oa-bind-callback__message" :class="`is-${status}`">
      {{ message }}
    </p>
  </div>
</template>

<style scoped lang="scss">
.weixin-oa-bind-callback {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 100vh;
  padding: 24px;
  background: #fff;
}

.weixin-oa-bind-callback__message {
  margin: 0;
  color: var(--el-text-color-primary);
  font-size: 15px;
  line-height: 1.6;
  text-align: center;
}

.weixin-oa-bind-callback__message.is-error {
  color: var(--el-color-danger);
}

.weixin-oa-bind-callback__message.is-success {
  color: var(--el-color-success);
}
</style>

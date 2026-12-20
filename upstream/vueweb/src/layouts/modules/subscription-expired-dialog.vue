<script setup lang="ts">
import { computed } from 'vue';
import { useSubscriptionStore } from '@/store/modules/subscription';

defineOptions({ name: 'SubscriptionExpiredDialog' });

const UI = {
  titleExpired: '\u5957\u9910\u5DF2\u5230\u671F',
  titleFrozen: '\u5957\u9910\u5DF2\u51BB\u7ED3',
  titleGrace: '\u5957\u9910\u5BBD\u9650\u671F\u63D0\u9192',
  bodyExpired:
    '\u5F53\u524D\u4F01\u4E1A\u5957\u9910\u5DF2\u5230\u671F\uFF0C\u60A8\u4ECD\u53EF\u4EE5\u67E5\u770B\u9875\u9762\uFF0C\u4F46\u65E0\u6CD5\u8FDB\u884C\u65B0\u589E\u3001\u4FEE\u6539\u3001\u5220\u9664\u7B49\u64CD\u4F5C\u3002\u8BF7\u8054\u7CFB\u5E73\u53F0\u7BA1\u7406\u5458\u7EED\u8D39\u3002',
  bodyFrozen:
    '\u5F53\u524D\u4F01\u4E1A\u5957\u9910\u5DF2\u88AB\u51BB\u7ED3\uFF0C\u60A8\u4ECD\u53EF\u4EE5\u67E5\u770B\u9875\u9762\uFF0C\u4F46\u65E0\u6CD5\u8FDB\u884C\u5199\u64CD\u4F5C\u3002\u8BF7\u8054\u7CFB\u5E73\u53F0\u7BA1\u7406\u5458\u3002',
  bodyGrace:
    '\u5F53\u524D\u4F01\u4E1A\u5957\u9910\u5DF2\u8FDB\u5165\u5BBD\u9650\u671F\uFF0C\u60A8\u4ECD\u53EF\u6B63\u5E38\u4F7F\u7528\u7CFB\u7EDF\u3002\u8BF7\u5C3D\u5FEB\u8054\u7CFB\u5E73\u53F0\u7BA1\u7406\u5458\u7EED\u8D39\uFF1B\u5BBD\u9650\u671F\u7ED3\u675F\u540E\u5C06\u4EC5\u53EF\u67E5\u770B\u3001\u4E0D\u53EF\u64CD\u4F5C\u3002',
  plan: '\u5F53\u524D\u5957\u9910',
  expires: '\u5230\u671F\u65E5\u671F',
  graceEnds: '\u5BBD\u9650\u622A\u6B62\u65E5',
  confirm: '\u6211\u77E5\u9053\u4E86',
} as const;

const subscriptionStore = useSubscriptionStore();

const title = computed(() => {
  if (subscriptionStore.status === 'frozen') return UI.titleFrozen;
  if (subscriptionStore.status === 'grace') return UI.titleGrace;
  return UI.titleExpired;
});

const body = computed(() => {
  if (subscriptionStore.status === 'frozen') return UI.bodyFrozen;
  if (subscriptionStore.status === 'grace') return UI.bodyGrace;
  return UI.bodyExpired;
});

function formatDate(value: string | null) {
  if (!value) return '-';
  return value.slice(0, 10);
}
</script>

<template>
  <ElDialog
    v-model="subscriptionStore.dialogVisible"
    :title="title"
    width="440px"
    align-center
    :close-on-click-modal="false"
    @close="subscriptionStore.closeNoticeDialog"
  >
    <p class="sub-notice-dialog__body">{{ body }}</p>
    <ul class="sub-notice-dialog__meta">
      <li>
        <span>{{ UI.plan }}</span>
        <strong>{{ subscriptionStore.planName || '-' }}</strong>
      </li>
      <li>
        <span>{{ UI.expires }}</span>
        <strong>{{ formatDate(subscriptionStore.expiresAt) }}</strong>
      </li>
      <li v-if="subscriptionStore.graceEndsAt">
        <span>{{ UI.graceEnds }}</span>
        <strong>{{ formatDate(subscriptionStore.graceEndsAt) }}</strong>
      </li>
    </ul>
    <template #footer>
      <ElButton type="primary" @click="subscriptionStore.closeNoticeDialog">
        {{ UI.confirm }}
      </ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.sub-notice-dialog__body {
  margin: 0 0 16px;
  color: var(--el-text-color-regular);
  line-height: 1.6;
  font-size: 14px;
}

.sub-notice-dialog__meta {
  margin: 0;
  padding: 12px 14px;
  list-style: none;
  border-radius: 8px;
  background: var(--el-fill-color-light);
}

.sub-notice-dialog__meta li {
  display: flex;
  justify-content: space-between;
  gap: 12px;
  font-size: 13px;
  line-height: 1.8;
}

.sub-notice-dialog__meta span {
  color: var(--el-text-color-secondary);
}

.sub-notice-dialog__meta strong {
  color: var(--el-text-color-primary);
  font-weight: 600;
}
</style>

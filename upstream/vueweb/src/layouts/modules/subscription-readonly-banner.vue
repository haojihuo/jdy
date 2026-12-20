<script setup lang="ts">
import { computed } from 'vue';
import { useSubscriptionStore } from '@/store/modules/subscription';

defineOptions({ name: 'SubscriptionReadonlyBanner' });

const UI = {
  expired:
    '\u4F01\u4E1A\u5957\u9910\u5DF2\u5230\u671F\uFF0C\u5F53\u524D\u4E3A\u53EA\u8BFB\u6A21\u5F0F\uFF0C\u53EF\u67E5\u770B\u4E0D\u53EF\u64CD\u4F5C',
  frozen:
    '\u4F01\u4E1A\u5957\u9910\u5DF2\u51BB\u7ED3\uFF0C\u5F53\u524D\u4E3A\u53EA\u8BFB\u6A21\u5F0F\uFF0C\u53EF\u67E5\u770B\u4E0D\u53EF\u64CD\u4F5C',
  grace:
    '\u4F01\u4E1A\u5957\u9910\u5DF2\u8FDB\u5165\u5BBD\u9650\u671F\uFF0C\u8BF7\u5C3D\u5FEB\u8054\u7CFB\u5E73\u53F0\u7EED\u8D39\uFF1B\u5BBD\u9650\u671F\u7ED3\u675F\u540E\u5C06\u65E0\u6CD5\u64CD\u4F5C',
  detail: '\u67E5\u770B\u8BE6\u60C5',
} as const;

const subscriptionStore = useSubscriptionStore();

const visible = computed(() => subscriptionStore.needsNotice);

const text = computed(() => {
  if (subscriptionStore.status === 'frozen') return UI.frozen;
  if (subscriptionStore.status === 'grace') return UI.grace;
  return UI.expired;
});

const toneClass = computed(() =>
  subscriptionStore.isGrace ? 'sub-notice-banner--grace' : 'sub-notice-banner--readonly',
);
</script>

<template>
  <div v-if="visible" class="sub-notice-banner" :class="toneClass">
    <span class="sub-notice-banner__text">{{ text }}</span>
    <button
      class="sub-notice-banner__link"
      type="button"
      @click="subscriptionStore.openNoticeDialog"
    >
      {{ UI.detail }}
    </button>
  </div>
</template>

<style scoped>
.sub-notice-banner {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 12px;
  flex-shrink: 0;
  width: 100%;
  box-sizing: border-box;
  min-height: 36px;
  padding: 6px 16px;
  border-bottom: 1px solid;
  font-size: 13px;
  z-index: 1;
}

.sub-notice-banner--readonly {
  background: #fff7e6;
  border-bottom-color: #ffd591;
  color: #ad6800;
}

.sub-notice-banner--grace {
  background: #e6f4ff;
  border-bottom-color: #91caff;
  color: #0958d9;
}

.sub-notice-banner__text {
  line-height: 1.4;
}

.sub-notice-banner__link {
  border: 0;
  background: transparent;
  color: var(--el-color-primary);
  cursor: pointer;
  padding: 0;
  font-size: 13px;
  white-space: nowrap;
}

.sub-notice-banner__link:hover {
  text-decoration: underline;
}
</style>

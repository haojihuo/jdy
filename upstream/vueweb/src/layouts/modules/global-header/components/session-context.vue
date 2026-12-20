<script setup lang="ts">
import { computed } from 'vue';
import { useAuthStore } from '@/store/modules/auth';

defineOptions({ name: 'SessionContext' });

const authStore = useAuthStore();

const companyName = computed(() => authStore.userInfo.companyName?.trim() || '');
const identity = computed(() => authStore.userInfo.identity?.trim() || '');

const sessionLabel = computed(() => {
  return [companyName.value, identity.value].filter(Boolean).join(' · ');
});

const visible = computed(() => authStore.isLogin && Boolean(companyName.value || identity.value));
</script>

<template>
  <div v-if="visible" class="session-context" :title="sessionLabel">
    <span v-if="companyName" class="session-context__company">{{ companyName }}</span>
    <span v-if="companyName && identity" class="session-context__sep">·</span>
    <span v-if="identity" class="session-context__identity">{{ identity }}</span>
  </div>
</template>

<style scoped>
.session-context {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  max-width: 360px;
  margin-right: 8px;
  padding: 6px 12px;
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
  background: var(--el-fill-color-blank);
}

.session-context__company,
.session-context__identity {
  overflow: hidden;
  color: var(--el-text-color-primary);
  font-size: 14px;
  line-height: 20px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.session-context__company {
  flex-shrink: 1;
  min-width: 0;
}

.session-context__identity {
  flex-shrink: 0;
}

.session-context__sep {
  flex-shrink: 0;
  color: var(--el-text-color-placeholder);
  font-size: 14px;
  line-height: 20px;
}
</style>

<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton } from 'element-plus';
import { useReleaseStore } from '@/store/modules/data-release';
import DelegationBanner from '@/components/delegation/delegation-banner.vue';
import { isDelegateMode } from '@/components/delegation/delegate-session';
import SupportViewBanner from '@/components/support-view/support-banner.vue';
import { isSupportMode } from '@/components/support-view/support-session';
import UserAvatar from '@/layouts/modules/global-header/components/user-avatar.vue';
import { freezeView } from './release-model';
import ReleaseExportEntry from './release-export-entry.vue';
import ReleaseStayFree from './release-stay-free.vue';

/** 冻结整页（66 附图 4）：盖住整个后台，只留说明、续费、改用免费版和右上角头像（退出登录、改密码） */
defineOptions({ name: 'ReleaseFreezePage' });

const store = useReleaseStore();
const router = useRouter();
const view = computed(() => (store.me ? freezeView(store.me) : null));
const guest = isDelegateMode() || isSupportMode();
const checking = ref(false);

function renew() {
  router.push({ path: '/plan-center', query: { tab: 'plans' } }).catch(() => undefined);
}
async function recheck() {
  if (checking.value) return;
  checking.value = true;
  await store.refresh();
  checking.value = false;
}
</script>

<template>
  <div class="release-freeze">
    <DelegationBanner />
    <SupportViewBanner />
    <header class="release-freeze__top"><UserAvatar /></header>
    <main v-if="view" class="release-freeze__main">
      <h1>{{ view.title }}</h1>
      <p v-if="view.big" class="release-freeze__big">{{ view.big }}</p>
      <p v-for="t in view.lines" :key="t" class="release-freeze__line">{{ t }}</p>
      <div class="release-freeze__acts">
        <template v-if="!guest">
          <ElButton v-if="view.renew" type="primary" size="large" @click="renew">续费，立即恢复</ElButton>
          <ElButton v-if="view.stayFree" size="large" @click="store.stayFreeOpen = true">改用免费版</ElButton>
          <ReleaseExportEntry v-if="store.exp" size="large" />
        </template>
        <ElButton size="large" :loading="checking" @click="recheck">重新检查</ElButton>
      </div>
      <ReleaseStayFree v-if="view.stayFree" />
    </main>
  </div>
</template>

<style scoped>
.release-freeze {
  display: flex;
  flex-direction: column;
  min-height: 100vh;
  background: var(--el-bg-color-page);
  color: var(--el-text-color-primary);
}

.release-freeze__top {
  display: flex;
  justify-content: flex-end;
  padding: 14px 8px;
}

.release-freeze__main {
  margin: auto;
  max-width: 640px;
  padding: 24px 20px 96px;
  text-align: center;
}

.release-freeze__main h1 {
  margin: 0 0 16px;
  font-size: 26px;
  font-weight: 700;
}

.release-freeze__big {
  margin: 0 0 16px;
  color: var(--el-color-danger);
  font-size: 20px;
  font-weight: 600;
  line-height: 1.5;
}

.release-freeze__line {
  margin: 0 0 6px;
  color: var(--el-text-color-regular);
  line-height: 1.7;
}

.release-freeze__acts {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 12px;
  margin-top: 24px;
}

.release-freeze__acts :deep(.el-button + .el-button) {
  margin-left: 0;
}
</style>

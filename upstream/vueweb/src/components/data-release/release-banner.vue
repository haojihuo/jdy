<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElButton } from 'element-plus';
import { useAuthStore } from '@/store/modules/auth';
import { useReleaseStore } from '@/store/modules/data-release';
import { isDelegateMode } from '@/components/delegation/delegate-session';
import { isSupportMode } from '@/components/support-view/support-session';
import ReleaseExportEntry from './release-export-entry.vue';
import ReleaseStayFree from './release-stay-free.vue';

/** 到期横幅（66 附图 3）。黄、橙可以关，关掉后当天不再出现（天数变了会再出来）；红色不能关 */
defineOptions({ name: 'ReleaseBanner' });

const store = useReleaseStore();
const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const view = computed(() => store.banner);
/** 伙伴代管、平台代查看：只看提示，不替客户付款 */
const guest = isDelegateMode() || isSupportMode();

const KEY = 'jdy2-release-banner-closed';
const mark = computed(() => `${auth.userInfo.companyId}|${store.me?.stage}|${store.me?.days_left}`);
function readClosed(): string {
  try {
    return sessionStorage.getItem(KEY) ?? '';
  } catch {
    return '';
  }
}
const closed = ref(readClosed());
const visible = computed(() => view.value !== null && !(view.value.closable && closed.value === mark.value));

function close() {
  closed.value = mark.value;
  try {
    sessionStorage.setItem(KEY, mark.value);
  } catch {
    // 存不了就只在这一页关掉
  }
}
function renew() {
  router.push({ path: '/plan-center', query: { tab: 'plans' } }).catch(() => undefined);
}
</script>

<template>
  <div v-if="visible && view" class="release-banner" :class="`is-${view.tone}`" role="status">
    <span class="release-banner__text">{{ view.text }}</span>
    <span v-if="!guest" class="release-banner__acts">
      <ElButton v-if="view.renew && !(route.name === 'plan-center' && route.query.tab === 'plans')" size="small" type="primary" @click="renew">去续费</ElButton>
      <ElButton v-if="view.stayFree" size="small" @click="store.stayFreeOpen = true">改用免费版</ElButton>
      <ReleaseExportEntry v-if="store.exp && route.name !== 'plan-center'" size="small" />
    </span>
    <button v-if="view.closable" class="release-banner__close" type="button" aria-label="关闭提示" @click="close">×</button>
    <ReleaseStayFree v-if="view.stayFree" />
  </div>
</template>

<style scoped>
.release-banner {
  display: flex;
  flex-shrink: 0;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 6px 12px;
  box-sizing: border-box;
  width: 100%;
  min-height: 36px;
  padding: 6px 40px 6px 16px;
  border-bottom: 1px solid;
  position: relative;
  font-size: 13px;
  z-index: 1;
}

.release-banner.is-yellow {
  background: #fffbe6;
  border-color: #ffe58f;
  color: #7c5800;
}

.release-banner.is-orange {
  background: #fff2e8;
  border-color: #ffbb96;
  color: #ad2102;
}

.release-banner.is-red {
  background: #cf1322;
  border-color: #a8071a;
  color: #fff;
}

.release-banner__text {
  line-height: 1.5;
  overflow-wrap: anywhere;
}

.release-banner__acts {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 8px;
}

.release-banner__acts :deep(.el-button + .el-button) {
  margin-left: 0;
}

.release-banner__close {
  position: absolute;
  top: 6px;
  right: 12px;
  border: 0;
  background: transparent;
  color: inherit;
  cursor: pointer;
  font-size: 18px;
  line-height: 24px;
}
</style>

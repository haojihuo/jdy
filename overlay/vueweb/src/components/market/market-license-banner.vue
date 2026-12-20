<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElButton, ElIcon } from 'element-plus';
import { Close, WarningFilled } from '@element-plus/icons-vue';
import { useAuthStore } from '@/store/modules/auth';
import { fetchSystemLicenseStates } from '@/service/api/market';
import { LIMITED_STATES, licenseStateMeta } from './market-dict';
import { remainingDays } from './market-utils';
import { installMarketAxiosGuard } from './use-market-error';

/**
 * 运行时授权横幅（契约 §8：基础布局 MarketLicenseBanner，插槽同 SubscriptionReadonlyBanner；M1 §4.2「宽限期全员横幅」）。
 *
 * 数据源：网关 MarketSystemAppsDecorator 给 GET /system-apps/accessible 加的 license_state 等字段（MG.md §1）。
 *   - 当前在某个系统里（?systemId=）且它受限 → 只说这个系统；
 *   - 否则汇总本企业受限的市场应用（宽限 / 只读 / 停用 / 试用冻结）。
 * 「去续费」跳 我的应用?license=<id>（与网关闸门 renew_url 同一个地址）；续费需要财务权限，没有的人在我的应用里看到「请联系管理员」。
 * 60 秒内不重复拉；网关闸门拦截（market:license-blocked 事件）时立即刷新。宽限期横幅本次会话可关闭，只读 / 停用不能关。
 *
 * 顺带：挂载时装一次 installMarketAxiosGuard，让表单、审批、AI 工具等非市场页面上的闸门错误码也弹统一对话框。
 * 市场关闭 / 网关没有装饰字段时，列表里没有 license_state，横幅不出现。
 */
defineOptions({ name: 'MarketLicenseBanner' });

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();

const systems = ref<Api.Market.SystemLicenseInfo[]>([]);
const dismissed = ref(sessionStorage.getItem('jdy2-market-banner-dismissed') === '1');
let loadedAt = 0;
let loading = false;

async function load(force = false) {
  if (!authStore.isLogin || loading) return;
  if (!force && Date.now() - loadedAt < 60_000) return;
  loading = true;
  try {
    systems.value = (await fetchSystemLicenseStates()).filter((s) => s.license_state && LIMITED_STATES.includes(s.license_state));
  } catch {
    // 拉不到就不显示（横幅只是提醒，闸门本身在网关）
  } finally {
    loadedAt = Date.now();
    loading = false;
  }
}

const currentSystemId = computed(() => Number(route.query.systemId ?? 0) || null);

const focus = computed(() => {
  if (!systems.value.length) return [];
  const cur = currentSystemId.value ? systems.value.filter((s) => s.id === currentSystemId.value) : [];
  return cur.length ? cur : systems.value;
});

const severe = computed(() => focus.value.some((s) => s.license_state !== 'GRACE'));

const text = computed(() => {
  const list = focus.value;
  if (!list.length) return '';
  if (list.length === 1) {
    const s = list[0];
    const meta = licenseStateMeta(s.license_state);
    const left = s.license_state === 'GRACE' ? remainingDays(s.license_expires_at) : null;
    const tail = s.license_state === 'GRACE' ? `宽限期内可正常使用${left !== null && left > 0 ? `，还剩约 ${left} 天` : ''}` : (meta.desc ?? '');
    return `「${s.name}」的应用授权${s.license_state === 'GRACE' ? '已到期' : `处于「${meta.label}」`}：${tail}。`;
  }
  const names = list.slice(0, 3).map((s) => `「${s.name}」`).join('、');
  return `${names}${list.length > 3 ? ` 等 ${list.length} 个` : ''}市场应用的授权已到期${severe.value ? '，部分已只读或停用' : '，处于宽限期'}，续费后立即恢复。`;
});

const visible = computed(() => Boolean(text.value) && (severe.value || !dismissed.value));

function renew() {
  const s = focus.value[0];
  router.push({ name: 'app-market_my-apps' as never, query: s?.market_license_id ? { license: String(s.market_license_id) } : {} }).catch(() => undefined);
}

function close() {
  dismissed.value = true;
  sessionStorage.setItem('jdy2-market-banner-dismissed', '1');
}

function onBlocked() {
  load(true);
}

watch(
  () => route.fullPath,
  () => load(),
);

watch(
  () => authStore.userInfo.companyId,
  () => {
    systems.value = [];
    load(true);
  },
);

onMounted(() => {
  installMarketAxiosGuard();
  load(true);
  window.addEventListener('market:license-blocked', onBlocked);
  window.addEventListener('market:license-changed', onBlocked);
});

onBeforeUnmount(() => {
  window.removeEventListener('market:license-blocked', onBlocked);
  window.removeEventListener('market:license-changed', onBlocked);
});
</script>

<template>
  <div v-if="visible" class="mlb" :class="severe ? 'is-severe' : 'is-grace'" role="alert">
    <ElIcon class="mlb__icon"><WarningFilled /></ElIcon>
    <span class="mlb__text">{{ text }}</span>
    <ElButton size="small" :type="severe ? 'danger' : 'warning'" @click="renew">去续费</ElButton>
    <button v-if="!severe" type="button" class="mlb__close" aria-label="关闭" @click="close">
      <ElIcon><Close /></ElIcon>
    </button>
  </div>
</template>

<style scoped lang="scss">
.mlb {
  display: flex;
  align-items: center;
  gap: 10px;
  margin: 0 0 12px;
  padding: 8px 14px;
  border-radius: 8px;
  font-size: 13px;

  &.is-grace {
    color: var(--el-color-warning-dark-2);
    background: var(--el-color-warning-light-9);
    border: 1px solid var(--el-color-warning-light-7);
  }

  &.is-severe {
    color: var(--el-color-danger-dark-2);
    background: var(--el-color-danger-light-9);
    border: 1px solid var(--el-color-danger-light-7);
  }

  &__icon {
    flex: none;
    font-size: 16px;
  }

  &__text {
    flex: 1;
    line-height: 1.6;
  }

  &__close {
    display: grid;
    place-items: center;
    padding: 2px;
    border: none;
    background: transparent;
    color: inherit;
    cursor: pointer;
  }
}
</style>

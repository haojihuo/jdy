<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue';
import {
  type CompanySubscriptionMeDto,
  fetchMyCompanySubscription,
} from '@/service/api/company-subscription';
import { getToken } from '@/store/modules/auth/shared';
import { useAuthStore } from '@/store/modules/auth';

defineOptions({ name: 'CompanySubscriptionButton' });

const STATUS_LABELS: Record<string, string> = {
  active: '正常',
  grace: '宽限期',
  expired: '已到期',
  frozen: '已冻结',
};

const authStore = useAuthStore();

const visible = ref(false);
const loading = ref(false);
const errorMessage = ref('');
/** 只保留本次请求成功且仍属于当前登录企业的结果。 */
const detail = ref<CompanySubscriptionMeDto | null>(null);
let requestSeq = 0;

const companyName = computed(() => authStore.userInfo.companyName?.trim() || '—');

const isPlatform = computed(() => detail.value?.is_platform === true);

const hasPackage = computed(() => {
  const data = detail.value;
  if (!data || data.is_platform) return false;
  return (
    typeof data.plan_id === 'number' || Boolean(data.plan_name?.trim()) || Boolean(data.status)
  );
});

const statusLabel = computed(() => {
  const status = detail.value?.status;
  if (!status) return '—';
  return STATUS_LABELS[status] ?? '—';
});

const graceEndsAt = computed(() => {
  const value = detail.value?.grace_ends_at?.trim() ?? '';
  return value ? formatDate(value) : '';
});

function formatDate(value: string | null | undefined): string {
  const text = value?.trim() ?? '';
  if (!text) return '—';
  const matched = text.match(/^(\d{4}-\d{2}-\d{2})/);
  return matched?.[1] ?? text;
}

/** 复用接口剩余天数，负数仅在展示时归零。 */
function formatRemainingDays(value: number | null | undefined): string {
  if (typeof value !== 'number' || !Number.isFinite(value)) return '—';
  return String(Math.max(0, value));
}

function currentCompanyId(): number {
  const id = Number(authStore.userInfo.companyId);
  return Number.isFinite(id) && id > 0 ? id : 0;
}

/** 关闭、卸载、重新请求或切换登录企业后，旧请求不能再写本地结果。 */
function isActiveRequest(seq: number, token: string, companyId: number): boolean {
  if (seq !== requestSeq) return false;
  if (!token || getToken() !== token) return false;
  return currentCompanyId() === companyId && companyId > 0;
}

function invalidateRequest(): void {
  requestSeq += 1;
  loading.value = false;
  detail.value = null;
}

function openDialog() {
  visible.value = true;
  loadSubscription();
}

function closeDialog() {
  visible.value = false;
  invalidateRequest();
}

async function loadSubscription() {
  requestSeq += 1;
  const seq = requestSeq;
  const token = getToken();
  const companyId = currentCompanyId();
  loading.value = true;
  errorMessage.value = '';
  detail.value = null;
  if (!isActiveRequest(seq, token, companyId)) {
    if (seq === requestSeq) {
      loading.value = false;
      errorMessage.value = '套餐信息加载失败，请重试';
    }
    return;
  }
  try {
    const next = await fetchMyCompanySubscription();
    if (!isActiveRequest(seq, token, companyId)) return;
    if (next.company_id !== companyId) {
      errorMessage.value = '套餐信息与当前企业不一致，请重试';
      return;
    }
    detail.value = next;
  } catch {
    if (!isActiveRequest(seq, token, companyId)) return;
    errorMessage.value = '套餐信息加载失败，请重试';
  } finally {
    if (seq === requestSeq) loading.value = false;
  }
}

watch(
  () => [authStore.isLogin, authStore.userInfo.companyId] as const,
  () => {
    invalidateRequest();
    errorMessage.value = '';
    if (!visible.value) return;
    if (!authStore.isLogin) {
      visible.value = false;
      return;
    }
    loadSubscription();
  },
);

onUnmounted(() => {
  requestSeq += 1;
});
</script>

<template>
  <ButtonIcon
    v-if="authStore.isLogin"
    local-icon="menu-package-config"
    tooltip-content="企业套餐"
    @click="openDialog"
  />

  <StandardDialog
    v-model="visible"
    title="企业套餐"
    width="480px"
    align-center
    @close="closeDialog"
  >
    <div v-loading="loading" class="company-subscription">
      <p v-if="errorMessage" class="company-subscription__message">{{ errorMessage }}</p>
      <template v-else-if="detail">
        <div class="company-subscription__row">
          <span>企业名称</span>
          <strong>{{ companyName }}</strong>
        </div>
        <p v-if="isPlatform" class="company-subscription__message">平台企业，无需套餐</p>
        <p v-else-if="!hasPackage" class="company-subscription__message">暂无套餐信息</p>
        <template v-else>
          <div class="company-subscription__row">
            <span>套餐名称</span>
            <strong>{{ detail.plan_name?.trim() || '—' }}</strong>
          </div>
          <div class="company-subscription__row">
            <span>套餐状态</span>
            <strong>{{ statusLabel }}</strong>
          </div>
          <div class="company-subscription__row">
            <span>到期日期</span>
            <strong>{{ formatDate(detail.expires_at) }}</strong>
          </div>
          <div class="company-subscription__row">
            <span>剩余天数</span>
            <strong>{{ formatRemainingDays(detail.remaining_days) }}</strong>
          </div>
          <div v-if="graceEndsAt" class="company-subscription__row">
            <span>宽限期截止日期</span>
            <strong>{{ graceEndsAt }}</strong>
          </div>
        </template>
      </template>
    </div>
    <template #footer>
      <ElButton v-if="errorMessage" @click="loadSubscription">重试</ElButton>
      <ElButton type="primary" @click="closeDialog">关闭</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped>
.company-subscription {
  min-height: 72px;
}

.company-subscription__row {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  font-size: 14px;
  line-height: 1.6;
}

.company-subscription__row + .company-subscription__row {
  margin-top: 10px;
}

.company-subscription__row span {
  flex: none;
  color: var(--el-text-color-secondary);
}

.company-subscription__row strong {
  min-width: 0;
  color: var(--el-text-color-primary);
  font-weight: 600;
  text-align: right;
  overflow-wrap: anywhere;
  word-break: break-word;
}

.company-subscription__message {
  margin: 12px 0 0;
  color: var(--el-text-color-regular);
  font-size: 14px;
  line-height: 1.6;
}
</style>

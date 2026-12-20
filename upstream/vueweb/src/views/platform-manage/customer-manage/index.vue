<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useDebounceFn } from '@vueuse/core';
import { ElMessage } from 'element-plus';
import type {
  PlatformCustomerListItemDto,
  PlatformCustomerSummaryDto,
  PlatformCustomerTabDto,
} from '@/service/api/platform-customers';
import {
  extractPlatformCustomerErrorMessage,
  fetchPlatformCustomerList,
  fetchPlatformCustomerSummary,
} from '@/service/api/platform-customers';
import ExtendPeriodDialog from './extend-period-dialog.vue';
import ChangePlanDialog from './change-plan-dialog.vue';
import ChangeLogDrawer from './change-log-drawer.vue';
import CompanyAccountsDialog from './company-accounts-dialog.vue';
import CompanyInfoDialog from './company-info-dialog.vue';
import CompanyContractsDialog from './company-contracts-dialog.vue';
import CustomerFollowUpDialog from './customer-follow-up-dialog.vue';
// import SuspendDialog from './suspend-dialog.vue';
// import RestoreDialog from './restore-dialog.vue';

defineOptions({ name: 'PlatformManageCustomerManage' });

const router = useRouter();

// const ACCOUNT_STATUS_LABEL: Record<string, string> = {
//   active: '启用',
//   disabled: '停用',
//   frozen: '冻结',
//   suspended: '已关停',
// };

// const COMPANY_STATUS_OPTIONS = [
//   { value: '', label: '全部' },
//   { value: 'active', label: '正常' },
//   { value: 'suspended', label: '已关停' },
// ] as const;

const tabs = ref<PlatformCustomerTabDto[]>([]);
const summary = ref<PlatformCustomerSummaryDto | null>(null);
const activeTabKey = ref('all');
const keyword = ref('');
const statusFilter = ref('');
const page = ref(1);
const pageSize = ref(20);
const total = ref(0);
const loading = ref(false);
const summaryLoading = ref(false);
const items = ref<PlatformCustomerListItemDto[]>([]);

const extendDialogVisible = ref(false);
const changePlanDialogVisible = ref(false);
const changeLogDrawerVisible = ref(false);
const accountsDialogVisible = ref(false);
const infoDialogVisible = ref(false);
const contractsDialogVisible = ref(false);
const followUpDialogVisible = ref(false);
// const suspendDialogVisible = ref(false);
// const restoreDialogVisible = ref(false);
const activeItem = ref<PlatformCustomerListItemDto | null>(null);

const activeTab = computed(() => tabs.value.find((t) => t.key === activeTabKey.value) ?? null);

const activePlanId = computed(() => activeTab.value?.plan_id ?? null);

const activeTabLabel = computed(() => activeTab.value?.label || '全部客户');

const activeTabCount = computed(() => {
  if (activeTab.value) return activeTab.value.count;
  return summary.value?.total_companies ?? total.value;
});

const subscriptionStats = computed(() => {
  const counts = summary.value?.subscription_status_counts;
  return {
    active: counts?.active ?? 0,
    grace: counts?.grace ?? 0,
    expired: counts?.expired ?? 0,
  };
});

const certifiedCount = computed(() => {
  const list = Array.isArray(items.value) ? items.value : [];
  return list.filter((item) => item.certification_status === '已认证').length;
});

const portraitFilledCount = computed(() => {
  if (
    summary.value?.portrait_filled_count !== undefined &&
    summary.value?.portrait_filled_count !== null
  ) {
    return summary.value.portrait_filled_count;
  }
  const list = Array.isArray(items.value) ? items.value : [];
  return list.filter((item) => (item.customer_portrait || '').trim() !== '').length;
});

const portraitFilledHint = computed(() =>
  summary.value?.portrait_filled_count !== undefined &&
  summary.value?.portrait_filled_count !== null
    ? '全部客户'
    : '当前页统计',
);

function formatDate(value: string | null | undefined) {
  if (!value) return '-';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

// function accountStatusLabel(status: string | null | undefined) {
//   if (!status) return '-';
//   return ACCOUNT_STATUS_LABEL[status] || status;
// }

// function accountTagClass(status: string | null | undefined) {
//   if (status === 'active') return 'success';
//   if (status === 'disabled' || status === 'frozen') return 'reject';
//   return 'neutral';
// }

function certTagClass(label: string) {
  if (label === '已认证') return 'success';
  if (label === '已驳回') return 'reject';
  if (label === '待审核' || label === '变更待审核') return 'pending';
  if (label === '未认证') return 'warn';
  return 'neutral';
}

function chargeModeLabel(mode: string | null | undefined) {
  if (mode === 'paid') return '收费';
  if (mode === 'free') return '免费';
  return mode || '-';
}

function chargeModeTagClass(mode: string | null | undefined) {
  if (mode === 'paid') return 'purple';
  if (mode === 'free') return 'success';
  return 'neutral';
}

function contractStatusLabel(status: string | null | undefined) {
  if (!status) return '-';
  if (status === 'active') return '合同生效';
  if (status === 'draft') return '草稿';
  if (status === 'expired') return '已到期';
  return status;
}

function contractTagClass(status: string | null | undefined) {
  if (status === 'active' || status === '合同生效') return 'success';
  if (status === 'expired' || status === '已到期') return 'reject';
  return 'neutral';
}

function paymentStatusLabel(status: string | null | undefined) {
  if (!status) return '-';
  if (status === 'paid') return '已付款';
  if (status === 'partial') return '部分付款';
  if (status === 'unpaid') return '未付款';
  return status;
}

function paymentTagClass(status: string | null | undefined) {
  if (status === 'paid' || status === '已付款') return 'success';
  if (status === 'partial' || status === '部分付款') return 'warn';
  return 'neutral';
}

function remainingDaysMain(days: number | null | undefined) {
  if (days === null || days === undefined) return '-';
  if (days < 0) return `过期 ${Math.abs(days)} 天`;
  if (days === 0) return '今天到期';
  return `${days} 天`;
}

function remainingDaysSub(days: number | null | undefined) {
  if (days === null || days === undefined) return '';
  if (days < 0) return '已过期';
  return '有效期内';
}

function remainingDaysClass(days: number | null | undefined) {
  if (days === null || days === undefined) return '';
  return days < 0 ? 'is-expired' : 'is-valid';
}

/** Align with backend CompanySubscription::deriveLifecycleStatus */
function isInGracePeriod(item: PlatformCustomerListItemDto) {
  if (item.subscription_status === 'grace') return true;
  if (item.subscription_status === 'frozen') return false;

  const expiresAt = item.expires_at ? new Date(item.expires_at) : null;
  if (!expiresAt || Number.isNaN(expiresAt.getTime())) return false;

  const now = Date.now();
  if (now < expiresAt.getTime()) return false;

  const graceEndsAt = item.grace_ends_at ? new Date(item.grace_ends_at) : expiresAt;
  if (Number.isNaN(graceEndsAt.getTime())) return false;

  return now <= graceEndsAt.getTime();
}

function rowClass(item: PlatformCustomerListItemDto) {
  return isInGracePeriod(item) ? 'row-grace' : '';
}

function companySubline(item: PlatformCustomerListItemDto) {
  const name = item.super_admin_name?.trim() || '待设置';
  const admins = item.admin_count ?? 0;
  const employees = item.employee_count ?? 0;
  return `超级管理员：${name} · 管理员 ${admins} · 员工 ${employees}`;
}

function planSubline(item: PlatformCustomerListItemDto) {
  if (item.plan_code) return item.plan_code;
  if (item.plan_id) return `plan_${item.plan_id}`;
  return '-';
}

function stageLabel(item: PlatformCustomerListItemDto) {
  return item.plan_name || item.plan_code || '-';
}

function goContractList() {
  router.push({ name: 'platform-manage_contract-list' });
}

// jdy2-review: go reviewed ops —— 改套餐、延期要双人复核，统一到客户中心「运维」页签发起
function goReviewedOps(item: PlatformCustomerListItemDto) {
  ElMessage.info('该操作需要双人复核，请在「运维」里发起申请');
  void router.push({
    name: 'platform-manage_customer-center',
    query: { cid: String(item.company_id), tab: 'ops' },
  });
}

function openExtendDialog(item: PlatformCustomerListItemDto) {
  goReviewedOps(item); // jdy2-review: extend
}

function openChangePlanDialog(item: PlatformCustomerListItemDto) {
  goReviewedOps(item); // jdy2-review: change plan
}

function openChangeLogDrawer(item: PlatformCustomerListItemDto) {
  activeItem.value = item;
  changeLogDrawerVisible.value = true;
}

function openAccountsDialog(item: PlatformCustomerListItemDto) {
  activeItem.value = item;
  accountsDialogVisible.value = true;
}

function openInfoDialog(item: PlatformCustomerListItemDto) {
  activeItem.value = item;
  infoDialogVisible.value = true;
}

function openContractsDialog(item: PlatformCustomerListItemDto) {
  if (item.charge_mode !== 'paid') {
    ElMessage.warning('仅收费套餐客户可管理合同');
    return;
  }
  activeItem.value = item;
  contractsDialogVisible.value = true;
}

function openFollowUpDialog(item: PlatformCustomerListItemDto) {
  activeItem.value = item;
  followUpDialogVisible.value = true;
}

function onOpsCommand(item: PlatformCustomerListItemDto, command: string | number | object) {
  const key = String(command);
  if (key === 'change-plan') {
    openChangePlanDialog(item);
    return;
  }
  if (key === 'accounts') {
    openAccountsDialog(item);
    return;
  }
  if (key === 'info') {
    openInfoDialog(item);
    return;
  }
  if (key === 'contracts') {
    openContractsDialog(item);
    return;
  }
  if (key === 'follow-up') {
    openFollowUpDialog(item);
    return;
  }
  if (key === 'change-log') {
    openChangeLogDrawer(item);
  }
}

// function openSuspendDialog(item: PlatformCustomerListItemDto) {
//   activeItem.value = item;
//   suspendDialogVisible.value = true;
// }

// function openRestoreDialog(item: PlatformCustomerListItemDto) {
//   activeItem.value = item;
//   restoreDialogVisible.value = true;
// }

// function companyStatusLabel(status: string | undefined) {
//   if (status === 'suspended') return '已关停';
//   return '正常';
// }

// function companyStatusTagClass(status: string | undefined) {
//   if (status === 'suspended') return 'reject';
//   return 'success';
// }

function followersText(item: PlatformCustomerListItemDto) {
  const list = Array.isArray(item.followers) ? item.followers : [];
  if (!list.length) return '-';
  return (
    list
      .map((f) => f.name)
      .filter(Boolean)
      .join('\u3001') || '-'
  );
}

async function handleFollowUpSuccess() {
  await refreshAll();
}

async function handleDialogSuccess() {
  await refreshAll();
}

async function loadSummary() {
  summaryLoading.value = true;
  try {
    const res = await fetchPlatformCustomerSummary();
    summary.value = res;
    tabs.value = Array.isArray(res.tabs) ? res.tabs : [];
    if (!tabs.value.some((t) => t.key === activeTabKey.value)) {
      activeTabKey.value = tabs.value[0]?.key || 'all';
    }
  } catch {
    ElMessage.error('客户统计刷新失败');
  } finally {
    summaryLoading.value = false;
  }
}
let listRequestSeq = 0;

function readCustomerList(res: { items?: unknown; total?: unknown } | null | undefined) {
  if (!res || !Array.isArray(res.items)) return null;
  return {
    items: res.items as PlatformCustomerListItemDto[],
    total: typeof res.total === 'number' ? res.total : 0,
  };
}

async function loadList() {
  listRequestSeq += 1;
  const seq = listRequestSeq;
  loading.value = true;
  try {
    const kw = keyword.value.trim();
    const params = {
      plan_id: activePlanId.value ?? undefined,
      keyword: kw || undefined,
      status: statusFilter.value || undefined,
      page: page.value,
      limit: pageSize.value,
    };
    let res = readCustomerList(await fetchPlatformCustomerList(params));
    if (seq !== listRequestSeq) return;
    if (!res) {
      ElMessage.error('客户列表数据异常');
      return;
    }
    const maxPage = Math.max(1, Math.ceil(res.total / pageSize.value));
    if (res.total > 0 && res.items.length === 0 && page.value > 1) {
      page.value = maxPage;
      if (seq !== listRequestSeq) return;
      res = readCustomerList(await fetchPlatformCustomerList({ ...params, page: maxPage }));
      if (seq !== listRequestSeq) return;
      if (!res) {
        ElMessage.error('客户列表数据异常');
        return;
      }
    }
    items.value = res.items;
    total.value = res.total;
  } catch (error) {
    if (seq !== listRequestSeq) return;
    ElMessage.error(extractPlatformCustomerErrorMessage(error));
  } finally {
    if (seq === listRequestSeq) loading.value = false;
  }
}

async function refreshAll() {
  await loadSummary();
  await loadList();
}

let keywordSearchGeneration = 0;
let lastSearchedKeyword: string | null = null;

function runKeywordSearch(force = false) {
  const kw = keyword.value.trim();
  if (!force && kw === lastSearchedKeyword && page.value === 1) return;
  lastSearchedKeyword = kw;
  if (page.value !== 1) {
    page.value = 1;
    return;
  }
  loadList();
}

const debouncedKeywordSearch = useDebounceFn((generation: number) => {
  if (generation !== keywordSearchGeneration) return;
  runKeywordSearch();
}, 600);

function handleSearch() {
  keywordSearchGeneration += 1;
  runKeywordSearch(true);
}

function handlePageSizeChange() {
  if (page.value !== 1) {
    page.value = 1;
    return;
  }
  loadList();
}

function selectTab(key: string) {
  if (activeTabKey.value === key) return;
  activeTabKey.value = key;
}

watch(page, () => {
  loadList();
});

watch(activeTabKey, () => {
  if (page.value !== 1) {
    page.value = 1;
    return;
  }
  loadList();
});

watch(statusFilter, () => {
  if (page.value !== 1) {
    page.value = 1;
    return;
  }
  loadList();
});

watch(keyword, () => {
  debouncedKeywordSearch(keywordSearchGeneration);
});

onMounted(() => {
  refreshAll();
});
</script>

<template>
  <div v-loading="summaryLoading && !tabs.length" class="customer-page">
    <section class="panel">
      <div class="tabs">
        <button
          v-for="tab in tabs"
          :key="tab.key"
          type="button"
          class="tab"
          :class="{ active: activeTabKey === tab.key }"
          @click="selectTab(tab.key)"
        >
          {{ tab.label }}
          <span class="tab-count">{{ tab.count }}</span>
        </button>
        <div v-if="!tabs.length && !summaryLoading" class="tabs-empty">暂无套餐 Tab</div>
      </div>

      <div class="toolbar">
        <div class="toolbar-left">
          <input
            v-model="keyword"
            class="input"
            maxlength="128"
            placeholder="企业名称"
            @keyup.enter="handleSearch"
          />
          <!--
 <div class="status-filter">
            <button
              v-for="opt in COMPANY_STATUS_OPTIONS"
              :key="opt.value"
              type="button"
              class="status-filter-btn"
              :class="{ active: statusFilter === opt.value }"
              @click="statusFilter = opt.value"
            >
              <span v-if="opt.value === 'active'" class="status-dot status-dot--active" />
              <span v-else-if="opt.value === 'suspended'" class="status-dot status-dot--suspended" />
              {{ opt.label }}
            </button>
          </div> 
-->
        </div>
        <div class="toolbar-actions">
          <button class="btn primary" type="button" @click="goContractList">合同清单</button>
        </div>
      </div>

      <div class="stats">
        <div class="stat-card">
          <div class="stat-label">当前客户类型</div>
          <div class="stat-value stat-value--text">{{ activeTabLabel }}</div>
        </div>
        <div class="stat-card">
          <div class="stat-label">客户数量</div>
          <div class="stat-value">{{ activeTabCount }}</div>
        </div>
        <div class="stat-card">
          <div class="stat-label">正常 / 宽限期 / 已过期</div>
          <div class="stat-value stat-value--ratio">
            <span>{{ subscriptionStats.active }}</span>
            <span class="sep">/</span>
            <span>{{ subscriptionStats.grace }}</span>
            <span class="sep">/</span>
            <span>{{ subscriptionStats.expired }}</span>
          </div>
        </div>
        <div class="stat-card">
          <div class="stat-label">已认证客户</div>
          <div class="stat-value">{{ certifiedCount }}</div>
          <div class="stat-hint">当前页统计</div>
        </div>
        <div class="stat-card">
          <div class="stat-label">已建画像客户</div>
          <div class="stat-value">{{ portraitFilledCount }}</div>
          <div class="stat-hint">{{ portraitFilledHint }}</div>
        </div>
      </div>

      <div v-loading="loading" class="table-wrap">
        <table v-if="items.length">
          <thead>
            <tr>
              <th class="col-company">企业名称</th>
              <th class="col-cert">认证状态</th>
              <th class="col-stage">客户阶段</th>
              <th class="col-plan">当前套餐</th>
              <th class="col-nature">企业性质</th>
              <th class="col-contract">合同状态</th>
              <th class="col-payment">付款状态</th>
              <!-- <th class="col-company-status">运营状态</th> -->
              <th class="col-expire">到期时间</th>
              <th class="col-grace">宽限期到期时间</th>
              <th class="col-remain">剩余天数</th>
              <th class="col-followers">跟进人</th>
              <th class="col-ops">操作</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in items" :key="item.company_id" :class="rowClass(item)">
              <td class="cell-stack col-company">
                <div class="cell-main">{{ item.company_name || '-' }}</div>
                <div class="cell-sub">{{ companySubline(item) }}</div>
              </td>
              <td>
                <span class="tag" :class="certTagClass(item.certification_status)">
                  {{ item.certification_status || '-' }}
                </span>
              </td>
              <td>{{ stageLabel(item) }}</td>
              <td class="cell-stack">
                <div class="cell-main">{{ item.plan_name || item.plan_code || '-' }}</div>
                <div class="cell-sub">{{ planSubline(item) }}</div>
              </td>
              <td>
                <span class="tag" :class="chargeModeTagClass(item.charge_mode)">
                  {{ chargeModeLabel(item.charge_mode) }}
                </span>
              </td>
              <td>
                <span
                  v-if="item.contract_status"
                  class="tag"
                  :class="contractTagClass(item.contract_status)"
                >
                  {{ contractStatusLabel(item.contract_status) }}
                </span>
                <span v-else class="cell-dash">-</span>
              </td>
              <td>
                <span
                  v-if="item.payment_status"
                  class="tag"
                  :class="paymentTagClass(item.payment_status)"
                >
                  {{ paymentStatusLabel(item.payment_status) }}
                </span>
                <span v-else class="cell-dash">-</span>
              </td>
              <!--
 <td>
                <span class="tag" :class="companyStatusTagClass(item.status)">
                  <span class="status-dot-inline" :class="item.status === 'suspended' ? 'status-dot--suspended' : 'status-dot--active'" />
                  {{ companyStatusLabel(item.status) }}
                </span>
              </td> 
-->
              <td>{{ formatDate(item.expires_at) }}</td>
              <td>{{ formatDate(item.grace_ends_at) }}</td>
              <td class="cell-stack">
                <div class="cell-main" :class="remainingDaysClass(item.remaining_days)">
                  {{ remainingDaysMain(item.remaining_days) }}
                </div>
                <div
                  v-if="remainingDaysSub(item.remaining_days)"
                  class="cell-sub"
                  :class="remainingDaysClass(item.remaining_days)"
                >
                  {{ remainingDaysSub(item.remaining_days) }}
                </div>
              </td>
              <td>
                <span class="cell-ellipsis" :title="followersText(item)">
                  {{ followersText(item) }}
                </span>
              </td>
              <td class="col-ops">
                <div class="actions">
                  <button class="btn mini primary" type="button" @click="openExtendDialog(item)">
                    修改使用时间
                  </button>
                  <ElDropdown
                    trigger="click"
                    placement="bottom-end"
                    teleported
                    popper-class="customer-ops-menu"
                    @command="(command) => onOpsCommand(item, command)"
                  >
                    <button class="btn mini" type="button">更多</button>
                    <template #dropdown>
                      <ElDropdownMenu>
                        <ElDropdownItem command="change-plan">更换套餐</ElDropdownItem>
                        <ElDropdownItem command="accounts">企业账号</ElDropdownItem>
                        <ElDropdownItem command="info">企业信息</ElDropdownItem>
                        <ElDropdownItem
                          v-if="item.charge_mode === 'paid'"
                          command="contracts"
                          class="ops-menu-warn"
                        >
                          合同管理
                        </ElDropdownItem>
                        <ElDropdownItem command="follow-up">客户跟进</ElDropdownItem>
                        <ElDropdownItem command="change-log">操作记录</ElDropdownItem>
                      </ElDropdownMenu>
                    </template>
                  </ElDropdown>
                  <!--
 <button
                    v-if="item.status !== 'suspended'"
                    class="btn mini danger"
                    type="button"
                    @click="openSuspendDialog(item)"
                  >
                    关停
                  </button>
                  <button
                    v-else
                    class="btn mini success"
                    type="button"
                    @click="openRestoreDialog(item)"
                  >
                    恢复
                  </button> 
-->
                </div>
              </td>
            </tr>
          </tbody>
        </table>
        <div v-else class="empty">暂无客户数据</div>
      </div>
      <section class="customer-pager list-pager" aria-label="分页">
        <span class="list-pager__total">共 {{ total }} 条</span>
        <ElPagination
          v-model:current-page="page"
          v-model:page-size="pageSize"
          class="list-pager__control"
          :total="total"
          :page-sizes="[10, 20, 50, 100]"
          layout="sizes, prev, pager, next, jumper"
          background
          @size-change="handlePageSizeChange"
        />
      </section>
    </section>

    <ExtendPeriodDialog
      v-model="extendDialogVisible"
      :item="activeItem"
      @success="handleDialogSuccess"
    />
    <ChangePlanDialog
      v-model="changePlanDialogVisible"
      :item="activeItem"
      @success="handleDialogSuccess"
    />
    <ChangeLogDrawer v-model="changeLogDrawerVisible" :item="activeItem" />
    <CompanyAccountsDialog v-model="accountsDialogVisible" :item="activeItem" />
    <CompanyInfoDialog v-model="infoDialogVisible" :item="activeItem" />
    <CompanyContractsDialog v-model="contractsDialogVisible" :item="activeItem" />
    <CustomerFollowUpDialog
      v-model="followUpDialogVisible"
      :item="activeItem"
      @success="handleFollowUpSuccess"
    />
    <!--
 <SuspendDialog
      v-model="suspendDialogVisible"
      :item="activeItem"
      @success="handleDialogSuccess"
    />
    <RestoreDialog
      v-model="restoreDialogVisible"
      :item="activeItem"
      @success="handleDialogSuccess"
    /> 
-->
  </div>
</template>

<style scoped>
.customer-page {
  --line: #e8edf5;
  --line-strong: #dfe5ef;
  --text: #2f3542;
  --muted: #8a92a4;
  --primary: rgb(var(--primary-color));
  --shadow: 0 1px 3px rgba(20, 30, 55, 0.05);
  min-height: 100%;
  color: var(--text);
}

.customer-page * {
  box-sizing: border-box;
}

.panel {
  background: #fff;
  border: 1px solid var(--line);
  border-radius: 6px;
  box-shadow: var(--shadow);
  overflow: hidden;
}

.tabs {
  min-height: 52px;
  padding: 0 18px;
  display: flex;
  align-items: flex-end;
  gap: 28px;
  border-bottom: 1px solid var(--line);
  overflow-x: auto;
}

.tabs-empty {
  height: 51px;
  display: flex;
  align-items: center;
  color: var(--muted);
  font-size: 13px;
}

.tab {
  height: 51px;
  border: 0;
  background: transparent;
  color: #596275;
  cursor: pointer;
  font-size: 14px;
  font-weight: 700;
  position: relative;
  white-space: nowrap;
  flex-shrink: 0;
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.tab-count {
  min-width: 22px;
  height: 22px;
  padding: 0 6px;
  border-radius: 11px;
  background: #f0f3f8;
  color: #7b8498;
  font-size: 12px;
  font-weight: 700;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.tab.active {
  color: var(--primary);
}

.tab.active .tab-count {
  background: rgb(var(--primary-50-color));
  color: var(--primary);
}

.tab.active::after {
  content: '';
  position: absolute;
  left: 0;
  right: 0;
  bottom: -1px;
  height: 3px;
  background: var(--primary);
}

.toolbar {
  min-height: 58px;
  padding: 12px 16px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  border-bottom: 1px solid var(--line);
}

.toolbar-left {
  display: flex;
  align-items: center;
  gap: 12px;
  flex: 1;
  min-width: 0;
}

.toolbar-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-shrink: 0;
}

.status-filter {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  background: #f3f5f9;
  border-radius: 6px;
  padding: 2px;
}

.status-filter-btn {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  height: 30px;
  padding: 0 12px;
  border: 0;
  border-radius: 5px;
  background: transparent;
  color: #596275;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  white-space: nowrap;
  transition: all 0.15s ease;
}

.status-filter-btn.active {
  background: #fff;
  color: var(--primary);
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08);
}

.status-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  display: inline-block;
  flex-shrink: 0;
}

.status-dot--active {
  background: #22c55e;
}

.status-dot--suspended {
  background: #ef4444;
}

.status-dot-inline {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  display: inline-block;
  flex-shrink: 0;
  margin-right: 4px;
}

.input {
  width: 320px;
  max-width: 100%;
  height: 34px;
  padding: 0 10px;
  border: 1px solid var(--line-strong);
  border-radius: 5px;
  outline: none;
}

.btn {
  height: 32px;
  padding: 0 12px;
  border: 1px solid var(--line-strong);
  border-radius: 5px;
  background: #fff;
  color: #596275;
  cursor: pointer;
  font-size: 13px;
  font-weight: 700;
  white-space: nowrap;
}

.btn.text {
  border-color: transparent;
  background: transparent;
  color: var(--primary);
}

.btn.primary {
  border-color: var(--primary);
  background: var(--primary);
  color: #fff;
}

.btn.warn {
  border-color: #f6d9a8;
  background: #fff8eb;
  color: #c58a1a;
}

.btn.danger {
  border-color: #fecaca;
  background: #fef2f2;
  color: #dc2626;
}

.btn.success {
  border-color: #bbf7d0;
  background: #f0fdf4;
  color: #16a34a;
}

.btn.mini {
  height: 28px;
  padding: 0 10px;
  font-size: 12px;
  font-weight: 600;
}

.btn:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.stats {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 12px;
  padding: 14px 16px;
  border-bottom: 1px solid var(--line);
  background: #fafbfd;
}

.stat-card {
  min-height: 78px;
  padding: 12px 14px;
  border: 1px solid var(--line);
  border-radius: 6px;
  background: #fff;
}

.stat-label {
  color: var(--muted);
  font-size: 12px;
  font-weight: 700;
}

.stat-value {
  margin-top: 8px;
  color: var(--text);
  font-size: 24px;
  font-weight: 800;
  line-height: 1.2;
}

.stat-value--text {
  font-size: 18px;
  font-weight: 700;
}

.stat-value--ratio {
  font-size: 22px;
}

.stat-value--ratio .sep {
  margin: 0 4px;
  color: #c0c6d4;
  font-weight: 600;
}

.stat-hint {
  margin-top: 4px;
  color: #b0b7c6;
  font-size: 11px;
}

.table-wrap {
  min-height: 420px;
  overflow-x: auto;
  overflow-y: auto;
}

.customer-pager {
  padding: 0 16px 12px;
}

table {
  width: max-content;
  min-width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  table-layout: auto;
}

th,
td {
  padding: 12px 14px;
  border-bottom: 1px solid var(--line);
  text-align: left;
  font-size: 13px;
  vertical-align: middle;
  white-space: nowrap;
  background: #fff;
}

th {
  position: sticky;
  top: 0;
  z-index: 2;
  height: 46px;
  background: #f5f7fc;
  color: #657087;
  font-weight: 700;
}

tbody tr {
  transition: background-color 0.15s ease;
}

tbody tr:nth-child(even) td {
  background-color: #fafbfd;
}

tbody tr:hover td {
  background-color: #f5f8ff;
}

tbody tr.row-grace td {
  background-color: #fff1d6;
}

tbody tr.row-grace:hover td {
  background-color: #ffe4a8;
}

tbody tr.row-grace td:first-child {
  box-shadow: inset 3px 0 0 #f0a020;
}

.col-company {
  min-width: 220px;
}

th.col-company,
td.col-company {
  position: sticky;
  left: 0;
  z-index: 1;
  background: #fff;
  box-shadow: 6px 0 10px -6px rgba(20, 30, 55, 0.12);
}

th.col-company {
  z-index: 3;
  background: #f5f7fc;
}

tbody tr:nth-child(even) td.col-company {
  background-color: #fafbfd;
}

tbody tr:hover td.col-company {
  background-color: #f5f8ff;
}

tbody tr.row-grace td.col-company {
  background-color: #fff1d6;
}

tbody tr.row-grace:hover td.col-company {
  background-color: #ffe4a8;
}

.col-cert,
.col-account,
.col-company-status {
  min-width: 96px;
}
.col-stage {
  min-width: 120px;
}
.col-plan {
  min-width: 150px;
}
.col-nature,
.col-contract,
.col-payment {
  min-width: 92px;
}
.col-followers {
  min-width: 120px;
  max-width: 180px;
}
.col-expire,
.col-grace {
  min-width: 120px;
}
.col-remain {
  min-width: 108px;
}
.col-ops {
  min-width: 180px;
}

th.col-ops,
td.col-ops {
  position: sticky;
  right: 0;
  z-index: 1;
  background: #fff;
  box-shadow: -6px 0 10px -6px rgba(20, 30, 55, 0.12);
}

th.col-ops {
  z-index: 3;
  background: #f5f7fc;
}

tbody tr:nth-child(even) td.col-ops {
  background-color: #fafbfd;
}

tbody tr:hover td.col-ops {
  background-color: #f5f8ff;
}

tbody tr.row-grace td.col-ops {
  background-color: #fff1d6;
}

tbody tr.row-grace:hover td.col-ops {
  background-color: #ffe4a8;
}

.cell-stack .cell-main {
  color: var(--text);
  font-weight: 700;
  line-height: 1.4;
  white-space: nowrap;
}

.cell-stack .cell-sub {
  margin-top: 3px;
  color: var(--muted);
  font-size: 12px;
  line-height: 1.4;
  white-space: nowrap;
}

.cell-main.is-valid {
  color: #2f9b57;
}

.cell-sub.is-valid {
  color: #67b98d;
}

.cell-main.is-expired,
.cell-sub.is-expired {
  color: var(--el-color-danger);
}

.cell-dash {
  color: #c0c6d4;
}

.cell-ellipsis {
  display: inline-block;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  vertical-align: bottom;
}

.tag {
  display: inline-flex;
  align-items: center;
  height: 26px;
  padding: 0 10px;
  border-radius: 13px;
  font-size: 12px;
  font-weight: 700;
  white-space: nowrap;
}

.tag.pending,
.tag.warn {
  background: var(--el-color-warning-light-9);
  color: var(--el-color-warning);
}

.tag.success {
  background: var(--el-color-success-light-9);
  color: var(--el-color-success);
}

.tag.reject {
  background: var(--el-color-danger-light-9);
  color: var(--el-color-danger);
}

.tag.purple {
  background: #f1ebff;
  color: #7b4fe0;
}

.tag.neutral {
  background: #f3f5f9;
  color: #7b8498;
}

.actions {
  display: inline-flex;
  flex-wrap: nowrap;
  align-items: center;
  gap: 6px;
  white-space: nowrap;
}

:global(.customer-ops-menu .ops-menu-warn) {
  color: #c58a1a;
}

.empty {
  padding: 48px 16px;
  text-align: center;
  color: var(--muted);
  font-size: 14px;
}

@media (max-width: 1280px) {
  .stats {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElMessage,
  ElMessageBox,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatDateTime } from '@/components/billing/billing-format';
import { SellerFeatureOff, featureName, handleSellerError, isFeatureOff, toastDualPending } from '@/components/market-seller';
import { refreshTodoSummary } from '@/components/market-govern';
import {
  fetchMarketplaceOnboarding,
  fetchMarketplaceStatus,
  fetchMarketplaceSwitches,
  reviewMarketplaceOnboarding,
  reviewMarketplaceSwitch,
} from '@/service/api/market-admin';

/**
 * 平台管理 · 应用市场 · 伙伴直接收款（契约 §8 platform-manage_market-marketplace；MZ3；后端 MS2 Marketplace）。
 *
 * 伙伴直接收款（持牌分账、服务商直接开票）本期**只做数据模型、流程和开关，不接真实分账通道**：分账走 SplitGateway，只交付
 * NullSplitGateway（调用即 FEATURE_DISABLED {feature:'marketplace'}）。开关要 market 的 MARKET_MARKETPLACE_ENABLED 与
 * billing 的 BILLING_MARKETPLACE_ENABLED 都开才生效，默认都关——关时本页整页只读（只能看伙伴进件状态与历史切换单）。
 * 商品从经销制（RESALE）切到伙伴直接收款（MARKETPLACE）是双人操作（§7.7），存量订单仍按 RESALE 结完。
 */
defineOptions({ name: 'PlatformManageMarketMarketplace' });

const tab = ref<'onboarding' | 'switches'>('onboarding');
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
/** 开关状态：GET /market/admin/marketplace → {enabled, billing_enabled}（MS2；取不到一律按关处理 = 只读） */
// MKI：后端不单独回开关状态（null = 未知）；只有明确关闭才整页只读，写操作被关时后端回 FEATURE_DISABLED
const status = ref<{ enabled: boolean | null; billing_enabled: boolean | null }>({ enabled: null, billing_enabled: null });
const readonly = computed(() => status.value.enabled === false || status.value.billing_enabled === false);

const MODE: Record<string, string> = { RESALE: '平台代收', MARKETPLACE: '伙伴直接收款' };
const SWITCH_STATUS: Record<string, string> = { SUBMITTED: '待处理', IN_REVIEW: '待审批', APPROVED: '已切换', REJECTED: '已驳回', WITHDRAWN: '已撤回' };
const ONBOARD_STATUS: Record<string, { label: string; type: 'info' | 'warning' | 'success' | 'danger' }> = {
  NONE: { label: '未进件', type: 'info' },
  SUBMITTED: { label: '进件中', type: 'warning' },
  APPROVED: { label: '已开户', type: 'success' },
  REJECTED: { label: '被拒', type: 'danger' },
};

const loading = ref(false);
const onboarding = ref<Record<string, any>[]>([]);
const switches = ref<Record<string, any>[]>([]);

async function loadStatus() {
  try {
    const s = await fetchMarketplaceStatus();
    status.value = { enabled: s?.enabled ?? null, billing_enabled: s?.billing_enabled ?? null };
  } catch {
    status.value = { enabled: null, billing_enabled: null };
  }
}

async function load() {
  loading.value = true;
  try {
    if (tab.value === 'onboarding') onboarding.value = (await fetchMarketplaceOnboarding({ per_page: 200 })).items;
    else {
      // IN_REVIEW = 已发起双人（MARKETPLACE_SWITCH），dual_pending 由接口层换算
      switches.value = (await fetchMarketplaceSwitches({ per_page: 200 })).items;
    }
    off.value = { off: false };
  } catch (e) {
    off.value = isFeatureOff(e);
    if (!off.value.off) handleSellerError(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

function onTab() {
  load();
}

/** 审进件（伙伴提交的分账开户资料）：通过可回填通道进件号 */
async function reviewOnboard(row: Record<string, any>, decision: 'approve' | 'reject') {
  try {
    const { value } = await ElMessageBox.prompt(decision === 'approve' ? '通道进件号（可空，接通道后回填）' : '驳回原因', decision === 'approve' ? '通过进件' : '驳回进件', {
      inputValidator: (v) => decision === 'approve' || Boolean(v && v.trim()) || '请填写原因',
    });
    await reviewMarketplaceOnboarding(Number(row.subject_id ?? row.partner_id), decision, decision === 'approve' ? { channel_ref: value?.trim() || undefined } : { note: value.trim() });
    ElMessage.success('已处理');
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

/** 审切换申请（伙伴发起）：通过 = 发起审批，另一位平台管理员在「待我处理」批准后执行 */
async function reviewSwitch(row: Record<string, any>, decision: 'approve' | 'reject') {
  try {
    const { value } = await ElMessageBox.prompt(decision === 'approve' ? '通过说明（之后由另一位平台人员批准）' : '驳回原因（伙伴可见）', decision === 'approve' ? '通过切换' : '驳回切换', {
      inputValidator: (v) => Boolean(v && v.trim()) || '请填写',
    });
    await reviewMarketplaceSwitch(String(row.request_no), decision, value.trim());
    if (decision === 'approve') {
      toastDualPending('结算模式切换');
      refreshTodoSummary();
    }
    else ElMessage.success('已驳回');
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

onMounted(async () => {
  await loadStatus();
  load();
});
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>伙伴直接收款</h2>
        <p>伙伴支付进件状态与商品结算模式切换（平台代收 ⇄ 伙伴直接收款）。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="load">刷新</ElButton>
      </div>
    </div>

    <ElAlert v-if="readonly" type="info" :closable="false" show-icon title="伙伴直接收款还没开启，本页只读">
      <template #default>
        本期只建好数据模型、流程与开关，<b>不接真实分账通道</b>（分账走空实现，调用即返回「功能未开放」）。
        要 market 与 billing 两边的开关都打开才生效；在此之前所有商品按经销制（平台收款、平台开票）结算。
      </template>
    </ElAlert>

    <div class="pp-card">
      <ElTabs v-model="tab" @tab-change="onTab">
        <ElTabPane label="伙伴进件" name="onboarding" />
        <ElTabPane label="商品切换" name="switches" />
      </ElTabs>

      <SellerFeatureOff v-if="off.off" :feature="off.feature ? featureName(off.feature) : '伙伴直接收款'" :not-ready="off.notReady" @retry="load" />

      <ElTable v-else-if="tab === 'onboarding'" v-loading="loading" :data="onboarding" size="small">
        <ElTableColumn label="伙伴" min-width="160">
          <template #default="{ row }">{{ row.partner_name || `#${row.partner_id}` }}</template>
        </ElTableColumn>
        <ElTableColumn label="进件状态" width="110">
          <template #default="{ row }">
            <ElTag size="small" :type="ONBOARD_STATUS[row.psp_onboarding_status ?? row.status]?.type ?? 'info'">
              {{ ONBOARD_STATUS[row.psp_onboarding_status ?? row.status]?.label ?? row.psp_onboarding_status ?? row.status ?? '—' }}
            </ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="子商户号" min-width="160">
          <template #default="{ row }">
            <span class="ms-mono">{{ row.psp_sub_merchant_id || '—' }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="直接收款商品数" width="100">
          <template #default="{ row }">{{ row.marketplace_products ?? 0 }}</template>
        </ElTableColumn>
        <ElTableColumn label="更新时间" width="150">
          <template #default="{ row }">{{ formatDateTime(row.updated_at) }}</template>
        </ElTableColumn>
        <ElTableColumn v-if="!readonly" label="" width="120" fixed="right">
          <template #default="{ row }">
            <template v-if="row.status === 'SUBMITTED'">
              <ElButton link type="primary" @click="reviewOnboard(row, 'approve')">通过</ElButton>
              <ElButton link type="danger" @click="reviewOnboard(row, 'reject')">驳回</ElButton>
            </template>
          </template>
        </ElTableColumn>
      </ElTable>

      <ElTable v-else v-loading="loading" :data="switches" size="small">
        <ElTableColumn label="商品" min-width="180">
          <template #default="{ row }">{{ row.product_title || `#${row.product_id}` }}</template>
        </ElTableColumn>
        <ElTableColumn label="切换" width="200">
          <template #default="{ row }">{{ MODE[row.from ?? 'RESALE'] ?? row.from }} → {{ MODE[row.to] ?? row.to }}</template>
        </ElTableColumn>
        <ElTableColumn prop="reason" label="原因" min-width="200" />
        <ElTableColumn label="状态" width="110">
          <template #default="{ row }">
            <ElTag v-if="row.dual_pending" size="small" type="warning">待审批</ElTag>
            <ElTag v-else size="small">{{ SWITCH_STATUS[row.status] ?? row.status ?? '—' }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="时间" width="150">
          <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn v-if="!readonly" label="" width="120" fixed="right">
          <template #default="{ row }">
            <template v-if="row.status === 'SUBMITTED'">
              <ElButton link type="primary" @click="reviewSwitch(row, 'approve')">通过</ElButton>
              <ElButton link type="danger" @click="reviewSwitch(row, 'reject')">驳回</ElButton>
            </template>
          </template>
        </ElTableColumn>
      </ElTable>
      <p v-if="tab === 'switches'" class="ms-sub">切换由伙伴申请；这里通过后还要由另一位平台管理员在「待我处理」批准才执行；存量订单仍按经销制结完。</p>
    </div>

  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;
</style>

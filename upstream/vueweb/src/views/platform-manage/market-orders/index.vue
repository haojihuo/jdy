<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import {
  ElButton,
  ElDatePicker,
  ElDescriptions,
  ElDescriptionsItem,
  ElDrawer,
  ElEmpty,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  ElTimeline,
  ElTimelineItem,
} from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { SellerStatusTag, handleSellerError } from '@/components/market-seller';
import type { StatusMeta } from '@/components/market-seller';
import { closeAdminOrder, fetchAdminOrder, fetchAdminOrders, retryAdminInstall } from '@/service/api/market-admin';
import DualPanel from './modules/dual-panel.vue';
import LicensePanel from './modules/license-panel.vue';
import ServicePanel from './modules/service-panel.vue';

/**
 * 平台管理 · 市场订单与授权（契约 §8 platform-manage_market-orders；后端 MA Trade / License / Core DualReview，MS2 Service）。
 *
 * 页签：订单 / 服务工单 / 授权 / 双人审核。
 * - 订单字段照 MA Orders::shape（金额全是分）：list / discount / owned_deduct（凑单抵扣）/ coupon / pay / paid / refunded；
 *   详情另带 lines_full（含快照 id、分摊、结算模式）、logs、refunds；billing 单号可拿去「伙伴结算 → 退款审批」对照。
 * - 后端列表按 company_id / status / kind / order_no / owner_partner_id / product_id 精确过滤，日期区间走 from / to（MKI 补，含两端）。
 * - 平台关单只对未付款单有意义（已付款要走售后退款），后端按状态机拒绝时给 STATE_CONFLICT。
 * 支持 ?no=<市场单号> 直接打开详情（通知 / 售后页跳来）。
 */
defineOptions({ name: 'PlatformManageMarketOrders' });

const route = useRoute();
const tab = ref(String(route.query.tab ?? 'orders'));

/** MA 订单状态（Trade/Services/Orders.php）；seller-dict 的 ORDER_STATUS 没覆盖到的在这里补 */
const MA_ORDER_STATUS: Record<string, StatusMeta> = {
  CREATED: { label: '已创建', type: 'info', desc: '' },
  PENDING_PAY: { label: '待付款', type: 'warning', desc: '' },
  AWAITING_TRANSFER: { label: '待对公转账', type: 'warning', desc: '' },
  TRANSFER_REVIEW: { label: '转账审核中', type: 'warning', desc: '' },
  PAID: { label: '已付款', type: 'primary', desc: '' },
  FULFILLING: { label: '履约中', type: 'primary', desc: '' },
  PARTIAL: { label: '部分交付', type: 'warning', desc: '' },
  DELIVERED: { label: '已交付', type: 'success', desc: '' },
  COMPLETED: { label: '已完成', type: 'success', desc: '售后期满，已推结算' },
  PART_REFUNDED: { label: '部分退款', type: 'warning', desc: '' },
  REFUNDED: { label: '已退款', type: 'info', desc: '' },
  CLOSED: { label: '已关闭', type: 'info', desc: '' },
  CANCELLED: { label: '已取消', type: 'info', desc: '' },
};
const KIND_NAMES: Record<string, string> = { MARKET: '购买', MARKET_RENEW: '续费', MARKET_ADDON: '增购', RENEW: '续费', ADDON: '增购' };

const loading = ref(false);
const rows = ref<Api.MarketAdmin.Order[]>([]);
const total = ref(0);
const q = reactive({
  order_no: '',
  company_id: undefined as number | undefined,
  owner_partner_id: undefined as number | undefined,
  status: '',
  dates: null as [string, string] | null,
  page: 1,
});

async function load() {
  loading.value = true;
  try {
    const res = await fetchAdminOrders({
      order_no: q.order_no.trim() || undefined,
      company_id: q.company_id || undefined,
      owner_partner_id: q.owner_partner_id ?? undefined,
      status: q.status || undefined,
      from: q.dates?.[0] || undefined,
      to: q.dates?.[1] || undefined,
      page: q.page,
      per_page: 20,
    });
    rows.value = res.items;
    total.value = res.total;
  } catch (e) {
    handleSellerError(e, '加载市场订单失败');
  } finally {
    loading.value = false;
  }
}

function search() {
  q.page = 1;
  load();
}

// ---------- 详情 ----------
const detailOpen = ref(false);
const detailLoading = ref(false);
const detail = ref<Record<string, any> | null>(null);

async function openDetail(no: string) {
  detailOpen.value = true;
  detailLoading.value = true;
  detail.value = null;
  try {
    detail.value = await fetchAdminOrder(no);
  } catch (e) {
    handleSellerError(e, '加载订单详情失败');
  } finally {
    detailLoading.value = false;
  }
}

function fullLine(lineNo: number): Record<string, any> {
  return ((detail.value?.lines_full ?? []) as Record<string, any>[]).find((l) => Number(l.line_no) === lineNo) ?? {};
}

const canClose = (s?: string) => ['PENDING_PAY', 'TRANSFER_REVIEW'].includes(String(s ?? ''));

async function closeOrder(no: string) {
  try {
    const { value } = await ElMessageBox.prompt(`关闭订单 ${no}？关闭后买家不能再付款。`, '平台关单', {
      inputValidator: (v) => (v && v.trim() ? true : '必须写原因'),
      inputPlaceholder: '关单原因（会记录在订单日志）',
      confirmButtonText: '关闭订单',
      type: 'warning',
    });
    await closeAdminOrder(no, value.trim());
    ElMessage.success('订单已关闭');
    load();
    if (detailOpen.value) openDetail(no);
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '关单失败');
  }
}

const retrying = ref(0);

async function retryInstall(no: string, lineNo: number) {
  try {
    await ElMessageBox.confirm(`重试订单 ${no} 第 ${lineNo} 行？没开通的会重新开通；安装失败的会重新装到客户企业里，沿用客户原来选的位置。`, '重试', { type: 'warning', confirmButtonText: '重试' });
  } catch {
    return;
  }
  retrying.value = lineNo;
  try {
    const res = await retryAdminInstall(no, lineNo);
    if (res.status === 'INSTALL_FAILED') ElMessage.warning('这次还是没有成功，原因见订单日志');
    else ElMessage.success('已重新处理');
  } catch (e) {
    handleSellerError(e, '重试失败');
  } finally {
    retrying.value = 0;
    openDetail(no);
    load();
  }
}

const dualRef = ref<InstanceType<typeof DualPanel>>();

onMounted(() => {
  load();
  if (route.query.no) openDetail(String(route.query.no));
});
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>市场订单与授权</h2>
        <p>订单查询与关单、服务工单监管、授权查询与补发 / 撤销。补发、撤销等资金与授权操作一律双人：一人发起，另一位平台管理员批准。</p>
      </div>
    </div>

    <div class="pp-card">
      <ElTabs v-model="tab">
        <ElTabPane label="订单" name="orders">
          <div class="ms-toolbar">
            <ElInput v-model="q.order_no" placeholder="市场单号 MO…" clearable @keyup.enter="search" />
            <ElInputNumber v-model="q.company_id" :min="1" :controls="false" placeholder="买家企业 id" />
            <ElInputNumber v-model="q.owner_partner_id" :min="0" :controls="false" placeholder="卖家伙伴 id（0=自营）" />
            <ElSelect v-model="q.status" clearable placeholder="全部状态">
              <ElOption v-for="(m, k) in MA_ORDER_STATUS" :key="k" :value="k" :label="m.label" />
            </ElSelect>
            <ElDatePicker
              v-model="q.dates"
              type="daterange"
              value-format="YYYY-MM-DD"
              start-placeholder="下单起"
              end-placeholder="下单止"
              style="width: 240px"
            />
            <ElButton type="primary" :icon="Search" @click="search">查询</ElButton>
            <span class="ms-toolbar__grow" />
            <ElButton :icon="Refresh" :loading="loading" @click="load" />
          </div>
          <ElTable v-loading="loading" :data="rows" size="small" border>
            <template #empty><ElEmpty description="没有订单" :image-size="60" /></template>
            <ElTableColumn label="市场单号" min-width="170">
              <template #default="{ row }">
                <ElButton link type="primary" @click="openDetail(row.order_no)">{{ row.order_no }}</ElButton>
              </template>
            </ElTableColumn>
            <ElTableColumn label="内容" prop="title" min-width="180" show-overflow-tooltip />
            <ElTableColumn label="类型" width="70">
              <template #default="{ row }">{{ KIND_NAMES[row.kind] ?? row.kind }}</template>
            </ElTableColumn>
            <ElTableColumn label="企业" prop="company_id" width="80" />
            <ElTableColumn label="应付" width="110" align="right">
              <template #default="{ row }"><span class="pp-money">{{ formatCents(row.pay_cents) }}</span></template>
            </ElTableColumn>
            <ElTableColumn label="已退" width="100" align="right">
              <template #default="{ row }">{{ row.refunded_cents ? formatCents(row.refunded_cents) : '—' }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="110">
              <template #default="{ row }">
                <SellerStatusTag :map="MA_ORDER_STATUS" :value="row.status" />
                <ElTag v-if="row.failed_lines" size="small" type="danger">{{ row.failed_lines }} 项未成功</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="下单时间" width="150">
              <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="110" fixed="right">
              <template #default="{ row }">
                <ElButton link type="primary" @click="openDetail(row.order_no)">详情</ElButton>
                <ElButton v-if="canClose(row.status)" link type="danger" @click="closeOrder(row.order_no)">关单</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
          <div class="ms-pager">
            <ElPagination v-model:current-page="q.page" :total="total" :page-size="20" layout="total, prev, pager, next" @current-change="load" />
          </div>
        </ElTabPane>
        <ElTabPane label="服务工单" name="services" lazy><ServicePanel /></ElTabPane>
        <ElTabPane label="授权" name="licenses" lazy><LicensePanel @requested="dualRef?.load()" /></ElTabPane>
        <ElTabPane label="双人审核" name="dual" lazy>
          <!-- MKI：这里是全平台统一的双人队列（推广驳回退款、撮合切换等没有别的审批入口），不再限定类型 -->
          <DualPanel ref="dualRef" />
        </ElTabPane>
      </ElTabs>
    </div>

    <ElDrawer v-model="detailOpen" :title="`订单 ${detail?.order_no ?? ''}`" size="760px">
      <div v-loading="detailLoading" class="order-detail">
        <template v-if="detail">
          <ElDescriptions :column="3" size="small" border>
            <ElDescriptionsItem label="状态"><SellerStatusTag :map="MA_ORDER_STATUS" :value="detail.status" /></ElDescriptionsItem>
            <ElDescriptionsItem label="企业 / 下单人">{{ detail.company_id }} / {{ detail.user_id }}</ElDescriptionsItem>
            <ElDescriptionsItem label="billing 单号">
              <span class="ms-mono">{{ detail.billing_order_no ?? '—（0 元单不建）' }}</span>
            </ElDescriptionsItem>
            <ElDescriptionsItem label="标价合计">{{ formatCents(detail.list_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="优惠">{{ formatCents(detail.discount_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="凑单抵扣">{{ formatCents(detail.owned_deduct_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="券">{{ formatCents(detail.coupon_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="应付 / 已付">{{ formatCents(detail.pay_cents) }} / {{ formatCents(detail.paid_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="已退">{{ formatCents(detail.refunded_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="下单">{{ formatDateTime(detail.created_at) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="付款">{{ formatDateTime(detail.paid_at) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="付款截止">{{ formatDateTime(detail.pay_deadline_at) }}</ElDescriptionsItem>
            <ElDescriptionsItem v-if="detail.close_reason" label="关闭原因" :span="3">{{ detail.close_reason }}</ElDescriptionsItem>
          </ElDescriptions>

          <div class="ms-section-title">订单行</div>
          <ElTable :data="detail.lines ?? []" size="small" border>
            <ElTableColumn label="行" prop="line_no" width="50" />
            <ElTableColumn label="商品" min-width="170">
              <template #default="{ row }">
                {{ row.title }}
                <div class="ms-sub">商品 {{ row.product_id }} · 规格 {{ row.sku_id }}{{ row.bundle_group ? ` · 组合 ${row.bundle_group}` : '' }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="履约" width="80" prop="fulfill_type" />
            <ElTableColumn label="分摊 / 实付" width="140" align="right">
              <template #default="{ row }">
                {{ formatCents(row.alloc_cents) }}
                <div class="ms-sub">实付 {{ formatCents(row.pay_cents) }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="卖家 / 结算" width="130">
              <template #default="{ row }">
                {{ Number(fullLine(row.line_no).owner_partner_id ?? 0) === 0 ? '自营' : `伙伴 ${fullLine(row.line_no).owner_partner_id}` }}
                <div class="ms-sub">{{ fullLine(row.line_no).settle_mode ?? 'RESALE' }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="快照" width="90">
              <template #default="{ row }">
                <span class="ms-mono">{{ fullLine(row.line_no).pricing_snapshot_id ?? '—' }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="120">
              <template #default="{ row }">
                <ElTag size="small">{{ row.status }}</ElTag>
                <ElTag v-if="row.aftersale_open" size="small" type="warning">售后中</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="授权 / 任务" width="110">
              <template #default="{ row }">
                <span class="ms-sub">{{ row.license_id ?? '—' }} / {{ row.task_id ?? '—' }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="开通 / 安装问题" min-width="200">
              <template #default="{ row }">
                <template v-if="row.install">
                  {{ row.install.reason }}
                  <div v-if="row.install.next_retry_at" class="ms-sub">{{ formatDateTime(row.install.next_retry_at) }} 自动重试</div>
                  <div v-else-if="row.install.auto_refund_at" class="ms-sub">{{ formatDateTime(row.install.auto_refund_at) }} 自动申请退款</div>
                  <ElButton v-if="row.install.can_retry" link type="primary" :loading="retrying === row.line_no" @click="retryInstall(detail!.order_no, row.line_no)">{{ row.install.stage === 'open' ? '重试开通' : '重试安装' }}</ElButton>
                </template>
                <span v-else class="ms-sub">—</span>
              </template>
            </ElTableColumn>
          </ElTable>

          <template v-if="detail.refunds?.length">
            <div class="ms-section-title">退款</div>
            <ElTable :data="detail.refunds" size="small" border>
              <ElTableColumn label="退款键" prop="refund_key" min-width="160" />
              <ElTableColumn label="金额" width="110">
                <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
              </ElTableColumn>
              <ElTableColumn label="状态" prop="status" width="110" />
              <ElTableColumn label="原因" prop="reason" min-width="140" show-overflow-tooltip />
            </ElTable>
          </template>

          <div class="ms-section-title">订单日志</div>
          <ElEmpty v-if="!detail.logs?.length" description="没有日志" :image-size="50" />
          <ElTimeline v-else>
            <ElTimelineItem v-for="(lg, i) in detail.logs" :key="i" :timestamp="formatDateTime(lg.created_at)" placement="top">
              {{ lg.from ?? lg.from_status ?? '' }} → {{ lg.to ?? lg.to_status ?? lg.action ?? '' }}
              <span class="ms-sub">{{ lg.line_no ? `行 ${lg.line_no} · ` : '' }}{{ lg.reason ?? lg.note ?? '' }}</span>
            </ElTimelineItem>
          </ElTimeline>

          <div v-if="canClose(detail.status)" class="pp-actions">
            <ElButton type="danger" plain @click="closeOrder(detail.order_no)">平台关单</ElButton>
          </div>
        </template>
      </div>
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.ms-toolbar .el-input-number {
  width: 150px;
}

.order-detail {
  min-height: 200px;
}
</style>

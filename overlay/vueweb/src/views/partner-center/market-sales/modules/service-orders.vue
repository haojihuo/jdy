<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElDescriptions,
  ElDescriptionsItem,
  ElDialog,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElLink,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElTable,
  ElTableColumn,
} from 'element-plus';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import {
  MILESTONE_STATUS,
  SERVICE_STATUS,
  SellerFeatureOff,
  SellerStatusTag,
  featureName,
  handleSellerError,
  isFeatureOff,
  optionsOf,
} from '@/components/market-seller';
import {
  actPartnerServiceOrder,
  disputePartnerServiceOrder,
  fetchPartnerServiceOrder,
  fetchPartnerServiceOrders,
  submitPartnerMilestone,
} from '@/service/api/market-partner';

/**
 * 服务履约（MS2 Service；契约 §7.5）。服务行开始 → 伙伴 48 小时内接单（否则全额自动退款并扣评分）→
 * 需要进客户企业时生成委托草稿（买家确认范围后生效，在「委托工作台」里办）→ 逐个里程碑提交交付 → 买家验收或 7 天自动验收 →
 * 每个里程碑一条结算明细。开关 service_products 关闭或接口未交付时占位。
 */
defineOptions({ name: 'MarketServiceOrders' });

const props = defineProps<{ canOperate: boolean }>();
const router = useRouter();

/** 委托单在 W4 的委托工作台里办（市场不改委托页面，只跳过去） */
function goDelegation(id: number) {
  router.push(`/partner-center/delegations?id=${id}`);
}

const status = ref('');
const page = ref(1);
const perPage = 20;
const loading = ref(false);
const rows = ref<Api.MarketPartner.ServiceOrder[]>([]);
const total = ref(0);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const now = ref(Date.now());
let timer: ReturnType<typeof setInterval> | null = null;

async function load() {
  loading.value = true;
  try {
    const d = await fetchPartnerServiceOrders({ page: page.value, per_page: perPage, status: status.value || undefined });
    rows.value = d.items;
    total.value = d.total;
    off.value = { off: false };
  } catch (e) {
    off.value = isFeatureOff(e);
    if (!off.value.off) handleSellerError(e, '服务工单加载失败');
  } finally {
    loading.value = false;
  }
}

/** 48h 接单倒计时文案 */
function countdown(due?: string | null): string {
  if (!due) return '';
  const ms = Date.parse(due.replace(' ', 'T')) - now.value;
  if (!Number.isFinite(ms)) return '';
  if (ms <= 0) return '已超时';
  const h = Math.floor(ms / 3_600_000);
  const m = Math.floor((ms % 3_600_000) / 60_000);
  return `剩 ${h} 小时 ${m} 分`;
}

// —— 详情 ——
const drawer = ref(false);
const current = ref<Api.MarketPartner.ServiceOrder | null>(null);
const detailLoading = ref(false);

async function open(row: Api.MarketPartner.ServiceOrder) {
  drawer.value = true;
  current.value = row;
  detailLoading.value = true;
  try {
    current.value = await fetchPartnerServiceOrder(row.no ?? row.id);
  } catch (e) {
    handleSellerError(e, '工单详情加载失败');
  } finally {
    detailLoading.value = false;
  }
}

async function accept(row: Api.MarketPartner.ServiceOrder) {
  try {
    await ElMessageBox.confirm('接单后需按里程碑交付；需要进入客户企业时会生成委托草稿，买家确认范围后生效。', '确认接单', { type: 'info' });
  } catch {
    return;
  }
  try {
    const d = await actPartnerServiceOrder(row.no ?? row.id, 'accept');
    ElMessage.success('已接单');
    if (current.value?.id === row.id) current.value = d;
    load();
  } catch (e) {
    handleSellerError(e, '接单失败');
  }
}

async function decline(row: Api.MarketPartner.ServiceOrder) {
  let reason = '';
  try {
    const r = await ElMessageBox.prompt('拒单后买家全额退款，并计入服务响应评分。请写明原因：', '拒单', {
      inputValidator: (v) => (v && v.trim().length >= 2) || '请填写原因',
      type: 'warning',
    });
    reason = r.value.trim();
  } catch {
    return;
  }
  try {
    await actPartnerServiceOrder(row.no ?? row.id, 'decline', { reason });
    ElMessage.success('已拒单，买家将收到全额退款');
    drawer.value = false;
    load();
  } catch (e) {
    handleSellerError(e, '拒单失败');
  }
}

/** 已接单待开始 → 开始服务（MS2 start；也可由买家开始或到排期自动开始） */
async function start(row: Api.MarketPartner.ServiceOrder) {
  try {
    current.value = await actPartnerServiceOrder(row.no ?? row.id, 'start');
    ElMessage.success('已开始服务');
    load();
  } catch (e) {
    handleSellerError(e, '开始失败');
  }
}

// —— 终止与平台介入 ——
async function dispute(act: 'terminate' | 'respond-terminate' | 'intervene', body: Record<string, any>, done: string) {
  if (!current.value) return;
  try {
    current.value = await disputePartnerServiceOrder(current.value.no ?? current.value.id, act, body);
    ElMessage.success(done);
    load();
  } catch (e) {
    handleSellerError(e, '操作失败');
  }
}

async function askReason(title: string, tip: string): Promise<string | null> {
  const r = await ElMessageBox.prompt(tip, title, { inputType: 'textarea', inputValidator: (v) => (v && v.trim().length >= 5) || '至少 5 个字' }).catch(() => null);
  return r ? String(r.value).trim() : null;
}

async function terminate() {
  const reason = await askReason('申请终止', '已验收的阶段照常结算；没开始的阶段退给买家。说一下原因：');
  if (!reason) return;
  const r = await ElMessageBox.prompt('进行中的这个阶段，你要保留多少（0–100，%）？其余退给买家。', '申请终止', {
    inputValue: '0',
    inputValidator: (v) => (/^\d{1,3}$/.test(String(v ?? '').trim()) && Number(v) <= 100) || '填 0–100 的整数',
  }).catch(() => null);
  if (r) dispute('terminate', { reason, ratio_bp: Number(r.value) * 100 }, '已发给买家，7 天不答复会转平台处理');
}

async function respond(decision: 'agree' | 'disagree' | 'withdraw') {
  const tip = {
    agree: `同意后服务终止，进行中的阶段你保留 ${Number(current.value?.terminate_ratio_bp ?? 0) / 100}%。`,
    disagree: '不同意会转平台处理，由平台裁定。',
    withdraw: '撤回后服务照常继续。',
  }[decision];
  const ok = await ElMessageBox.confirm(tip, '终止协商', { type: 'warning' })
    .then(() => true)
    .catch(() => false);
  if (ok) dispute('respond-terminate', { decision }, '已提交');
}

async function intervene() {
  const reason = await askReason('申请平台介入', '和买家谈不拢时用。说清楚哪里有争议：');
  if (reason) dispute('intervene', { reason }, '已转平台处理');
}

// —— 里程碑提交 ——
const msDialog = ref(false);
const msTarget = ref<Api.MarketPartner.Milestone | null>(null);
const msForm = ref({ note: '', attachments: '', man_days: null as number | null });
const msSaving = ref(false);
const isManDay = computed(() => (current.value?.pricing_mode ?? '') === 'PER_MANDAY');

function openSubmit(m: Api.MarketPartner.Milestone) {
  msTarget.value = m;
  msForm.value = { note: '', attachments: '', man_days: null };
  msDialog.value = true;
}

async function submitMs() {
  if (!current.value || !msTarget.value) return;
  if (!msForm.value.note.trim()) {
    ElMessage.warning('请填写交付说明');
    return;
  }
  msSaving.value = true;
  try {
    const attachments = msForm.value.attachments
      .split(/\n+/)
      .map((s) => s.trim())
      .filter(Boolean);
    current.value = await submitPartnerMilestone(current.value.no ?? current.value.id, msTarget.value.no, {
      note: msForm.value.note.trim(),
      attachments,
      man_days: isManDay.value ? msForm.value.man_days : undefined,
    });
    ElMessage.success('已提交，等待买家验收（7 天未验收自动通过）');
    msDialog.value = false;
    load();
  } catch (e) {
    handleSellerError(e, '提交失败');
  } finally {
    msSaving.value = false;
  }
}

const canSubmitMs = (m: Api.MarketPartner.Milestone) => m.status === 'IN_PROGRESS';

onMounted(() => {
  load();
  timer = setInterval(() => (now.value = Date.now()), 60_000);
});
onUnmounted(() => timer && clearInterval(timer));
</script>

<template>
  <SellerFeatureOff v-if="off.off" :feature="featureName(off.feature || 'service_products')" :not-ready="off.notReady" @retry="load" />
  <div v-else>
    <div class="ms-toolbar">
      <ElSelect v-model="status" placeholder="全部状态" clearable @change="(page = 1), load()">
        <ElOption v-for="o in optionsOf(SERVICE_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <span class="ms-sub">待接单的工单 48 小时内不接单将全额自动退款。</span>
    </div>
    <ElTable v-loading="loading" :data="rows" size="small">
      <ElTableColumn label="工单" min-width="170">
        <template #default="{ row }">
          <ElLink type="primary" @click="open(row)">{{ row.product_title || `服务工单 ${row.id}` }}</ElLink>
          <div class="ms-sub ms-mono">{{ row.order_no }}{{ row.line_no ? ` #${row.line_no}` : '' }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="买家（脱敏）" min-width="130">
        <template #default="{ row }">{{ row.buyer_label || '—' }}</template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="150">
        <template #default="{ row }">
          <SellerStatusTag :map="SERVICE_STATUS" :value="row.status" />
          <div v-if="row.status === 'PENDING_ACCEPT'" class="so-countdown">{{ countdown(row.accept_due_at) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="里程碑" width="110">
        <template #default="{ row }">
          {{ (row.milestones || []).filter((m: any) => ['ACCEPTED', 'AUTO_ACCEPTED'].includes(m.status)).length }} /
          {{ (row.milestones || []).length }}
        </template>
      </ElTableColumn>
      <ElTableColumn label="创建" width="140">
        <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="160" fixed="right">
        <template #default="{ row }">
          <template v-if="row.status === 'PENDING_ACCEPT' && props.canOperate">
            <ElButton link type="primary" @click="accept(row)">接单</ElButton>
            <ElButton link type="danger" @click="decline(row)">拒单</ElButton>
          </template>
          <ElButton link @click="open(row)">详情</ElButton>
        </template>
      </ElTableColumn>
      <template #empty><ElEmpty description="没有服务工单" :image-size="64" /></template>
    </ElTable>
    <div class="ms-pager">
      <ElPagination v-model:current-page="page" :page-size="perPage" :total="total" layout="total, prev, pager, next" @current-change="load" />
    </div>

    <ElDrawer v-model="drawer" title="服务工单" size="640px">
      <div v-if="current" v-loading="detailLoading" class="so-drawer">
        <ElDescriptions :column="2" border size="small">
          <ElDescriptionsItem label="服务">{{ current.product_title || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="状态"><SellerStatusTag :map="SERVICE_STATUS" :value="current.status" /></ElDescriptionsItem>
          <ElDescriptionsItem label="订单">{{ current.order_no || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="买家">{{ current.buyer_label || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="接单截止">{{ formatDateTime(current.accept_due_at) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="委托单">
            <ElLink v-if="current.delegation_id" type="primary" @click="goDelegation(current.delegation_id)">
              委托单 #{{ current.delegation_id }}
            </ElLink>
            <span v-else class="ms-sub">无需进入客户企业 / 尚未生成</span>
          </ElDescriptionsItem>
        </ElDescriptions>
        <ElAlert
          v-if="['REQUESTED', 'DRAFT'].includes(String(current.delegation_state ?? ''))"
          type="info"
          :closable="false"
          show-icon
          title="已生成委托草稿，等待买家确认委托范围；生效后在「委托工作台」里进入客户企业办理"
        />
        <div v-if="current.status === 'TO_START' && props.canOperate" class="so-start">
          <ElButton type="primary" size="small" @click="start(current)">开始服务</ElButton>
          <span class="ms-sub">已接单、等待开始；需要进入客户企业的，委托生效后再开始。</span>
        </div>
        <ElAlert v-if="current.status === 'TERMINATING'" type="warning" :closable="false" show-icon :title="current.terminate_side === 'partner' ? '你申请了终止，等买家答复' : '买家申请终止，请你答复'">
          <p>原因：{{ current.terminate_reason || '—' }}；进行中的阶段你保留 {{ Number(current.terminate_ratio_bp ?? 0) / 100 }}%。7 天不答复会转平台处理。</p>
          <template v-if="props.canOperate">
            <ElButton v-if="current.terminate_side === 'partner'" size="small" @click="respond('withdraw')">撤回申请</ElButton>
            <template v-else>
              <ElButton size="small" type="primary" @click="respond('agree')">同意</ElButton>
              <ElButton size="small" @click="respond('disagree')">不同意</ElButton>
            </template>
          </template>
        </ElAlert>
        <ElAlert v-else-if="current.status === 'INTERVENING'" type="warning" :closable="false" show-icon title="平台正在处理这个争议，有结果会通知你" />
        <div v-if="props.canOperate && ['IN_SERVICE', 'TO_ACCEPT', 'TERMINATING'].includes(current.status)" class="so-start">
          <ElButton v-if="current.status !== 'TERMINATING'" size="small" @click="terminate">申请终止</ElButton>
          <ElButton size="small" @click="intervene">申请平台介入</ElButton>
        </div>
        <div class="ms-section-title">里程碑</div>
        <ElTable :data="current.milestones || []" size="small" border>
          <ElTableColumn label="#" prop="no" width="50" />
          <ElTableColumn label="名称" prop="name" min-width="120" />
          <ElTableColumn label="比例 / 金额" width="130">
            <template #default="{ row }">{{ row.pct ? `${row.pct}%` : '' }} {{ formatCents(row.amount_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }">
              <SellerStatusTag :map="MILESTONE_STATUS" :value="row.status" />
              <div v-if="row.reject_reason" class="ms-sub">{{ row.reject_reason }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="时间" min-width="140">
            <template #default="{ row }">
              <div v-if="row.submitted_at" class="ms-sub">提交 {{ formatDateTime(row.submitted_at) }}</div>
              <div v-if="row.accepted_at" class="ms-sub">验收 {{ formatDateTime(row.accepted_at) }}</div>
              <div v-else-if="row.auto_accept_at" class="ms-sub">自动验收 {{ formatDateTime(row.auto_accept_at) }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="90">
            <template #default="{ row }">
              <ElButton v-if="props.canOperate && canSubmitMs(row) && current.status === 'IN_SERVICE'" link type="primary" @click="openSubmit(row)">提交交付</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <p class="ms-sub">每个里程碑验收后生成一条结算明细（验收 + 售后期后可结算）；人天差额在最后一个里程碑自动退。</p>
      </div>
    </ElDrawer>

    <ElDialog v-model="msDialog" :title="`提交交付：${msTarget?.name ?? ''}`" width="520px">
      <ElForm label-width="90px">
        <ElFormItem label="交付说明" required>
          <ElInput v-model="msForm.note" type="textarea" :rows="4" maxlength="2000" show-word-limit placeholder="本阶段完成了什么、买家如何验收" />
        </ElFormItem>
        <ElFormItem label="附件链接">
          <ElInput v-model="msForm.attachments" type="textarea" :rows="2" placeholder="每行一个（文档、截图地址）" />
        </ElFormItem>
        <ElFormItem v-if="isManDay" label="实际人天">
          <ElInputNumber v-model="msForm.man_days" :min="0" :precision="1" :step="0.5" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="msDialog = false">取消</ElButton>
        <ElButton type="primary" :loading="msSaving" @click="submitMs">提交</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.so-countdown {
  margin-top: 2px;
  font-size: 12px;
  color: var(--el-color-danger);
}

.so-drawer {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
</style>

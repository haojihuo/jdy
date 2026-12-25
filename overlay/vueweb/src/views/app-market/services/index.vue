<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElDrawer,
  ElEmpty,
  ElMessage,
  ElMessageBox,
  ElSkeleton,
  ElStep,
  ElSteps,
  ElTable,
  ElTableColumn,
} from 'element-plus';
import { actServiceMilestone, actServiceOrder, fetchServiceTicket, fetchServiceTickets, skipServiceDelegation } from '@/service/api/market';
import MarketStatusTag from '@/components/market/market-status-tag.vue';
import { SERVICE_PENDING, milestoneStatusMeta, serviceStatusMeta } from '@/components/market/market-dict';
import { formatCents, formatDate, formatDateTime } from '@/components/market/market-utils';
import { useMarketFeatures } from '@/components/market/market-features';
import { handleMarketError } from '@/components/market/use-market-error';

/**
 * 服务工单（M1 §3.7 / §6.14，MS2）：买的实施、培训、定制服务在这里跟进。
 *   里程碑：服务商提交 → 你验收（通过 / 不通过）；超过自动验收时间未处理视为通过；
 *   软服一体：需要服务商进你的企业操作时，到「服务商 → 委托」确认委托（生效后工单自动开通）；也可以「不进企业，直接开始」（MS2 skip-delegation）；
 *   服务商品开关没开：整页显示「待开通」（总控 2026-12-07）。
 */
defineOptions({ name: 'AppMarketServices' });

const route = useRoute();
const router = useRouter();
const features = useMarketFeatures();

const loading = ref(false);
const list = ref<Api.Market.ServiceTicket[]>([]);
const unavailable = ref(false);

async function load() {
  loading.value = true;
  try {
    list.value = (await fetchServiceTickets({ per_page: 100 })).items;
  } catch (e) {
    unavailable.value = true;
    if (features.on('service_products')) handleMarketError(e, '服务工单加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(() => {
  features.load();
  load();
  // MS2 通知链接带 ?no=<工单号>
  if (typeof route.query.no === 'string' && route.query.no) openTicket(route.query.no);
});

const pending = computed(() => !features.on('service_products') && !list.value.length);

// —— 详情 ——
const ticket = ref<Api.Market.ServiceTicket | null>(null);
const openId = ref<string | null>(null);
const detailLoading = ref(false);
const acting = ref(false);

async function openTicket(no: string) {
  openId.value = no;
  detailLoading.value = true;
  try {
    ticket.value = await fetchServiceTicket(no);
  } catch (e) {
    handleMarketError(e, '加载失败');
  } finally {
    detailLoading.value = false;
  }
}

async function milestone(m: Api.Market.Milestone, act: 'accept' | 'reject') {
  if (!ticket.value) return;
  let note: string | undefined;
  if (act === 'reject') {
    const r = await ElMessageBox.prompt('说明哪里没达到要求，服务商会整改后重新提交：', '验收不通过', {
      inputType: 'textarea',
      inputValidator: (v) => (v && v.trim().length >= 5) || '至少 5 个字',
    }).catch(() => null);
    if (!r) return;
    note = r.value.trim();
  } else {
    const ok = await ElMessageBox.confirm(`确认「${m.name}」验收通过？通过后这一阶段的款项结算给服务商。`, '验收通过', { type: 'info' })
      .then(() => true)
      .catch(() => false);
    if (!ok) return;
  }
  acting.value = true;
  try {
    await actServiceMilestone(ticket.value.ticket_no, m.seq, act, note);
    ElMessage.success('已提交');
    await openTicket(ticket.value.ticket_no);
    load();
  } catch (e) {
    handleMarketError(e, '操作失败');
  } finally {
    acting.value = false;
  }
}

async function skipDelegation() {
  if (!ticket.value) return;
  const ok = await ElMessageBox.confirm('不进企业时服务商无法在你的系统里直接操作，只能远程指导或交付文件。确定直接开始？', '不进企业，直接开始', { type: 'warning' })
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  acting.value = true;
  try {
    await skipServiceDelegation(ticket.value.ticket_no);
    ElMessage.success('已开通，等待服务商接单');
    await openTicket(ticket.value.ticket_no);
  } catch (e) {
    handleMarketError(e, '确认失败');
  } finally {
    acting.value = false;
  }
}

/** 弹框收集原因；取消返回 null */
async function askReason(title: string, tip: string): Promise<string | null> {
  const r = await ElMessageBox.prompt(tip, title, { inputType: 'textarea', inputValidator: (v) => (v && v.trim().length >= 5) || '至少 5 个字' }).catch(() => null);
  return r ? String(r.value).trim() : null;
}

async function run(act: 'cancel' | 'start' | 'terminate' | 'respond-terminate' | 'intervene', body: Parameters<typeof actServiceOrder>[2], done: string) {
  if (!ticket.value) return;
  acting.value = true;
  try {
    await actServiceOrder(ticket.value.ticket_no, act, body);
    ElMessage.success(done);
    await openTicket(ticket.value.ticket_no);
    load();
  } catch (e) {
    handleMarketError(e, '操作失败');
  } finally {
    acting.value = false;
  }
}

async function cancelOrder() {
  const reason = await askReason('取消服务', '服务还没开始，取消后全额退款（平台审核后退到企业余额）。说一下原因：');
  if (reason) run('cancel', { reason }, '已取消，退款等平台审核');
}

async function startNow() {
  run('start', {}, '服务已开始');
}

async function terminate() {
  const reason = await askReason('申请终止', '已验收的阶段不退；进行中的阶段按双方同意的比例；没开始的阶段全额退。说一下原因：');
  if (!reason) return;
  const r = await ElMessageBox.prompt('进行中的这个阶段，你同意付给服务商多少（0–100，%）？', '申请终止', {
    inputValue: '0',
    inputValidator: (v) => (/^\d{1,3}$/.test(String(v ?? '').trim()) && Number(v) <= 100) || '填 0–100 的整数',
  }).catch(() => null);
  if (r) run('terminate', { reason, ratio_bp: Number(r.value) * 100 }, '已发给服务商，7 天不答复会转平台处理');
}

async function respond(decision: 'agree' | 'disagree' | 'withdraw') {
  const tip = {
    agree: `同意后服务终止，进行中的阶段付给服务商 ${Number(ticket.value?.terminate_ratio_bp ?? 0) / 100}%，其余退给你。`,
    disagree: '不同意会转平台处理，由平台裁定。',
    withdraw: '撤回后服务照常继续。',
  }[decision];
  const ok = await ElMessageBox.confirm(tip, '终止协商', { type: 'warning' })
    .then(() => true)
    .catch(() => false);
  if (ok) run('respond-terminate', { decision }, '已提交');
}

async function intervene() {
  const reason = await askReason('申请平台介入', '和服务商谈不拢时用。说清楚哪里有争议：');
  if (reason) run('intervene', { reason }, '已转平台处理');
}

const activeStep = computed(() => {
  const ms = ticket.value?.milestones ?? [];
  const i = ms.findIndex((m) => m.status !== 'ACCEPTED');
  return i < 0 ? ms.length : i;
});
const needScope = computed(() => Boolean(ticket.value?.scope_pending));
</script>

<template>
  <div class="mk-page">
    <div class="mk-head">
      <div>
        <h2>服务工单</h2>
        <p>买的实施、培训、定制服务在这里跟进。下单时一次付清，钱先放在平台；每验收一个阶段，平台才结算这一阶段给服务商。</p>
      </div>
    </div>

    <section class="mk-card">
      <ElSkeleton v-if="loading" :rows="5" animated />
      <ElEmpty v-else-if="pending" :description="`服务类商品${SERVICE_PENDING.label}：${SERVICE_PENDING.desc}`">
        <MarketStatusTag :meta="SERVICE_PENDING" size="default" />
      </ElEmpty>
      <ElEmpty v-else-if="!list.length" :description="unavailable ? '服务工单暂时打不开，稍后再试' : '还没有服务工单'">
        <ElButton @click="router.push({ name: 'app-market_search' as never, query: { type: 'SERVICE' } })">看看服务类商品</ElButton>
      </ElEmpty>
      <ElTable v-else :data="list" row-key="id" size="small" @row-click="(r: Api.Market.ServiceTicket) => openTicket(r.ticket_no)">
        <ElTableColumn label="服务" min-width="220">
          <template #default="{ row }">
            <b>{{ row.product_title }}</b>
            <div class="mk-muted">{{ row.ticket_no }} · {{ row.partner_name ?? '平台' }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="110">
          <template #default="{ row }"><MarketStatusTag :meta="serviceStatusMeta(row.status)" /></template>
        </ElTableColumn>
        <ElTableColumn label="进度" width="140">
          <template #default="{ row }">
            {{ row.milestones.filter((m: Api.Market.Milestone) => m.status === 'ACCEPTED').length }} / {{ row.milestones.length || 1 }} 阶段
          </template>
        </ElTableColumn>
        <ElTableColumn label="预约" width="120">
          <template #default="{ row }">{{ row.scheduled_at ? formatDate(row.scheduled_at) : '—' }}</template>
        </ElTableColumn>
      </ElTable>
    </section>

    <ElDrawer :model-value="openId !== null" :title="ticket?.product_title ?? '服务工单'" size="600px" append-to-body @close="openId = null">
      <ElSkeleton v-if="detailLoading" :rows="6" animated />
      <template v-else-if="ticket">
        <dl class="mk-kv mb-12px">
          <dt>工单号</dt>
          <dd>{{ ticket.ticket_no }}</dd>
          <dt>状态</dt>
          <dd><MarketStatusTag :meta="serviceStatusMeta(ticket.status)" /></dd>
          <dt>服务商</dt>
          <dd>{{ ticket.partner_name ?? '平台' }}</dd>
          <dt>订单</dt>
          <dd>
            <a class="text-primary cursor-pointer" @click="router.push({ name: 'app-market_orders' as never, query: { no: ticket.order_no } })">{{ ticket.order_no }}</a>
          </dd>
        </dl>

        <ElAlert v-if="needScope" type="warning" :closable="false" show-icon class="mb-12px" title="服务商需要进入你的企业操作：请到「服务商 → 委托」确认委托，生效后自动开通">
          <ElButton size="small" class="mt-6px" :loading="acting" @click="skipDelegation">不进企业，直接开始</ElButton>
          <ElButton size="small" class="mt-6px" @click="router.push({ name: 'service-provider_delegations' as never })">查看委托</ElButton>
        </ElAlert>

        <ElAlert v-if="ticket.status === 'TERMINATING'" type="warning" :closable="false" show-icon class="mb-12px" :title="ticket.terminate_side === 'buyer' ? '你申请了终止，等服务商答复' : '服务商申请终止，请你答复'">
          <p>原因：{{ ticket.terminate_reason || '—' }}；进行中的阶段付给服务商 {{ Number(ticket.terminate_ratio_bp ?? 0) / 100 }}%。7 天不答复会转平台处理。</p>
          <ElButton v-if="ticket.terminate_side === 'buyer'" size="small" :loading="acting" @click="respond('withdraw')">撤回申请</ElButton>
          <template v-else>
            <ElButton size="small" type="primary" :loading="acting" @click="respond('agree')">同意</ElButton>
            <ElButton size="small" :loading="acting" @click="respond('disagree')">不同意</ElButton>
          </template>
        </ElAlert>
        <ElAlert v-else-if="ticket.status === 'INTERVENING'" type="warning" :closable="false" show-icon class="mb-12px" title="平台正在处理这个争议，有结果会通知你" />
        <ElAlert v-else-if="ticket.status === 'PENDING_ACCEPT' && ticket.accept_due_at" type="info" :closable="false" show-icon class="mb-12px" :title="`服务商要在 ${formatDateTime(ticket.accept_due_at)} 前接单，超时全额退款`" />
        <div class="mks__act">
          <ElButton v-if="ticket.status === 'TO_START' && !needScope" size="small" type="primary" :loading="acting" @click="startNow">现在开始</ElButton>
          <ElButton v-if="['WAITING_ACTIVATION', 'PENDING_ACCEPT', 'TO_START'].includes(ticket.status) && features.finance.value !== false" size="small" :loading="acting" @click="cancelOrder">取消并退款</ElButton>
          <ElButton v-if="['IN_SERVICE', 'TO_ACCEPT'].includes(ticket.status) && features.finance.value !== false" size="small" :loading="acting" @click="terminate">申请终止</ElButton>
          <ElButton v-if="['IN_SERVICE', 'TO_ACCEPT', 'TERMINATING'].includes(ticket.status)" size="small" :loading="acting" @click="intervene">申请平台介入</ElButton>
        </div>

        <ElSteps v-if="ticket.milestones.length" direction="vertical" :active="activeStep" finish-status="success">
          <ElStep v-for="m in ticket.milestones" :key="m.id" :title="m.name">
            <template #description>
              <div class="mks__ms">
                <MarketStatusTag :meta="milestoneStatusMeta(m.status)" />
                <span v-if="m.amount_cents" class="mk-muted">{{ formatCents(m.amount_cents) }}</span>
                <span v-if="m.due_at" class="mk-muted">计划 {{ formatDate(m.due_at) }}</span>
                <span v-if="m.status === 'SUBMITTED' && m.auto_accept_at" class="mk-muted">{{ formatDateTime(m.auto_accept_at) }} 自动验收</span>
              </div>
              <p v-if="m.deliverables" class="mk-muted">交付物：{{ m.deliverables }}</p>
              <div v-if="m.status === 'SUBMITTED'" class="mks__ms-act">
                <ElButton size="small" type="primary" :loading="acting" @click="milestone(m, 'accept')">验收通过</ElButton>
                <ElButton size="small" :loading="acting" @click="milestone(m, 'reject')">不通过</ElButton>
              </div>
            </template>
          </ElStep>
        </ElSteps>
        <ElEmpty v-else description="一次交付的服务，服务商完成后在这里验收" :image-size="60" />
      </template>
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mks {
  &__ms {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }

  &__act {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 12px;
  }

  &__ms-act {
    display: flex;
    gap: 6px;
    margin: 6px 0 10px;
  }
}
</style>

<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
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
  ElMessage,
  ElOption,
  ElPagination,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTimeline,
  ElTimelineItem,
} from 'element-plus';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { AFTER_SALE_STATUS, SellerFeatureOff, SellerStatusTag, featureName, handleSellerError, isFeatureOff, labelOf, optionsOf } from '@/components/market-seller';
import type { StatusMeta } from '@/components/market-seller';
import { aftersaleText } from '@/components/market/market-dict';
import { actPartnerAfterSale, fetchPartnerAfterSale, fetchPartnerAfterSales } from '@/service/api/market-partner';

/**
 * 售后处理（MA /market/partner/after-sales；M1 §5.6 状态机）。
 * 伙伴在 PARTNER_HANDLING 时三选一：同意退款 / 承诺修复（买家 7 天内确认）/ 不同意（必须写原因并给凭证，买家可申请平台介入）。
 * 总控定：同意退款后仍要平台财务审核一次才真正退款（状态 REFUND_REVIEW，前端标「待平台审核」）。
 * MA 的实际状态名（PARTNER_HANDLING 等）比共享字典多，这里就地补上，不改共享字典。
 */
defineOptions({ name: 'MarketPartnerAfterSales' });

const props = defineProps<{ canOperate: boolean }>();
const route = useRoute();

const m = (label: string, type: StatusMeta['type'], desc = ''): StatusMeta => ({ label, type, desc });
const STATUS: Record<string, StatusMeta> = {
  ...AFTER_SALE_STATUS,
  PARTNER_HANDLING: m('待我处理', 'warning', '请在截止时间前处理，超时视同同意'),
  PARTNER_REJECTED: m('我已拒绝', 'danger', '买家 7 天内可申请平台介入'),
  PLATFORM_ARBITRATION: m('平台仲裁中', 'danger'),
  REFUND_REVIEW: m('待平台审核退款', 'warning', '退款需平台财务审核一次后才执行'),
  REFUND_FAILED: m('退款失败', 'danger'),
};
const KINDS: Record<string, string> = {
  UNUSED_REFUND: '未安装退款',
  BUNDLE_PARTIAL: '组合部分退',
  MANAGED_NO_REASON: '托管无理由退款',
  QUALITY: '质量问题',
  SUB_CANCEL: '订阅退订',
  INSTALL_FAILED: '安装失败',
};
const ACTORS: Record<string, string> = { BUYER: '买家', PARTNER: '服务商', PLATFORM: '平台', SYSTEM: '系统' };

const status = ref('');
const page = ref(1);
const perPage = 20;
const loading = ref(false);
const rows = ref<Api.MarketPartner.AfterSale[]>([]);
const total = ref(0);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function load() {
  loading.value = true;
  try {
    const d = await fetchPartnerAfterSales({ page: page.value, per_page: perPage, status: status.value || undefined });
    rows.value = d.items;
    total.value = d.total;
    off.value = { off: false };
  } catch (e) {
    off.value = isFeatureOff(e);
    if (!off.value.off) handleSellerError(e, '售后单加载失败');
  } finally {
    loading.value = false;
  }
}

const drawer = ref(false);
const current = ref<Api.MarketPartner.AfterSale | null>(null);
const detailLoading = ref(false);
const logs = computed<any[]>(() => (current.value?.logs as any[]) ?? current.value?.events ?? []);

async function open(row: Api.MarketPartner.AfterSale) {
  drawer.value = true;
  current.value = row;
  detailLoading.value = true;
  try {
    current.value = await fetchPartnerAfterSale(row.id);
  } catch (e) {
    handleSellerError(e, '售后详情加载失败');
  } finally {
    detailLoading.value = false;
  }
}

/** 通知里的链接带 ?no=售后单号：直接打开那一张 */
watch(
  () => (route.path === '/partner-center/market-sales' ? String(route.query.no ?? '') : ''),
  async (no) => {
    if (!no) return;
    try {
      const hit = (await fetchPartnerAfterSales({ as_no: no, per_page: 1 })).items.find((i) => i.as_no === no);
      if (hit) open(hit);
      else ElMessage.warning(`没有找到售后单 ${no}`);
    } catch (e) {
      if (!isFeatureOff(e).off) handleSellerError(e, '售后详情加载失败');
    }
  },
  { immediate: true },
);

// —— 处理 ——
const actDialog = ref(false);
const act = ref<'agree' | 'repair' | 'reject'>('agree');
const actForm = ref({ note: '', evidence: '' });
const acting = ref(false);
const ACT_TITLE = { agree: '同意退款', repair: '承诺修复', reject: '不同意' } as const;

function openAct(a: 'agree' | 'repair' | 'reject') {
  act.value = a;
  actForm.value = { note: '', evidence: '' };
  actDialog.value = true;
}

async function doAct() {
  if (!current.value) return;
  const evidence = actForm.value.evidence
    .split(/\n+/)
    .map((s) => s.trim())
    .filter(Boolean);
  if (act.value !== 'agree' && !actForm.value.note.trim()) {
    ElMessage.warning('请填写说明');
    return;
  }
  if (act.value === 'reject' && !evidence.length) {
    ElMessage.warning('拒绝必须上传凭证（填写凭证链接）');
    return;
  }
  acting.value = true;
  try {
    await actPartnerAfterSale(current.value.id, act.value, { note: actForm.value.note.trim() || undefined, evidence: evidence.length ? evidence : undefined });
    ElMessage.success(act.value === 'agree' ? '已同意，退款待平台审核后执行' : '已提交');
    actDialog.value = false;
    await open(current.value);
    load();
  } catch (e) {
    handleSellerError(e, '提交失败');
  } finally {
    acting.value = false;
  }
}

function deadline(row: Api.MarketPartner.AfterSale) {
  return row.partner_deadline_at || row.deadline_at || null;
}

onMounted(load);
</script>

<template>
  <SellerFeatureOff v-if="off.off" :feature="featureName(off.feature) || '售后'" :not-ready="off.notReady" @retry="load" />
  <div v-else>
    <ElAlert
      type="info"
      :closable="false"
      show-icon
      class="as-tip"
      title="同意退款后，退款要平台财务审核一次才执行；已安装的买断商品只接受质量问题售后；组合只能退未安装的子项。"
    />
    <div class="ms-toolbar">
      <ElSelect v-model="status" placeholder="全部状态" clearable @change="(page = 1), load()">
        <ElOption v-for="o in optionsOf(STATUS)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
    </div>
    <ElTable v-loading="loading" :data="rows" size="small">
      <ElTableColumn label="售后单" min-width="160">
        <template #default="{ row }">
          <span class="ms-mono">{{ row.as_no || row.id }}</span>
          <div class="ms-sub ms-mono">{{ row.order_no }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="类型" width="120">
        <template #default="{ row }">{{ labelOf(KINDS, row.kind) }}</template>
      </ElTableColumn>
      <ElTableColumn label="申请金额" width="110" align="right">
        <template #default="{ row }">{{ formatCents(row.request_cents ?? row.amount_cents) }}</template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="140">
        <template #default="{ row }"><SellerStatusTag :map="STATUS" :value="row.status" /></template>
      </ElTableColumn>
      <ElTableColumn label="处理截止" width="140">
        <template #default="{ row }">
          <span :class="{ 'as-due': row.status === 'PARTNER_HANDLING' }">{{ formatDateTime(deadline(row)) }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="申请时间" width="140">
        <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="" width="80" fixed="right">
        <template #default="{ row }">
          <ElButton link type="primary" @click="open(row)">{{ row.status === 'PARTNER_HANDLING' ? '处理' : '详情' }}</ElButton>
        </template>
      </ElTableColumn>
      <template #empty><ElEmpty description="没有售后单" :image-size="64" /></template>
    </ElTable>
    <div class="ms-pager">
      <ElPagination v-model:current-page="page" :page-size="perPage" :total="total" layout="total, prev, pager, next" @current-change="load" />
    </div>

    <ElDrawer v-model="drawer" title="售后详情" size="600px">
      <div v-if="current" v-loading="detailLoading" class="as-drawer">
        <ElDescriptions :column="2" border size="small">
          <ElDescriptionsItem label="售后单">{{ current.as_no || current.id }}</ElDescriptionsItem>
          <ElDescriptionsItem label="状态"><SellerStatusTag :map="STATUS" :value="current.status" /></ElDescriptionsItem>
          <ElDescriptionsItem label="订单">{{ current.order_no }}</ElDescriptionsItem>
          <ElDescriptionsItem label="类型">{{ labelOf(KINDS, current.kind) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="涉及订单行">{{ (current.line_nos || []).join('、') || '整单' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="申请金额">{{ formatCents(current.request_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="处理截止">{{ formatDateTime(deadline(current)) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="已退金额">{{ formatCents(current.refund_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="买家原因" :span="2">{{ current.reason || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="(current.evidence || []).length" label="买家凭证" :span="2">
            <div v-for="(ev, i) in current.evidence" :key="i" class="ms-mono">{{ ev }}</div>
          </ElDescriptionsItem>
        </ElDescriptions>

        <div v-if="current.status === 'PARTNER_HANDLING' && props.canOperate" class="pp-actions">
          <ElButton type="primary" @click="openAct('agree')">同意退款</ElButton>
          <ElButton type="warning" plain @click="openAct('repair')">承诺修复</ElButton>
          <ElButton type="danger" plain @click="openAct('reject')">不同意</ElButton>
        </div>

        <div class="ms-section-title">处理记录</div>
        <ElTimeline v-if="logs.length">
          <ElTimelineItem v-for="(l, i) in logs" :key="i" :timestamp="formatDateTime(l.created_at)" placement="top">
            <b>{{ labelOf(ACTORS, l.actor) }}</b>
            {{ l.from ? `${STATUS[l.from]?.label ?? l.from} → ` : '' }}{{ STATUS[l.to]?.label ?? l.to }}
            <div v-if="l.note" class="ms-sub">{{ aftersaleText(l.note) }}</div>
          </ElTimelineItem>
        </ElTimeline>
        <ElEmpty v-else description="暂无记录" :image-size="48" />
      </div>
    </ElDrawer>

    <ElDialog v-model="actDialog" :title="ACT_TITLE[act]" width="500px">
      <ElAlert v-if="act === 'agree'" type="info" :closable="false" show-icon title="同意后进入「待平台审核退款」，审核通过后按原路退给买家，并冲回对应的待结算货款。" />
      <ElAlert v-if="act === 'reject'" type="warning" :closable="false" show-icon title="拒绝必须写明原因并给出凭证；买家可在 7 天内申请平台介入。" />
      <ElForm label-width="80px" class="as-form">
        <ElFormItem :label="act === 'repair' ? '修复方案' : '说明'" :required="act !== 'agree'">
          <ElInput v-model="actForm.note" type="textarea" :rows="4" maxlength="2000" show-word-limit />
        </ElFormItem>
        <ElFormItem v-if="act !== 'agree'" label="凭证" :required="act === 'reject'">
          <ElInput v-model="actForm.evidence" type="textarea" :rows="2" placeholder="每行一个凭证链接（截图、日志）" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="actDialog = false">取消</ElButton>
        <ElButton type="primary" :loading="acting" @click="doAct">确定</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.as-tip {
  margin-bottom: 12px;
}

.as-due {
  color: var(--el-color-danger);
}

.as-drawer {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.as-form {
  margin-top: 12px;
}
</style>

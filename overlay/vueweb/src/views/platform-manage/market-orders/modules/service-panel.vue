<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  ElButton,
  ElDrawer,
  ElEmpty,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElTable,
  ElTableColumn,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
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
import { actAdminService, fetchAdminServices, fulfilAdminService } from '@/service/api/market-admin';

/**
 * 服务工单监管（MS2 Service；第 2 波并行开发，接口按 market-admin.ts 先写）。
 * 伙伴的服务平台只在纠纷时介入：强制验收（买家长期不验收）、终止服务（已验收部分照结，未验收部分退款）。平台自营的服务（没有伙伴）由平台在这里接单、开始、提交交付。
 * 服务商品开关 service_products 关闭、或接口未就绪时显示占位。
 */
defineOptions({ name: 'MarketServicePanel' });

const loading = ref(false);
const rows = ref<Api.MarketPartner.ServiceOrder[]>([]);
const total = ref(0);
const q = reactive({ status: '', page: 1 });
const off = ref<{ feature?: string; notReady?: boolean } | null>(null);

async function load() {
  loading.value = true;
  try {
    const res = await fetchAdminServices({ status: q.status || undefined, page: q.page, per_page: 20 });
    rows.value = res.items;
    total.value = res.total;
    off.value = null;
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) off.value = { feature: f.feature || 'service_products', notReady: f.notReady };
    else handleSellerError(e, '加载服务工单失败');
  } finally {
    loading.value = false;
  }
}

const current = ref<Api.MarketPartner.ServiceOrder | null>(null);

// MS2 平台裁定只对「介入中」的工单：continue 继续履约 / accept 验收当前里程碑 / terminate 终止（定伙伴保留比例）
const ACTS: Record<string, string> = { continue: '裁定继续履约', force_accept: '强制验收当前里程碑', terminate: '终止服务' };

async function act(row: Api.MarketPartner.ServiceOrder, a: string) {
  try {
    const { value } = await ElMessageBox.prompt(`${ACTS[a]}（工单 ${row.wo_no ?? row.order_no ?? row.id}）？此操作会影响结算与退款。`, '平台裁定', {
      inputValidator: (v) => (v && v.trim() ? true : '必须写原因'),
      confirmButtonText: '确定',
      type: 'warning',
    });
    let ratioBp: number | undefined;
    if (a === 'terminate') {
      const r = await ElMessageBox.prompt('伙伴保留比例（0–100，%；其余退买家）', '终止服务', {
        inputValue: '0',
        inputValidator: (v) => (/^\d{1,3}(\.\d{1,2})?$/.test(String(v ?? '').trim()) && Number(v) <= 100 ? true : '填 0–100 的数字'),
      });
      ratioBp = Math.round(Number(r.value) * 100);
    }
    await actAdminService(row, a, { reason: value.trim(), ratio_bp: ratioBp });
    ElMessage.success('已处理');
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

const selfRun = (row: Api.MarketPartner.ServiceOrder) => Number(row.owner_partner_id ?? 0) === 0;
const currentMilestone = (row: Api.MarketPartner.ServiceOrder) => (row.milestones ?? []).find((m) => m.status === 'IN_PROGRESS');

/** 平台自营服务的履约 */
async function fulfil(row: Api.MarketPartner.ServiceOrder, a: 'accept' | 'reject' | 'start' | 'submit') {
  const no = String(row.wo_no ?? '');
  try {
    if (a === 'accept' || a === 'start') {
      await ElMessageBox.confirm(a === 'accept' ? '接单后要按里程碑交付。' : '开始后买家会看到服务进行中。', a === 'accept' ? '确认接单' : '开始服务', { type: 'info' });
      await fulfilAdminService(no, a);
    } else {
      const { value } = await ElMessageBox.prompt(a === 'reject' ? '拒单后买家全额退款。请写原因：' : `第 ${currentMilestone(row)?.no} 个里程碑完成了什么、买家怎么验收：`, a === 'reject' ? '拒单' : '提交交付', {
        inputType: 'textarea',
        inputValidator: (v) => (v && v.trim().length >= 2) || '请填写内容',
      });
      const note = String(value).trim();
      if (a === 'reject') {
        await fulfilAdminService(no, a, { reason: note });
      } else {
        let mandays: number | undefined;
        if (row.pricing_mode === 'PER_MANDAY') {
          const r = await ElMessageBox.prompt('本阶段实际人天：', '提交交付', { inputValidator: (v) => (/^\d+(\.\d)?$/.test(String(v ?? '').trim()) ? true : '填数字，最多一位小数') });
          mandays = Number(r.value);
        }
        await fulfilAdminService(no, a, { milestone_no: currentMilestone(row)?.no, deliverable: { note }, mandays });
      }
    }
    ElMessage.success('已处理');
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

onMounted(load);
</script>

<template>
  <SellerFeatureOff v-if="off" :feature="featureName(off.feature)" :not-ready="off.notReady" @retry="load" />
  <div v-else>
    <div class="ms-toolbar">
      <ElSelect v-model="q.status" clearable placeholder="全部状态" @change="(q.page = 1), load()">
        <ElOption v-for="o in optionsOf(SERVICE_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <span class="ms-toolbar__grow" />
      <ElButton :icon="Refresh" :loading="loading" @click="load" />
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" border>
      <template #empty><ElEmpty description="没有服务工单" :image-size="60" /></template>
      <ElTableColumn label="工单" width="150">
        <template #default="{ row }">{{ row.wo_no ?? row.id }}</template>
      </ElTableColumn>
      <ElTableColumn label="订单 / 行" min-width="150">
        <template #default="{ row }">{{ row.order_no ?? '—' }} / {{ row.line_no ?? '—' }}</template>
      </ElTableColumn>
      <ElTableColumn label="服务" min-width="160" show-overflow-tooltip>
        <template #default="{ row }">{{ row.product_title ?? row.title ?? '—' }}</template>
      </ElTableColumn>
      <ElTableColumn label="服务商" min-width="120">
        <template #default="{ row }">{{ selfRun(row) ? '平台自营' : (row.partner_name ?? `服务商 #${row.owner_partner_id}`) }}</template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="130">
        <template #default="{ row }"><SellerStatusTag :map="SERVICE_STATUS" :value="row.status" /></template>
      </ElTableColumn>
      <ElTableColumn label="里程碑" width="90">
        <template #default="{ row }">
          {{ (row.milestones ?? []).filter((m: any) => ['ACCEPTED', 'AUTO_ACCEPTED'].includes(m.status)).length }} / {{ row.milestones?.length ?? 0 }}
        </template>
      </ElTableColumn>
      <ElTableColumn label="创建" width="150">
        <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="200" fixed="right">
        <template #default="{ row }">
          <ElButton link type="primary" @click="current = row">详情</ElButton>
          <template v-if="selfRun(row)">
            <ElButton v-if="row.status === 'PENDING_ACCEPT'" link type="primary" @click="fulfil(row, 'accept')">接单</ElButton>
            <ElButton v-if="row.status === 'PENDING_ACCEPT'" link type="danger" @click="fulfil(row, 'reject')">拒单</ElButton>
            <ElButton v-if="row.status === 'TO_START'" link type="primary" @click="fulfil(row, 'start')">开始</ElButton>
            <ElButton v-if="row.status === 'IN_SERVICE'" link type="primary" @click="fulfil(row, 'submit')">提交交付</ElButton>
          </template>
          <template v-if="row.status === 'INTERVENING'">
            <ElButton link type="primary" @click="act(row, 'continue')">继续</ElButton>
            <ElButton link type="warning" @click="act(row, 'force_accept')">强制验收</ElButton>
            <ElButton link type="danger" @click="act(row, 'terminate')">终止</ElButton>
          </template>
        </template>
      </ElTableColumn>
    </ElTable>
    <div class="ms-pager">
      <ElPagination v-model:current-page="q.page" :total="total" :page-size="20" layout="total, prev, pager, next" @current-change="load" />
    </div>
    <ElDrawer :model-value="!!current" title="服务工单详情" size="560px" @close="current = null">
      <template v-if="current">
        <p class="ms-sub">委托单：{{ current.delegation_id ?? '未生成' }} · 接单截止 {{ formatDateTime(current.accept_due_at) }}</p>
        <ElTable :data="current.milestones ?? []" size="small" border>
          <ElTableColumn label="#" prop="no" width="50" />
          <ElTableColumn label="里程碑" prop="name" min-width="120" />
          <ElTableColumn label="金额" width="110">
            <template #default="{ row }">{{ formatCents(row.amount_cents ?? row.pay_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }"><SellerStatusTag :map="MILESTONE_STATUS" :value="row.status" /></template>
          </ElTableColumn>
          <ElTableColumn label="验收 / 自动验收" width="150">
            <template #default="{ row }">{{ formatDateTime(row.accepted_at ?? row.auto_accept_at) }}</template>
          </ElTableColumn>
        </ElTable>
      </template>
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;
</style>

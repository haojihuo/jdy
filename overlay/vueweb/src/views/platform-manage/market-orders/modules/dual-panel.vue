<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import {
  ElButton,
  ElEmpty,
  ElMessage,
  ElMessageBox,
  ElPagination,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElOption,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatDateTime } from '@/components/billing/billing-format';
import { handleSellerError } from '@/components/market-seller';
import { DUAL_ACTION_NAMES, approveDualReview, fetchDualReviews, rejectDualReview } from '@/service/api/market-admin';

/**
 * 双人审核待办（MA mkt_dual_reviews；契约 §7.7）。
 * 市场的补发 / 撤销授权、强制下架 / 召回、先行赔付都由一位平台管理员发起，必须另一位管理员在这里批准才执行；
 * 本人批准后端回 409 DUAL_REVIEW_REQUIRED（这里不在前端预判「是不是本人」，以后端为准，避免拿不到当前用户 id 时误挡）。
 * 「只看本页相关的几类」由后端 actions 参数过滤（MKI 补），分页总数准确。
 */
defineOptions({ name: 'MarketDualPanel' });

const props = withDefaults(defineProps<{ actions?: string[] }>(), { actions: () => [] });
const emit = defineEmits<{ changed: [] }>();

const ACTION_NAMES: Record<string, string> = DUAL_ACTION_NAMES;
const STATUS: Record<string, { label: string; type: 'warning' | 'success' | 'info' | 'danger' | 'primary' }> = {
  PENDING: { label: '待审批', type: 'warning' },
  APPROVED: { label: '已批准', type: 'success' },
  EXECUTED: { label: '已执行', type: 'success' },
  REJECTED: { label: '已驳回', type: 'info' },
  FAILED: { label: '执行失败', type: 'danger' },
};

const loading = ref(false);
const rows = ref<Api.MarketAdmin.DualReview[]>([]);
const total = ref(0);
const page = ref(1);
const status = ref('PENDING');
const action = ref('');

async function load() {
  loading.value = true;
  try {
    const res = await fetchDualReviews({
      status: status.value,
      action: action.value || undefined,
      actions: props.actions.length ? props.actions : undefined,
      page: page.value,
      per_page: 20,
    });
    rows.value = res.items;
    total.value = res.total;
  } catch (e) {
    handleSellerError(e, '加载双人审核失败');
  } finally {
    loading.value = false;
  }
}

function describe(r: Api.MarketAdmin.DualReview): string {
  const p = (r.payload ?? {}) as Record<string, any>;
  const parts: string[] = [];
  if (p.company_id) parts.push(`企业 ${p.company_id}`);
  if (p.product_id) parts.push(`商品 ${p.product_id}`);
  if (p.license_id) parts.push(`授权 ${p.license_id}`);
  if (p.version_id) parts.push(`版本 ${p.version_id}`);
  if (p.order_no) parts.push(`订单 ${p.order_no}`);
  if (p.type) parts.push(`类型 ${p.type}`);
  return parts.join(' · ') || `${r.target_type ?? ''} ${r.target_id ?? ''}`;
}

async function approve(r: Api.MarketAdmin.DualReview) {
  try {
    const { value } = await ElMessageBox.prompt(`批准「${ACTION_NAMES[String(r.action)] ?? r.action}」？批准后立即执行。`, '批准', {
      inputPlaceholder: '审批意见（可选）',
      confirmButtonText: '批准并执行',
    });
    await approveDualReview(r.id, value || undefined);
    ElMessage.success('已批准');
    emit('changed');
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '批准失败');
  }
}

async function reject(r: Api.MarketAdmin.DualReview) {
  try {
    const { value } = await ElMessageBox.prompt('请写驳回原因', '驳回', {
      inputValidator: (v) => (v && v.trim() ? true : '必须写原因'),
      confirmButtonText: '驳回',
    });
    await rejectDualReview(r.id, value);
    ElMessage.success('已驳回');
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '驳回失败');
  }
}

watch([status, action], () => {
  page.value = 1;
  load();
});
onMounted(load);
defineExpose({ load });
</script>

<template>
  <div>
    <div class="ms-toolbar">
      <ElRadioGroup v-model="status" size="small">
        <ElRadioButton value="PENDING">待审批</ElRadioButton>
        <ElRadioButton value="EXECUTED">已执行</ElRadioButton>
        <ElRadioButton value="REJECTED">已驳回</ElRadioButton>
      </ElRadioGroup>
      <ElSelect v-model="action" clearable placeholder="全部类型" size="small">
        <ElOption v-for="a in actions.length ? actions : Object.keys(ACTION_NAMES)" :key="a" :value="a" :label="ACTION_NAMES[a] ?? a" />
      </ElSelect>
      <span class="ms-toolbar__grow" />
      <ElButton :icon="Refresh" size="small" :loading="loading" @click="load">刷新</ElButton>
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" border>
      <template #empty><ElEmpty description="没有待办" :image-size="60" /></template>
      <ElTableColumn label="#" prop="id" width="70" />
      <ElTableColumn label="操作" width="130">
        <template #default="{ row }">{{ ACTION_NAMES[String(row.action ?? row.kind)] ?? row.action }}</template>
      </ElTableColumn>
      <ElTableColumn label="对象" min-width="200">
        <template #default="{ row }">{{ describe(row) }}</template>
      </ElTableColumn>
      <ElTableColumn label="原因" prop="reason" min-width="200" show-overflow-tooltip />
      <ElTableColumn label="发起人" width="90" prop="requested_by" />
      <ElTableColumn label="发起时间" width="150">
        <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="100">
        <template #default="{ row }">
          <ElTag :type="STATUS[row.status]?.type ?? 'info'" size="small">{{ STATUS[row.status]?.label ?? row.status }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="审批" width="150" fixed="right">
        <template #default="{ row }">
          <template v-if="row.status === 'PENDING'">
            <ElButton link type="primary" @click="approve(row)">批准</ElButton>
            <ElButton link type="danger" @click="reject(row)">驳回</ElButton>
          </template>
          <span v-else class="ms-sub">{{ row.reviewed_by ? `审批人 ${row.reviewed_by}` : '—' }}</span>
        </template>
      </ElTableColumn>
    </ElTable>
    <div class="ms-pager">
      <ElPagination v-model:current-page="page" :total="total" :page-size="20" layout="total, prev, pager, next" @current-change="load" />
    </div>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;
</style>

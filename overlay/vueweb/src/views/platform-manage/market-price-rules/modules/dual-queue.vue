<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElButton, ElEmpty, ElMessage, ElMessageBox, ElTable, ElTableColumn, ElTag, ElTooltip, vLoading } from 'element-plus';
import { formatDateTime } from '@/components/billing/billing-format';
import { SellerFeatureOff, featureName, handleSellerError, isFeatureOff } from '@/components/market-seller';
import { DUAL_ACTION_NAMES, approveDualReview, fetchDualReviews, rejectDualReview } from '@/service/api/market-admin';
import { useAuthStore } from '@/store/modules/auth';

/**
 * 双人审核待办（契约 §7.7：定价规则发布、单品特批 L6 破锁、策展补贴等，发起人 ≠ 审核人）。
 * 统一走 MA 的 /market/admin/dual-reviews；按 action 前缀由后端过滤（MKI：实际 action 见 market-admin.ts DUAL_ACTION_NAMES）。
 * 本人发起的单子不给「通过」按钮并提示（后端同样会回 409 DUAL_REVIEW_REQUIRED）。
 */
defineOptions({ name: 'MarketDualQueue' });

const props = withDefaults(defineProps<{ kindPrefixes?: string[]; title?: string }>(), { kindPrefixes: () => [], title: '双人审核待办' });
const emit = defineEmits<{ changed: [] }>();

// 定价规则的发布 / 回滚 / L6 特批都落成 PRICE_RULE_PUBLISH（回滚 = 起草旧版本内容再发布）
const KIND_NAMES: Record<string, string> = DUAL_ACTION_NAMES;

const authStore = useAuthStore();
const me = computed(() => Number(authStore.userInfo.userId || 0));

const loading = ref(false);
const rows = ref<Api.MarketAdmin.DualReview[]>([]);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function load() {
  loading.value = true;
  try {
    const res = await fetchDualReviews({ status: 'PENDING', per_page: 100, prefix: props.kindPrefixes.length ? props.kindPrefixes : undefined });
    rows.value = res.items;
    off.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) off.value = f;
    else handleSellerError(e, '加载待办失败');
  } finally {
    loading.value = false;
  }
}

function mine(r: Api.MarketAdmin.DualReview) {
  return Boolean(me.value) && Number(r.requested_by) === me.value;
}

async function approve(r: Api.MarketAdmin.DualReview) {
  try {
    await ElMessageBox.confirm(`确认通过「${KIND_NAMES[r.kind] ?? r.kind}」？通过后立即执行。`, '审批', { type: 'warning' });
    await approveDualReview(r.id);
    ElMessage.success('已通过并执行');
    load();
    emit('changed');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '审批失败');
  }
}

async function reject(r: Api.MarketAdmin.DualReview) {
  try {
    const { value } = await ElMessageBox.prompt('驳回原因', '驳回', { inputValidator: (v) => Boolean(v && v.trim()) || '请填写原因' });
    await rejectDualReview(r.id, value.trim());
    ElMessage.success('已驳回');
    load();
    emit('changed');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '驳回失败');
  }
}

function payloadText(p: unknown) {
  if (!p) return '';
  const s = JSON.stringify(p);
  return s.length > 160 ? `${s.slice(0, 160)}…` : s;
}

onMounted(load);
defineExpose({ load });
</script>

<template>
  <div class="pp-card">
    <div class="pp-card__head">
      <h3 class="pp-card__title">{{ title }} <small>发起人不能审批自己发起的操作</small></h3>
      <ElButton size="small" :loading="loading" @click="load">刷新</ElButton>
    </div>
    <SellerFeatureOff v-if="off.off" :feature="featureName(off.feature) || '双人审核'" :not-ready="off.notReady" @retry="load" />
    <ElEmpty v-else-if="!loading && !rows.length" description="没有待审批的操作" :image-size="60" />
    <ElTable v-else v-loading="loading" :data="rows" size="small" border>
      <ElTableColumn label="操作" min-width="150">
        <template #default="{ row }">{{ KIND_NAMES[row.kind] ?? row.kind }}</template>
      </ElTableColumn>
      <ElTableColumn label="对象" min-width="140">
        <template #default="{ row }">{{ row.target_type }} #{{ row.target_id }}</template>
      </ElTableColumn>
      <ElTableColumn label="原因" min-width="180" prop="reason" />
      <ElTableColumn label="内容" min-width="200">
        <template #default="{ row }">
          <ElTooltip :content="JSON.stringify(row.payload ?? {})" placement="top" :show-after="300">
            <span class="ms-mono">{{ payloadText(row.payload) }}</span>
          </ElTooltip>
        </template>
      </ElTableColumn>
      <ElTableColumn label="发起" width="150">
        <template #default="{ row }">
          {{ row.requested_by }} <ElTag v-if="mine(row)" size="small" type="info">我</ElTag>
          <div class="ms-sub">{{ formatDateTime(row.created_at) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="审批" width="150" fixed="right">
        <template #default="{ row }">
          <ElTooltip v-if="mine(row)" content="这是你发起的，请另一位平台管理员审批">
            <span class="ms-sub">等待他人审批</span>
          </ElTooltip>
          <template v-else>
            <ElButton link type="primary" @click="approve(row)">通过</ElButton>
            <ElButton link type="danger" @click="reject(row)">驳回</ElButton>
          </template>
        </template>
      </ElTableColumn>
    </ElTable>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;
</style>

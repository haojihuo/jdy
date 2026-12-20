<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDrawer,
  ElEmpty,
  ElMessageBox,
  ElMessage,
  ElSkeleton,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { formatDateTime } from '@/components/billing/billing-format';
import { ReviewStages, ScanReport, SellerStatusTag, VERSION_STATUS, handleSellerError, isFeatureOff } from '@/components/market-seller';
import { TenantDiff } from '@/components/tenant-diff';
import type { DiffData, DiffNode } from '@/components/tenant-diff';
import { fetchPartnerVersionDiff, fetchPartnerVersions, withdrawPartnerVersion } from '@/service/api/market-partner';

/**
 * 某个商品的版本、审核进度与差异（M2 §2.4、§2.5；共享差异组件 components/tenant-diff）。
 * - 审核中的版本展示各阶段（机审 → 试装 → 升级演练 → 查重 → 人审 → 签名）；
 * - 驳回原因 + 定位用扫描报告组件显示，一键「修改并重提」= 回到打包向导重新打包；
 * - 「与上一版差异」打开抽屉，用 TenantDiff 显示 kit DiffBuilder 结果；小 / 大版本与 diff_score 一并展示。
 */
defineOptions({ name: 'MarketWorksProductVersions' });

const props = defineProps<{ productId: number | null; readonly?: boolean }>();
const emit = defineEmits<{ resubmit: [] }>();

const loading = ref(false);
const off = ref(false);
const versions = ref<Api.MarketPartner.Version[]>([]);

const REVIEWING = ['PACKAGING', 'MACHINE_REVIEW', 'SMOKE_INSTALL', 'UPGRADE_DRILL', 'MANUAL_REVIEW', 'APPROVED', 'SIGNING'];

async function load() {
  if (!props.productId) {
    versions.value = [];
    return;
  }
  loading.value = true;
  off.value = false;
  try {
    versions.value = await fetchPartnerVersions(props.productId);
  } catch (e) {
    versions.value = [];
    if (isFeatureOff(e).off) off.value = true;
    else handleSellerError(e, '读取版本失败');
  } finally {
    loading.value = false;
  }
}

watch(() => props.productId, load, { immediate: true });

const current = computed(() => versions.value.find((v) => REVIEWING.includes(v.review_status) || v.review_status === 'REJECTED') ?? null);

function locateItems(v: Api.MarketPartner.Version) {
  const list = Array.isArray(v.reject_locate) ? v.reject_locate : [];
  const stageIssues = (v.stages ?? []).flatMap((s) => (Array.isArray(s.issues) ? s.issues : []));
  return [...list.map((x) => ({ level: 'error', code: String(x.code ?? 'REJECTED'), ...x })), ...stageIssues];
}

async function withdraw(v: Api.MarketPartner.Version) {
  if (!props.productId) return;
  try {
    await ElMessageBox.confirm(`撤回版本 ${v.version} 的审核？撤回后可修改再提。`, '撤回审核', { type: 'warning' });
  } catch {
    return;
  }
  try {
    await withdrawPartnerVersion(props.productId, v.id);
    ElMessage.success('已撤回');
    load();
  } catch (e) {
    handleSellerError(e, '撤回失败');
  }
}

// ---- 差异抽屉 ----
const diffOpen = ref(false);
const diffLoading = ref(false);
const diff = ref<DiffData | null>(null);
const diffVersion = ref<Api.MarketPartner.Version | null>(null);

async function openDiff(v: Api.MarketPartner.Version) {
  if (!props.productId) return;
  diffVersion.value = v;
  diffOpen.value = true;
  diffLoading.value = true;
  diff.value = null;
  try {
    const d = await fetchPartnerVersionDiff(props.productId, v.id);
    diff.value = { ...d, tree: Array.isArray(d?.tree) ? d.tree : [] };
  } catch (e) {
    handleSellerError(e, '读取差异失败');
  } finally {
    diffLoading.value = false;
  }
}

/** 节点明细：差异接口按 node 参数返回单个节点的属性变更（没有就只看节点自带 before / after） */
async function loadDetail(n: DiffNode) {
  if (!props.productId || !diffVersion.value) return null;
  return fetchPartnerVersionDiff(props.productId, diffVersion.value.id, { node: n.key });
}

defineExpose({ reload: load });
</script>

<template>
  <div class="pv">
    <ElSkeleton v-if="loading" :rows="5" animated />
    <ElAlert v-else-if="off" type="info" :closable="false" show-icon title="版本与审核暂不可用（接口联调中）" />
    <ElEmpty v-else-if="!versions.length" :image-size="64" description="还没有版本：打包成功后建版本并提审" />
    <template v-else>
      <div v-if="current" class="pv-current">
        <div class="pv-current__head">
          <b>版本 {{ current.version }}</b>
          <SellerStatusTag :map="VERSION_STATUS" :value="current.review_status" />
          <ElTag v-if="current.is_major !== null && current.is_major !== undefined" size="small" :type="current.is_major ? 'warning' : 'info'">
            {{ current.is_major ? '大版本 · 全流程' : '小版本 · 人审只看差异' }}
          </ElTag>
        </div>
        <ReviewStages :stages="current.stages" :review-status="current.review_status" :is-first="versions.length <= 1" />
        <template v-if="current.review_status === 'REJECTED'">
          <ElAlert type="error" :closable="false" show-icon :title="`驳回原因：${current.reject_reason || '见下方定位'}`" class="pv-reject" />
          <ScanReport v-if="locateItems(current).length" :report="locateItems(current)" max-height="300" />
          <div class="pv-actions">
            <ElButton type="primary" :disabled="readonly" @click="emit('resubmit')">修改并重提</ElButton>
          </div>
        </template>
      </div>

      <ElTable :data="versions" size="small" class="pv-table">
        <ElTableColumn label="版本" width="100" prop="version" />
        <ElTableColumn label="状态" width="120">
          <template #default="{ row }"><SellerStatusTag :map="VERSION_STATUS" :value="row.review_status" /></template>
        </ElTableColumn>
        <ElTableColumn label="级别" width="120">
          <template #default="{ row }">
            <span v-if="row.is_major === true">大版本</span>
            <span v-else-if="row.is_major === false">小版本</span>
            <span v-else class="ms-sub">—</span>
            <span v-if="row.diff_score !== null && row.diff_score !== undefined" class="ms-sub">（{{ Math.round(row.diff_score * 100) }}%）</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="更新日志" min-width="220" show-overflow-tooltip prop="changelog" />
        <ElTableColumn label="发布 / 创建" width="150">
          <template #default="{ row }">{{ formatDateTime(row.released_at || row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="180" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="openDiff(row)">与上一版差异</ElButton>
            <ElButton v-if="REVIEWING.includes(row.review_status) && row.review_status !== 'APPROVED'" link type="warning" :disabled="readonly" @click="withdraw(row)">
              撤回
            </ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </template>

    <ElDrawer v-model="diffOpen" :title="`版本 ${diffVersion?.version ?? ''} 与上一版的差异`" size="80%" destroy-on-close>
      <ElSkeleton v-if="diffLoading" :rows="8" animated />
      <template v-else>
        <ElAlert
          v-if="diff && (diff.diff_score !== undefined || diff.is_major !== undefined)"
          :type="diff.is_major ? 'warning' : 'info'"
          :closable="false"
          show-icon
          :title="`${diff.is_major ? '大版本' : '小版本'}${diff.diff_score !== undefined ? ` · 结构差异 ${Math.round(Number(diff.diff_score) * 100)}%` : ''}`"
          :description="diff.reason || '结构差异 ≥ 15%、新增外联 / 权限 / 依赖、定价模式或来源变化都算大版本'"
          class="pv-reject"
        />
        <TenantDiff :diff="diff" :load-detail="loadDetail" height="calc(100vh - 220px)" />
      </template>
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.pv-current {
  padding: 14px 16px;
  margin-bottom: 14px;
  border-radius: 10px;
  background: var(--el-fill-color-lighter);

  &__head {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 14px;
  }
}

.pv-reject {
  margin: 12px 0 8px;
}

.pv-actions {
  display: flex;
  justify-content: flex-end;
  margin-top: 10px;
}
</style>

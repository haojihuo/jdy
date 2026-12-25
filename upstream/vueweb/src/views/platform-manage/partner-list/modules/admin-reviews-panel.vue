<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElCard, ElMessage, ElMessageBox, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { formatDate } from '@/components/billing/billing-format';
import { handlePartnerError } from '@/components/partner';
import { approveOutcome } from '@/components/partner/approve-outcome';
import { approveAdminReview, fetchAdminReviewQueue, rejectAdminReview } from '@/service/api/partner-core';
import type { ReviewPostStatus } from '@/service/api/partner-core';

/**
 * Y：平台全部待审单 + 资金审核岗在岗提示。
 * 伙伴详情里只列挂在身份上的审核单；钱包退回、退出保证金退回、违约账单执行后撤销等不挂身份的单在这里处理。
 * 资金审核岗（默认 PARTNER_REVIEW）不足 2 人时顶部给出明确提示：否则这类操作一律被拒却看不出原因。
 */
defineOptions({ name: 'PartnerAdminReviewsPanel' });

const ACTION_LABELS: Record<string, string> = {
  FORCE_EXIT: '强制退出',
  EXPEL: '清退',
  FLAG_ON: '打上限制标记',
  DEACTIVATE: '停用伙伴',
  UNFLAG: '解除限制标记',
  WALLET_REFUND: '钱包退回企业余额',
  DEPOSIT_REFUND: '退出保证金退回',
  PENALTY_REVERSE: '违约账单执行后撤销（原路退回）',
  ROLE_FORCE_CAPS: '强制发布角色能力',
  SANDBOX_DESTROY: '销毁沙箱',
  SCORE_RULE: '修改处罚规则',
  SCORE_SETTINGS: '修改评分设置',
};
const MONEY = ['WALLET_REFUND', 'DEPOSIT_REFUND', 'PENALTY_REVERSE'];

const loading = ref(false);
const items = ref<Api.PartnerCore.PendingReview[]>([]);
const post = ref<ReviewPostStatus | null>(null);
const busy = ref<number | null>(null);

const postWarning = computed(() => (post.value && post.value.enforced && !post.value.enough ? post.value.message : null));

function label(a: string) {
  return ACTION_LABELS[a] ?? a;
}

/** 冻结、清退都是「打上标记」，按标记说清楚是哪一种 */
function reviewLabel(r: Api.PartnerCore.PendingReview) {
  const flag = String(r.payload?.flag ?? '');
  if (r.action === 'FLAG_ON') return ({ PLATFORM_FROZEN: '冻结伙伴', EXPELLED: '打上清退标记' } as Record<string, string>)[flag] ?? label(r.action);
  if (r.action === 'UNFLAG' && flag === 'PLATFORM_FROZEN') return '解除冻结';
  return label(r.action);
}

function isMoney(r: Api.PartnerCore.PendingReview) {
  return MONEY.includes(r.action) || (r.action === 'FORCE_EXIT' && r.payload?.reason_type === 'PLATFORM');
}

function target(r: Api.PartnerCore.PendingReview) {
  const raw = r as unknown as Record<string, unknown>;
  return `${String(raw.target_type ?? '')} ${String(raw.target_id ?? '')}`.trim() || '-';
}

async function load() {
  loading.value = true;
  try {
    const res = await fetchAdminReviewQueue();
    items.value = res.items;
    post.value = res.reviewPost;
  } catch (e) {
    handlePartnerError(e, '加载待审单失败');
  } finally {
    loading.value = false;
  }
}

function approveMessage(res: unknown) {
  const o = approveOutcome(res, '已通过');
  return { type: o.type, message: o.text, duration: o.type === 'success' ? 3000 : 6000 };
}

async function approve(r: Api.PartnerCore.PendingReview) {
  try {
    await ElMessageBox.confirm(`确认通过「${reviewLabel(r)}」？通过后立即执行。`, '复核通过', { type: 'warning' });
  } catch {
    return;
  }
  busy.value = r.id;
  try {
    ElMessage(approveMessage(await approveAdminReview(r.id)));
    await load();
  } catch (e) {
    handlePartnerError(e, '复核失败');
  } finally {
    busy.value = null;
  }
}

async function reject(r: Api.PartnerCore.PendingReview) {
  let reason = '';
  try {
    const res = await ElMessageBox.prompt('请填写驳回原因', '驳回', {
      inputValidator: (v: string) => (v && v.trim() ? true : '请填写原因'),
    });
    reason = (res as { value: string }).value.trim();
  } catch {
    return;
  }
  busy.value = r.id;
  try {
    await rejectAdminReview(r.id, reason);
    ElMessage.success('已驳回');
    await load();
  } catch (e) {
    handlePartnerError(e, '驳回失败');
  } finally {
    busy.value = null;
  }
}

onMounted(load);
defineExpose({ load });
</script>

<template>
  <div class="ar-panel">
    <ElAlert v-if="postWarning" type="error" :closable="false" show-icon class="mb-12px" title="资金审核岗人数不足">
      <template #default>{{ postWarning }}</template>
    </ElAlert>
    <ElCard v-if="items.length" class="card-wrapper mb-12px" shadow="never">
      <div class="ar-head">
        <strong>待复核的平台操作（{{ items.length }}）</strong>
        <ElButton link :loading="loading" @click="load">刷新</ElButton>
      </div>
      <ElTable :data="items" size="small" stripe>
        <ElTableColumn label="动作" min-width="180">
          <template #default="{ row }">
            {{ reviewLabel(row) }}
            <ElTag v-if="isMoney(row)" type="warning" size="small" class="ml-4px">资金</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="对象" min-width="140">
          <template #default="{ row }">{{ target(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="原因" prop="reason" min-width="220" show-overflow-tooltip />
        <ElTableColumn label="发起人" width="90">
          <template #default="{ row }">{{ row.initiator_id ? row.initiator_id : '系统' }}</template>
        </ElTableColumn>
        <ElTableColumn label="发起时间" width="120">
          <template #default="{ row }">{{ formatDate(row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="130" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" :loading="busy === row.id" @click="approve(row)">通过</ElButton>
            <ElButton link type="danger" :disabled="busy === row.id" @click="reject(row)">驳回</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>
  </div>
</template>

<style scoped lang="scss">
.ar-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}
</style>

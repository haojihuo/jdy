<script setup lang="ts" generic="T extends BillingReviewable & { amount_cents: number }">
import { ElButton, ElTable, ElTableColumn, ElTag, ElTooltip } from 'element-plus';
import type { BillingReviewable } from '@/service/api/billing-admin';
import { REVIEW_STATUS, formatCents, formatTime, statusMeta } from '@/service/api/billing-admin';

/**
 * 双人审核单据的通用表格（调账、后台入账、退款共用）。
 *
 * 双人规则（契约 §5.4 / §6）：发起人和审批人必须不同。这里把「自己发起的单」的「通过」按钮置灰并说明原因；
 * 只是少一次无效请求，真正的拦截在 billing-service（同一个人调 approve 会被拒）。
 * 驳回不受限制：发起人发现填错了，可以自己驳回（相当于撤回）。
 */
defineOptions({ name: 'BillingReviewTable' });

defineProps<{
  rows: T[];
  loading: boolean;
  /** 当前登录人 ID，用来判断是不是自己发起的 */
  currentUserId: string;
  /** 正在处理的单据 id，按钮转圈 */
  busyId: number | null;
}>();

defineEmits<{
  approve: [row: T];
  reject: [row: T];
}>();

defineSlots<{
  extra?: (props: { row: T }) => unknown;
}>();

function isMine(row: BillingReviewable, uid: string) {
  return row.initiator_id !== null && row.initiator_id !== undefined && String(row.initiator_id) === uid && uid !== '';
}

function signedAmount(cents: number) {
  return cents < 0 ? `-${formatCents(Math.abs(cents))}` : formatCents(cents);
}
</script>

<template>
  <ElTable v-loading="loading" :data="rows" border stripe empty-text="暂无记录">
    <ElTableColumn label="单号" width="90">
      <template #default="{ row }">#{{ row.id }}</template>
    </ElTableColumn>
    <ElTableColumn label="企业" min-width="160">
      <template #default="{ row }">
        <div>{{ row.company_name || '-' }}</div>
        <div class="muted">ID {{ row.company_id }}</div>
      </template>
    </ElTableColumn>
    <ElTableColumn label="金额" width="130" align="right">
      <template #default="{ row }">
        <span class="money" :class="{ negative: row.amount_cents < 0 }">{{ signedAmount(row.amount_cents) }}</span>
      </template>
    </ElTableColumn>
    <ElTableColumn label="内容" min-width="140" show-overflow-tooltip>
      <template #default="{ row }">
        <slot name="extra" :row="row">-</slot>
      </template>
    </ElTableColumn>
    <ElTableColumn label="原因" min-width="160" show-overflow-tooltip>
      <template #default="{ row }">{{ row.reason || '-' }}</template>
    </ElTableColumn>
    <ElTableColumn label="发起" min-width="150">
      <template #default="{ row }">
        <div>
          {{ row.initiator_name || row.initiator_id || '-' }}
          <ElTag v-if="isMine(row, currentUserId)" size="small" type="primary" effect="plain" class="ml-4px">我</ElTag>
        </div>
        <div class="muted">{{ formatTime(row.created_at) }}</div>
      </template>
    </ElTableColumn>
    <ElTableColumn label="状态" width="90" align="center">
      <template #default="{ row }">
        <ElTag size="small" :type="statusMeta(REVIEW_STATUS, row.status).type">{{ statusMeta(REVIEW_STATUS, row.status).text }}</ElTag>
      </template>
    </ElTableColumn>
    <ElTableColumn label="审核" min-width="150">
      <template #default="{ row }">
        <template v-if="row.status !== 'PENDING'">
          <div>{{ row.approver_name || row.approver_id || '-' }}</div>
          <div class="muted">{{ formatTime(row.reviewed_at) }}</div>
          <div v-if="row.reject_reason" class="muted reject">驳回：{{ row.reject_reason }}</div>
        </template>
        <span v-else class="muted">-</span>
      </template>
    </ElTableColumn>
    <ElTableColumn label="操作" width="130" fixed="right">
      <template #default="{ row }">
        <template v-if="row.status === 'PENDING'">
          <ElTooltip :disabled="!isMine(row, currentUserId)" content="发起人不能审批自己的申请，请由另一位平台管理员审核" placement="top">
            <span>
              <ElButton
                link
                type="primary"
                :disabled="isMine(row, currentUserId)"
                :loading="busyId === row.id"
                @click="$emit('approve', row)"
              >
                通过
              </ElButton>
            </span>
          </ElTooltip>
          <ElButton link type="danger" :disabled="busyId === row.id" @click="$emit('reject', row)">驳回</ElButton>
        </template>
        <span v-else class="muted">-</span>
      </template>
    </ElTableColumn>
  </ElTable>
</template>

<style scoped>
.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.money {
  font-variant-numeric: tabular-nums;
  font-weight: 600;
  color: var(--el-color-success);
}

.money.negative {
  color: var(--el-color-danger);
}

.reject {
  color: var(--el-color-danger);
}
</style>

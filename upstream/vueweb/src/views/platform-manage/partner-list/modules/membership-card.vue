<script setup lang="ts">
import { computed } from 'vue';
import { ElButton, ElDescriptions, ElDescriptionsItem, ElTag } from 'element-plus';
import { formatDate } from '@/components/billing/billing-format';
import { MEMBERSHIP_OPS, PartnerEntitlementTable, PartnerStatusTag } from '@/components/partner';
import type { OpAction } from './types';

/**
 * 伙伴详情 · 一个身份一张卡：角色 / 档位、状态与标记、关键日期、能力数、权益用量，以及按当前状态可做的平台操作。
 * 按钮只按 MEMBERSHIP_OPS.allowed 做前端过滤（少点无效按钮）；真正的状态校验在服务端（STATE_CONFLICT）。
 */
defineOptions({ name: 'PartnerMembershipCard' });

const props = defineProps<{ membership: Api.PartnerCore.Membership }>();
const emit = defineEmits<{ op: [action: OpAction] }>();

const m = computed(() => props.membership);
const frozen = computed(() => m.value.flags.includes('PLATFORM_FROZEN'));
const expelled = computed(() => m.value.flags.includes('EXPELLED'));

const ops = computed(() =>
  (Object.keys(MEMBERSHIP_OPS) as Api.PartnerCore.MembershipOp[])
    .filter((op) => MEMBERSHIP_OPS[op].allowed.includes(m.value.status))
    // 冻结 / 解冻按标记二选一显示
    .filter((op) => (op === 'freeze' ? !frozen.value : op === 'unfreeze' ? frozen.value : true))
    .map((op) => ({ op, ...MEMBERSHIP_OPS[op] })),
);

const canExpel = computed(() => !expelled.value && !['EXITED', 'REJECTED', 'WITHDRAWN'].includes(m.value.status));
const terminal = computed(() => ['EXITED', 'REJECTED', 'WITHDRAWN'].includes(m.value.status));
</script>

<template>
  <div class="ms-card">
    <div class="ms-card__head">
      <div class="ms-card__title">
        <strong>{{ m.role_type_name }}</strong>
        <span v-if="m.plan_name" class="ms-card__plan">{{ m.plan_name }}</span>
        <PartnerStatusTag :status="m.status" :flags="m.flags" size="default" />
      </div>
      <span class="muted">身份 #{{ m.id }}</span>
    </div>

    <ElDescriptions :column="3" size="small" border class="mt-10px">
      <ElDescriptionsItem label="申请">{{ formatDate(m.applied_at) }}</ElDescriptionsItem>
      <ElDescriptionsItem label="生效">{{ formatDate(m.activated_at) }}</ElDescriptionsItem>
      <ElDescriptionsItem label="到期">{{ formatDate(m.expires_at) }}</ElDescriptionsItem>
      <ElDescriptionsItem label="宽限至">{{ formatDate(m.grace_ends_at) }}</ElDescriptionsItem>
      <ElDescriptionsItem label="暂停至">{{ formatDate(m.suspend_ends_at) }}</ElDescriptionsItem>
      <ElDescriptionsItem label="自动续费">
        <ElTag v-if="m.auto_renew !== undefined" size="small" :type="m.auto_renew ? 'success' : 'info'">
          {{ m.auto_renew ? '开' : '关' }}
        </ElTag>
        <span v-else>—</span>
      </ElDescriptionsItem>
      <ElDescriptionsItem label="能力">{{ m.capabilities.length }} 项</ElDescriptionsItem>
      <ElDescriptionsItem label="待生效变更">
        <template v-if="m.pending_change">
          {{ m.pending_change.type }} → {{ m.pending_change.to_plan_name || m.pending_change.to_plan_code || '—' }}
          <span class="muted">{{ formatDate(m.pending_change.effective_at) }}</span>
        </template>
        <span v-else>—</span>
      </ElDescriptionsItem>
      <ElDescriptionsItem label="状态原因">{{ m.status_reason || '—' }}</ElDescriptionsItem>
    </ElDescriptions>

    <PartnerEntitlementTable v-if="m.entitlements?.length" :usage="m.entitlements" class="mt-12px" />

    <div v-if="!terminal" class="ms-card__ops">
      <ElButton
        v-for="o in ops"
        :key="o.op"
        size="small"
        :type="o.danger ? 'danger' : 'default'"
        :plain="o.danger"
        @click="emit('op', o.op)"
      >
        {{ o.label }}<span v-if="o.dual" class="dual">双人</span>
      </ElButton>
      <ElButton size="small" @click="emit('op', 'flag')">手动标记</ElButton>
      <ElButton v-if="canExpel" size="small" type="danger" @click="emit('op', 'expel')">
        清退<span class="dual">双人</span>
      </ElButton>
    </div>
  </div>
</template>

<style scoped>
.ms-card {
  padding: 14px 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-bg-color);
}

.ms-card + .ms-card {
  margin-top: 12px;
}

.ms-card__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.ms-card__title {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.ms-card__title strong {
  font-size: 15px;
  color: var(--el-text-color-primary);
}

.ms-card__plan {
  color: var(--el-text-color-regular);
}

.ms-card__ops {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 12px;
}

.ms-card__ops :deep(.el-button + .el-button) {
  margin-left: 0;
}

.dual {
  margin-left: 4px;
  padding: 0 4px;
  border-radius: 4px;
  font-size: 11px;
  background: var(--el-fill-color);
  color: var(--el-text-color-secondary);
}

.muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>

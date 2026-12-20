<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElCard, ElMessage, ElMessageBox, ElTag, ElTooltip } from 'element-plus';
import ReviewDiff from './review-diff.vue';
import {
  type ReviewAction,
  type ReviewApi,
  type ReviewChange,
  formatTime,
  requesterLabel,
  reviewErrorMessage,
  reviewerLabel,
  statusMeta,
} from './review-model';

/**
 * 通用双审组件：一张待审卡（product/admin-handoff/X4-双审组件.md §2）。
 * 复核通过：自己提交的置灰；拒绝：必须写原因（自己的没有拒绝、只有撤回）；所有动作先确认。
 */
const props = defineProps<{ change: ReviewChange; api: ReviewApi; busy?: boolean }>();
const emit = defineEmits<{ done: [action: ReviewAction, updated: ReviewChange] }>();

const working = ref<ReviewAction | null>(null);

async function run(action: ReviewAction, fn: () => Promise<ReviewChange>, okText: string) {
  working.value = action;
  try {
    const updated = await fn();
    ElMessage.success(okText);
    emit('done', action, updated);
  } catch (e) {
    ElMessage.error(reviewErrorMessage(e, '操作失败'));
  } finally {
    working.value = null;
  }
}

function cancelled(e: unknown) {
  return e === 'cancel' || e === 'close';
}

async function approve() {
  let note = '';
  try {
    const r = await ElMessageBox.prompt(props.change.effect ?? '复核通过后立即生效。', `复核通过：${props.change.title}`, {
      inputPlaceholder: '复核备注（可选）',
      confirmButtonText: '复核通过',
      cancelButtonText: '取消',
      inputValidator: (v: string) => ((v ?? '').length <= 500 ? true : '不超过 500 字'),
    });
    note = (r.value ?? '').trim();
  } catch (e) {
    if (cancelled(e)) return;
    throw e;
  }
  await run('approve', () => props.api.approve(props.change.id, note || undefined), '已复核通过');
}

async function reject() {
  let reason = '';
  try {
    const r = await ElMessageBox.prompt('拒绝后这份申请作废，当前配置不变。请写明原因：', `拒绝：${props.change.title}`, {
      inputPlaceholder: '拒绝原因（必填）',
      confirmButtonText: '拒绝',
      cancelButtonText: '取消',
      inputValidator: (v: string) => (v && v.trim() ? (v.length <= 500 ? true : '不超过 500 字') : '请填写原因'),
    });
    reason = (r.value ?? '').trim();
  } catch (e) {
    if (cancelled(e)) return;
    throw e;
  }
  await run('reject', () => props.api.reject(props.change.id, reason), '已拒绝');
}

async function withdraw() {
  let reason = '';
  try {
    const r = await ElMessageBox.prompt('撤回后这份申请作废，可以改好再重新提交。', `撤回：${props.change.title}`, {
      inputPlaceholder: '撤回原因（可选）',
      confirmButtonText: '撤回',
      cancelButtonText: '取消',
      inputValidator: (v: string) => ((v ?? '').length <= 500 ? true : '不超过 500 字'),
    });
    reason = (r.value ?? '').trim();
  } catch (e) {
    if (cancelled(e)) return;
    throw e;
  }
  await run('withdraw', () => props.api.withdraw(props.change.id, reason || undefined), '已撤回');
}
</script>

<template>
  <ElCard shadow="never" class="admin-review-card">
    <div class="admin-review-card__head">
      <ElTag :type="statusMeta(change.status).type" size="small">{{ statusMeta(change.status).label }}</ElTag>
      <span class="admin-review-card__title">{{ change.title }}</span>
      <span class="admin-review-card__actions">
        <ElTooltip
          :disabled="!change.requested_by_me || change.status !== 'pending'"
          content="不能复核自己提交的，请另一位平台管理员复核"
          placement="top"
        >
          <span>
            <ElButton
              v-if="change.status === 'pending'"
              size="small"
              type="success"
              :disabled="!change.actions.approve || busy || working !== null"
              :loading="working === 'approve'"
              @click="approve"
            >
              复核通过
            </ElButton>
          </span>
        </ElTooltip>
        <ElButton
          v-if="change.actions.reject"
          size="small"
          type="danger"
          plain
          :disabled="busy || working !== null"
          :loading="working === 'reject'"
          @click="reject"
        >
          拒绝
        </ElButton>
        <ElButton
          v-if="change.actions.withdraw"
          size="small"
          plain
          :disabled="busy || working !== null"
          :loading="working === 'withdraw'"
          @click="withdraw"
        >
          撤回
        </ElButton>
      </span>
    </div>
    <div class="admin-review-card__meta">
      提交人 {{ requesterLabel(change) }} · {{ formatTime(change.requested_at) }}
      <template v-if="change.summary"> · {{ change.summary }}</template>
      <template v-if="change.status !== 'pending'">
        · 处理人 {{ reviewerLabel(change) }} · {{ formatTime(change.reviewed_at) }}
      </template>
    </div>
    <div v-if="change.note" class="admin-review-card__note">说明：{{ change.note }}</div>
    <div v-if="change.review_note" class="admin-review-card__note">处理意见：{{ change.review_note }}</div>
    <div v-if="change.effect && change.status === 'pending'" class="admin-review-card__effect">{{ change.effect }}</div>
    <p v-if="change.requested_by_me && change.status === 'pending'" class="admin-review-card__hint">
      这是你提交的申请，需要另一位平台管理员复核；复核前当前配置照常生效。
    </p>
    <ReviewDiff v-if="change.diff.length" :items="change.diff" />
  </ElCard>
</template>

<style scoped>
.admin-review-card {
  margin-bottom: 8px;
  border-color: var(--el-color-warning-light-5);
}
.admin-review-card__head {
  display: flex;
  align-items: center;
  gap: 8px;
}
.admin-review-card__title {
  font-weight: 600;
}
.admin-review-card__actions {
  margin-left: auto;
  display: flex;
  gap: 6px;
}
.admin-review-card__meta,
.admin-review-card__hint {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin: 6px 0;
}
.admin-review-card__note {
  font-size: 13px;
  margin: 4px 0;
}
.admin-review-card__effect {
  font-size: 12px;
  color: var(--el-color-warning-dark-2);
  margin: 4px 0;
}
</style>

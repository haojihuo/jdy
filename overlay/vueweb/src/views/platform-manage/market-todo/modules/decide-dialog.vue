<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElCheckbox, ElDialog, ElInput, ElMessage } from 'element-plus';
import { PRODUCT_STATUS, metaOf, resolveSellerError } from '@/components/market-seller';
import { approveOutcome } from '@/components/partner/approve-outcome';
import { NEED_RELOAD, decisionToast, diffLines, governError, governErrorText, refreshTodoSummary } from '@/components/market-govern';
import { approveDualReview, rejectDualReview } from '@/service/api/market-admin';
import { approveAdminReview, rejectAdminReview } from '@/service/api/partner-core';
import { approveProductRequest, rejectProductRequest } from '@/service/api/market-govern';

/**
 * 批准 / 驳回。商品处理单、其他市场审批、伙伴冻结停用三种来源共用。
 * 发起之后商品有变化时，要勾「看过了」才能批准。
 */
defineOptions({ name: 'DecideDialog' });

export interface DecideTarget {
  source: 'request' | 'dual' | 'partner';
  id: number;
  title: string;
  name: string;
  diff?: unknown;
  /** 批准后会不会通知伙伴 */
  notified?: boolean;
}
const props = defineProps<{ target: DecideTarget | null; kind: 'approve' | 'reject' }>();
const emit = defineEmits<{ close: []; done: [] }>();

const visible = computed({
  get: () => Boolean(props.target),
  set: (v) => {
    if (!v) emit('close');
  },
});
const note = ref('');
const ack = ref(false);
const saving = ref(false);
const error = ref('');
const diff = ref<unknown>(null);
const changes = computed(() => diffLines(diff.value, (s) => metaOf(PRODUCT_STATUS, s).label));
const needAck = ref(false);

watch(
  () => props.target,
  (t) => {
    if (!t) return;
    note.value = '';
    ack.value = false;
    error.value = '';
    saving.value = false;
    diff.value = t.diff ?? null;
    needAck.value = changes.value.length > 0;
  },
);

async function submit() {
  const t = props.target;
  if (!t || saving.value) return;
  const text = note.value.trim();
  if (props.kind === 'reject' && !text) {
    error.value = '先写驳回原因';
    return;
  }
  if (props.kind === 'approve' && needAck.value && !ack.value) {
    error.value = '商品有变化，请看过并勾选后再批准';
    return;
  }
  saving.value = true;
  error.value = '';
  try {
    let res: unknown = null;
    if (t.source === 'request') {
      if (props.kind === 'approve') res = await approveProductRequest(t.id, { ...(text ? { note: text } : {}), ...(ack.value ? { ack_changes: true } : {}) });
      else await rejectProductRequest(t.id, text);
    } else if (t.source === 'dual') {
      if (props.kind === 'approve') res = await approveDualReview(t.id, text || undefined);
      else await rejectDualReview(t.id, text);
    } else if (props.kind === 'approve') res = await approveAdminReview(t.id, text || undefined);
    else await rejectAdminReview(t.id, text);
    const o = approveOutcome(props.kind === 'approve' ? res : null, decisionToast(props.kind, t.name, t.notified === true));
    ElMessage({ type: o.type, message: o.text, duration: o.type === 'success' ? 3000 : 6000 });
    emit('done');
    refreshTodoSummary();
  } catch (e) {
    const p = resolveSellerError(e);
    if (p?.code === 'CHANGES_NEED_ACK') {
      diff.value = p.data.diff ?? null;
      needAck.value = true;
      ack.value = false;
      error.value = '发起之后商品有变化，请看过并勾选后再批准';
    } else if (NEED_RELOAD.includes(p?.code ?? '')) {
      governError(e);
      emit('done');
      refreshTodoSummary();
    } else error.value = governErrorText(e, props.kind === 'approve' ? '批准失败，请稍后重试' : '驳回失败，请稍后重试');
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog
    v-model="visible"
    :title="`${kind === 'approve' ? '批准' : '驳回'}「${target?.title ?? ''}」`"
    width="min(480px, calc(100vw - 24px))"
    align-center
    append-to-body
    :close-on-click-modal="false"
    :close-on-press-escape="!saving"
    :show-close="!saving"
  >
    <p class="dcd__text">{{ kind === 'approve' ? '批准后马上执行。' : '驳回后不执行，发起人会收到原因。' }}</p>
    <div v-if="kind === 'approve' && needAck" class="dcd__diff">
      <b>发起之后商品有变化：</b>
      <ul v-if="changes.length">
        <li v-for="c in changes" :key="c.field">{{ c.field }}：{{ c.from }} → {{ c.to }}</li>
      </ul>
      <ElCheckbox v-model="ack" @change="error = ''">我看过了，仍然批准</ElCheckbox>
    </div>
    <label class="dcd__label" for="dcd-note">{{ kind === 'approve' ? '审批意见（选填）' : '驳回原因（必填）' }}</label>
    <ElInput id="dcd-note" v-model="note" type="textarea" :rows="3" maxlength="500" show-word-limit @input="error = ''" />
    <p class="dcd__err" role="alert">{{ error }}</p>
    <template #footer>
      <ElButton :disabled="saving" @click="visible = false">取消</ElButton>
      <ElButton :type="kind === 'approve' ? 'primary' : 'danger'" :loading="saving" @click="submit">{{ kind === 'approve' ? '批准' : '驳回' }}</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.dcd__text {
  margin: 0 0 10px;
}

.dcd__diff {
  margin-bottom: 12px;
  padding: 8px 12px;
  border-radius: 8px;
  background: var(--el-color-warning-light-9);
  font-size: 13px;
}

.dcd__diff ul {
  margin: 4px 0;
  padding-left: 18px;
}

.dcd__label {
  display: block;
  margin-bottom: 4px;
  font-size: 13px;
}

.dcd__err {
  min-height: 20px;
  margin: 6px 0 0;
  font-size: 13px;
  color: var(--el-color-danger);
}
</style>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { ElButton, ElDialog, ElForm, ElFormItem, ElInput, ElMessage, ElMessageBox } from 'element-plus';
import { formatDateTime } from '@/components/billing/billing-format';
import { APPEAL_KINDS, EvidenceUpload, HOLD_KINDS, NEED_RELOAD, governError, governErrorText, reasonName } from '@/components/market-govern';
import { resolveSellerError } from '@/components/market-seller';
import { createAppeal, withdrawAppeal } from '@/service/api/market-govern';
import type { Evidence, ProductHold } from '@/service/api/market-govern';

/**
 * 商品被平台处理时，伙伴看到的说明和申诉（契约 product/61 §4.7、§4.8）。
 * 不同意平台的处理 → 申诉；已经改好了 → 提交「已整改」。处理前可以撤回。
 */
defineOptions({ name: 'PartnerHoldNote' });
const props = defineProps<{ hold: ProductHold; title: string; canEdit: boolean }>();
const emit = defineEmits<{ changed: [] }>();

const appeal = computed(() => props.hold.appeal ?? null);
const waiting = computed(() => appeal.value?.status === 'OPEN');
/** 整改只适用于下架和暂停；申诉有没有过期、能不能再提，以后端 can_appeal、can_rectify 为准 */
const canRectify = computed(() => props.canEdit && !waiting.value && props.hold.can_rectify === true);
const canAppeal = computed(() => props.canEdit && !waiting.value && props.hold.can_appeal === true);

const visible = ref(false);
const kind = ref<'APPEAL' | 'RECTIFY'>('APPEAL');
const form = reactive({ content: '', evidence: [] as Evidence[] });
const uploading = ref(false);
const saving = ref(false);
const error = ref('');

function open(k: 'APPEAL' | 'RECTIFY') {
  kind.value = k;
  form.content = '';
  form.evidence = [];
  error.value = '';
  visible.value = true;
}

async function submit() {
  if (saving.value || uploading.value) return;
  const content = form.content.trim();
  if ([...content].length < 10) {
    error.value = '请至少写 10 个字，说清楚情况';
    return;
  }
  saving.value = true;
  try {
    await createAppeal(Number(props.hold.id), { kind: kind.value, content, ...(form.evidence.length ? { evidence: form.evidence } : {}) });
    ElMessage.success('已提交，平台处理后会通知你');
    visible.value = false;
    emit('changed');
  } catch (e) {
    if (NEED_RELOAD.includes(resolveSellerError(e)?.code ?? '')) {
      governError(e);
      visible.value = false;
      emit('changed');
    } else error.value = governErrorText(e, '没有提交成功，请再试一次');
  } finally {
    saving.value = false;
  }
}

const withdrawing = ref(false);
async function withdraw() {
  if (!appeal.value || withdrawing.value) return;
  try {
    await ElMessageBox.confirm('撤回后平台不再处理这条，时间没过的话可以重新提交。', '撤回', { type: 'warning', confirmButtonText: '撤回', cancelButtonText: '取消' });
  } catch {
    return;
  }
  withdrawing.value = true;
  try {
    await withdrawAppeal(appeal.value.id);
    ElMessage.success('已撤回');
  } catch (e) {
    governError(e, '没有撤回成功');
  } finally {
    withdrawing.value = false;
    emit('changed');
  }
}
</script>

<template>
  <div class="phn">
    <b>{{ HOLD_KINDS[hold.kind] ?? '平台限制销售' }}</b>
    <p>原因：{{ [hold.reason_text ?? reasonName(hold.reason_code), hold.reason].filter(Boolean).join('，') || '平台没有写明，可以联系平台客服' }}</p>
    <p v-if="hold.delete_due_at">{{ formatDateTime(hold.delete_due_at) }} 之后会被删除。</p>
    <p v-if="waiting">你的{{ APPEAL_KINDS[appeal?.kind ?? ''] ?? '申诉' }}正在处理。<ElButton v-if="canEdit" link type="primary" :loading="withdrawing" @click="withdraw">撤回</ElButton></p>
    <p v-else-if="appeal?.reply">平台答复：{{ appeal.reply }}</p>
    <p v-if="canAppeal && hold.appeal_due_at">可以申诉到 {{ formatDateTime(hold.appeal_due_at) }}。</p>
    <div v-if="canAppeal || canRectify" class="phn__btns">
      <ElButton v-if="canAppeal" size="small" @click="open('APPEAL')">申诉</ElButton>
      <ElButton v-if="canRectify" size="small" @click="open('RECTIFY')">已整改，申请恢复</ElButton>
    </div>

    <ElDialog
      v-model="visible"
      :title="kind === 'APPEAL' ? `申诉「${title}」` : `已整改「${title}」`"
      width="min(520px, calc(100vw - 24px))"
      append-to-body
      align-center
      destroy-on-close
      :close-on-click-modal="false"
      :close-on-press-escape="!saving"
      :show-close="!saving"
    >
      <p>{{ kind === 'APPEAL' ? '觉得平台处理得不对，写清楚理由。平台会换一位同事来看。' : '写清楚改了什么。平台看过后会恢复销售，不会自动恢复。' }}</p>
      <ElForm label-position="top" @submit.prevent="submit">
        <ElFormItem :label="kind === 'APPEAL' ? '申诉理由' : '整改说明'" required>
          <ElInput v-model="form.content" type="textarea" :rows="4" maxlength="2000" show-word-limit @input="error = ''" />
        </ElFormItem>
        <ElFormItem label="证据"><EvidenceUpload v-model="form.evidence" v-model:busy="uploading" /></ElFormItem>
      </ElForm>
      <p class="phn__err" role="alert">{{ error }}</p>
      <template #footer>
        <ElButton :disabled="saving" @click="visible = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" :disabled="uploading" @click="submit">提交</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.phn {
  margin-top: 4px;
  padding: 6px 8px;
  border-radius: 6px;
  background: var(--el-color-warning-light-9);
  font-size: 12px;
  line-height: 1.6;
}

.phn p {
  margin: 0;
  overflow-wrap: anywhere;
}

.phn__btns {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 4px;
}

.phn__btns .el-button + .el-button {
  margin-left: 0;
}

.phn__err {
  min-height: 20px;
  color: var(--el-color-danger);
}
</style>

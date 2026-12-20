<script setup lang="ts">
import { onBeforeUnmount, reactive, ref } from 'vue';
import { ElButton, ElCheckbox, ElDialog, ElInput, ElMessage } from 'element-plus';
import {
  newIdempotencyKey,
  saveNodeDraft,
  showPartnerError,
  submitNode,
} from '@/service/api/partner-flow';
import { jdy2SanitizeHtml, safeOpenUrl } from '@/utils/jdy2-safe-url';

/**
 * 「伙伴自查确认」节点的固定页面（P2 §3.3 self_check）：清单勾选 + 协议阅读确认。
 * 协议要在弹窗里阅读满 N 秒才能勾选「已阅读并同意」；计时只在前端做体验约束，提交时后端再按勾选结果校验必勾项。
 */
defineOptions({ name: 'PartnerNodeSelfCheck' });

const props = defineProps<{ no: string; page: Api.PartnerFlow.NodePage }>();
const emit = defineEmits<{ done: [] }>();

const items = props.page.config?.items ?? [];
/** 引擎只有一份协议 config.agreement（兼容旧的 agreements[0]） */
const agreement: Api.PartnerFlow.Agreement | null = props.page.config?.agreement ?? props.page.config?.agreements?.[0] ?? null;

/** 平台还没填协议正文：没东西可读，就不能让人同意（后端也会拒绝提交） */
const missing = Boolean(agreement) && (agreement?.ready === false || !(agreement?.content || agreement?.url));

/** 引擎落库格式：{checked: [key], notes: {key: 说明}, agreement_accepted} */
type CheckData = {
  checked: string[];
  notes: Record<string, string>;
  agreement_accepted: boolean;
};
const prev = (props.page.data ?? {}) as Partial<CheckData>;
const state = reactive<CheckData>({
  checked: Array.isArray(prev.checked) ? prev.checked.map(String) : [],
  notes: { ...(prev.notes ?? {}) },
  // 还能改的时候不带出上次的勾：正文可能是后来才补上或改过的，要重新读一遍再同意
  agreement_accepted: !props.page.editable && Boolean(prev.agreement_accepted),
});
const ok = reactive<Record<string, boolean>>(Object.fromEntries(items.map((i) => [i.key, state.checked.includes(String(i.key))])));
items.forEach((i) => {
  if (state.notes[i.key] === undefined) state.notes[i.key] = '';
});

function payload(): CheckData {
  return {
    checked: items.filter((i) => ok[i.key]).map((i) => String(i.key)),
    notes: Object.fromEntries(Object.entries(state.notes).filter(([, v]) => v)),
    agreement_accepted: state.agreement_accepted,
  };
}

/** 协议读满时长后才能勾（服务端也按节点进入时间校验最短阅读时长） */
const readDone = ref(state.agreement_accepted);
const reading = ref(false);
const remain = ref(0);
let timer: ReturnType<typeof setInterval> | null = null;

function openAgreement() {
  if (!agreement || missing) return;
  if (!agreement.content && agreement.url) safeOpenUrl(agreement.url);
  reading.value = true;
  remain.value = readDone.value ? 0 : (agreement.min_read_seconds ?? 0);
  if (timer) clearInterval(timer);
  if (remain.value > 0) {
    timer = setInterval(() => {
      remain.value -= 1;
      if (remain.value <= 0 && timer) {
        clearInterval(timer);
        timer = null;
      }
    }, 1000);
  }
}

function closeReading(agree: boolean) {
  if (reading.value && agree && remain.value <= 0) {
    readDone.value = true;
    state.agreement_accepted = true;
  }
  reading.value = false;
  if (timer) clearInterval(timer);
  timer = null;
}

onBeforeUnmount(() => {
  if (timer) clearInterval(timer);
});

const saving = ref(false);
const submitting = ref(false);
let rev = props.page.rev;

async function saveDraft() {
  saving.value = true;
  try {
    const r = await saveNodeDraft(props.no, props.page.run_id, payload(), rev);
    if (r?.rev !== undefined) rev = r.rev;
    ElMessage.success('已暂存');
  } catch (e) {
    showPartnerError(e, '暂存失败');
  } finally {
    saving.value = false;
  }
}

async function submit() {
  const miss = items.filter((i) => i.required && !ok[i.key]);
  if (miss.length) {
    ElMessage.warning(`还有 ${miss.length} 项必勾的检查项没有确认`);
    return;
  }
  if (missing) {
    ElMessage.warning('协议正文还没有准备好，请联系平台');
    return;
  }
  if (agreement && !state.agreement_accepted) {
    ElMessage.warning(`请阅读并同意《${agreement.title}》`);
    return;
  }
  submitting.value = true;
  try {
    await submitNode(props.no, props.page.run_id, payload(), rev, newIdempotencyKey());
    ElMessage.success('已提交');
    emit('done');
  } catch (e) {
    showPartnerError(e, '提交失败');
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <div class="pns">
    <p v-if="page.description" class="pns-desc">{{ page.description }}</p>

    <div v-if="items.length" class="pns-block">
      <h4 class="pns-title">自查清单</h4>
      <div v-for="i in items" :key="i.key" class="pns-item">
        <ElCheckbox v-model="ok[i.key]" :disabled="!page.editable">
          {{ i.text }}
          <span v-if="i.required" class="pns-req">*</span>
        </ElCheckbox>
        <ElInput v-if="i.allow_note" v-model="state.notes[i.key]" size="small" placeholder="补充说明（可空）" class="pns-note" :disabled="!page.editable" />
      </div>
    </div>

    <div v-if="agreement" class="pns-block">
      <h4 class="pns-title">协议确认</h4>
      <div class="pns-item">
        <ElCheckbox v-model="state.agreement_accepted" :disabled="!page.editable || !readDone || missing">我已阅读并同意</ElCheckbox>
        <ElButton link type="primary" :disabled="missing" @click="openAgreement">《{{ agreement.title }}》</ElButton>
        <span v-if="missing" class="pns-req">协议正文还没有准备好，请联系平台</span>
        <span v-else-if="!readDone && agreement.min_read_seconds" class="pns-muted">需阅读满 {{ agreement.min_read_seconds }} 秒</span>
      </div>
    </div>

    <div v-if="page.editable" class="pns-actions">
      <ElButton :loading="saving" @click="saveDraft">暂存</ElButton>
      <ElButton type="primary" :loading="submitting" @click="submit">确认提交</ElButton>
    </div>

    <ElDialog :model-value="reading" :title="agreement?.title" width="720px" :close-on-click-modal="false" @close="closeReading(false)">
      <!-- eslint-disable-next-line vue/no-v-html -->
      <div v-if="agreement?.content" class="pns-doc" v-html="jdy2SanitizeHtml(agreement.content)" />
      <p v-else class="pns-muted">协议已在新窗口打开，请阅读后回到这里确认。</p>
      <template #footer>
        <ElButton @click="closeReading(false)">关闭</ElButton>
        <ElButton type="primary" :disabled="remain > 0 || !page.editable" @click="closeReading(true)">
          {{ remain > 0 ? `请阅读 ${remain} 秒` : '我已阅读并同意' }}
        </ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.pns-desc {
  margin: 0 0 12px;
  font-size: 13px;
  line-height: 1.6;
  white-space: pre-wrap;
}

.pns-block {
  padding: 12px 14px;
  margin-bottom: 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}

.pns-title {
  margin: 0 0 8px;
  font-size: 14px;
}

.pns-item {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding: 4px 0;
}

.pns-note {
  width: 280px;
}

.pns-req {
  color: var(--el-color-danger);
}

.pns-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pns-doc {
  max-height: 60vh;
  overflow: auto;
  font-size: 13px;
  line-height: 1.8;
}

.pns-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>

<script setup lang="ts">
import { onBeforeUnmount, reactive, ref } from 'vue';
import { ElButton, ElCheckbox, ElDialog, ElInput, ElMessage } from 'element-plus';
import {
  newIdempotencyKey,
  showPartnerError,
  submitNode,
} from '@/service/api/partner-flow';
import { jdy2SanitizeHtml, safeOpenUrl } from '@/utils/jdy2-safe-url';
import DraftStatus from '../draft-status.vue';
import { useDraftAutosave } from '../use-draft-autosave';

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

/** 引擎落库格式：{checked: [key], notes: {key: 说明}, agreement_accepted} */
type CheckData = {
  checked: string[];
  notes: Record<string, string>;
  agreement_accepted: boolean;
};
const state = reactive<Pick<CheckData, 'notes' | 'agreement_accepted'>>({ notes: {}, agreement_accepted: false });
const ok = reactive<Record<string, boolean>>({});
function fill(prev: Partial<CheckData>) {
  const checked = Array.isArray(prev.checked) ? prev.checked.map(String) : [];
  state.agreement_accepted = Boolean(prev.agreement_accepted);
  items.forEach((i) => {
    ok[i.key] = checked.includes(String(i.key));
    state.notes[i.key] = String(prev.notes?.[i.key] ?? '');
  });
}
fill((props.page.data ?? {}) as Partial<CheckData>);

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

/** 协议在哪看：页面里的正文 / 外部链接 / 平台还没配（不能说成「已打开」） */
const source: 'content' | 'url' | 'none' = props.page.agreement_source ?? (agreement?.content?.trim() ? 'content' : agreement?.url?.trim() ? 'url' : 'none');
const urlOpened = ref(false);
function openUrl() {
  urlOpened.value = safeOpenUrl(agreement?.url);
}

/**
 * 每次进到这一步（包括退回重交），后端都要求满最短阅读时长才收提交。按后端给的剩余秒数倒数，按钮先灰着；
 * 后端没给时从打开页面算起，只会多等不会少等。用时间差算，切到别的标签页也准。
 */
const minRead = agreement?.min_read_seconds ?? 0;
const holdSeconds = props.page.editable && minRead > 0 ? (props.page.read_remaining_seconds ?? minRead) : 0;
const holdUntil = Date.now() + holdSeconds * 1000;
const hold = ref(holdSeconds);
const holdTimer =
  holdSeconds > 0
    ? setInterval(() => {
        hold.value = Math.max(0, Math.ceil((holdUntil - Date.now()) / 1000));
        if (!hold.value) clearInterval(holdTimer!);
      }, 500)
    : null;

function openAgreement() {
  if (!agreement) return;
  if (source === 'url') openUrl();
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
  if (holdTimer) clearInterval(holdTimer);
});

const saving = ref(false);
const submitting = ref(false);

const auto = useDraftAutosave({
  no: props.no,
  page: props.page,
  enabled: Boolean(props.page.editable),
  payload: () => ({ ...payload() }),
  apply: (d) => {
    fill(d as Partial<CheckData>);
    readDone.value = state.agreement_accepted;
  },
  describe: (d) => {
    const v = d as Partial<CheckData>;
    const out: Record<string, string> = {};
    items.forEach((i) => {
      const note = v.notes?.[i.key];
      out[i.text] = [(v.checked ?? []).map(String).includes(String(i.key)) ? '已勾选' : '没勾选', note].filter(Boolean).join('，');
    });
    if (agreement) out[`《${agreement.title}》`] = v.agreement_accepted ? '已同意' : '没同意';
    return out;
  },
});

async function saveDraft() {
  saving.value = true;
  if (await auto.flush()) ElMessage.success('已保存');
  saving.value = false;
}

async function submit() {
  const miss = items.filter((i) => i.required && !ok[i.key]);
  if (miss.length) {
    ElMessage.warning(`还有 ${miss.length} 项必勾的检查项没有确认`);
    return;
  }
  if (agreement && !state.agreement_accepted) {
    ElMessage.warning(`请阅读并同意《${agreement.title}》`);
    return;
  }
  submitting.value = true;
  try {
    const { ok: ready, rev } = await auto.beforeSubmit();
    if (!ready) return;
    await submitNode(props.no, props.page.run_id, { ...payload() }, rev, newIdempotencyKey());
    auto.stop();
    ElMessage.success('已提交');
    emit('done');
  } catch (e) {
    if (!auto.submitFailed(e)) showPartnerError(e, '提交失败');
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
        <ElCheckbox v-model="state.agreement_accepted" :disabled="!page.editable || !readDone">我已阅读并同意</ElCheckbox>
        <ElButton link type="primary" @click="openAgreement">《{{ agreement.title }}》</ElButton>
        <span v-if="!readDone && agreement.min_read_seconds" class="pns-muted">需阅读满 {{ agreement.min_read_seconds }} 秒</span>
        <p v-if="source === 'none'" class="pns-warn">这份协议的正文还没有上传。您现在可以先同意并提交，正文补上后需要重新确认。</p>
      </div>
    </div>

    <div v-if="page.editable" class="pns-actions">
      <DraftStatus :auto="auto" />
      <ElButton :loading="saving" @click="saveDraft">暂存</ElButton>
      <ElButton type="primary" :loading="submitting" :disabled="hold > 0" @click="submit">
        {{ hold > 0 ? `协议还需阅读 ${hold} 秒` : '确认提交' }}
      </ElButton>
    </div>

    <ElDialog :model-value="reading" :title="agreement?.title" width="min(720px, 96vw)" :close-on-click-modal="false" @close="closeReading(false)">
      <!-- eslint-disable-next-line vue/no-v-html -->
      <div v-if="source === 'content'" class="pns-doc" v-html="jdy2SanitizeHtml(agreement?.content ?? '')" />
      <p v-else-if="source === 'url'" class="pns-muted">
        {{ urlOpened ? '协议已在新窗口打开，请阅读后回到这里确认。' : '协议链接打不开，请联系平台客服。' }}
        <ElButton v-if="urlOpened" link type="primary" @click="openUrl">没看到新窗口？再打开一次</ElButton>
      </p>
      <p v-else class="pns-muted">平台还没有上传这份协议的正文，这里暂时看不到内容。您可以先同意并提交，正文补上后需要重新确认。如需查看，请联系平台客服。</p>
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

.pns-warn {
  flex-basis: 100%;
  margin: 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-color-warning-dark-2);
}

.pns-doc {
  max-height: 60vh;
  overflow: auto;
  font-size: 13px;
  line-height: 1.8;
}

.pns-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;
}
</style>

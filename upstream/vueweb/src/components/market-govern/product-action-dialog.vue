<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { ElAlert, ElButton, ElCheckbox, ElDialog, ElForm, ElFormItem, ElInput, ElMessage, ElOption, ElRadio, ElRadioGroup, ElSelect } from 'element-plus';
import { formatCents } from '@/components/billing/billing-format';
import { changeAdminProductStatus } from '@/service/api/market-admin';
import {
  createProductRequest,
  deleteBoardProduct,
  emergencyPause,
  fetchDeleteImpact,
  previewProductRequest,
  restoreBoardProduct,
} from '@/service/api/market-govern';
import type { DeleteImpact, Evidence, RequestBody } from '@/service/api/market-govern';
import { LEVELS, MAX_PLAN, NEED_RELOAD, REASONS, canUrgent, countText, draftProblem, levelAllowed, mayStrand, needsLevel, splitStranded, strandedInfo } from './govern-dict';
import type { StrandedInfo } from './govern-dict';
import { governError, governErrorText } from './govern-error';
import { resolveSellerError } from '@/components/market-seller';
import { refreshTodoSummary } from './use-todo-summary';
import EvidenceUpload from './evidence-upload.vue';

/**
 * 商品上架 / 下架 / 暂停 / 删除 / 找回 / 召回 / 紧急暂停 的统一弹窗（样子照 product/58 原型图）。
 * - mode='direct'（平台自营）：写原因，确认后马上生效。
 * - mode='request'（合作伙伴）：选原因分类、写说明、附证据，提交后等另一位平台人员批准。
 * - 删除分两步：先说影响；卖过或有人在用时，第二步输入商品名。
 */
defineOptions({ name: 'ProductActionDialog' });

export interface ActionTarget {
  id: number;
  title: string;
  installs?: number | null;
}

const props = defineProps<{
  modelValue: boolean;
  product: ActionTarget | null;
  /** 后端 actions 里的 key */
  action: string;
  mode: 'direct' | 'request';
  /** 召回时可选的版本 */
  versions?: { id: number; version: string }[];
  /** 平台自营的商品（只有召回会走到审批） */
  isPlatform?: boolean;
}>();
const emit = defineEmits<{ 'update:modelValue': [v: boolean]; done: []; stale: [] }>();

const visible = computed({ get: () => props.modelValue, set: (v) => emit('update:modelValue', v) });

const NAMES: Record<string, string> = {
  list: '上架',
  off_shelf: '下架',
  pause: '暂停销售',
  delete: '删除',
  restore: '找回',
  recall: '召回版本',
  emergency_pause: '紧急暂停',
};
const REQUEST_OF: Record<string, string> = {
  list: 'PRODUCT_RELIST',
  off_shelf: 'PRODUCT_OFF_SHELF',
  pause: 'PRODUCT_PAUSE',
  delete: 'PRODUCT_FORCE_DELETE',
  restore: 'PRODUCT_RESTORE',
  recall: 'PRODUCT_RECALL',
};
const TO_STATUS: Record<string, string> = { list: 'ON_SALE', off_shelf: 'OFF_SHELF', pause: 'PAUSED' };

/** 召回不管谁的商品都要两个人（契约 product/61 §3） */
const isRequest = computed(() => (props.mode === 'request' || props.action === 'recall') && props.action !== 'emergency_pause');
const isEmergency = computed(() => props.action === 'emergency_pause');
const requestAction = computed(() => REQUEST_OF[props.action] ?? '');
const name = computed(() => (isRequest.value && props.action === 'delete' ? '强制删除' : (NAMES[props.action] ?? '')));

const blank = () => ({
  reason_code: '',
  reason: '',
  internal_note: '',
  /** 不给默认值：扣不扣伙伴的分要经办人自己选 */
  level: '',
  urgent: false,
  version_id: null as number | null,
  stop_sale: false,
  public_reason: '',
  stranded_plan: '',
  follow_action: 'PRODUCT_OFF_SHELF',
  confirm_title: '',
  evidence: [] as Evidence[],
});
const form = reactive(blank());
const step = ref<1 | 2>(1);
/** 紧急、内部备注默认收起；填过又收起时写一句，免得忘了 */
const extra = ref(false);
const extraText = computed(() => [form.urgent ? '已选紧急' : '', form.internal_note.trim() ? '有内部备注' : ''].filter(Boolean).join('，'));
const error = ref('');
const saving = ref(false);
const uploading = ref(false);
const impact = ref<DeleteImpact | null>(null);
const impactState = ref<'idle' | 'loading' | 'ok' | 'fail'>('idle');
const preview = ref<string[]>([]);
const previewing = ref(false);
/** 付了钱还没装、处理后装不了的客户；只有强制删除和召回会有 */
const stranded = ref<StrandedInfo | null>(null);
const strandedNote = ref('');
const needPlan = ref(false);
const strandedEl = ref<HTMLElement | null>(null);
/** 预览按哪几项查的；改了这几项，之前查的就不算数 */
const previewKey = () => JSON.stringify([requestAction.value, form.version_id, form.urgent, form.level, form.stop_sale]);
let checkedKey = '';
function clearPreview() {
  checkedKey = '';
  preview.value = [];
  stranded.value = null;
  needPlan.value = false;
}

async function loadImpact(id: number) {
  impactState.value = 'loading';
  impact.value = null;
  try {
    const r = await fetchDeleteImpact(id);
    if (props.product?.id !== id || !visible.value) return;
    impact.value = r;
    impactState.value = 'ok';
  } catch {
    if (props.product?.id === id) impactState.value = 'fail';
  }
}

watch(visible, (v) => {
  if (!v || !props.product) return;
  Object.assign(form, blank());
  if (props.versions?.length) form.version_id = props.versions[0].id;
  step.value = 1;
  extra.value = false;
  error.value = '';
  clearPreview();
  saving.value = false;
  impactState.value = 'idle';
  if (props.action === 'delete' && !isRequest.value) loadImpact(props.product.id);
});

const title = computed(() => {
  const what = `${isRequest.value ? '申请' : ''}${name.value}「${props.product?.title ?? ''}」`;
  return step.value === 2 ? `再次确认：${what}` : what;
});

const text = computed(() => {
  const n = props.product?.installs;
  if (isEmergency.value) return '点了马上停止新购买，24 小时有效。同时发起一张处理单，要由另一位平台人员在 24 小时内批准；没批准就自动恢复销售，并且 7 天内不能再紧急暂停。已经买了的企业照常使用。';
  if (props.action === 'recall') return `召回后不再给新客户安装这个版本，已经装了的企业照常使用。提交后要由另一位平台人员批准才会执行${props.isPlatform ? '' : '，并通知伙伴'}。`;
  if (isRequest.value) {
    return `这是合作伙伴的商品。提交后要由另一位平台人员批准才会执行，并通知伙伴。${props.action === 'delete' && !form.urgent ? '批准后先下架，给伙伴 7 天申诉。' : ''}`;
  }
  switch (props.action) {
    case 'delete':
      return '将从市场和商品列表移除，订单和授权记录保留。';
    case 'off_shelf':
      return `确认后马上生效。已购买的 ${n === null || n === undefined ? '' : `${n} 家`}企业不受影响。`;
    case 'pause':
      return '确认后马上生效：商品还看得到，但不能买。已购买的企业不受影响。';
    case 'restore':
      return '找回后停在「已下架」，要卖的话再点上架。';
    default:
      return '确认后马上恢复销售。';
  }
});

const impactLines = computed(() => {
  const i = impact.value;
  if (!i) return [];
  const list = (v: unknown) => (Array.isArray(v) ? v.length : v);
  const paid = strandedInfo(i.stranded);
  return [
    ...(paid ? [['付了钱还没装', `${paid.companies} 家，涉及 ${formatCents(paid.payCents)}，删除后装不了，可以申请退款`]] : i.stranded === 'unknown' ? [['付了钱还没装', '没查到']] : []),
    ['在用企业', countText(i.installs, '家')],
    ['历史订单', countText(i.orders, '单')],
    ['订阅中', countText(i.subscriptions, '家')],
    ['会受影响的组合', countText(list(i.bundles), '个')],
    ['首页推荐位', countText(list(i.slots), '个')],
    ['市场活动', countText(list(i.promos), '个')],
  ];
});
/** 查不到影响时按最稳的来：要输入商品名 */
const needTitle = computed(() => props.action === 'delete' && !isRequest.value && (impactState.value !== 'ok' || Boolean(impact.value?.need_title)));

const reasons = computed(() => (isEmergency.value ? REASONS.filter((r) => r.urgent) : REASONS));
const urgentOk = computed(() => canUrgent(requestAction.value, form.reason_code));
watch(urgentOk, (ok) => {
  if (!ok) form.urgent = false;
});
/** 要分轻重的动作：申请看申请的动作，紧急暂停看「之后怎么处理」 */
const levelAction = computed(() => (isEmergency.value ? form.follow_action : isRequest.value ? requestAction.value : ''));
const levelOk = (v: string) => levelAllowed(v, form.reason_code);
watch(
  () => form.reason_code,
  () => {
    if (form.level && !levelOk(form.level)) form.level = '';
  },
);
watch(
  () => [form.reason, form.reason_code, form.level, form.follow_action, form.confirm_title, form.version_id, form.stranded_plan],
  () => {
    error.value = '';
  },
);

function body(): RequestBody {
  return {
    product_id: props.product!.id,
    action: requestAction.value,
    reason_code: form.reason_code,
    reason: form.reason.trim(),
    ...(form.internal_note.trim() ? { internal_note: form.internal_note.trim() } : {}),
    ...(needsLevel(requestAction.value) ? { level: form.level } : {}),
    ...(form.evidence.length ? { evidence: form.evidence } : {}),
    ...(form.urgent ? { urgent: true } : {}),
    ...(needPlan.value && form.stranded_plan.trim() ? { stranded_plan: form.stranded_plan.trim() } : {}),
    ...(props.action === 'recall' ? { version_id: form.version_id!, stop_sale: form.stop_sale } : {}),
    ...(mayStrand(requestAction.value) && form.public_reason.trim() ? { public_reason: form.public_reason.trim() } : {}),
  };
}

function problem(): string {
  if (isRequest.value || isEmergency.value) return draftProblem({ ...form, action: isEmergency.value ? form.follow_action : requestAction.value });
  if (!form.reason.trim()) return '先写原因';
  if (step.value === 2 && form.confirm_title.trim() !== props.product?.title.trim()) return '输入的名称和商品名称不一致';
  return '';
}

watch(previewKey, (k) => {
  if (checkedKey && k !== checkedKey) clearPreview();
});

/** 查批准后会怎样；查的时候改了内容，结果就不用 */
async function runPreview() {
  const key = previewKey();
  const r = await previewProductRequest(body());
  if (key !== previewKey() || !visible.value) return;
  checkedKey = key;
  const lines: string[] = Array.isArray(r?.will) ? r.will.map(String) : [];
  if (r?.installs !== undefined && r?.installs !== null) lines.push(`在用企业：${countText(r.installs, '家')}`);
  stranded.value = strandedInfo(r?.stranded);
  const parts = splitStranded(lines, stranded.value);
  preview.value = parts.lines.length ? parts.lines : ['没有查到别的影响'];
  strandedNote.value = parts.note;
  needPlan.value = Boolean(stranded.value?.needPlan);
  if (stranded.value) showStranded();
}
function showStranded() {
  nextTick(() => strandedEl.value?.scrollIntoView({ block: 'nearest' }));
}

async function look() {
  const p = problem();
  if (p) {
    error.value = p;
    return;
  }
  previewing.value = true;
  try {
    await runPreview();
  } catch (e) {
    error.value = governErrorText(e, '没查到影响，可以直接提交');
  } finally {
    previewing.value = false;
  }
}

async function submit() {
  if (saving.value || uploading.value || previewing.value || !props.product) return;
  const p = problem();
  if (p) {
    error.value = p;
    return;
  }
  if (needTitle.value && step.value === 1) {
    step.value = 2;
    return;
  }
  // 还没查过影响就提交：先替他查一次，有付了钱没装的客户就停下来让他看到
  if (isRequest.value && mayStrand(requestAction.value) && checkedKey !== previewKey()) {
    saving.value = true;
    try {
      await runPreview();
      if (checkedKey !== previewKey()) return;
    } catch {
      // 查不到就直接提交，由后端把关：缺安排会回 422，下面会把填写框显示出来
    } finally {
      saving.value = false;
    }
    if (!visible.value) return;
    if (stranded.value) {
      error.value = needPlan.value && !form.stranded_plan.trim() ? '有客户付了钱还没装，先写好怎么安排，再提交' : '有客户付了钱还没装，看清楚后再点一次提交';
      return;
    }
  }
  if (needPlan.value && !form.stranded_plan.trim()) {
    error.value = '先写付了钱还没装的客户怎么安排';
    showStranded();
    return;
  }
  const { id, title: t } = props.product;
  const reason = form.reason.trim();
  saving.value = true;
  try {
    if (isEmergency.value) {
      const r = await emergencyPause(id, { reason_code: form.reason_code, reason, follow_action: form.follow_action, ...(needsLevel(form.follow_action) ? { level: form.level } : {}), ...(form.evidence.length ? { evidence: form.evidence } : {}) });
      if (r?.reused_request) ElMessage({ type: 'warning', duration: 8000, showClose: true, message: '已紧急暂停。这个商品本来就有一张待审批的单，这次沿用它：违规轻重以那张单原来选的为准，这次选的不算。' });
      else ElMessage.success('已紧急暂停，等另一位平台人员在 24 小时内审批');
    } else if (isRequest.value) {
      await createProductRequest(body());
      ElMessage.success('已提交，等另一位平台人员审批');
    } else {
      if (props.action === 'delete') await deleteBoardProduct(id, { reason, ...(needTitle.value ? { confirm_title: form.confirm_title.trim() } : {}) });
      else if (props.action === 'restore') await restoreBoardProduct(id, reason);
      else await changeAdminProductStatus(id, { to: TO_STATUS[props.action], reason });
      ElMessage.success(`「${t}」已${name.value}`);
    }
    visible.value = false;
    emit('done');
    refreshTodoSummary();
  } catch (e) {
    const code = resolveSellerError(e)?.code ?? '';
    if (code === 'CONFIRM_TITLE') {
      // 刚好这会儿有人买了：补上第二步
      step.value = 2;
      impactState.value = 'fail';
      error.value = '刚刚有企业买了或装了它，请输入完整的商品名称再删除';
    } else if (NEED_RELOAD.includes(code) || code === 'NEED_DUAL_REVIEW') {
      governError(e);
      visible.value = false;
      emit('stale');
    } else {
      error.value = governErrorText(e);
      if (resolveSellerError(e)?.data?.errors?.stranded_plan) {
        needPlan.value = true;
        showStranded();
      }
    }
  } finally {
    saving.value = false;
  }
}

const danger = computed(() => ['delete', 'emergency_pause', 'recall'].includes(props.action));
const okText = computed(() => {
  if (isEmergency.value) return '马上暂停';
  if (isRequest.value) return '提交审批';
  return needTitle.value && step.value === 1 ? '继续删除' : `确认${name.value}`;
});
</script>

<template>
  <ElDialog
    v-model="visible"
    :title="title"
    width="min(520px, calc(100vw - 24px))"
    align-center
    destroy-on-close
    append-to-body
    :close-on-click-modal="false"
    :close-on-press-escape="!saving"
    :show-close="!saving"
  >
    <template v-if="step === 1">
      <p class="pad__text">{{ text }}</p>
      <div v-if="impactState !== 'idle'" class="pad__impact" aria-live="polite">
        <span v-if="impactState === 'loading'">正在查影响…</span>
        <span v-else-if="impactState === 'fail'">没查到影响范围。为了安全，下一步要输入商品名称。</span>
        <dl v-else>
          <div v-for="[k, v] in impactLines" :key="k">
            <dt>{{ k }}</dt>
            <dd>{{ v }}</dd>
          </div>
        </dl>
      </div>
      <ElForm label-position="top" @submit.prevent="submit">
        <ElFormItem v-if="action === 'recall'" label="召回哪个版本" required>
          <ElSelect v-model="form.version_id" class="w-full" placeholder="选择版本">
            <ElOption v-for="v in versions" :key="v.id" :value="v.id" :label="v.version" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="isRequest || isEmergency" label="原因分类" required>
          <ElSelect v-model="form.reason_code" class="w-full" placeholder="请选择">
            <ElOption v-for="r in reasons" :key="r.value" :value="r.value" :label="r.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="isEmergency" label="之后怎么处理" required>
          <ElSelect v-model="form.follow_action" class="w-full">
            <ElOption value="PRODUCT_PAUSE" label="继续暂停销售" />
            <ElOption value="PRODUCT_OFF_SHELF" label="下架" />
            <ElOption value="PRODUCT_FORCE_DELETE" label="强制删除" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="needsLevel(levelAction)" label="算不算违规" required>
          <ElRadioGroup v-model="form.level" aria-label="算不算违规">
            <ElRadio v-for="l in LEVELS" :key="l.value" :value="l.value" :disabled="!levelOk(l.value)">{{ l.label }}</ElRadio>
          </ElRadioGroup>
          <p class="pad__tip">算违规的，批准后会按规则扣伙伴的评分。</p>
        </ElFormItem>
        <ElFormItem :label="isRequest || isEmergency ? (isPlatform ? '说明' : '说明（伙伴会看到）') : '原因'" required>
          <ElInput v-model="form.reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="例如：连续收到 3 家企业投诉" />
        </ElFormItem>
        <template v-if="isRequest || isEmergency">
          <ElFormItem label="证据"><EvidenceUpload v-model="form.evidence" v-model:busy="uploading" /></ElFormItem>
          <ElFormItem v-if="isRequest && mayStrand(requestAction)" label="给客户看的说明">
            <ElInput v-model="form.public_reason" type="textarea" :rows="2" maxlength="300" show-word-limit placeholder="选填。不写就只告诉客户原因分类，上面的说明不会发给客户" />
          </ElFormItem>
          <ElCheckbox v-if="action === 'recall'" v-model="form.stop_sale">同时停止销售</ElCheckbox>
          <template v-if="isRequest">
            <ElButton link type="primary" :aria-expanded="extra" @click="extra = !extra">{{ extra ? '收起更多选项' : '更多选项' }}</ElButton>
            <span v-if="!extra && extraText" class="pad__tip">{{ extraText }}</span>
            <div v-show="extra" class="pad__extra">
              <ElCheckbox v-if="urgentOk" v-model="form.urgent">紧急：批准后马上删除，并停止安装，通知已经装了的企业</ElCheckbox>
              <ElFormItem label="内部备注（只有平台人员看得到）">
                <ElInput v-model="form.internal_note" type="textarea" :rows="2" maxlength="500" show-word-limit placeholder="选填" />
              </ElFormItem>
            </div>
          </template>
        </template>
      </ElForm>
      <template v-if="isRequest">
        <ElButton link type="primary" :loading="previewing" @click="look">先看看批准后会怎样</ElButton>
        <ul v-if="preview.length" class="pad__preview" aria-live="polite">
          <li v-for="(l, i) in preview" :key="i">{{ l }}</li>
        </ul>
        <div v-if="stranded || needPlan" ref="strandedEl" class="pad__stranded" aria-live="polite">
          <ElAlert v-if="stranded" type="error" show-icon :closable="false" :title="`${strandedNote}。涉及 ${formatCents(stranded.payCents)}`" />
          <ElForm v-if="needPlan" label-position="top" @submit.prevent>
            <ElFormItem label="这些客户怎么安排" required>
              <ElInput v-model="form.stranded_plan" type="textarea" :rows="3" :maxlength="MAX_PLAN" show-word-limit placeholder="例如：逐个联系，协助申请退款" />
            </ElFormItem>
          </ElForm>
        </div>
      </template>
    </template>
    <template v-else>
      <p class="pad__text">有企业买过或正在用它。删除后市场里不再出现，已经装好的照常使用，还没装的不能再装。请输入商品名称「{{ product?.title }}」：</p>
      <ElInput v-model="form.confirm_title" :placeholder="product?.title" autofocus aria-label="输入商品名称确认删除" @keyup.enter="submit" />
    </template>
    <p class="pad__err" role="alert">{{ error }}</p>
    <template #footer>
      <ElButton v-if="step === 2" :disabled="saving" @click="step = 1">上一步</ElButton>
      <ElButton :disabled="saving" @click="visible = false">取消</ElButton>
      <ElButton :type="danger ? 'danger' : 'primary'" :loading="saving" :disabled="uploading || impactState === 'loading'" @click="submit">{{ okText }}</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.pad__text {
  margin: 0 0 12px;
  line-height: 1.7;
  color: var(--el-text-color-primary);
}

.pad__impact {
  margin-bottom: 12px;
  padding: 10px 12px;
  border-radius: 8px;
  background: var(--el-fill-color-light);
  font-size: 13px;
  color: var(--el-text-color-regular);

  dl {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
    gap: 6px 12px;
    margin: 0;
  }

  dt {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  dd {
    margin: 0;
  }
}

.pad__extra {
  margin-top: 8px;
}

.pad__stranded {
  display: grid;
  gap: 10px;
  margin-top: 10px;
}

.pad__tip {
  margin: 0;
  width: 100%;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}

.pad__preview {
  margin: 6px 0 0;
  padding-left: 18px;
  font-size: 13px;
  line-height: 1.7;
}

.pad__err {
  min-height: 20px;
  margin: 8px 0 0;
  font-size: 13px;
  color: var(--el-color-danger);
}
</style>

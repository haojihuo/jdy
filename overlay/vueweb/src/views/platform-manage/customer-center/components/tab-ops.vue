<script setup lang="ts">
import { computed, onMounted, ref, shallowRef } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElDescriptions,
  ElDescriptionsItem,
  ElForm,
  ElFormItem,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElTag,
  ElTooltip,
} from 'element-plus';
import { AdminReviewPanel, type ReviewChange, SubmitReviewDialog, reviewErrorMessage } from '@/components/admin-review';
import { createOpsReviewApi, fetchOpsContext, retryOpsRequest, submitOpsRequest } from '../ops/ops-api';
import {
  GIFT_KIND_LABEL,
  type OpsActionDef,
  type OpsContext,
  type OpsForm,
  REASON_TYPE_LABEL,
  SCOPE_LABEL,
  buildOpsParams,
  emptyOpsForm,
  opsActionHint,
  opsButtonType,
  opsFields,
  opsResultText,
  validateReason,
} from '../ops/ops-model';
import { COMPANY_STATUS, formatTime, labelOf } from '../customer-center-utils';

/**
 * 运维页签（Y2；契约 product/24 Y2、A2 §3.4 C7）：对这家企业发起运维单 → 另一位员工复核（X4 通用双审组件）→ 通过即执行 → 结果与通知。
 * 9 个动作都是 L3：发起与复核都要 2FA 凭证；都要写原因；都要双人（发起人 ≠ 复核人，按员工号）；执行成功后按动作站内信通知客户超管。
 * 改版本只走 billing；重置超管只发找回密码入口（平台不设置、不知道任何密码）。企业端「安全 → 平台操作记录」能看到执行的动作。
 */
defineOptions({ name: 'CustomerCenterTabOps' });

const props = defineProps<{ companyId: number }>();

const api = createOpsReviewApi();
const panel = ref<{ reload: () => Promise<void> | void } | null>(null);

const ctx = shallowRef<OpsContext | null>(null);
const loading = ref(false);
const loadError = ref<string | null>(null);

async function load() {
  loading.value = true;
  try {
    ctx.value = await fetchOpsContext(props.companyId);
    loadError.value = null;
  } catch (e) {
    loadError.value = reviewErrorMessage(e, '运维信息加载失败');
  } finally {
    loading.value = false;
  }
  void loadRetryable();
}

// ---------------- 结果未知、可重试的单子 ----------------
const retryable = ref<ReviewChange[]>([]);
const retrying = ref<number | null>(null);

async function loadRetryable() {
  try {
    const r = await api.list('history', 50, props.companyId);
    retryable.value = r.items.filter((c) => (c.meta as Record<string, unknown> | undefined)?.retryable === true);
  } catch {
    retryable.value = [];
  }
}

async function retry(c: ReviewChange) {
  retrying.value = Number(c.id);
  try {
    const out = await retryOpsRequest(Number(c.id));
    ElMessage.success(opsResultText(out.meta as Record<string, unknown>) || '已重试');
    await reloadAll();
  } catch (e) {
    if (e !== 'cancel') ElMessage.error(reviewErrorMessage(e, '重试失败'));
  } finally {
    retrying.value = null;
  }
}

async function reloadAll() {
  await Promise.all([load(), panel.value?.reload()]);
}

// ---------------- 发起 ----------------
const dialog = ref(false);
const current = ref<OpsActionDef | null>(null);
const form = ref<OpsForm>(emptyOpsForm());
const formError = ref('');
const submitting = ref(false);

const fields = computed(() => (current.value ? opsFields(current.value.action, form.value.kind) : []));
const catalog = computed(() => (ctx.value?.billing_catalog.status === 'ok' ? ctx.value.billing_catalog.data : null));
const delegations = computed(() => (ctx.value?.delegations.status === 'ok' ? (ctx.value.delegations.data?.items ?? []) : []));
const billing = computed(() => (ctx.value?.billing_state.status === 'ok' ? ctx.value.billing_state.data : null));

function open(a: OpsActionDef) {
  current.value = a;
  form.value = emptyOpsForm();
  // G2：统一点数模式下 billing 目录带 default_meter=points，赠送默认送点数（老的算力点在点数模式下送了不起作用）
  const defMeter = (catalog.value as { default_meter?: string } | null)?.default_meter;
  if (defMeter && (catalog.value?.meters ?? []).some((m) => m.key === defMeter)) form.value.meter = defMeter;
  if (a.action === 'revoke-partner') form.value.delegation_id = delegations.value[0]?.id ?? null;
  formError.value = '';
  dialog.value = true;
}

function today(): string {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

async function submit(reason: string) {
  const a = current.value;
  if (!a) return;
  const bad = validateReason(reason);
  if (bad) {
    formError.value = bad;
    return;
  }
  const built = buildOpsParams(a.action, form.value, today());
  if ('error' in built) {
    formError.value = built.error;
    return;
  }
  submitting.value = true;
  formError.value = '';
  try {
    await submitOpsRequest(a.action, props.companyId, built.params, reason);
    ElMessage.success('已提交，等待另一位员工复核');
    dialog.value = false;
    await reloadAll();
  } catch (e) {
    if (e !== 'cancel') formError.value = reviewErrorMessage(e, '提交失败');
  } finally {
    submitting.value = false;
  }
}

function hint(a: OpsActionDef): string | null {
  return ctx.value ? opsActionHint(a.action, ctx.value) : null;
}

function onChanged() {
  void load();
}

onMounted(load);
defineExpose({ reload: reloadAll });
</script>

<template>
  <div v-loading="loading" class="cc-ops">
    <ElAlert v-if="loadError" type="error" :title="loadError" :closable="false" class="mb-12px" />
    <template v-if="ctx">
      <ElAlert v-if="!ctx.enabled" type="warning" :closable="false" class="mb-12px" title="客户运维动作未开启（CS_OPS_ENABLED=false），只能查看运维单。" />
      <ElAlert type="info" :closable="false" class="mb-12px">
        <template #title>
          运维动作一律「发起 → 另一位员工复核 → 通过即执行」；全部为 L3：发起与复核都要二次验证（6 位动态码），都要写原因。执行结果会记到企业端「平台操作记录」。
        </template>
        <div class="text-12px">
          我：员工号 {{ ctx.me.staff_id ?? '—（按账号认人）' }} · 权限判定 {{ ctx.me.rbac }} · 二次验证
          {{ ctx.me.require_2fa ? (ctx.me.two_fa_available ? '必需' : '必需（员工服务未接入，暂不能发起）') : '已应急关闭' }}
          <span v-if="!ctx.notify_configured"> · 站内信通道未接入（不会通知客户，「重置超管」会失败）</span>
        </div>
      </ElAlert>

      <ElDescriptions :column="3" border size="small" class="mb-12px">
        <ElDescriptionsItem label="企业状态">
          <ElTag size="small" :type="labelOf(COMPANY_STATUS, ctx.company.company_status).type">{{ labelOf(COMPANY_STATUS, ctx.company.company_status).text }}</ElTag>
        </ElDescriptionsItem>
        <ElDescriptionsItem label="版本 / 到期">
          {{ billing?.edition_name || billing?.edition_code || ctx.company.edition_code || '—' }} ·
          {{ formatTime(billing?.expires_at ?? ctx.company.expires_at) }}
        </ElDescriptionsItem>
        <ElDescriptionsItem label="计费冻结">
          <template v-if="billing">
            <ElTag :type="billing.auto_deduct_frozen ? 'danger' : 'info'" size="small">自动扣费{{ billing.auto_deduct_frozen ? '已冻结' : '正常' }}</ElTag>
            <ElTag :type="billing.overage_suspended ? 'danger' : 'info'" size="small" class="ml-4px">超额续用{{ billing.overage_suspended ? '已停' : '正常' }}</ElTag>
          </template>
          <span v-else class="cc-muted">{{ ctx.billing_state.status === 'not_configured' ? '计费未接入' : '暂不可用' }}</span>
        </ElDescriptionsItem>
        <ElDescriptionsItem label="进行中的服务商委托">
          <span v-if="ctx.delegations.status === 'ok'">{{ delegations.length }} 张</span>
          <span v-else class="cc-muted">暂不可用</span>
        </ElDescriptionsItem>
        <ElDescriptionsItem label="待复核运维单">{{ ctx.pending_count }}</ElDescriptionsItem>
      </ElDescriptions>

      <div class="flex flex-wrap gap-8px mb-16px">
        <ElTooltip v-for="a in ctx.actions" :key="a.action" placement="top">
          <template #content>
            <div class="max-w-320px">
              {{ a.effect }}<br />
              权限点 {{ a.perm }} · {{ a.level }}{{ a.notify_customer ? ' · 通知客户超管' : '' }}
              <template v-if="hint(a)"><br />提示：{{ hint(a) }}</template>
            </div>
          </template>
          <ElButton :type="opsButtonType(a.action)" plain :disabled="!ctx.enabled" :class="`cc-ops-btn-${a.action}`" @click="open(a)">
            {{ a.label }}
            <ElTag size="small" class="ml-4px" effect="plain">{{ a.level }}{{ a.needs_2fa ? ' · 2FA' : '' }}</ElTag>
          </ElButton>
        </ElTooltip>
      </div>

      <ElAlert v-for="c in retryable" :key="c.id" type="warning" :closable="false" class="mb-8px">
        <template #title>运维单 #{{ c.id }}「{{ c.title }}」执行结果未知（下游超时）</template>
        <div class="flex items-center gap-8px">
          <span class="text-12px">用同一个幂等键再执行一次，不会重复生效。只有发起人以外的员工可以重试。</span>
          <ElButton size="small" type="warning" :loading="retrying === Number(c.id)" @click="retry(c)">重试执行</ElButton>
        </div>
      </ElAlert>
    </template>

    <AdminReviewPanel ref="panel" :api="api" :subject-id="companyId" title="运维单 · 待复核" empty-text="这家企业没有待复核的运维单" @changed="onChanged" />

    <SubmitReviewDialog
      v-model="dialog"
      :title="current ? `发起运维单：${current.label}` : '发起运维单'"
      :effect="current?.effect ?? null"
      :loading="submitting"
      @submit="submit"
    >
      <ElForm v-if="current" label-width="96px" size="default" class="mt-8px" @submit.prevent>
        <ElFormItem v-if="fields.includes('reason_type')" label="暂停原因">
          <ElRadioGroup v-model="form.reason_type">
            <ElRadioButton v-for="(l, k) in REASON_TYPE_LABEL" :key="k" :value="k">{{ l }}</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="fields.includes('scope')" label="范围">
          <ElRadioGroup v-model="form.scope">
            <ElRadioButton v-for="(l, k) in SCOPE_LABEL" :key="k" :value="k">{{ l }}</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="fields.includes('kind')" label="赠送">
          <ElRadioGroup v-model="form.kind">
            <ElRadioButton v-for="(l, k) in GIFT_KIND_LABEL" :key="k" :value="k">{{ l }}</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="fields.includes('meter')" label="计量项">
          <ElSelect v-model="form.meter" filterable class="w-240px">
            <ElOption v-for="m in catalog?.meters ?? [{ key: 'ai_points', name: '算力点', type: 'FLOW', unit: '点' }]" :key="m.key" :label="`${m.name}（${m.key}）`" :value="m.key" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="fields.includes('qty')" label="数量">
          <ElInputNumber v-model="form.qty" :min="1" :max="100000000" :step="100" />
        </ElFormItem>
        <ElFormItem v-if="fields.includes('pack_code')" label="资源包">
          <ElSelect v-model="form.pack_code" filterable placeholder="选择资源包" class="w-280px">
            <ElOption v-for="p in catalog?.packs ?? []" :key="p.code" :label="`${p.name}（${p.amount}）`" :value="p.code" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="fields.includes('days')" :label="current.action === 'extend' ? '延期天数' : '赠送天数'">
          <ElInputNumber v-model="form.days" :min="1" :max="366" />
        </ElFormItem>
        <ElFormItem v-if="fields.includes('valid_days')" label="有效天数">
          <ElInputNumber v-model="form.valid_days" :min="1" :max="3650" />
          <span v-if="form.kind === 'pack'" class="cc-muted ml-8px text-12px">留空 = 按包定义</span>
        </ElFormItem>
        <ElFormItem v-if="fields.includes('edition_code')" label="新版本">
          <ElSelect v-model="form.edition_code" placeholder="选择版本" class="w-200px">
            <ElOption v-for="e in catalog?.editions ?? []" :key="e.code" :label="`${e.name}（${e.code}）`" :value="e.code" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="fields.includes('expires_at')" label="到期日">
          <ElDatePicker v-model="form.expires_at" type="date" value-format="YYYY-MM-DD" placeholder="付费版本必填；免费版留空" />
        </ElFormItem>
        <ElFormItem v-if="fields.includes('cycle')" label="周期">
          <ElRadioGroup v-model="form.cycle">
            <ElRadioButton value="">不指定</ElRadioButton>
            <ElRadioButton value="MONTH">月</ElRadioButton>
            <ElRadioButton value="YEAR">年</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="fields.includes('delegation_id')" label="委托单">
          <ElSelect v-model="form.delegation_id" placeholder="选择进行中的委托单" class="w-320px">
            <ElOption v-for="d in delegations" :key="d.id" :label="`${d.no} · ${d.partner_name ?? '服务商'} · ${d.status}`" :value="d.id" />
          </ElSelect>
        </ElFormItem>
        <div class="cc-muted text-12px mb-4px">
          {{ current.level }}：发起需二次验证；复核人必须是另一位员工{{ current.notify_customer ? '；执行成功后站内信通知企业超管' : '' }}。下面「修改说明」即运维原因（至少 4 个字）。
        </div>
        <div v-if="hint(current)" class="text-12px text-[var(--el-color-warning)]">提示：{{ hint(current) }}</div>
        <div v-if="formError" class="text-12px text-[var(--el-color-danger)]">{{ formError }}</div>
      </ElForm>
    </SubmitReviewDialog>
  </div>
</template>

<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElCheckbox,
  ElInput,
  ElDialog,
  ElEmpty,
  ElMessage,
  ElRadio,
  ElRadioGroup,
  ElSkeleton,
  ElTable,
  ElTableColumn,
  ElTag,
  ElTooltip,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import BillingCheckout from '@/components/billing/billing-checkout.vue';
import {
  PURPOSES,
  PartnerFlowError,
  createApplication,
  fetchEligibility,
  formatCents,
  formatTime,
  newIdempotencyKey,
  partnerErrorText,
  refreshEligibility,
  showPartnerError,
} from '@/service/api/partner-flow';
import EligibilityItems from './eligibility-items.vue';

/**
 * 可申请的角色（P2 §8.1）：角色卡片 → 选档位 → 门槛逐条进度（未满足的「去完成」）→ 发起申请。
 *
 * 也承接伙伴中心「我的身份与套餐」跳过来的续费 / 升级 / 降级 / 加身份 / 退出（?purpose=&membership=）：
 * 这时只请求该身份相关的门槛，按钮文字换成对应用途。是否能点由后端求值决定（can_apply / blocked_reason），前端不自己判断门槛。
 */
defineOptions({ name: 'PartnerRoleCards' });

const props = defineProps<{ purpose?: Api.PartnerFlow.Purpose | null; membershipId?: string | null }>();
const emit = defineEmits<{ open: [no: string] }>();

const loading = ref(false);
const refreshing = ref(false);
const error = ref('');
const data = ref<Api.PartnerFlow.EligibilityList | null>(null);
/** 每张卡选中的档位 */
const picked = reactive<Record<string, string>>({});
const compareRole = ref<Api.PartnerFlow.RoleCard | null>(null);

const mode = computed<Api.PartnerFlow.Purpose>(() => props.purpose ?? 'onboard');
const needTier = computed(() => ['onboard', 'add_role', 'upgrade', 'downgrade'].includes(mode.value));
/** 入驻 / 加身份才需要选主体；续费、升级等针对已有身份 */
const chooseSubject = computed(() => !props.purpose || props.purpose === 'onboard' || props.purpose === 'add_role');

// ---------------- 主体类型（R3 P1-4） ----------------
/** 每张卡选的申请主体：COMPANY = 以当前企业（企业 / 个体户，A 按企业资料判断）；NATURAL_PERSON = 以本人 */
const subjectPick = reactive<Record<string, 'COMPANY' | 'NATURAL_PERSON'>>({});

function allowsPerson(role: Api.PartnerFlow.RoleCard) {
  return (role.allowed_subjects ?? []).includes('NATURAL_PERSON');
}

function allowsCompany(role: Api.PartnerFlow.RoleCard) {
  return role.subject_type_allowed !== false && (role.allowed_subjects ?? []).some((s) => s !== 'NATURAL_PERSON');
}

function subjectOf(role: Api.PartnerFlow.RoleCard): 'COMPANY' | 'NATURAL_PERSON' {
  return subjectPick[String(role.id)] ?? (allowsCompany(role) || !allowsPerson(role) ? 'COMPANY' : 'NATURAL_PERSON');
}

function asPerson(role: Api.PartnerFlow.RoleCard) {
  return chooseSubject.value && subjectOf(role) === 'NATURAL_PERSON';
}

/** 自然人申请时该档位是否免门槛（threshold_by_subject） */
function personSkipsThreshold(role: Api.PartnerFlow.RoleCard) {
  const tier = tierOf(role);
  return Boolean(tier?.threshold_skipped_subjects?.includes('NATURAL_PERSON'));
}

const personMemberships = computed(() => data.value?.person_memberships ?? []);

async function load() {
  loading.value = true;
  try {
    data.value = await fetchEligibility(props.purpose ? { purpose: props.purpose, membership_id: props.membershipId ?? undefined } : undefined);
    error.value = '';
    data.value.roles.forEach((r) => {
      const key = String(r.id);
      if (picked[key] && r.tiers.some((t) => String(t.id) === picked[key])) return;
      const first = r.tiers.find((t) => !t.current && t.can_apply !== false) ?? r.tiers.find((t) => !t.current) ?? r.tiers[0];
      if (first) picked[key] = String(first.id);
    });
  } catch (e) {
    error.value = partnerErrorText(e, '读取可申请角色失败');
  } finally {
    loading.value = false;
  }
}

watch(() => [props.purpose, props.membershipId], load, { immediate: true });

async function refresh() {
  refreshing.value = true;
  try {
    const r = await refreshEligibility();
    ElMessage.success(r?.queued === false && r.next_allowed_at ? `刚刚刷新过，${formatTime(r.next_allowed_at)} 后可再次刷新` : '已提交重新计算，数据稍后更新');
    await load();
  } catch (e) {
    showPartnerError(e, '刷新失败');
  } finally {
    refreshing.value = false;
  }
}

function tierOf(role: Api.PartnerFlow.RoleCard): Api.PartnerFlow.TierCard | undefined {
  return role.tiers.find((t) => String(t.id) === picked[String(role.id)]);
}

function evalOf(role: Api.PartnerFlow.RoleCard) {
  return (needTier.value ? tierOf(role)?.eligibility : null) ?? role.eligibility ?? null;
}

interface ApplyState {
  disabled: boolean;
  text: string;
  reason: string;
  resume?: string;
}

function applyState(role: Api.PartnerFlow.RoleCard): ApplyState {
  const label = PURPOSES[mode.value]?.label ?? '申请';
  if (role.in_flight) return { disabled: false, text: '继续办理', reason: '', resume: role.in_flight.instance_no };
  if (role.open === false) return { disabled: true, text: '暂不开放', reason: '该角色暂未开放申请' };
  if (asPerson(role)) {
    // 自然人：门槛按本人求值、由 A 在提交时校验；卡片上的门槛进度是企业的，不拿来拦
    if (role.person_held) return { disabled: true, text: '已是该角色', reason: '您个人已持有该角色' };
    const tier = tierOf(role);
    if (needTier.value && role.tiers.length && !tier) return { disabled: true, text: label, reason: '请先选择档位' };
    return { disabled: false, text: `以个人身份${label}${tier && needTier.value ? `「${tier.name}」` : ''}`, reason: '' };
  }
  if (chooseSubject.value && !allowsCompany(role)) {
    return { disabled: true, text: label, reason: allowsPerson(role) ? '当前企业的主体类型不能申请该角色，可选择以个人身份申请' : '当前主体类型不能申请该角色' };
  }
  if (mode.value === 'onboard' && role.held) return { disabled: true, text: '已是该角色', reason: '可在合作伙伴中心升级档位或续费' };
  if (role.cooldown_until) return { disabled: true, text: label, reason: `${formatTime(role.cooldown_until)} 之后可再次申请` };
  const tier = tierOf(role);
  if (needTier.value && role.tiers.length && !tier) return { disabled: true, text: label, reason: '请先选择档位' };
  if (tier?.current) return { disabled: true, text: label, reason: '这是当前档位' };
  const canApply = needTier.value && tier ? tier.can_apply : role.can_apply;
  const ev = evalOf(role);
  if (canApply === false || (canApply === undefined && ev && !ev.passed)) {
    return { disabled: true, text: label, reason: (tier?.blocked_reason ?? role.blocked_reason) || '还有条件没有满足，满足后即可申请' };
  }
  return { disabled: false, text: `${label}${tier && needTier.value ? `「${tier.name}」` : ''}`, reason: '' };
}

const confirm = reactive({
  visible: false,
  role: null as Api.PartnerFlow.RoleCard | null,
  reuse: true,
  reason: '',
  displayName: '',
  submitting: false,
  key: '',
  /** W5：提交前复查门槛被拦下时的结果（逐条显示差距） */
  blocked: null as { reason: string; result: Api.PartnerFlow.EvalResult | null } | null,
});

// ---------------- 入驻是否必交预存款（W5，Y §4：种子套餐 prepay_required_cents 为 0 时也要说清楚「不用交」） ----------------
/** 只在入驻 / 加身份时展示：A 建身份时按套餐 prepay_required_cents 补足预存款差额并入入驻缴费单（自然人主体不收） */
const showPrepay = computed(() => mode.value === 'onboard' || mode.value === 'add_role');

function prepayText(tier: Api.PartnerFlow.TierCard | undefined) {
  const cents = Number(tier?.prepay_cents ?? 0);
  return cents > 0 ? `是，${formatCents(cents)}` : '否';
}

function prepayHint(tier: Api.PartnerFlow.TierCard | undefined) {
  const cents = Number(tier?.prepay_cents ?? 0);
  return cents > 0
    ? `入驻时预存款余额需达到 ${formatCents(cents)}，不足部分并入入驻缴费单一起缴纳；预存款仍归您所有，可用于支付年费等平台费用。`
    : '该档位入驻不要求预存款，需要时可在合作伙伴中心的钱包页自行充值。';
}

// ---------------- 提交前复查门槛（W5，Y §4：升级被门槛拦下原本是「先回 200、再异步撤销 + 站内信」） ----------------
/** 入驻 / 加身份 / 升级会过门槛：卡片上的结果可能是几分钟前的缓存，提交前用 GET /flow/eligibility 重新查一次 */
const PRECHECK_PURPOSES: Api.PartnerFlow.Purpose[] = ['onboard', 'add_role', 'upgrade'];

/**
 * 返回 null = 可以提交；否则返回拦截原因。只在后端说 block_apply（不满足就不让申请）时拦——
 * fetchEligibility 已把 block_apply=false（不满足也可申请，审核时人工看）折算进 can_apply。
 * 查询本身失败时不拦（eligibilityOf 失败返回 null），以提交时服务端强制重算为准。
 * 自然人主体的门槛按本人由 A 在提交时校验，卡片上的是企业的，这里不查。
 */
async function precheck(role: Api.PartnerFlow.RoleCard): Promise<{ reason: string; result: Api.PartnerFlow.EvalResult | null } | null> {
  if (!PRECHECK_PURPOSES.includes(mode.value) || asPerson(role)) return null;
  const fresh = await fetchEligibility({ purpose: mode.value, membership_id: props.membershipId ?? undefined, role_id: role.id });
  const r = fresh.roles.find((x) => String(x.id) === String(role.id));
  if (!r) return null;
  if (needTier.value && r.tiers.length) {
    const t = r.tiers.find((x) => String(x.id) === picked[String(role.id)]);
    if (!t || t.can_apply !== false) return null;
    return { reason: t.blocked_reason || '还有申请条件没有满足，满足后才能提交', result: t.eligibility ?? null };
  }
  if (r.can_apply !== false) return null;
  return { reason: r.blocked_reason || '还有申请条件没有满足，满足后才能提交', result: r.eligibility ?? null };
}

// ---------------- 收银台（续费 / 无流程换档直接建单，R3 P1-6） ----------------
const checkout = reactive({ visible: false, orderNo: null as string | null });

function openCheckout(orderNo: string) {
  checkout.orderNo = orderNo;
  checkout.visible = true;
}

function onPaid() {
  checkout.visible = false;
  ElMessage.success('支付成功，身份状态稍后更新');
  load();
}
/** 退出 / 恢复 / 资料变更要写原因（A 的退出接口原因必填） */
const needReason = computed(() => ['exit', 'reactivate', 'profile_change'].includes(mode.value));

function onApply(role: Api.PartnerFlow.RoleCard) {
  const st = applyState(role);
  if (st.resume) {
    emit('open', st.resume);
    return;
  }
  confirm.role = role;
  confirm.reuse = true;
  confirm.reason = '';
  confirm.displayName = data.value?.person_subject?.name ?? '';
  confirm.key = newIdempotencyKey();
  confirm.blocked = null;
  confirm.visible = true;
}

async function submitApply() {
  const role = confirm.role;
  if (!role) return;
  if (mode.value === 'exit' && !confirm.reason.trim()) {
    ElMessage.warning('请填写退出原因');
    return;
  }
  confirm.submitting = true;
  try {
    // W5：提交前复查门槛；被拦下就不发请求，弹窗里逐条列出差距，同时刷新卡片
    confirm.blocked = await precheck(role);
    if (confirm.blocked) {
      load();
      return;
    }
    const tier = needTier.value ? tierOf(role) : undefined;
    const person = asPerson(role);
    const r = await createApplication(
      {
        role_id: role.id,
        tier_id: tier?.id ?? null,
        purpose: mode.value === 'onboard' && data.value?.roles.some((x) => x.held) ? 'add_role' : mode.value,
        membership_id: props.membershipId ?? role.membership_id ?? null,
        reuse_last: confirm.reuse,
        reason: confirm.reason.trim() || undefined,
        subject_type: person ? 'NATURAL_PERSON' : null,
        display_name: person ? confirm.displayName.trim() || undefined : undefined,
      },
      confirm.key,
    );
    confirm.visible = false;
    if (r.renewed) {
      ElMessage.success('续费已生效');
      load();
    } else if (r.instance_no) {
      ElMessage.success('申请已发起');
      emit('open', r.instance_no);
    } else if (r.order_no) {
      // 续费（及没配流程的换档）不走流程：A 已建待付订单，直接打开收银台
      ElMessage.success('订单已生成，请完成支付');
      openCheckout(r.order_no);
    } else {
      // A 已受理；没配流程或流程还在生成，稍后在「我的申请」里能看到
      ElMessage.success('已提交，流程生成后可在「我的申请」中查看办理进度');
      load();
    }
  } catch (e) {
    // 点申请时服务端强制重算门槛（P2 §2.3），可能和卡片上的缓存结果不一致：J 的统一弹窗逐条列出差距，同时刷新卡片
    if (e instanceof PartnerFlowError && e.code === 'ELIGIBILITY_NOT_MET') {
      confirm.visible = false;
      load();
    }
    showPartnerError(e, '发起申请失败');
  } finally {
    confirm.submitting = false;
  }
}

// A 的主体枚举是 ENTERPRISE / INDIVIDUAL_BUSINESS / NATURAL_PERSON（R3 P2：原字典对不上）；旧值保留兼容
const subjectText: Record<string, string> = {
  ENTERPRISE: '企业',
  INDIVIDUAL_BUSINESS: '个体户',
  NATURAL_PERSON: '自然人',
  COMPANY: '企业',
  INDIVIDUAL_BIZ: '个体户',
  PERSON: '自然人',
};

const MS_STATUS_TEXT: Record<string, string> = {
  APPLYING: '申请中',
  ONBOARDING: '入驻中',
  ACTIVE: '正常',
  GRACE: '宽限期',
  SUSPENDED: '已暂停',
  DEACTIVATED: '已停用',
  EXITING: '退出中',
  EXITED: '已退出',
};
</script>

<template>
  <div class="prc">
    <div class="prc-bar">
      <ElAlert
        v-if="purpose && purpose !== 'onboard'"
        type="info"
        :closable="false"
        show-icon
        :title="`正在办理：${PURPOSES[purpose]?.label ?? purpose}（${PURPOSES[purpose]?.hint ?? ''}）`"
        class="prc-bar__alert"
      />
      <span v-else class="prc-muted">选择想成为的角色和档位，满足门槛后即可申请。门槛数据每天凌晨更新一次，可手动刷新。</span>
      <ElButton :icon="Refresh" :loading="refreshing" @click="refresh">刷新数据</ElButton>
    </div>

    <!-- 本人以自然人身份持有 / 在办的伙伴身份（/me 的 person_memberships，R3 P1-4） -->
    <div v-if="personMemberships.length" class="prc-person">
      <span class="prc-label">我的个人伙伴身份</span>
      <span v-for="m in personMemberships" :key="m.id" class="prc-person__item">
        <b>{{ m.role_type_name }}</b>
        <span v-if="m.plan_name" class="prc-muted">· {{ m.plan_name }}</span>
        <ElTag size="small" effect="plain">{{ MS_STATUS_TEXT[m.status] ?? m.status }}</ElTag>
        <ElButton v-if="m.current_flow_instance_no" link type="primary" size="small" @click="emit('open', m.current_flow_instance_no)">查看办理进度</ElButton>
        <ElButton v-else-if="m.pending_order_no" link type="primary" size="small" @click="openCheckout(m.pending_order_no)">去支付</ElButton>
      </span>
    </div>

    <ElSkeleton v-if="loading && !data" :rows="6" animated />
    <ElAlert v-else-if="error" type="error" :title="error" show-icon :closable="false" />
    <ElEmpty v-else-if="!data?.roles.length" description="暂时没有可申请的角色" />

    <div v-else class="prc-grid">
      <ElCard v-for="role in data.roles" :key="role.id" shadow="hover" class="prc-card" :class="{ 'is-closed': role.open === false }">
        <div class="prc-card__head">
          <h3 class="prc-card__name">{{ role.name }}</h3>
          <ElTag v-if="role.held" type="success" size="small">已持有</ElTag>
          <ElTag v-if="role.in_flight" type="warning" size="small">申请中</ElTag>
          <ElTag v-if="role.open === false" type="info" size="small">暂不开放</ElTag>
        </div>
        <p v-if="role.description" class="prc-card__desc">{{ role.description }}</p>
        <div v-if="role.allowed_subjects?.length" class="prc-subjects">
          <span class="prc-muted">可申请主体：</span>
          <ElTag v-for="s in role.allowed_subjects" :key="s" size="small" effect="plain">{{ subjectText[s] ?? s }}</ElTag>
          <ElTag v-if="role.person_held" size="small" type="success">个人已持有</ElTag>
        </div>
        <div v-if="chooseSubject && allowsPerson(role) && !role.in_flight && role.open !== false" class="prc-subject-pick">
          <span class="prc-label">申请主体</span>
          <ElRadioGroup :model-value="subjectOf(role)" size="small" @update:model-value="(v: any) => (subjectPick[String(role.id)] = v)">
            <ElRadio value="COMPANY" :disabled="!allowsCompany(role)">当前企业</ElRadio>
            <ElRadio value="NATURAL_PERSON">我个人（自然人）</ElRadio>
          </ElRadioGroup>
        </div>

        <div v-if="needTier && role.tiers.length" class="prc-tiers">
          <div class="prc-tiers__head">
            <span class="prc-label">选择档位</span>
            <ElButton link type="primary" size="small" @click="compareRole = role">套餐对比</ElButton>
          </div>
          <ElRadioGroup v-model="picked[String(role.id)]" class="prc-tiers__list">
            <ElRadio v-for="t in role.tiers" :key="t.id" :value="String(t.id)" :disabled="t.current" border class="prc-tier">
              <span class="prc-tier__name">{{ t.name }}</span>
              <ElTag v-if="t.current" size="small" type="info">当前</ElTag>
              <span class="prc-tier__fee">
                {{ t.annual_fee_cents ? `年费 ${formatCents(t.annual_fee_cents)}` : '免年费' }}
                <template v-if="t.deposit_cents">· 保证金 {{ formatCents(t.deposit_cents) }}</template>
                <template v-if="showPrepay && !asPerson(role)">· 入驻必交预存款：{{ prepayText(t) }}</template>
              </span>
            </ElRadio>
          </ElRadioGroup>
        </div>

        <div class="prc-eval">
          <div class="prc-label">申请条件</div>
          <ElAlert
            v-if="asPerson(role)"
            type="info"
            :closable="false"
            :title="personSkipsThreshold(role) ? '以个人身份申请该档位不设门槛，提交后需完成实名等流程步骤' : '以个人身份申请时，条件按您本人校验，以提交时的结果为准'"
          />
          <EligibilityItems v-else :result="evalOf(role)" show-guide />
        </div>

        <div class="prc-foot">
          <span v-if="applyState(role).reason" class="prc-muted">{{ applyState(role).reason }}</span>
          <ElTooltip :disabled="!applyState(role).disabled" :content="applyState(role).reason" placement="top">
            <span class="prc-foot__btn">
              <ElButton type="primary" :disabled="applyState(role).disabled" @click="onApply(role)">{{ applyState(role).text }}</ElButton>
            </span>
          </ElTooltip>
        </div>
      </ElCard>
    </div>

    <ElDialog :model-value="Boolean(compareRole)" :title="`${compareRole?.name ?? ''} · 套餐对比`" width="720px" @close="compareRole = null">
      <ElTable v-if="compareRole" :data="compareRole.tiers" border size="small">
        <ElTableColumn prop="name" label="档位" width="110" />
        <ElTableColumn label="年费" width="110" align="right">
          <template #default="{ row }">{{ row.annual_fee_cents ? formatCents(row.annual_fee_cents) : '免费' }}</template>
        </ElTableColumn>
        <ElTableColumn label="保证金" width="110" align="right">
          <template #default="{ row }">{{ row.deposit_cents ? formatCents(row.deposit_cents) : '-' }}</template>
        </ElTableColumn>
        <ElTableColumn v-if="showPrepay" label="入驻必交预存款" width="130" align="right">
          <template #default="{ row }">{{ prepayText(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="权益与说明">
          <template #default="{ row }">
            <div v-if="row.description" class="prc-muted">{{ row.description }}</div>
            <ElTag v-for="h in row.highlights ?? []" :key="h" size="small" effect="plain" class="mr-4px mb-4px">{{ h }}</ElTag>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElDialog>

    <ElDialog v-model="confirm.visible" title="确认发起申请" width="460px" :close-on-click-modal="false">
      <template v-if="confirm.role">
        <p>
          {{ PURPOSES[mode]?.label ?? '申请' }}：<b>{{ confirm.role.name }}</b>
          <template v-if="needTier && tierOf(confirm.role)">· {{ tierOf(confirm.role)?.name }}</template>
        </p>
        <p class="prc-muted">发起后按流程逐步办理（填写资料、上传材料、平台审核、缴费等），进度可在「我的申请」查看。</p>
        <ElAlert
          v-if="showPrepay && needTier && !asPerson(confirm.role) && tierOf(confirm.role)"
          :type="Number(tierOf(confirm.role)?.prepay_cents ?? 0) > 0 ? 'warning' : 'info'"
          :closable="false"
          :title="`入驻是否必交预存款：${prepayText(tierOf(confirm.role))}`"
          :description="prepayHint(tierOf(confirm.role))"
          class="mb-8px"
        />
        <template v-if="confirm.blocked">
          <ElAlert type="error" :closable="false" show-icon :title="`暂不能提交：${confirm.blocked.reason}`" class="mb-8px" />
          <EligibilityItems v-if="confirm.blocked.result" :result="confirm.blocked.result" show-guide compact />
        </template>
        <template v-if="asPerson(confirm.role)">
          <p class="prc-muted">以<b>您个人（自然人）</b>的身份申请，身份归属于您本人，不属于当前企业。</p>
          <ElInput v-model="confirm.displayName" maxlength="64" placeholder="对外显示名称（可空，默认用账号姓名）" class="mb-8px" />
        </template>
        <ElCheckbox v-if="!['onboard', 'add_role', 'upgrade', 'downgrade', 'renew', 'exit'].includes(mode)" v-model="confirm.reuse">带入上次申请填写的资料</ElCheckbox>
        <ElInput v-if="needReason" v-model="confirm.reason" type="textarea" :rows="3" maxlength="255" show-word-limit :placeholder="mode === 'exit' ? '退出原因（必填）' : '说明（可空）'" class="mt-8px" />
      </template>
      <template #footer>
        <ElButton @click="confirm.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="confirm.submitting" :disabled="Boolean(confirm.blocked)" @click="submitApply">发起申请</ElButton>
      </template>
    </ElDialog>

    <BillingCheckout v-model="checkout.visible" :order-no="checkout.orderNo" @paid="onPaid" />
  </div>
</template>

<style scoped>
.prc-person {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 16px;
  padding: 8px 12px;
  margin-bottom: 12px;
  border-radius: 8px;
  background: var(--el-fill-color-light);
}

.prc-person__item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.prc-subject-pick {
  display: flex;
  align-items: center;
  gap: 10px;
}

.prc-bar {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 14px;
}

.prc-bar > :first-child {
  flex: 1;
}

.prc-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.prc-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(360px, 1fr));
  gap: 14px;
}

.prc-card {
  display: flex;
  flex-direction: column;
  border-radius: 10px;
}

.prc-card :deep(.el-card__body) {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 10px;
}

.prc-card.is-closed {
  opacity: 0.7;
}

.prc-card__head {
  display: flex;
  align-items: center;
  gap: 8px;
}

.prc-card__name {
  margin: 0;
  font-size: 16px;
  font-weight: 700;
}

.prc-card__desc {
  margin: 0;
  font-size: 13px;
  line-height: 1.6;
  color: var(--el-text-color-regular);
}

.prc-subjects {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
}

.prc-label {
  margin-bottom: 6px;
  font-size: 13px;
  font-weight: 600;
}

.prc-tiers__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.prc-tiers__list {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 6px;
}

.prc-tier {
  width: 100%;
  height: auto;
  margin-right: 0 !important;
  padding: 8px 12px;
}

.prc-tier__name {
  margin-right: 6px;
  font-weight: 600;
}

.prc-tier__fee {
  margin-left: 6px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.prc-eval {
  padding: 10px 12px;
  border-radius: 8px;
  background: var(--el-fill-color-lighter);
}

.prc-foot {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 10px;
  margin-top: auto;
}

.prc-foot__btn {
  display: inline-block;
}
</style>

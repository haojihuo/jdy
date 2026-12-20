<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElDatePicker,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElRadio,
  ElRadioGroup,
  ElSelect,
  ElStep,
  ElSteps,
  ElSwitch,
  ElTag,
} from 'element-plus';
import { fetchOrgMembers } from '@/service/api/org';
import {
  createDelegationDraft,
  customerDelegationAction,
  emptyScope,
  fetchDelegablePartners,
  fetchDelegationTemplates,
  updateDelegationDraft,
} from '@/service/api/partner-delegation';
import { usePartnerError } from '@/components/partner/use-partner-error';
import { KIND_LABEL, kindsText } from '@/components/delegation/delegation-dict';
import ScopeEditor from './scope-editor.vue';

/**
 * 发起委托向导（P5 §4.1、§9.4）：① 选服务商 ② 选模板与范围 ③ 时间与 AI 点数 ④ 需求说明与审核人 → 存草稿 / 发送。
 * 服务商只能从已建立合作且具备委托能力的伙伴里选（后端 customer/partners 已过滤）；搭建类在沙箱开关关闭时后端返回 FEATURE_DISABLED。
 */
defineOptions({ name: 'DelegationCreateWizard' });

const props = defineProps<{ visible: boolean; draft?: Api.PartnerDelegation.Delegation | null; sandboxEnabled?: boolean }>();

/** 需要沙箱的模板在沙箱开关关着时不能选（R3 P2：原来忽略后端的 available，选了到发送才报 FEATURE_DISABLED） */
function templateAvailable(t: Api.PartnerDelegation.Template): boolean {
  if (t.available === false) return false;
  return props.sandboxEnabled !== false || !(t.requires_sandbox ?? (t.types ?? []).some((k) => k !== 'data'));
}
const emit = defineEmits<{ 'update:visible': [v: boolean]; saved: [d: Api.PartnerDelegation.Delegation] }>();

const { handlePartnerError } = usePartnerError();

const FALLBACK_TEMPLATES: Api.PartnerDelegation.Template[] = [
  { code: 'T1', name: '新建系统', types: ['build_new'], description: '服务商在沙箱里搭建新系统，审核通过后安装进生产', requires_sandbox: true },
  { code: 'T2', name: '修改指定系统', types: ['modify'], description: '把选定系统克隆进沙箱修改，期间生产加设计锁', requires_sandbox: true },
  { code: 'T3', name: '数据维护', types: ['data'], description: '直接在生产里按栏目维护数据，每条写操作留痕可回滚' },
  { code: 'T4', name: '组合', types: ['build_new', 'modify', 'data'], description: '以上组合，范围逐项勾选', requires_sandbox: true },
];

const step = ref(0);
const saving = ref(false);
const partners = ref<Api.PartnerDelegation.PartnerOption[]>([]);
const templates = ref<Api.PartnerDelegation.Template[]>(FALLBACK_TEMPLATES);
const loadingOptions = ref(false);
const reviewerOptions = ref<{ user_id: number; name: string }[]>([]);
const reviewerLoading = ref(false);

function blank(): Api.PartnerDelegation.DraftInput {
  return {
    partner_subject_id: null,
    membership_id: null,
    template_code: 'T3',
    types: ['data'],
    scope: emptyScope(),
    accept_hours: 24,
    first_enter_hours: 48,
    deliver_by: null,
    access_expires_at: null,
    ai_payer: 'PARTNER',
    ai_cap_points: 2000,
    max_staff: 3,
    reviewer_user_ids: [],
    requirement_md: '',
    attachment_file_ids: [],
  };
}

const form = reactive<Api.PartnerDelegation.DraftInput>(blank());

const selectedPartner = computed(() => partners.value.find((p) => p.partner_subject_id === form.partner_subject_id) ?? null);
const template = computed(() => templates.value.find((t) => t.code === form.template_code) ?? null);
const hasData = computed(() => form.types.includes('data'));
const hasBuild = computed(() => form.types.includes('build_new') || form.types.includes('modify'));
const scopeModes = computed<Api.PartnerDelegation.SystemMode[]>(() => {
  const m: Api.PartnerDelegation.SystemMode[] = [];
  if (form.types.includes('modify')) m.push('modify');
  if (form.types.includes('data')) m.push('data');
  return m;
});

/** 伙伴具备的委托能力是否覆盖本次类型（硬件服务商没有搭建能力，P1 §2.2） */
const capabilityGap = computed(() => {
  const p = selectedPartner.value;
  if (!p || !p.capabilities.length) return '';
  const need: string[] = [];
  if (hasBuild.value && !p.capabilities.includes('CAP_DELEGATE_BUILD')) need.push('搭建委托');
  if (hasData.value && !p.capabilities.includes('CAP_DELEGATE_DATA')) need.push('数据委托');
  return need.length ? `该服务商的身份没有「${need.join('、')}」能力，不能接这类委托` : '';
});

function pickTemplate(code: string) {
  const t = templates.value.find((x) => x.code === code);
  if (t && !templateAvailable(t)) return;
  form.template_code = code;
  form.types = t?.types?.length ? [...t.types] : ['data'];
  // 换类型后清掉不再允许的系统方式
  form.scope = {
    ...form.scope,
    systems: form.scope.systems.filter((s) => scopeModes.value.includes(s.mode)),
  };
}

async function loadOptions() {
  loadingOptions.value = true;
  try {
    const [p, t] = await Promise.allSettled([fetchDelegablePartners(), fetchDelegationTemplates()]);
    if (p.status === 'fulfilled') partners.value = p.value;
    else handlePartnerError(p.reason, '可委托的服务商加载失败');
    if (t.status === 'fulfilled' && t.value.length) templates.value = t.value;
    // 当前选中的模板不可用（沙箱未开放）：换成第一个可用的
    const cur = templates.value.find((x) => x.code === form.template_code);
    if (!props.draft && cur && !templateAvailable(cur)) {
      const first = templates.value.find(templateAvailable);
      if (first) pickTemplate(first.code);
    }
  } finally {
    loadingOptions.value = false;
  }
}

async function searchReviewers(keyword: string) {
  reviewerLoading.value = true;
  try {
    const r = await fetchOrgMembers({ keyword, page: 1, page_size: 20 });
    reviewerOptions.value = r.items.map((m) => ({ user_id: m.user_id, name: m.display_name }));
  } catch {
    reviewerOptions.value = [];
  } finally {
    reviewerLoading.value = false;
  }
}

watch(
  () => props.visible,
  (v) => {
    if (!v) return;
    step.value = 0;
    Object.assign(form, blank());
    if (props.draft) {
      const d = props.draft;
      Object.assign(form, {
        partner_subject_id: d.partner_subject_id || null,
        membership_id: d.membership_id,
        template_code: d.template_code || 'T3',
        types: d.types.length ? d.types : ['data'],
        scope: d.scope,
        deliver_by: d.deliver_by,
        access_expires_at: d.access_expires_at,
        ai_payer: d.ai_payer,
        ai_cap_points: d.ai_cap_points,
        max_staff: d.max_staff,
        reviewer_user_ids: d.reviewer_user_ids,
        requirement_md: d.requirement_md,
        attachment_file_ids: d.attachment_file_ids,
      });
    }
    loadOptions();
    searchReviewers('');
  },
  { immediate: true },
);

function stepError(i: number): string {
  if (i === 0) {
    if (!form.partner_subject_id) return '请选择服务商';
    if (capabilityGap.value) return capabilityGap.value;
  }
  if (i === 1) {
    if (!form.types.length) return '请选择委托类型';
    if (hasData.value && !form.scope.systems.some((s) => s.mode === 'data' && s.columns.length)) {
      return '数据维护至少要勾选一个栏目的操作';
    }
    if (form.types.includes('modify') && !form.scope.systems.some((s) => s.mode === 'modify')) return '修改已有系统请至少选择一个系统';
  }
  if (i === 2) {
    if (!form.deliver_by) return '请填写交付期限';
    if (Date.parse(form.deliver_by) <= Date.now()) return '交付期限必须晚于现在';
    if (form.ai_payer === 'CUSTOMER' && form.ai_cap_points !== null && form.ai_cap_points < 0) return 'AI 点数上限不能为负';
  }
  if (i === 3) {
    if (!form.requirement_md.trim()) return '请填写需求说明';
    if (form.reviewer_user_ids.length > 3) return '审核人最多 3 人';
  }
  return '';
}

function next() {
  const err = stepError(step.value);
  if (err) {
    ElMessage.warning(err);
    return;
  }
  step.value += 1;
}

async function save(send: boolean) {
  for (let i = 0; i < 4; i += 1) {
    const err = stepError(i);
    if (err) {
      step.value = i;
      ElMessage.warning(err);
      return;
    }
  }
  saving.value = true;
  try {
    const payload: Api.PartnerDelegation.DraftInput = {
      ...form,
      membership_id: form.membership_id ?? selectedPartner.value?.membership_id ?? null,
      ai_cap_points: form.ai_payer === 'CUSTOMER' ? form.ai_cap_points : null,
    };
    let d = props.draft ? await updateDelegationDraft(props.draft.id, payload) : await createDelegationDraft(payload);
    if (send) {
      await customerDelegationAction(d.id, 'send');
      d = { ...d, status: 'PENDING_ACCEPT' };
      ElMessage.success('委托已发送，等待服务商接受');
    } else {
      ElMessage.success('草稿已保存');
    }
    emit('saved', d);
    emit('update:visible', false);
  } catch (e) {
    handlePartnerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

function disabledPast(d: Date) {
  return d.getTime() < Date.now() - 86_400_000;
}
</script>

<template>
  <ElDialog
    :model-value="visible"
    :title="draft ? `编辑委托草稿 ${draft.no}` : '发起委托'"
    width="920px"
    top="6vh"
    :close-on-click-modal="false"
    destroy-on-close
    @update:model-value="(v: boolean) => emit('update:visible', v)"
  >
    <ElSteps :active="step" finish-status="success" align-center class="mb-18px">
      <ElStep title="选服务商" />
      <ElStep title="模板与范围" />
      <ElStep title="时间与 AI 点数" />
      <ElStep title="需求与审核人" />
    </ElSteps>

    <div class="wizard-body">
      <!-- ① 服务商 -->
      <div v-show="step === 0" v-loading="loadingOptions">
        <ElAlert
          v-if="!partners.length && !loadingOptions"
          type="info"
          :closable="false"
          show-icon
          title="还没有可以委托的服务商"
          description="只能向已建立合作关系、且具备委托能力的服务商发起委托。请先在「服务商名录」里找服务商并建立合作。"
        />
        <div class="partner-grid">
          <div
            v-for="p in partners"
            :key="p.partner_subject_id"
            class="partner-card"
            :class="{ 'partner-card--active': form.partner_subject_id === p.partner_subject_id }"
            @click="form.partner_subject_id = p.partner_subject_id"
          >
            <div class="font-medium">{{ p.name }}</div>
            <div class="mt-4px text-12px text-#909399">{{ p.role_type_name || p.role_type_code || '服务商' }}</div>
            <div class="mt-6px flex flex-wrap gap-4px">
              <ElTag v-if="p.capabilities.includes('CAP_DELEGATE_BUILD')" size="small" type="success" effect="plain">可接搭建</ElTag>
              <ElTag v-if="p.capabilities.includes('CAP_DELEGATE_DATA')" size="small" type="primary" effect="plain">可接数据维护</ElTag>
            </div>
          </div>
        </div>
        <ElAlert v-if="capabilityGap" class="mt-10px" type="warning" :closable="false" :title="capabilityGap" />
      </div>

      <!-- ② 模板与范围 -->
      <div v-show="step === 1">
        <ElRadioGroup :model-value="form.template_code" class="mb-12px" @update:model-value="(v) => pickTemplate(String(v))">
          <ElRadio v-for="t in templates" :key="t.code" :value="t.code" border class="mb-6px" :disabled="!templateAvailable(t)">
            {{ t.name }}<span class="ml-4px text-12px text-#909399">（{{ kindsText(t.types) }}）</span>
            <span v-if="!templateAvailable(t)" class="ml-4px text-12px text-#e6a23c">暂未开放</span>
          </ElRadio>
        </ElRadioGroup>
        <div v-if="template?.description" class="mb-10px text-12px text-#909399">{{ template.description }}</div>
        <ScopeEditor v-if="scopeModes.length" v-model="form.scope" :modes="scopeModes" />
        <div v-if="form.types.includes('build_new')" class="mb-10px text-13px text-#606266">
          新建系统：服务商在沙箱企业里搭建，审核通过后安装进生产，先只对审核人可见（灰度），你确认后再全员上线。
        </div>
        <div v-if="hasBuild" class="build-objects">
          <span class="text-13px text-#606266">额外授权（默认不交出）：</span>
          <ElCheckbox v-model="form.scope.objects.publish_config">发布配置（谁能看、数据范围）</ElCheckbox>
          <ElCheckbox v-model="form.scope.objects.data_factory">数据工厂</ElCheckbox>
          <ElCheckbox v-model="form.scope.objects.ai_tools">AI 小工具</ElCheckbox>
          <ElCheckbox v-if="form.types.includes('build_new')" v-model="form.scope.objects.ai_studio">AI 生成系统</ElCheckbox>
        </div>
        <div v-if="form.types.includes('modify')" class="mt-8px flex items-center gap-8px text-13px">
          <ElSwitch v-model="form.scope.with_sample_data" size="small" />
          克隆脱敏样例数据进沙箱（每表最多 200 条，手机号 / 身份证 / 银行卡 / 地址打码，附件不复制）
        </div>
        <div v-if="hasData" class="mt-8px flex items-center gap-8px text-13px">
          一次删除超过
          <ElInputNumber v-model="form.scope.bulk_delete_confirm" :min="1" :max="1000" size="small" controls-position="right" />
          条时需要我方二次确认
        </div>
      </div>

      <!-- ③ 时间与 AI 点数 -->
      <ElForm v-show="step === 2" label-width="140px" class="max-w-640px">
        <ElFormItem label="交付期限" required>
          <ElDatePicker v-model="form.deliver_by" type="datetime" value-format="YYYY-MM-DDTHH:mm:ssZ" :disabled-date="disabledPast" placeholder="服务商需在此前提交" />
        </ElFormItem>
        <ElFormItem label="访问有效期至">
          <ElDatePicker v-model="form.access_expires_at" type="datetime" value-format="YYYY-MM-DDTHH:mm:ssZ" :disabled-date="disabledPast" placeholder="默认 = 交付期限 + 14 天验收" clearable />
        </ElFormItem>
        <ElFormItem label="接受时限">
          <ElInputNumber v-model="form.accept_hours" :min="1" :max="168" controls-position="right" />
          <span class="ml-8px text-12px text-#909399">小时，超时自动过期</span>
        </ElFormItem>
        <ElFormItem label="首次进入时限">
          <ElInputNumber v-model="form.first_enter_hours" :min="1" :max="336" controls-position="right" />
          <span class="ml-8px text-12px text-#909399">小时（接受后起算），超时会提醒双方</span>
        </ElFormItem>
        <ElFormItem label="最多进入人数">
          <ElInputNumber v-model="form.max_staff" :min="1" :max="50" controls-position="right" />
        </ElFormItem>
        <ElFormItem label="AI 点数谁出">
          <ElRadioGroup v-model="form.ai_payer">
            <ElRadio value="PARTNER">服务商承担（默认）</ElRadio>
            <ElRadio value="CUSTOMER">本企业承担</ElRadio>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="form.ai_payer === 'CUSTOMER'" label="本企业承担上限">
          <ElInputNumber v-model="form.ai_cap_points" :min="0" :step="500" controls-position="right" />
          <span class="ml-8px text-12px text-#909399">点；到上限后服务商不能再用本企业的点数。委托进行中也可以改</span>
        </ElFormItem>
      </ElForm>

      <!-- ④ 需求与审核人 -->
      <ElForm v-show="step === 3" label-width="100px">
        <ElFormItem label="需求说明" required>
          <ElInput v-model="form.requirement_md" type="textarea" :rows="8" maxlength="20000" show-word-limit placeholder="要做什么、验收标准、注意事项（支持 Markdown）" />
        </ElFormItem>
        <ElFormItem label="审核人">
          <ElSelect
            v-model="form.reviewer_user_ids"
            multiple
            filterable
            remote
            :remote-method="searchReviewers"
            :loading="reviewerLoading"
            :multiple-limit="3"
            placeholder="企业内 1–3 人，默认发起人"
            class="w-420px"
          >
            <ElOption v-for="m in reviewerOptions" :key="m.user_id" :label="m.name" :value="m.user_id" />
          </ElSelect>
        </ElFormItem>
        <ElAlert type="info" :closable="false" show-icon class="mt-6px">
          <template #title>
            委托类型：{{ form.types.map((k) => KIND_LABEL[k]).join(' + ') }}；服务商：{{ selectedPartner?.name || '—' }}。
            发送后服务商在接受时限内确认；服务商员工用自己的账号进入，全程留痕、带水印，你可以随时暂停或收回。
          </template>
        </ElAlert>
      </ElForm>
    </div>

    <template #footer>
      <ElButton v-if="step > 0" @click="step -= 1">上一步</ElButton>
      <ElButton v-if="step < 3" type="primary" @click="next">下一步</ElButton>
      <template v-else>
        <ElButton :loading="saving" @click="save(false)">存草稿</ElButton>
        <ElButton type="primary" :loading="saving" @click="save(true)">发送给服务商</ElButton>
      </template>
    </template>
  </ElDialog>
</template>

<style scoped>
.wizard-body {
  min-height: 320px;
  max-height: 62vh;
  overflow: auto;
  padding: 0 4px;
}
.partner-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
  gap: 10px;
}
.partner-card {
  padding: 12px;
  border: 1px solid var(--el-border-color);
  border-radius: 8px;
  cursor: pointer;
  transition: all 0.15s;
}
.partner-card:hover {
  border-color: var(--el-color-primary-light-5);
}
.partner-card--active {
  border-color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
}
.build-objects {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 12px;
}
</style>

<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElDrawer,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElSelect,
  ElSwitch,
  ElTabPane,
  ElTabs,
  ElTag,
  ElTooltip,
} from 'element-plus';
import { Delete, Plus } from '@element-plus/icons-vue';
import { saveAdminRoleType } from '@/service/api/partner-core';
import {
  CAPABILITY_GROUPS,
  ENTERPRISE_ONLY_CAPS,
  LOCKED_CAPS,
  NATURAL_PERSON_CAPS,
  QUALIFICATION_DOCS,
  RISK_META,
  SUBJECT_TYPES,
  capabilityName,
  handlePartnerError,
} from '@/components/partner';

/**
 * 角色类型编辑抽屉（P1 §2.3、契约 Z3 / 12 §7.3）。
 *
 * - 编码创建后不可改（身份、流程绑定、名录标签都按编码引用）；
 * - 能力只能从系统清单里勾（平台不能增删能力），CAP_CONSOLE 所有角色必选；
 *   CAP_INVOICE_ISSUE 在接入持牌分账前不可选（P1 §2.2 系统硬约束）；
 * - 依赖与硬约束只做提示，最终以服务端校验为准（保存失败时 VALIDATION_FAILED 的首条错误会提示出来）；
 * - 保存只是存草稿，能力变化要「发布」才对存量身份生效（列表页发布时预览影响）。
 */
defineOptions({ name: 'PartnerRoleEditor' });

const props = defineProps<{
  modelValue: boolean;
  role: Api.PartnerCore.RoleType | null;
  capabilities: Api.PartnerCore.Capability[];
  roles: Api.PartnerCore.RoleType[];
  flowOptions: Api.PartnerCore.FlowOption[] | null;
}>();

const emit = defineEmits<{ 'update:modelValue': [v: boolean]; saved: [r: Api.PartnerCore.RoleType] }>();

const visible = computed({
  get: () => props.modelValue,
  set: (v: boolean) => emit('update:modelValue', v),
});

const SUBJECT_KEYS = Object.keys(SUBJECT_TYPES) as Api.PartnerCore.SubjectType[];
const RELATIONS: { value: Api.PartnerCore.RoleRelation['relation']; label: string; desc: string }[] = [
  { value: 'EXCLUSIVE', label: '互斥', desc: '两个角色不能同时有效（双向）' },
  { value: 'REQUIRES', label: '依赖', desc: '申请本角色时对方须生效或宽限；对方退出后本角色打标记，30 天未恢复则被迫退出' },
  { value: 'UPGRADE_FROM', label: '可转换自', desc: '从对方角色转到本角色走升级流程，无需先退出（二期）' },
];

interface Form {
  id?: number;
  code: string;
  name: string;
  icon: string;
  description: string;
  sort: number;
  self_apply: boolean;
  subject_types: Api.PartnerCore.SubjectType[];
  qualifications: Api.PartnerCore.Qualification[];
  caps: string[];
  /** 勾选能力时填的参数原样保留（本页不编辑参数，避免丢失） */
  capParams: Record<string, Record<string, unknown> | null | undefined>;
  relations: Api.PartnerCore.RoleRelation[];
  default_onboarding_flow_code: string | null;
  default_exit_flow_code: string | null;
}

function emptyForm(): Form {
  return {
    code: '',
    name: '',
    icon: '',
    description: '',
    sort: 0,
    self_apply: true,
    subject_types: ['ENTERPRISE', 'INDIVIDUAL_BUSINESS'],
    qualifications: [],
    caps: ['CAP_CONSOLE'],
    capParams: {},
    relations: [],
    default_onboarding_flow_code: null,
    default_exit_flow_code: null,
  };
}

const form = reactive<Form>(emptyForm());
const tab = ref('basic');
const saving = ref(false);
const isNew = computed(() => !props.role?.id);

watch(
  () => props.modelValue,
  (v) => {
    if (!v) return;
    tab.value = 'basic';
    const r = props.role;
    Object.assign(form, emptyForm());
    if (!r) return;
    Object.assign(form, {
      id: r.id,
      code: r.code,
      name: r.name,
      icon: r.icon ?? '',
      description: r.description ?? '',
      sort: r.sort ?? 0,
      self_apply: r.self_apply !== false,
      subject_types: [...(r.subject_types ?? [])],
      qualifications: (r.qualifications ?? []).map((q) => ({ ...q, documents: [...(q.documents ?? [])] })),
      caps: Array.from(new Set(['CAP_CONSOLE', ...(r.capabilities ?? []).map((c) => c.code)])),
      capParams: Object.fromEntries((r.capabilities ?? []).map((c) => [c.code, c.params ?? null])),
      relations: (r.relations ?? []).map((x) => ({ ...x })),
      default_onboarding_flow_code: r.default_onboarding_flow_code ?? null,
      default_exit_flow_code: r.default_exit_flow_code ?? null,
    });
  },
);

// 入驻资质：勾了哪些主体类型，就有哪几行资质要求
watch(
  () => [...form.subject_types],
  (types) => {
    form.qualifications = types.map(
      (t) => form.qualifications.find((q) => q.subject_type === t) ?? { subject_type: t, documents: [], remark: '' },
    );
  },
);

const grouped = computed(() =>
  CAPABILITY_GROUPS.map((g) => ({ group: g, items: props.capabilities.filter((c) => c.group === g) }))
    .concat([{ group: '其他', items: props.capabilities.filter((c) => !CAPABILITY_GROUPS.includes(c.group)) }])
    .filter((g) => g.items.length),
);

function capDisabled(code: string) {
  return code === 'CAP_CONSOLE' || (LOCKED_CAPS.includes(code) && !form.caps.includes(code));
}

/** 依赖与硬约束提示（不拦保存，服务端最终判定） */
const warnings = computed(() => {
  const out: string[] = [];
  for (const code of form.caps) {
    const c = props.capabilities.find((x) => x.code === code);
    if (!c) continue;
    const missing = (c.system_requires ?? []).filter((r) => !form.caps.includes(r));
    if (missing.length) out.push(`「${c.name}」需要先勾选：${missing.map((m) => capabilityName(m, props.capabilities)).join('、')}`);
    if (c.requires_any?.length && !c.requires_any.some((r) => form.caps.includes(r))) {
      out.push(`「${c.name}」需要至少勾选其一：${c.requires_any.map((m) => capabilityName(m, props.capabilities)).join('、')}`);
    }
  }
  if (form.subject_types.includes('NATURAL_PERSON')) {
    const extra = form.caps.filter((c) => !NATURAL_PERSON_CAPS.includes(c));
    if (extra.length) {
      out.push(
        `允许自然人入驻时，自然人主体只能用「${NATURAL_PERSON_CAPS.map((c) => capabilityName(c, props.capabilities)).join('、')}」，其余能力对自然人身份无效（系统硬约束）`,
      );
    }
  }
  const entOnly = form.caps.filter((c) => ENTERPRISE_ONLY_CAPS.includes(c));
  if (entOnly.length && !form.subject_types.includes('ENTERPRISE') && !form.subject_types.includes('INDIVIDUAL_BUSINESS')) {
    out.push('委托类能力要求主体是已认证企业，当前没有允许企业 / 个体户入驻');
  }
  return out;
});

const otherRoles = computed(() => props.roles.filter((r) => r.code !== form.code));

function addRelation() {
  form.relations.push({ other_role_type_code: '', relation: 'EXCLUSIVE' });
}

function relDesc(rel: string) {
  return RELATIONS.find((r) => r.value === rel)?.desc ?? '';
}

function flowOpts(purpose: string) {
  return (props.flowOptions ?? []).filter((f) => !f.purpose || f.purpose === purpose);
}

async function save() {
  if (!form.code.trim() || !form.name.trim()) {
    tab.value = 'basic';
    ElMessage.warning('编码和名称必填');
    return;
  }
  if (!/^[A-Z][A-Z0-9_]{1,31}$/.test(form.code.trim())) {
    tab.value = 'basic';
    ElMessage.warning('编码用大写字母、数字、下划线，字母开头，2–32 位');
    return;
  }
  if (!form.subject_types.length) {
    tab.value = 'qualify';
    ElMessage.warning('至少允许一种主体类型');
    return;
  }
  saving.value = true;
  try {
    const input: Api.PartnerCore.RoleTypeInput = {
      id: form.id,
      code: form.code.trim(),
      name: form.name.trim(),
      icon: form.icon || null,
      description: form.description || null,
      sort: form.sort,
      self_apply: form.self_apply,
      subject_types: form.subject_types,
      qualifications: form.qualifications,
      capabilities: form.caps.map((code) => ({ code, params: form.capParams[code] ?? null })),
      relations: form.relations.filter((r) => r.other_role_type_code),
      default_onboarding_flow_code: form.default_onboarding_flow_code || null,
      default_exit_flow_code: form.default_exit_flow_code || null,
    };
    const saved = await saveAdminRoleType(input);
    emit('saved', saved);
    visible.value = false;
  } catch (e) {
    handlePartnerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDrawer v-model="visible" :title="isNew ? '新建角色类型' : `编辑角色类型 · ${role?.name ?? ''}`" size="760px" destroy-on-close>
    <ElTabs v-model="tab">
      <ElTabPane label="基本信息" name="basic">
        <ElForm label-width="110px">
          <ElFormItem label="编码" required>
            <ElInput v-model="form.code" :disabled="!isNew" placeholder="如 SW_SP" maxlength="32" />
            <div class="hint">创建后不可修改：身份、流程绑定、名录标签都按编码引用。</div>
          </ElFormItem>
          <ElFormItem label="名称" required><ElInput v-model="form.name" maxlength="30" placeholder="如 软件服务商" /></ElFormItem>
          <ElFormItem label="图标"><ElInput v-model="form.icon" placeholder="图标名或图片地址（可空）" /></ElFormItem>
          <ElFormItem label="简介">
            <ElInput v-model="form.description" type="textarea" :rows="3" maxlength="300" show-word-limit placeholder="申请页角色卡片上展示：能做什么、适合谁" />
          </ElFormItem>
          <ElFormItem label="排序"><ElInputNumber v-model="form.sort" :min="0" :max="9999" /></ElFormItem>
          <ElFormItem label="允许自助申请">
            <ElSwitch v-model="form.self_apply" />
            <span class="hint ml-8px">关闭后只能由平台邀请或指派（例如区域运营商）</span>
          </ElFormItem>
        </ElForm>
      </ElTabPane>

      <ElTabPane label="能力" name="caps">
        <ElAlert type="info" :closable="false" show-icon class="mb-12px" title="能力清单由系统定义，平台只能勾选。增加能力发布后立即生效；减少能力默认在各身份下次续费时生效。" />
        <ElAlert v-for="w in warnings" :key="w" type="warning" :closable="false" show-icon class="mb-8px" :title="w" />
        <ElCheckboxGroup v-model="form.caps" class="cap-groups">
          <section v-for="g in grouped" :key="g.group" class="cap-group">
            <h4>{{ g.group }}</h4>
            <div class="cap-items">
              <div v-for="c in g.items" :key="c.code" class="cap-item">
                <ElTooltip :disabled="!capDisabled(c.code)" :content="c.code === 'CAP_CONSOLE' ? '所有角色必选' : '接入持牌分账后才能勾选'" placement="top">
                  <ElCheckbox :value="c.code" :disabled="capDisabled(c.code)">{{ c.name }}</ElCheckbox>
                </ElTooltip>
                <ElTag size="small" :type="RISK_META[c.risk_level]?.type ?? 'info'" effect="plain">{{ RISK_META[c.risk_level]?.label ?? c.risk_level }}</ElTag>
                <span v-if="c.phase" class="muted">{{ c.phase }}</span>
                <span class="muted mono">{{ c.code }}</span>
              </div>
            </div>
          </section>
        </ElCheckboxGroup>
      </ElTabPane>

      <ElTabPane label="入驻资质" name="qualify">
        <ElForm label-width="110px">
          <ElFormItem label="允许的主体">
            <ElCheckboxGroup v-model="form.subject_types">
              <ElCheckbox v-for="k in SUBJECT_KEYS" :key="k" :value="k">{{ SUBJECT_TYPES[k] }}</ElCheckbox>
            </ElCheckboxGroup>
            <div class="hint">自然人主体挂在用户账号上（实名认证必需），没有企业租户：资源加成无效，委托类能力不可用。</div>
          </ElFormItem>
          <ElFormItem v-for="q in form.qualifications" :key="q.subject_type" :label="`${SUBJECT_TYPES[q.subject_type]}资质`">
            <div class="qual-row">
              <ElSelect v-model="q.documents" multiple filterable allow-create default-first-option placeholder="选择或输入所需资质" class="w-full">
                <ElOption v-for="(label, key) in QUALIFICATION_DOCS" :key="key" :value="key" :label="label" />
              </ElSelect>
              <ElInput v-model="q.remark" placeholder="补充说明（可空），如：需在有效期内" />
            </div>
          </ElFormItem>
        </ElForm>
      </ElTabPane>

      <ElTabPane label="角色关系" name="relations">
        <ElAlert type="info" :closable="false" show-icon class="mb-12px" title="角色关系只看身份状态；「某角色不能搭建」属于能力配置，不在这里设。" />
        <div v-for="(r, i) in form.relations" :key="i" class="rel-row">
          <span>本角色</span>
          <ElSelect v-model="r.relation" class="w-140px">
            <ElOption v-for="x in RELATIONS" :key="x.value" :value="x.value" :label="x.label" />
          </ElSelect>
          <ElSelect v-model="r.other_role_type_code" filterable placeholder="选择角色" class="w-200px">
            <ElOption v-for="o in otherRoles" :key="o.code" :value="o.code" :label="`${o.name}（${o.code}）`" />
          </ElSelect>
          <ElButton :icon="Delete" link type="danger" @click="form.relations.splice(i, 1)" />
          <div class="hint w-full">{{ relDesc(r.relation) }}</div>
        </div>
        <ElButton :icon="Plus" @click="addRelation">添加关系</ElButton>
      </ElTabPane>

      <ElTabPane label="默认流程" name="flows">
        <ElAlert
          type="info"
          :closable="false"
          show-icon
          class="mb-12px"
          :title="flowOptions ? '套餐没有单独绑定流程时使用这里的默认流程；留空 = 平台内置默认流程。' : '流程服务未就绪，可先手填流程编码；留空 = 平台内置默认流程。'"
        />
        <ElForm label-width="110px">
          <ElFormItem label="入驻流程">
            <ElSelect v-model="form.default_onboarding_flow_code" filterable allow-create clearable default-first-option placeholder="选择或输入流程编码" class="w-320px">
              <ElOption v-for="f in flowOpts('onboard')" :key="f.code" :value="f.code" :label="`${f.name}（${f.code}）`" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="退出流程">
            <ElSelect v-model="form.default_exit_flow_code" filterable allow-create clearable default-first-option placeholder="选择或输入流程编码" class="w-320px">
              <ElOption v-for="f in flowOpts('exit')" :key="f.code" :value="f.code" :label="`${f.name}（${f.code}）`" />
            </ElSelect>
          </ElFormItem>
        </ElForm>
      </ElTabPane>
    </ElTabs>

    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="save">保存草稿</ElButton>
    </template>
  </ElDrawer>
</template>

<style scoped lang="scss">
.hint {
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}

.cap-groups {
  display: block;
}

.cap-group {
  margin-bottom: 14px;

  h4 {
    margin: 0 0 6px;
    font-size: 13px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }
}

.cap-items {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 8px 12px;
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
}

.cap-item {
  display: flex;
  align-items: center;
  gap: 8px;

  :deep(.el-checkbox) {
    min-width: 200px;
  }
}

.qual-row {
  display: flex;
  flex-direction: column;
  gap: 6px;
  width: 100%;
}

.rel-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
  padding: 10px 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}
</style>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { ElMessage } from 'element-plus';
import type { PlanDto, PlanMutationInput } from '@/service/api/plan';
import {
  createPlan,
  deletePlan,
  extractPlanErrorMessage,
  fetchPlanList,
  updatePlan,
} from '@/service/api/plan';
import { confirmDelete } from '@/hooks/common/confirm-delete';

defineOptions({ name: 'PlatformManagePackageConfig' });

/** 限额项编码（须与 rules-service PlanQuotaKeys::ALL 保持一致） */
const QUOTA_KEYS = [
  'max_super_admins',
  'max_admins',
  'max_employees',
  'max_cube_systems',
  'max_records',
  'attachment_storage_mb',
  'single_file_mb',
  'data_factory_cards',
  'max_install_products',
  'ai_traffic_quota',
] as const;

/** 模块开关编码（须与 rules-service PlanFeatureKeys::ALL 保持一致） */
const FEATURE_KEYS = [
  'permissionConfig',
  'formDesigner',
  'formPublish',
  'approvalFlow',
  'messagePush',
  'qrSettings',
  'productCenterAccess',
  'operationLog',
  'apiAccess',
  'dedicatedSupport',
] as const;

/** 模块权益「用户管理」暂未落地，前端先隐藏；恢复时改为 true */
const SHOW_USER_MANAGEMENT_MODULE = false;

/** 套餐排序范围（须与 rules-service PlansController sort_order 校验一致） */
const PLAN_SORT_ORDER_MIN = 0;
const PLAN_SORT_ORDER_MAX = 9999;

const planTypeMap: Record<string, string> = { account: '账号', product: '产品' };

const tabs = [
  { id: 'base', name: '基础信息' },
  { id: 'billing', name: '费用与周期' },
  { id: 'people', name: '人员权益' },
  { id: 'platform', name: '模块权益' },
  { id: 'advanced', name: '高级权益' },
];

interface PlanForm {
  id: number | null;
  code: string;
  name: string;
  plan_type: string;
  status: number;
  confirmed: number;
  default_plan: number;
  charge_mode: string;
  price_type: string;
  price: number;
  discount_price: number;
  default_days: number;
  grace_days: number;
  sort_order: number;
  description: string;
  extra: Record<string, unknown>;
  quotas: Record<string, number>;
  features: Record<string, boolean>;
}

function emptyQuotas(): Record<string, number> {
  return Object.fromEntries(QUOTA_KEYS.map((k) => [k, 0]));
}
function emptyFeatures(): Record<string, boolean> {
  return Object.fromEntries(FEATURE_KEYS.map((k) => [k, false]));
}

function planSortOrderError(value: unknown): string | null {
  const n = Number(value);
  if (!Number.isFinite(n) || !Number.isInteger(n)) {
    return '套餐排序须为整数';
  }
  if (n < PLAN_SORT_ORDER_MIN || n > PLAN_SORT_ORDER_MAX) {
    return `套餐排序须在 ${PLAN_SORT_ORDER_MIN}～${PLAN_SORT_ORDER_MAX} 之间`;
  }
  return null;
}

function planQuotasError(quotas: Record<string, number>): string | null {
  for (const key of QUOTA_KEYS) {
    const n = Number(quotas[key] ?? 0);
    if (!Number.isFinite(n) || !Number.isInteger(n) || n < 0) {
      return '权益数量须为不小于 0 的整数';
    }
  }
  return null;
}

function nonNegativeIntFieldError(label: string, value: unknown): string | null {
  const n = Number(value);
  if (!Number.isFinite(n) || !Number.isInteger(n) || n < 0) {
    return `${label}须为不小于 0 的整数`;
  }
  return null;
}

function planBillingError(form: PlanForm): string | null {
  return (
    nonNegativeIntFieldError('默认使用天数', form.default_days) ??
    nonNegativeIntFieldError('宽限天数', form.grace_days) ??
    (form.charge_mode !== 'free' && Number(form.price) < 0 ? '标准价格不能为负数' : null) ??
    (form.charge_mode !== 'free' && Number(form.discount_price) < 0 ? '折扣价不能为负数' : null)
  );
}

const loading = ref(false);
const saving = ref(false);
/** 新增/复制套餐提交中，防止连点导致重复创建 */
const creating = ref(false);
const plans = ref<PlanDto[]>([]);
const activeId = ref<number | null>(null);
const activeTab = ref('base');
const keyword = ref('');
const statusFilter = ref('');

const addBoxVisible = ref(false);
const newPlanName = ref('');
const newPlanCode = ref('');

const form = reactive<PlanForm>({
  id: null,
  code: '',
  name: '',
  plan_type: 'account',
  status: 1,
  confirmed: 0,
  default_plan: 0,
  charge_mode: 'free',
  price_type: '免费',
  price: 0,
  discount_price: 0,
  default_days: 0,
  grace_days: 0,
  sort_order: 99,
  description: '',
  extra: {},
  quotas: emptyQuotas(),
  features: emptyFeatures(),
});

const filteredPlans = computed(() => {
  const kw = keyword.value.trim().toLowerCase();
  const list = Array.isArray(plans.value) ? plans.value : [];
  return list
    .filter((p) => {
      const hitKw = !kw || p.name.toLowerCase().includes(kw) || p.code.toLowerCase().includes(kw);
      let hitStatus = true;
      if (statusFilter.value === 'pending') hitStatus = p.confirmed !== 1;
      else if (statusFilter.value === 'enabled') hitStatus = p.confirmed === 1 && p.status === 1;
      else if (statusFilter.value === 'disabled') hitStatus = p.confirmed === 1 && p.status === 0;
      return hitKw && hitStatus;
    })
    .sort((a, b) => a.sort_order - b.sort_order);
});

function planTag(p: PlanDto) {
  if (p.confirmed !== 1) return { cls: 'pending', text: '待生效' };
  return p.status === 1 ? { cls: 'enabled', text: '启用' } : { cls: '', text: '停用' };
}

function money(value: number) {
  return `¥${Number(value || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2 })}`;
}

function fillFormFromDto(dto: PlanDto) {
  form.id = dto.id;
  form.code = dto.code;
  form.name = dto.name;
  form.plan_type = dto.plan_type;
  form.status = dto.status;
  form.confirmed = dto.confirmed;
  form.default_plan = dto.default_plan;
  form.charge_mode = dto.charge_mode;
  form.price_type = dto.price_type;
  form.price = Number(dto.price);
  form.discount_price = Number(dto.discount_price);
  form.default_days = dto.default_days;
  form.grace_days = dto.grace_days;
  form.sort_order = dto.sort_order;
  form.description = dto.description ?? '';
  form.extra = { ...(dto.extra_json ?? {}) };

  const quotas = emptyQuotas();
  dto.quotas?.forEach((q) => {
    quotas[q.quota_key] = q.quota_value;
  });
  form.quotas = quotas;

  const features = emptyFeatures();
  dto.features?.forEach((f) => {
    features[f.feature_key] = f.enabled === 1;
  });
  form.features = features;
}

function buildMutation(): PlanMutationInput {
  return {
    code: form.code,
    name: form.name,
    plan_type: form.plan_type,
    status: form.status,
    confirmed: form.confirmed,
    charge_mode: form.charge_mode,
    price_type: form.charge_mode === 'free' ? '免费' : form.price_type,
    price: form.charge_mode === 'free' ? 0 : form.price,
    discount_price: form.charge_mode === 'free' ? 0 : form.discount_price,
    default_days: form.default_days,
    grace_days: form.grace_days,
    sort_order: form.sort_order,
    description: form.description,
    extra_json: form.extra,
    quotas: QUOTA_KEYS.map((k) => ({ quota_key: k, quota_value: Number(form.quotas[k] ?? 0) })),
    features: FEATURE_KEYS.map((k) => ({ feature_key: k, enabled: form.features[k] ? 1 : 0 })),
  };
}

const activePlan = computed(() => plans.value.find((p) => p.id === activeId.value) ?? null);
const publicSaleLocked = computed(() => form.default_plan === 1);
const chargeFree = computed(() => form.charge_mode === 'free');
const adminPermissionEnabled = computed(() => Number(form.quotas.max_admins ?? 0) > 0);

function selectPlan(id: number) {
  activeId.value = id;
  const dto = plans.value.find((p) => p.id === id);
  if (dto) fillFormFromDto(dto);
}

async function loadPlans(keepActive = true) {
  loading.value = true;
  try {
    plans.value = await fetchPlanList({ limit: 200 });
    if (plans.value.length) {
      const stillExists = plans.value.some((p) => p.id === activeId.value);
      selectPlan(keepActive && stillExists ? (activeId.value as number) : plans.value[0].id);
    } else {
      activeId.value = null;
    }
  } catch (error) {
    plans.value = [];
    activeId.value = null;
    ElMessage.error(extractPlanErrorMessage(error));
  } finally {
    loading.value = false;
  }
}

function validatePlanForm(): string | null {
  if (!form.name.trim() || !form.code.trim()) {
    return '套餐名称和编码不能为空';
  }
  return (
    planSortOrderError(form.sort_order) ?? planQuotasError(form.quotas) ?? planBillingError(form)
  );
}

function applyPlanFormLocks() {
  if (publicSaleLocked.value) form.extra.public_sale = false;
}

/** 提交当前表单；confirming 为 true 时一并确认生效 */
async function persistCurrentPlan(confirmed?: number): Promise<boolean> {
  if (form.id === null) return false;

  const payload = buildMutation();
  if (confirmed !== undefined) {
    payload.confirmed = confirmed;
  }

  const updated = await updatePlan(form.id, payload);
  if (updated.default_days !== payload.default_days || updated.grace_days !== payload.grace_days) {
    ElMessage.warning('天数未保存成功，请检查是否为合法的非负整数');
    await loadPlans();
    return false;
  }

  if (confirmed === 1) {
    form.confirmed = 1;
  }

  return true;
}

async function savePlan() {
  if (form.id === null) return;
  const formErr = validatePlanForm();
  if (formErr) {
    ElMessage.warning(formErr);
    return;
  }
  applyPlanFormLocks();

  saving.value = true;
  try {
    const ok = await persistCurrentPlan();
    if (!ok) return;
    if (form.confirmed !== 1) {
      ElMessage.success('套餐配置已暂存，点击「确认生效」后才会生效');
    } else {
      ElMessage.success('保存成功');
    }
    await loadPlans();
  } catch (error) {
    ElMessage.error(extractPlanErrorMessage(error));
  } finally {
    saving.value = false;
  }
}

async function toggleStatus() {
  if (form.id === null) return;
  try {
    form.status = form.status === 1 ? 0 : 1;
    await updatePlan(form.id, { status: form.status });
    ElMessage.success(form.status === 1 ? '已启用' : '已停用');
    await loadPlans();
  } catch (error) {
    form.status = form.status === 1 ? 0 : 1;
    ElMessage.error(extractPlanErrorMessage(error));
  }
}

async function confirmPlan() {
  if (form.id === null) return;
  const formErr = validatePlanForm();
  if (formErr) {
    ElMessage.warning(formErr);
    return;
  }
  applyPlanFormLocks();

  saving.value = true;
  try {
    const ok = await persistCurrentPlan(1);
    if (!ok) return;
    ElMessage.success('已确认生效');
    await loadPlans();
  } catch (error) {
    ElMessage.error(extractPlanErrorMessage(error));
  } finally {
    saving.value = false;
  }
}

async function removePlan() {
  const plan = activePlan.value;
  if (!plan) return;
  if (plan.default_plan === 1) {
    ElMessage.warning('系统内置套餐不可删除');
    return;
  }
  if (plan.confirmed === 1) {
    ElMessage.warning('已确认生效的套餐不可删除，请使用停用');
    return;
  }
  const accepted = await confirmDelete({
    message: `确认删除套餐「${plan.name}」吗？`,
  });
  if (!accepted) return;
  try {
    await deletePlan(plan.id);
    activeId.value = null;
    ElMessage.success('删除成功');
    await loadPlans(false);
  } catch (error) {
    ElMessage.error(extractPlanErrorMessage(error));
  }
}

async function copyPlan() {
  if (creating.value) return;
  if (form.id === null) return;
  const payload = buildMutation();
  payload.name = `${form.name} 副本`;
  payload.code = `${form.code}-COPY`;
  payload.confirmed = 0;
  payload.default_plan = 0;
  const nextSort = form.sort_order + 1;
  if (nextSort > PLAN_SORT_ORDER_MAX) {
    ElMessage.warning(`套餐排序不能超过 ${PLAN_SORT_ORDER_MAX}，无法复制`);
    return;
  }
  payload.sort_order = nextSort;
  creating.value = true;
  try {
    const created = await createPlan(payload);
    ElMessage.success('已复制套餐');
    await loadPlans(false);
    activeId.value = created.id;
    selectPlan(created.id);
  } catch (error) {
    ElMessage.error(extractPlanErrorMessage(error));
  } finally {
    creating.value = false;
  }
}

function openAddBox() {
  const next = plans.value.length + 1;
  newPlanName.value = `新套餐${next}`;
  newPlanCode.value = `PLAN-${next}`;
  addBoxVisible.value = true;
}

async function confirmAddPlan() {
  if (creating.value) return;
  const name = newPlanName.value.trim();
  const code = newPlanCode.value.trim();
  if (!name || !code) {
    ElMessage.warning('请填写套餐名称和套餐编码');
    return;
  }
  const base = activePlan.value ? buildMutation() : ({} as PlanMutationInput);
  const payload: PlanMutationInput = {
    ...base,
    name,
    code,
    confirmed: 0,
    default_plan: 0,
    status: 1,
  };
  creating.value = true;
  try {
    const created = await createPlan(payload);
    addBoxVisible.value = false;
    ElMessage.success('已新增套餐');
    await loadPlans(false);
    activeId.value = created.id;
    activeTab.value = 'base';
    selectPlan(created.id);
  } catch (error) {
    ElMessage.error(extractPlanErrorMessage(error));
  } finally {
    creating.value = false;
  }
}

const advancedFeatures = [
  { key: 'operationLog', title: '操作日志', desc: '查看操作记录与审计留痕' },
  { key: 'apiAccess', title: 'API接口', desc: '系统集成和接口访问预留' },
  { key: 'dedicatedSupport', title: '专属支持', desc: 'VIP或定制客户专属服务' },
];

function toggleFeature(key: string) {
  form.features[key] = !form.features[key];
}

onMounted(() => loadPlans(false));
</script>

<template>
  <div class="pkg-page">
    <section class="layout">
      <!-- 左侧：套餐列表 -->
      <aside class="panel">
        <div class="panel-head">
          <div>
            <div class="panel-title">套餐模板</div>
          </div>
          <button class="btn primary" type="button" @click="openAddBox">新增套餐</button>
        </div>
        <div class="plan-filter">
          <input v-model="keyword" class="input" placeholder="搜索套餐名称 / 编码" />
          <select v-model="statusFilter" class="select">
            <option value="">全部状态</option>
            <option value="pending">待生效</option>
            <option value="enabled">启用</option>
            <option value="disabled">停用</option>
          </select>
        </div>
        <div v-if="addBoxVisible" class="add-plan-box">
          <div class="add-plan-title">新增套餐</div>
          <div class="add-plan-row">
            <input v-model="newPlanName" class="input" placeholder="请输入套餐名称" />
            <input v-model="newPlanCode" class="input" placeholder="请输入套餐编码" />
          </div>
          <div class="add-plan-actions">
            <button class="btn" type="button" :disabled="creating" @click="addBoxVisible = false">
              取消
            </button>
            <button class="btn primary" type="button" :disabled="creating" @click="confirmAddPlan">
              {{ creating ? '提交中…' : '确定' }}
            </button>
          </div>
        </div>
        <div v-loading="loading" class="plan-list">
          <div
            v-for="p in filteredPlans"
            :key="p.id"
            class="plan-card"
            :class="{ active: p.id === activeId }"
            @click="selectPlan(p.id)"
          >
            <div class="plan-card-head">
              <div>
                <div class="plan-name">{{ p.name }}</div>
              </div>
              <span class="tag" :class="planTag(p).cls">{{ planTag(p).text }}</span>
            </div>
            <div class="plan-meta">
              <div class="metric">
                <div class="metric-label">套餐性质</div>
                <div class="metric-value">{{ p.charge_mode === 'paid' ? '收费' : '免费' }}</div>
              </div>
              <div class="metric">
                <div class="metric-label">默认天数</div>
                <div class="metric-value">{{ p.default_days }} 天</div>
              </div>
              <div class="metric">
                <div class="metric-label">价格</div>
                <div class="metric-value">
                  {{
                    p.charge_mode === 'free'
                      ? '免费'
                      : money(Number(p.discount_price) || Number(p.price))
                  }}
                </div>
              </div>
            </div>
          </div>
          <div v-if="!filteredPlans.length" class="empty">暂无套餐数据</div>
        </div>
      </aside>

      <!-- 右侧：详情 -->
      <section class="panel detail">
        <div v-if="!activePlan" class="empty">请选择或新增套餐</div>
        <template v-else>
          <div class="summary">
            <div class="summary-top">
              <div>
                <div class="summary-name">{{ form.name }}</div>
              </div>
            </div>
            <div class="summary-stats">
              <div class="stat">
                <div class="stat-label">生效状态</div>
                <div class="stat-value">{{ form.confirmed === 1 ? '已生效' : '待生效' }}</div>
              </div>
              <div class="stat">
                <div class="stat-label">套餐性质</div>
                <div class="stat-value">{{ form.charge_mode === 'paid' ? '收费' : '免费' }}</div>
              </div>
              <div class="stat">
                <div class="stat-label">类型</div>
                <div class="stat-value">{{ planTypeMap[form.plan_type] }}</div>
              </div>
              <div class="stat">
                <div class="stat-label">公开售卖</div>
                <div class="stat-value">{{ form.extra.public_sale ? '是' : '否' }}</div>
              </div>
              <div class="stat">
                <div class="stat-label">默认使用</div>
                <div class="stat-value">{{ form.default_days }} 天</div>
              </div>
              <div class="stat">
                <div class="stat-label">宽限期</div>
                <div class="stat-value">{{ form.grace_days }} 天</div>
              </div>
              <div class="stat">
                <div class="stat-label">管理员</div>
                <div class="stat-value">{{ form.quotas.max_admins }} 人</div>
              </div>
            </div>
          </div>

          <div class="tabs">
            <button
              v-for="tab in tabs"
              :key="tab.id"
              class="tab"
              :class="{ active: tab.id === activeTab }"
              type="button"
              @click="activeTab = tab.id"
            >
              {{ tab.name }}
            </button>
          </div>

          <div class="form-area">
            <!-- 基础信息 -->
            <div v-show="activeTab === 'base'" class="form-grid">
              <div class="field">
                <label>套餐名称</label>
                <input v-model="form.name" class="input" maxlength="100" />
              </div>
              <div class="field">
                <label>套餐编码</label>
                <input v-model="form.code" class="input" maxlength="64" />
              </div>
              <div class="field">
                <label>类型</label>
                <select v-model="form.plan_type" class="select">
                  <option value="account">账号</option>
                  <option value="product">产品</option>
                </select>
              </div>
              <div class="field">
                <label>套餐状态</label>
                <select v-model.number="form.status" class="select">
                  <option :value="1">启用</option>
                  <option :value="0">停用</option>
                </select>
              </div>
              <div class="field">
                <label>是否公开售卖</label>
                <select
                  v-model="form.extra.public_sale"
                  class="select"
                  :disabled="publicSaleLocked"
                >
                  <option :value="true">公开售卖</option>
                  <option :value="false">不公开</option>
                </select>
              </div>
              <div class="field">
                <label>套餐排序</label>
                <input
                  v-model.number="form.sort_order"
                  class="input"
                  type="number"
                  :min="PLAN_SORT_ORDER_MIN"
                  :max="PLAN_SORT_ORDER_MAX"
                  step="1"
                />
              </div>
              <div class="field">
                <label>适用认证状态</label>
                <select v-model="form.extra.certification_scope" class="select">
                  <option value="不限">不限</option>
                  <option value="未认证企业">未认证企业</option>
                  <option value="已认证企业">已认证企业</option>
                </select>
              </div>
              <div class="field wide">
                <label>套餐说明</label>
                <textarea v-model="form.description" class="textarea" maxlength="500" />
              </div>
            </div>

            <!-- 费用与周期 -->
            <div v-show="activeTab === 'billing'" class="form-grid">
              <div class="field">
                <label>套餐性质</label>
                <select v-model="form.charge_mode" class="select">
                  <option value="free">免费套餐</option>
                  <option value="paid">收费套餐</option>
                </select>
              </div>
              <div class="field">
                <label>价格类型</label>
                <select v-model="form.price_type" class="select" :disabled="chargeFree">
                  <option value="免费">免费</option>
                  <option value="一次性费用">一次性费用</option>
                  <option value="按月">按月</option>
                  <option value="按年">按年</option>
                  <option value="自定义周期">自定义周期</option>
                  <option value="架上产品费用">架上产品费用</option>
                  <option value="线下报价">线下报价</option>
                </select>
              </div>
              <div class="field">
                <label>标准价格/元</label>
                <input
                  v-model.number="form.price"
                  class="input"
                  type="number"
                  min="0"
                  step="0.01"
                  :disabled="chargeFree"
                />
              </div>
              <div class="field">
                <label>折扣价/元</label>
                <input
                  v-model.number="form.discount_price"
                  class="input"
                  type="number"
                  min="0"
                  step="0.01"
                  :disabled="chargeFree"
                />
              </div>
              <div class="field">
                <label>计费周期</label>
                <input v-model="form.extra.billing_cycle" class="input" type="text" />
              </div>
              <div class="field">
                <label>默认使用天数</label>
                <input
                  v-model.number="form.default_days"
                  class="input"
                  type="number"
                  min="0"
                  step="1"
                />
              </div>
              <div class="field">
                <label>宽限天数</label>
                <input
                  v-model.number="form.grace_days"
                  class="input"
                  type="number"
                  min="0"
                  step="1"
                />
              </div>
            </div>

            <!-- 人员权益 -->
            <div v-show="activeTab === 'people'" class="form-grid">
              <div class="field">
                <label>超级管理员数量</label>
                <input
                  v-model.number="form.quotas.max_super_admins"
                  class="input"
                  type="number"
                  min="0"
                  step="1"
                />
              </div>
              <div class="field">
                <label>管理员数量</label>
                <input
                  v-model.number="form.quotas.max_admins"
                  class="input"
                  type="number"
                  min="0"
                  step="1"
                />
              </div>
              <div class="field">
                <label>员工数量</label>
                <input
                  v-model.number="form.quotas.max_employees"
                  class="input"
                  type="number"
                  min="0"
                  step="1"
                />
              </div>
            </div>

            <!-- 模块权益 -->
            <div v-show="activeTab === 'platform'" class="form-section">
              <div class="section-title">模块权益</div>
              <div class="module-stack">
                <details v-if="SHOW_USER_MANAGEMENT_MODULE" class="module-panel">
                  <summary class="module-summary">
                    <div class="module-title">用户管理</div>
                    <div class="module-meta">
                      <span class="tag" :class="adminPermissionEnabled ? 'enabled' : 'disabled'">
                        {{ adminPermissionEnabled ? '已开启' : '未开启' }}
                      </span>
                      <span class="tag">跟随人数</span>
                    </div>
                  </summary>
                  <div class="module-body">
                    <div class="benefit-row" :class="{ disabled: !adminPermissionEnabled }">
                      <div class="benefit-name">管理员权限配置</div>
                      <span class="readonly-value">
                        {{ adminPermissionEnabled ? '已开启' : '未开启' }}｜跟随管理员数量：{{
                          form.quotas.max_admins || 0
                        }}
                        人
                      </span>
                    </div>
                  </div>
                </details>

                <details class="module-panel" open>
                  <summary class="module-summary">
                    <div class="module-title">CUBE系统</div>
                    <div class="module-meta">
                      <span>{{ form.quotas.max_cube_systems || 0 }} 个系统</span>
                    </div>
                  </summary>
                  <div class="module-body">
                    <div class="benefit-row">
                      <div class="benefit-name">系统卡片数量</div>
                      <input
                        v-model.number="form.quotas.max_cube_systems"
                        class="input inline-control small"
                        type="number"
                        min="0"
                        step="1"
                      />
                    </div>
                  </div>
                </details>

                <details class="module-panel">
                  <summary class="module-summary">
                    <div class="module-title">数据工厂</div>
                    <div class="module-meta">
                      <span>{{ form.quotas.data_factory_cards || 0 }} 张卡片</span>
                    </div>
                  </summary>
                  <div class="module-body">
                    <div class="benefit-row">
                      <div class="benefit-name">数据工厂卡片数量</div>
                      <input
                        v-model.number="form.quotas.data_factory_cards"
                        class="input inline-control small"
                        type="number"
                        min="0"
                        step="1"
                      />
                    </div>
                  </div>
                </details>

                <details class="module-panel">
                  <summary class="module-summary">
                    <div class="module-title">产品权益</div>
                    <div class="module-meta">
                      <span>{{ form.quotas.max_install_products || 0 }} 个可安装</span>
                    </div>
                  </summary>
                  <div class="module-body">
                    <div class="benefit-row">
                      <div class="benefit-name">可安装产品数量</div>
                      <input
                        v-model.number="form.quotas.max_install_products"
                        class="input inline-control small"
                        type="number"
                        min="0"
                        step="1"
                      />
                    </div>
                  </div>
                </details>

                <details class="module-panel">
                  <summary class="module-summary">
                    <div class="module-title">AI 额度</div>
                    <!-- jdy2 ai-quota title: <div class="module-title">流量</div> --><!-- /jdy2 ai-quota title -->
                    <div class="module-meta">
                      <span>{{ form.quotas.ai_traffic_quota || 0 }} 点 / 月</span>
                      <!-- jdy2 ai-quota meta: <span>{{ form.quotas.ai_traffic_quota || 0 }} 额度</span> --><!-- /jdy2 ai-quota meta -->
                    </div>
                  </summary>
                  <div class="module-body">
                    <div class="benefit-row">
                      <div class="benefit-name">
                        AI 额度（点 / 月）
                        <div style="margin-top: 2px; font-size: 12px; font-weight: 400; line-height: 1.5; color: #8c8c8c">
                          1 点 ≈ 1,000 token（推理模型按倍率加权），覆盖 AI 生成 / 修改 / 示例数据 / 问数 / 报告，每月 1 日重置；
                          0 表示该套餐不含 AI；2000000000 表示不限
                        </div>
                      </div>
                      <!-- jdy2 ai-quota name: <div class="benefit-name">AI流量预留</div> --><!-- /jdy2 ai-quota name -->
                      <input
                        v-model.number="form.quotas.ai_traffic_quota"
                        class="input inline-control small"
                        type="number"
                        min="0"
                        step="1"
                      />
                    </div>
                  </div>
                </details>
              </div>
            </div>

            <!-- 高级权益 -->
            <div v-show="activeTab === 'advanced'" class="right-grid">
              <div v-for="item in advancedFeatures" :key="item.key" class="right-card">
                <div>
                  <div class="right-title">{{ item.title }}</div>
                  <div class="right-desc">{{ item.desc }}</div>
                </div>
                <button
                  class="toggle"
                  :class="{ on: form.features[item.key] }"
                  type="button"
                  @click="toggleFeature(item.key)"
                />
              </div>
            </div>
          </div>

          <div class="detail-foot">
            <div class="tools">
              <button class="btn" type="button" :disabled="creating" @click="copyPlan">
                复制套餐
              </button>
              <button
                v-if="form.confirmed !== 1"
                class="btn primary"
                type="button"
                :disabled="saving"
                @click="confirmPlan"
              >
                确认生效
              </button>
              <button
                v-if="form.confirmed !== 1"
                class="btn danger"
                type="button"
                @click="removePlan"
              >
                删除套餐
              </button>
              <button
                v-if="form.confirmed === 1"
                class="btn warning"
                type="button"
                @click="toggleStatus"
              >
                {{ form.status === 1 ? '停用套餐' : '启用套餐' }}
              </button>
              <button class="btn primary" type="button" :disabled="saving" @click="savePlan">
                保存配置
              </button>
            </div>
          </div>
        </template>
      </section>
    </section>
  </div>
</template>

<style scoped>
.pkg-page {
  --line: #e8edf5;
  --line-strong: #dfe5ef;
  --text: #2f3542;
  --muted: #8a92a4;
  --primary: rgb(var(--primary-color));
  --primary-soft: rgb(var(--primary-50-color));
  --danger: rgb(var(--error-color));
  --shadow: 0 1px 3px rgba(20, 30, 55, 0.05);

  min-height: 100%;
  color: var(--text);
}

.pkg-page * {
  box-sizing: border-box;
}

.layout {
  display: grid;
  grid-template-columns: 390px 1fr;
  gap: 10px;
}

.panel {
  background: #fff;
  border: 1px solid var(--line);
  border-radius: 6px;
  box-shadow: var(--shadow);
  overflow: hidden;
}

.panel-head {
  min-height: 54px;
  padding: 0 16px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  border-bottom: 1px solid var(--line);
}

.panel-title {
  font-size: 14px;
  font-weight: 700;
}

.panel-desc {
  color: var(--muted);
  font-size: 12px;
}

.tools {
  display: flex;
  align-items: center;
  gap: 8px;
}

.btn {
  height: 32px;
  padding: 0 12px;
  border: 1px solid var(--line-strong);
  border-radius: 5px;
  background: #fff;
  color: #596275;
  cursor: pointer;
  font-size: 13px;
  font-weight: 600;
}

.btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.btn.primary {
  border-color: var(--primary);
  background: var(--primary);
  color: #fff;
}

.btn.warning {
  border-color: #f2d19b;
  background: #fff7e8;
  color: #b97916;
}

.btn.danger {
  border-color: #ffd5d7;
  background: #fff1f2;
  color: var(--danger);
}

.add-plan-box {
  margin: 0 16px 12px;
  padding: 12px;
  border: 1px solid var(--line);
  border-radius: 6px;
  background: #f8faff;
}

.add-plan-title {
  margin-bottom: 10px;
  font-size: 13px;
  font-weight: 800;
}

.add-plan-row {
  display: grid;
  gap: 8px;
}

.add-plan-actions {
  margin-top: 10px;
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.input,
.select,
.textarea {
  min-width: 0;
  height: 34px;
  padding: 0 10px;
  border: 1px solid var(--line-strong);
  border-radius: 5px;
  background: #fff;
  color: var(--text);
  outline: none;
}

.textarea {
  height: 74px;
  padding: 8px 10px;
  resize: vertical;
}

.input:focus,
.select:focus,
.textarea:focus {
  border-color: var(--primary);
  box-shadow: 0 0 0 3px rgba(106, 114, 255, 0.12);
}

.input:disabled,
.select:disabled {
  background: #f5f7fb;
  color: #9aa3b6;
  cursor: not-allowed;
}

.plan-filter {
  padding: 12px 14px;
  display: grid;
  grid-template-columns: 1fr;
  gap: 8px;
  border-bottom: 1px solid var(--line);
}

.plan-list {
  padding: 10px;
  display: grid;
  gap: 8px;
  max-height: calc(100vh - 230px);
  overflow: auto;
}

.plan-card {
  border: 1px solid var(--line);
  border-radius: 8px;
  padding: 12px;
  background: #fff;
  cursor: pointer;
}

.plan-card.active {
  border-color: var(--primary);
  background: linear-gradient(180deg, #fbfbff 0%, #f3f4ff 100%);
  box-shadow: 0 8px 20px rgba(106, 114, 255, 0.12);
}

.plan-card-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
}

.plan-name {
  font-size: 15px;
  font-weight: 800;
}

.tag {
  min-height: 22px;
  padding: 2px 8px;
  display: inline-flex;
  align-items: center;
  border-radius: 999px;
  background: #eef2f8;
  color: #778197;
  font-size: 12px;
  font-weight: 700;
}

.tag.enabled {
  background: #ecf8e8;
  color: #529b2e;
}

.tag.disabled {
  background: #f1f3f7;
  color: #8a94a6;
}

.tag.pending {
  background: #fff7e8;
  color: #b97916;
}

.plan-meta {
  margin-top: 10px;
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 8px;
}

.metric {
  min-height: 50px;
  padding: 8px;
  border-radius: 6px;
  background: #f7f9fd;
}

.metric-label {
  color: var(--muted);
  font-size: 11px;
}

.metric-value {
  margin-top: 4px;
  font-size: 13px;
  font-weight: 800;
}

.detail {
  display: grid;
  grid-template-rows: auto auto 1fr auto;
  min-height: calc(100vh - 92px);
}

.summary {
  padding: 18px 20px;
  border-bottom: 1px solid var(--line);
  background: linear-gradient(180deg, #ffffff 0%, #fafbff 100%);
}

.summary-name {
  font-size: 22px;
  font-weight: 900;
}

.summary-desc {
  margin-top: 8px;
  color: var(--muted);
  font-size: 13px;
  line-height: 1.7;
}

.summary-stats {
  margin-top: 16px;
  display: grid;
  grid-template-columns: repeat(5, 1fr);
  gap: 10px;
}

.stat {
  padding: 12px;
  border: 1px solid var(--line);
  border-radius: 8px;
  background: #fff;
}

.stat-label {
  color: var(--muted);
  font-size: 12px;
}

.stat-value {
  margin-top: 6px;
  font-size: 18px;
  font-weight: 900;
}

.tabs {
  height: 50px;
  padding: 0 18px;
  display: flex;
  align-items: flex-end;
  gap: 22px;
  border-bottom: 1px solid var(--line);
}

.tab {
  height: 49px;
  border: 0;
  background: transparent;
  color: #596275;
  cursor: pointer;
  font-size: 14px;
  font-weight: 800;
  position: relative;
}

.tab.active {
  color: var(--primary);
}

.tab.active::after {
  content: '';
  position: absolute;
  left: 0;
  right: 0;
  bottom: -1px;
  height: 3px;
  background: var(--primary);
}

.form-area {
  padding: 18px 20px 22px;
  overflow: auto;
}

.form-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 16px 18px;
}

.field {
  display: grid;
  gap: 7px;
}

.field.wide {
  grid-column: 1 / -1;
}

.field label {
  color: #596275;
  font-size: 13px;
  font-weight: 800;
}

.field-hint {
  color: var(--muted);
  font-size: 12px;
  line-height: 1.5;
}

.field .input,
.field .select,
.field .textarea {
  width: 100%;
}

.form-section {
  margin-bottom: 18px;
}

.section-title {
  margin-bottom: 12px;
  font-size: 14px;
  font-weight: 900;
}

.module-stack {
  display: grid;
  gap: 10px;
}

.module-panel {
  border: 1px solid var(--line);
  border-radius: 8px;
  background: #fff;
  overflow: hidden;
}

.module-panel[open] {
  border-color: #d9deff;
  box-shadow: 0 8px 18px rgba(106, 114, 255, 0.08);
}

.module-summary {
  min-height: 58px;
  padding: 0 14px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  cursor: pointer;
  list-style: none;
  background: #fbfcff;
}

.module-summary::-webkit-details-marker {
  display: none;
}

.module-title {
  font-size: 14px;
  font-weight: 900;
}

.module-meta {
  display: flex;
  align-items: center;
  gap: 8px;
  color: #8790a3;
  font-size: 12px;
  font-weight: 700;
}

.module-body {
  padding: 14px;
  border-top: 1px solid var(--line);
  display: grid;
  gap: 12px;
}

.benefit-row {
  min-height: 56px;
  padding: 12px;
  display: grid;
  grid-template-columns: 220px 1fr;
  gap: 14px;
  align-items: center;
  border: 1px solid var(--line);
  border-radius: 7px;
  background: #fff;
}

.benefit-row.disabled {
  border-color: #e5e9f1;
  background: #f7f9fc;
}

.benefit-row.disabled .benefit-name,
.benefit-row.disabled .readonly-value {
  color: #8a94a6;
}

.benefit-name {
  font-weight: 800;
}

.readonly-value {
  color: #596275;
  font-weight: 800;
}

.inline-control {
  width: 180px;
}

.inline-control.small {
  width: 120px;
}

.right-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.right-card {
  min-height: 74px;
  padding: 14px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  border: 1px solid var(--line);
  border-radius: 8px;
  background: #fff;
}

.right-title {
  font-size: 14px;
  font-weight: 900;
}

.right-desc {
  margin-top: 5px;
  color: var(--muted);
  font-size: 12px;
  line-height: 1.5;
}

.toggle {
  width: 46px;
  height: 24px;
  border: 0;
  border-radius: 999px;
  background: #c8cfdd;
  padding: 3px;
  cursor: pointer;
  flex: 0 0 auto;
}

.toggle::before {
  content: '';
  width: 18px;
  height: 18px;
  display: block;
  border-radius: 50%;
  background: #fff;
  transition: transform 160ms ease;
}

.toggle.on {
  background: var(--primary);
}

.toggle.on::before {
  transform: translateX(22px);
}

.detail-foot {
  min-height: 58px;
  padding: 12px 18px;
  display: flex;
  align-items: center;
  justify-content: flex-end;
  border-top: 1px solid var(--line);
  background: #fff;
}

.save-tip {
  color: var(--muted);
  font-size: 12px;
}

.empty {
  min-height: 200px;
  display: grid;
  place-items: center;
  color: var(--muted);
}
</style>

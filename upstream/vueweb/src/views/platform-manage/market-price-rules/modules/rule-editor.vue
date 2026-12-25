<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElCollapse,
  ElCollapseItem,
  ElDatePicker,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElOption,
  ElSelect,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
  ElMessage,
  ElMessageBox,
  ElTooltip,
  vLoading,
} from 'element-plus';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import {
  BUNDLE_KINDS,
  MERGE_NAMES,
  MoneyInput,
  PRICING_MODES,
  PRODUCT_TYPES,
  RULE_GROUPS,
  RULE_LAYERS,
  RULE_STATUS,
  SellerStatusTag,
  TEMPLATE_SUBTYPES,
  handleSellerError,
  labelOf,
  layerName,
  optionsOf,
  toastDualPending,
} from '@/components/market-seller';
import { scopeSummary } from './rule-utils';
import {
  fetchRuleImpact,
  fetchRuleVersionDiff,
  fetchRuleVersions,
  retirePriceRule,
  rollbackPriceRule,
  savePriceRule,
  submitPriceRule,
} from '@/service/api/market-admin';

/**
 * 定价规则编辑（M2 §4.1–4.3、§4.6 右栏 + 底部动作）。
 *
 * - 字段按注册表 A~L 分组折叠、按类型渲染；「启用」= 本层设这个字段，不勾就继承上层。
 * - 锁定开关只在 L0 / L1 出现（下层只能收紧）；合并语义 G（只能全局设）的字段只在 L0 可设；
 *   LC 营销活动只能设 F 组促销字段与佣金减免，有起止时间，不能破锁；L6 单品特批可破锁，但必须写原因、有效期 ≤ 180 天、双人审批。
 * - 输入即做跨字段一致性校验（§4.3 第 4 条），保存时后端再校验（RULE_CONFLICT 等）。
 * - 发布链路：保存草稿 → 提交审批（另一位平台管理员在「待我处理」里审批）→ 到生效时间切 ACTIVE。发布前可看影响面。
 */
defineOptions({ name: 'MarketRuleEditor' });

const props = defineProps<{
  rule: Api.MarketAdmin.PriceRule | null;
  /** 新建时的层 */
  layer: string;
  fields: Api.MarketAdmin.RuleField[];
  categories: Api.MarketAdmin.Category[];
}>();
const emit = defineEmits<{ saved: [rule: Api.MarketAdmin.PriceRule]; changed: [] }>();

interface FieldState {
  enabled: boolean;
  value: any;
  text: string;
  lock: boolean;
  note: string;
}

const form = reactive({
  code: '',
  name: '',
  layer: 'L0',
  priority: 0,
  effective_from: '' as string | null,
  effective_to: '' as string | null,
  grace_days_override: null as number | null,
  reason: '',
  scope: {} as Record<string, any>,
});
const states = reactive<Record<string, FieldState>>({});

function emptyValue(f: Api.MarketAdmin.RuleField): any {
  if (f.type === 'set') return [];
  if (f.type === 'bool') return true;
  if (f.type === 'struct' || f.type === 'range') return null;
  return null;
}

function reset() {
  const r = props.rule;
  form.code = r?.code ?? '';
  form.name = r?.name ?? '';
  form.layer = r?.layer ?? props.layer ?? 'L0';
  form.priority = r?.priority ?? 0;
  form.effective_from = r?.effective_from ?? null;
  form.effective_to = r?.effective_to ?? null;
  form.grace_days_override = r?.grace_days_override ?? null;
  form.reason = r?.reason ?? '';
  form.scope = JSON.parse(JSON.stringify(r?.scope ?? {}));
  for (const k of Object.keys(states)) delete states[k];
  for (const f of props.fields) {
    const c = r?.constraints?.[f.code];
    const value = c ? c.value : emptyValue(f);
    states[f.code] = {
      enabled: Boolean(c),
      value,
      text: (f.type === 'struct' || f.type === 'range') && value !== null && value !== undefined ? JSON.stringify(value, null, 2) : '',
      lock: Boolean(c?.lock),
      note: c?.note ?? '',
    };
  }
}

watch(() => [props.rule, props.layer, props.fields], reset, { immediate: true });

const isNew = computed(() => !props.rule?.id);
const status = computed(() => props.rule?.status ?? 'DRAFT');
const editable = computed(() => ['DRAFT', 'ACTIVE', 'SCHEDULED', 'RETIRED'].includes(status.value) || isNew.value);
const canLock = computed(() => form.layer === 'L0' || form.layer === 'L1');

/** 字段能否在当前层设 */
function allowedHere(f: Api.MarketAdmin.RuleField): boolean {
  if (Array.isArray(f.layers) && f.layers.length) {
    if (!f.layers.includes(form.layer)) return false;
  }
  if (f.merge === 'G' && form.layer !== 'L0') return false;
  if (form.layer === 'LC') return f.group === 'F' || f.code === 'commission_rate_bp' || f.code === 'commission_ladder';
  return true;
}

const groups = computed(() => {
  const map = new Map<string, Api.MarketAdmin.RuleField[]>();
  for (const f of props.fields) {
    const g = String(f.group || '?').slice(0, 1).toUpperCase();
    if (!map.has(g)) map.set(g, []);
    map.get(g)!.push(f);
  }
  return [...map.entries()].sort((a, b) => a[0].localeCompare(b[0])).map(([g, list]) => ({
    g,
    name: RULE_GROUPS[g] ?? g,
    list,
    setCount: list.filter((f) => states[f.code]?.enabled).length,
  }));
});
const openGroups = ref<string[]>(['A', 'B', 'C']);

// ---------------- JSON 字段 ----------------

const jsonErrors = computed(() => {
  const out: Record<string, string> = {};
  for (const f of props.fields) {
    if (f.type !== 'struct' && f.type !== 'range') continue;
    const s = states[f.code];
    if (!s?.enabled) continue;
    if (!s.text.trim()) {
      out[f.code] = '请填写 JSON';
      continue;
    }
    try {
      JSON.parse(s.text);
    } catch {
      out[f.code] = 'JSON 格式不对';
    }
  }
  return out;
});

function valOf(code: string): any {
  const s = states[code];
  if (!s?.enabled) return undefined;
  const f = props.fields.find((x) => x.code === code);
  if (f && (f.type === 'struct' || f.type === 'range')) {
    try {
      return JSON.parse(s.text);
    } catch {
      return undefined;
    }
  }
  return s.value;
}

// ---------------- 一致性校验（§4.3 第 4 条） ----------------

const consistency = computed(() => {
  const errs: string[] = [];
  const num = (v: any) => (v === null || v === undefined || v === '' ? null : Number(v));
  const pmin = num(valOf('price_min_cents'));
  const pmax = num(valOf('price_max_cents'));
  if (pmin !== null && pmax !== null && pmin > pmax) errs.push(`标价下限 ${formatCents(pmin)} 大于上限 ${formatCents(pmax)}`);
  const floor = num(valOf('commission_floor_bp'));
  const ceil = num(valOf('commission_ceiling_bp'));
  if (floor !== null && ceil !== null && floor > ceil) errs.push('佣金下限大于佣金上限');
  const bd = num(valOf('bundle_discount_max_pct'));
  if (bd !== null && bd > 90) errs.push('组合最大折扣不能超过 90%');
  const dm = num(valOf('discount_max_pct'));
  if (dm !== null && (dm < 0 || dm > 100)) errs.push('促销最大折扣应在 0~100% 之间');
  const ms = valOf('milestone_rule');
  if (ms && typeof ms === 'object') {
    const first = num(ms.first_max_pct) ?? 0;
    const fin = num(ms.final_min_pct) ?? 0;
    if (first + fin > 100) errs.push(`里程碑首期上限 ${first}% + 尾款下限 ${fin}% 超过 100%`);
  }
  const md = valOf('man_day_price_range');
  if (Array.isArray(md) && md.length === 2 && Number(md[0]) > Number(md[1])) errs.push('人天单价区间下限大于上限');
  if (form.layer === 'L6') {
    if (!form.effective_to) errs.push('单品特批必须设到期时间（≤ 180 天）');
    else {
      const from = form.effective_from ? Date.parse(form.effective_from) : Date.now();
      const to = Date.parse(String(form.effective_to));
      if (Number.isFinite(to) && to - from > 180 * 86_400_000) errs.push('单品特批有效期不能超过 180 天');
    }
    if (!form.reason.trim()) errs.push('单品特批必须写原因');
    if (!form.scope.product_id) errs.push('单品特批必须指定商品');
  }
  if (form.layer === 'LC' && (!form.effective_from || !form.effective_to)) errs.push('营销活动层必须设起止时间');
  if (form.layer === 'L5' && !form.scope.partner_id) errs.push('伙伴合同层必须指定伙伴');
  for (const [code, msg] of Object.entries(jsonErrors.value)) errs.push(`${fieldLabel(code)}：${msg}`);
  return errs;
});

function fieldLabel(code: string) {
  return props.fields.find((f) => f.code === code)?.label ?? code;
}

// ---------------- 作用域摘要 ----------------

const scopeText = computed(() => scopeSummary(form.scope, props.categories));

function payload() {
  const constraints: Record<string, { value: any; lock: boolean; note: string | null }> = {};
  for (const f of props.fields) {
    const s = states[f.code];
    if (!s?.enabled || !allowedHere(f)) continue;
    // 非 L0/L1 不能锁；L6 特批「破锁」由后端按层处理，这里不在下层加锁
    constraints[f.code] = { value: valOf(f.code), lock: canLock.value ? s.lock : false, note: s.note || null };
  }
  const scope: Record<string, any> = {};
  for (const [k, v] of Object.entries(form.scope)) {
    if (v === null || v === undefined || v === '' || (Array.isArray(v) && !v.length)) continue;
    scope[k] = v;
  }
  return {
    code: form.code.trim(),
    name: form.name.trim(),
    layer: form.layer,
    priority: form.priority,
    scope,
    constraints,
    effective_from: form.effective_from || null,
    effective_to: form.effective_to || null,
    grace_days_override: form.grace_days_override,
    reason: form.reason.trim() || null,
  };
}

const saving = ref(false);

async function save(): Promise<Api.MarketAdmin.PriceRule | null> {
  if (!form.code.trim() || !form.name.trim()) {
    handleSellerError(new Error('请填写规则编码和名称'));
    return null;
  }
  if (consistency.value.length) {
    handleSellerError(new Error(consistency.value[0]));
    return null;
  }
  saving.value = true;
  try {
    const r = await savePriceRule(payload(), props.rule?.id);
    emit('saved', r);
    return r;
  } catch (e) {
    handleSellerError(e, '保存失败');
    return null;
  } finally {
    saving.value = false;
  }
}

async function saveDraft() {
  const r = await save();
  if (r) handleSaved();
}

/** 保存成功提示放在这里，避免 save() 被提交审批复用时重复提示 */
function handleSaved() {
  ElMessage.success('草稿已保存');
}

// ---------------- 提交审批（双人） ----------------

const submitOpen = ref(false);
const submitForm = reactive({ reason: '', effective_from: '' as string | null });

function openSubmit() {
  submitForm.reason = form.reason;
  submitForm.effective_from = form.effective_from;
  submitOpen.value = true;
}

async function doSubmit() {
  if (!submitForm.reason.trim()) return;
  const r = props.rule?.id && status.value === 'DRAFT' ? props.rule : await save();
  if (!r?.id) return;
  saving.value = true;
  try {
    await submitPriceRule(r.id, { reason: submitForm.reason.trim(), effective_from: submitForm.effective_from || null });
    submitOpen.value = false;
    toastDualPending('规则发布');
    emit('changed');
  } catch (e) {
    handleSellerError(e, '提交审批失败');
  } finally {
    saving.value = false;
  }
}

// ---------------- 影响面 ----------------

const impactOpen = ref(false);
const impactLoading = ref(false);
const impact = ref<Record<string, any> | null>(null);

async function openImpact() {
  if (!props.rule?.id) return;
  impactOpen.value = true;
  impactLoading.value = true;
  impact.value = null;
  try {
    impact.value = await fetchRuleImpact(props.rule.id, payload());
  } catch (e) {
    handleSellerError(e, '影响面计算失败');
  } finally {
    impactLoading.value = false;
  }
}

const impactRows = computed<any[]>(() => {
  const v = impact.value;
  if (!v) return [];
  const list = v.out_of_range ?? v.skus ?? v.items;
  return Array.isArray(list) ? list : [];
});

// ---------------- 版本对比 / 回滚 ----------------

const versionsOpen = ref(false);
const versions = ref<Record<string, any>[]>([]);
const diffPick = reactive<{ from: number | null; to: number | null }>({ from: null, to: null });
const diffRows = ref<{ field: string; from: any; to: any }[]>([]);
const rollbackReason = ref('');

async function openVersions() {
  if (!props.rule?.id) return;
  versionsOpen.value = true;
  diffRows.value = [];
  try {
    versions.value = await fetchRuleVersions(props.rule.id);
    const vs = versions.value.map((v) => Number(v.version)).filter(Number.isFinite).sort((a, b) => b - a);
    diffPick.to = vs[0] ?? null;
    diffPick.from = vs[1] ?? null;
  } catch (e) {
    handleSellerError(e, '版本列表加载失败');
  }
}

async function runDiff() {
  if (!props.rule?.id || diffPick.from === null || diffPick.to === null) return;
  try {
    const d = await fetchRuleVersionDiff(props.rule.id, { from: diffPick.from, to: diffPick.to });
    const list = (d.fields ?? d.changes ?? d.items) as any[] | undefined;
    if (Array.isArray(list)) {
      diffRows.value = list.map((x) => ({ field: x.field ?? x.code, from: x.from ?? x.old, to: x.to ?? x.new }));
    } else {
      // 后端只回两份 constraints 时前端自己逐字段比
      const a = (d.from?.constraints ?? {}) as Record<string, any>;
      const b = (d.to?.constraints ?? {}) as Record<string, any>;
      const keys = [...new Set([...Object.keys(a), ...Object.keys(b)])];
      diffRows.value = keys
        .filter((k) => JSON.stringify(a[k]) !== JSON.stringify(b[k]))
        .map((k) => ({ field: k, from: a[k], to: b[k] }));
    }
  } catch (e) {
    handleSellerError(e, '版本对比失败');
  }
}

async function rollback(version: number) {
  if (!props.rule?.id || !rollbackReason.value.trim()) {
    handleSellerError(new Error('回滚要写原因'));
    return;
  }
  try {
    await rollbackPriceRule(props.rule.id, { version, reason: rollbackReason.value.trim() });
    toastDualPending(`回滚到 v${version}`);
    versionsOpen.value = false;
    emit('changed');
  } catch (e) {
    handleSellerError(e, '回滚失败');
  }
}

async function retire() {
  if (!props.rule?.id) return;
  try {
    const { value } = await ElMessageBox.prompt('停用后该规则不再参与求值，已售订单不受影响。请写原因：', '停用规则', {
      inputValidator: (v) => Boolean(v && v.trim()) || '请填写原因',
    });
    await retirePriceRule(props.rule.id, { reason: value.trim() });
    toastDualPending('停用规则');
    emit('changed');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '停用失败');
  }
}

function show(v: any): string {
  if (v === null || v === undefined) return '—';
  if (typeof v === 'object') return JSON.stringify(v.value !== undefined ? v.value : v) + (v.lock ? '（锁）' : '');
  return String(v);
}

/** 集合型字段的选项名：定价模式、订阅周期 */
const SET_LABELS: Record<string, string> = { ...PRICING_MODES, MONTH: '月', QUARTER: '季', YEAR: '年' };

const CATEGORY_OPTIONS = computed(() => props.categories.filter((c) => c.kind !== 'FRONT').map((c) => ({ value: c.id, label: c.name })));
</script>


<template>
  <div class="rule-editor">
    <div class="rule-editor__head">
      <div>
        <h3>{{ isNew ? `新建规则 · ${layerName(form.layer)}` : `${rule?.name}（${rule?.code}）` }}</h3>
        <p class="ms-sub">
          <template v-if="!isNew">
            <SellerStatusTag :map="RULE_STATUS" :value="status" /> v{{ rule?.version ?? 1 }} · 最后修改 {{ formatDateTime(rule?.updated_at) }}
          </template>
          <template v-else>{{ RULE_LAYERS.find((l) => l.value === form.layer)?.desc }}</template>
        </p>
      </div>
    </div>

    <ElAlert v-if="!isNew && status === 'ACTIVE'" type="info" :closable="false" show-icon title="修改生效中的规则会生成新的草稿版本，审批通过并到生效时间后替换当前版本；已售订单按下单快照，不追溯。" />
    <ElAlert v-if="status === 'PENDING_APPROVAL'" type="warning" :closable="false" show-icon title="该版本正在等待另一位平台管理员审批，审批前不能修改。" />
    <ElAlert v-if="form.layer === 'L6'" type="warning" :closable="false" show-icon title="单品特批可以突破上层锁定：必须写原因、有效期 ≤ 180 天，且需另一位平台管理员审批。" />
    <ElAlert v-if="form.layer === 'LC'" type="info" :closable="false" show-icon title="营销活动层只作用于 F 组促销字段与佣金减免，有起止时间，在 L6 之后叠加，不能破锁。" />

    <ElForm label-width="96px" :disabled="!editable || status === 'PENDING_APPROVAL'" class="rule-editor__form">
      <div class="rule-editor__row">
        <ElFormItem label="规则编码" required>
          <ElInput v-model="form.code" :disabled="!isNew" placeholder="如 CAT-SYS-01" maxlength="64" />
        </ElFormItem>
        <ElFormItem label="名称" required>
          <ElInput v-model="form.name" maxlength="64" />
        </ElFormItem>
        <ElFormItem label="层">
          <ElSelect v-model="form.layer" :disabled="!isNew">
            <ElOption v-for="l in RULE_LAYERS" :key="l.value" :value="l.value" :label="`${l.value} ${l.label}`" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="优先级">
          <ElTooltip content="同层多条命中：作用域维度多者优先 → 优先级大者优先 → 仍平局保存时拒绝（RULE_CONFLICT）">
            <ElInputNumber v-model="form.priority" :min="0" :max="9999" controls-position="right" />
          </ElTooltip>
        </ElFormItem>
      </div>

      <!-- 作用域：按层显示对应维度 -->
      <div class="ms-section-title">作用域 <small class="ms-sub">{{ scopeText }}</small></div>
      <div class="rule-editor__row">
        <ElFormItem v-if="form.layer === 'L0'" label="范围">
          <span class="ms-sub">全局层作用于全部商品，不设作用域。</span>
        </ElFormItem>
        <ElFormItem v-if="['L1', 'LC'].includes(form.layer)" label="类目">
          <ElSelect v-model="form.scope.category_ids" multiple filterable collapse-tags placeholder="后台类目">
            <ElOption v-for="c in CATEGORY_OPTIONS" :key="c.value" :value="c.value" :label="c.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="['L1', 'L2', 'LC'].includes(form.layer)" label="商品类型">
          <ElSelect v-model="form.scope.product_types" multiple collapse-tags>
            <ElOption v-for="o in optionsOf(PRODUCT_TYPES)" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="form.layer === 'L2'" label="模板子类">
          <ElSelect v-model="form.scope.template_subtypes" multiple collapse-tags>
            <ElOption v-for="o in optionsOf(TEMPLATE_SUBTYPES)" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="form.layer === 'L2'" label="组合类型">
          <ElSelect v-model="form.scope.bundle_kind" clearable>
            <ElOption v-for="o in optionsOf(BUNDLE_KINDS)" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="form.layer === 'L3'" label="角色类型">
          <ElSelect v-model="form.scope.partner_role_types" multiple filterable allow-create default-first-option placeholder="输入角色类型编码" />
        </ElFormItem>
        <ElFormItem v-if="form.layer === 'L3'" label="伙伴套餐">
          <ElSelect v-model="form.scope.partner_plan_ids" multiple filterable allow-create default-first-option placeholder="输入套餐 id" />
        </ElFormItem>
        <ElFormItem v-if="['L4', 'LC'].includes(form.layer)" label="伙伴等级">
          <ElSelect v-model="form.scope.partner_levels" multiple filterable allow-create default-first-option placeholder="如 CERTIFIED / GOLD" />
        </ElFormItem>
        <ElFormItem v-if="form.layer === 'L4'" label="评分档">
          <ElSelect v-model="form.scope.score_bands" multiple filterable allow-create default-first-option placeholder="如 A / B / C / D" />
        </ElFormItem>
        <ElFormItem v-if="['L1', 'L2'].includes(form.layer)" label="地区 / 行业">
          <div class="rule-editor__inline">
            <ElSelect v-model="form.scope.region_codes" multiple filterable allow-create default-first-option placeholder="地区编码（J 组差价）" />
            <ElSelect v-model="form.scope.industry_codes" multiple filterable allow-create default-first-option placeholder="行业编码" />
          </div>
        </ElFormItem>
        <ElFormItem v-if="form.layer === 'L5'" label="伙伴 ID" required>
          <ElInputNumber v-model="form.scope.partner_id" :min="1" controls-position="right" />
        </ElFormItem>
        <ElFormItem v-if="form.layer === 'L6'" label="商品 ID" required>
          <ElInputNumber v-model="form.scope.product_id" :min="1" controls-position="right" />
        </ElFormItem>
      </div>

      <div class="rule-editor__row">
        <ElFormItem label="生效时间" :required="['L6', 'LC'].includes(form.layer)">
          <ElDatePicker v-model="form.effective_from" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" placeholder="不填 = 审批后立即" />
        </ElFormItem>
        <ElFormItem label="到期时间" :required="['L6', 'LC'].includes(form.layer)">
          <ElDatePicker v-model="form.effective_to" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" placeholder="不填 = 长期" />
        </ElFormItem>
        <ElFormItem label="宽限天数">
          <ElTooltip content="规则变更使在售价格越界后的宽限期，默认 14 天，期满未改的商品暂停销售">
            <ElInputNumber v-model="form.grace_days_override" :min="0" :max="90" controls-position="right" placeholder="默认 14" />
          </ElTooltip>
        </ElFormItem>
      </div>
      <ElFormItem label="原因" :required="form.layer === 'L6'">
        <ElInput v-model="form.reason" type="textarea" :rows="2" maxlength="255" placeholder="为什么设这条规则（审批人与审计会看到）" />
      </ElFormItem>

      <!-- 字段 -->
      <div class="ms-section-title">约束字段 <small class="ms-sub">勾「本层设置」才生效，不勾即继承上层</small></div>
      <ElEmpty v-if="!fields.length" description="字段注册表为空" :image-size="60" />
      <ElCollapse v-model="openGroups">
        <ElCollapseItem v-for="g in groups" :key="g.g" :name="g.g">
          <template #title>
            <span class="rule-editor__group">{{ g.name }}</span>
            <ElTag v-if="g.setCount" size="small" type="primary" round>{{ g.setCount }}</ElTag>
          </template>
          <div v-for="f in g.list" :key="f.code" class="rule-field" :class="{ 'is-off': !allowedHere(f), 'is-on': states[f.code]?.enabled }">
            <div class="rule-field__label">
              <ElCheckbox v-model="states[f.code].enabled" :disabled="!allowedHere(f)">{{ f.label }}</ElCheckbox>
              <div class="ms-sub">
                <code>{{ f.code }}</code> · {{ MERGE_NAMES[String(f.merge)] ?? f.merge ?? '' }}
                <template v-if="!allowedHere(f)"> · 本层不可设</template>
              </div>
              <div v-if="rule?.inherited?.[f.code]" class="ms-sub">
                上层值：{{ show(rule.inherited[f.code].value) }}（{{ layerName(rule.inherited[f.code].layer) }} {{ rule.inherited[f.code].rule ?? '' }}）
                <ElTag v-if="rule.inherited[f.code].locked" size="small" type="danger">已锁定</ElTag>
              </div>
            </div>
            <div v-if="states[f.code].enabled && allowedHere(f)" class="rule-field__value">
              <ElSelect v-if="f.type === 'set'" v-model="states[f.code].value" multiple collapse-tags>
                <ElOption v-for="o in f.options ?? []" :key="o" :value="o" :label="labelOf(SET_LABELS, o)" />
              </ElSelect>
              <MoneyInput v-else-if="f.type === 'cents'" v-model="states[f.code].value" />
              <template v-else-if="f.type === 'bp'">
                <ElInputNumber v-model="states[f.code].value" :min="-10000" :max="10000" controls-position="right" />
                <span class="ms-sub">万分比（{{ states[f.code].value === null || states[f.code].value === undefined ? '—' : `${(Number(states[f.code].value) / 100).toFixed(2)}%` }}）</span>
              </template>
              <template v-else-if="f.type === 'pct'">
                <ElInputNumber v-model="states[f.code].value" :min="0" :max="100" controls-position="right" />
                <span class="ms-sub">%</span>
              </template>
              <template v-else-if="f.type === 'days'">
                <ElInputNumber v-model="states[f.code].value" :min="0" :max="3650" controls-position="right" />
                <span class="ms-sub">天</span>
              </template>
              <ElInputNumber v-else-if="f.type === 'number'" v-model="states[f.code].value" :min="0" controls-position="right" />
              <ElSwitch v-else-if="f.type === 'bool'" v-model="states[f.code].value" active-text="是" inactive-text="否" />
              <ElSelect v-else-if="f.type === 'enum'" v-model="states[f.code].value">
                <ElOption v-for="o in f.options ?? []" :key="o" :value="o" :label="o" />
              </ElSelect>
              <div v-else class="rule-field__json">
                <ElInput v-model="states[f.code].text" type="textarea" :rows="3" :placeholder="f.type === 'range' ? '[最小(分), 最大(分)]' : 'JSON，如 {&quot;max_changes_per_30d&quot;: 3}'" />
                <span v-if="jsonErrors[f.code]" class="rule-field__err">{{ jsonErrors[f.code] }}</span>
              </div>
              <ElTooltip v-if="canLock" content="锁定后下层只能收紧，不能放宽（L6 单品特批可破锁）">
                <ElSwitch v-model="states[f.code].lock" active-text="锁定" class="rule-field__lock" />
              </ElTooltip>
              <ElInput v-model="states[f.code].note" placeholder="备注" class="rule-field__note" />
            </div>
          </div>
        </ElCollapseItem>
      </ElCollapse>
    </ElForm>

    <ElAlert v-if="consistency.length" type="error" :closable="false" show-icon title="一致性校验未通过">
      <ul class="rule-editor__errs">
        <li v-for="e in consistency" :key="e">{{ e }}</li>
      </ul>
    </ElAlert>

    <div class="rule-editor__actions">
      <ElButton :loading="saving" :disabled="status === 'PENDING_APPROVAL'" @click="saveDraft">保存草稿</ElButton>
      <ElButton type="primary" :disabled="status === 'PENDING_APPROVAL' || consistency.length > 0" @click="openSubmit">提交审批</ElButton>
      <ElButton :disabled="isNew" @click="openImpact">影响面</ElButton>
      <ElButton :disabled="isNew" @click="openVersions">版本对比 / 回滚</ElButton>
      <ElButton v-if="status === 'ACTIVE' || status === 'SCHEDULED'" type="danger" plain @click="retire">停用</ElButton>
    </div>

    <ElDialog v-model="submitOpen" title="提交审批" width="480px" append-to-body>
      <p class="ms-sub">提交后由另一位平台管理员在「待我处理」审批；佣金上调须提前 30 天、其他变更提前 7 天通知受影响伙伴。</p>
      <ElForm label-width="80px">
        <ElFormItem label="生效时间">
          <ElDatePicker v-model="submitForm.effective_from" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" placeholder="不填 = 审批后立即" />
        </ElFormItem>
        <ElFormItem label="原因" required>
          <ElInput v-model="submitForm.reason" type="textarea" :rows="3" maxlength="255" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="submitOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" :disabled="!submitForm.reason.trim()" @click="doSubmit">提交</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="impactOpen" title="影响面" width="720px" append-to-body>
      <div v-loading="impactLoading">
        <template v-if="impact">
          <div class="ms-stats">
            <div class="ms-stat" :class="{ 'is-warn': Number(impact.out_of_range_skus ?? impactRows.length) > 0 }">
              <div class="ms-stat__label">将越界的在售 SKU</div>
              <div class="ms-stat__value">{{ impact.out_of_range_skus ?? impactRows.length }}</div>
              <div class="ms-stat__hint">越界后进入「价格待调整」，宽限期满暂停</div>
            </div>
            <div class="ms-stat">
              <div class="ms-stat__label">受影响伙伴</div>
              <div class="ms-stat__value">{{ impact.partners ?? impact.partner_count ?? '—' }}</div>
            </div>
            <div class="ms-stat">
              <div class="ms-stat__label">佣金变化的伙伴</div>
              <div class="ms-stat__value">{{ impact.commission_changed_partners ?? '—' }}</div>
            </div>
            <div class="ms-stat">
              <div class="ms-stat__label">预计月佣金变化</div>
              <div class="ms-stat__value">{{ formatCents(impact.monthly_commission_delta_cents, { sign: true }) }}</div>
            </div>
          </div>
          <ElTable v-if="impactRows.length" :data="impactRows" size="small" border max-height="320" class="mt-2">
            <ElTableColumn label="商品" min-width="180">
              <template #default="{ row }">{{ row.product_title ?? row.title ?? `#${row.product_id}` }}</template>
            </ElTableColumn>
            <ElTableColumn label="SKU" min-width="120">
              <template #default="{ row }">{{ row.sku_name ?? row.sku_id ?? '—' }}</template>
            </ElTableColumn>
            <ElTableColumn label="现价" width="110">
              <template #default="{ row }">{{ formatCents(row.price_cents ?? row.list_price_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="原因" min-width="160">
              <template #default="{ row }">{{ row.reason ?? row.code ?? '' }}</template>
            </ElTableColumn>
          </ElTable>
        </template>
      </div>
    </ElDialog>

    <ElDialog v-model="versionsOpen" title="版本对比 / 回滚" width="760px" append-to-body>
      <ElTable :data="versions" size="small" border max-height="220">
        <ElTableColumn label="版本" width="70">
          <template #default="{ row }">v{{ row.version }}</template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="100">
          <template #default="{ row }"><SellerStatusTag :map="RULE_STATUS" :value="row.status" /></template>
        </ElTableColumn>
        <ElTableColumn label="生效期" min-width="200">
          <template #default="{ row }">{{ formatDateTime(row.effective_from) }} ~ {{ formatDateTime(row.effective_to) }}</template>
        </ElTableColumn>
        <ElTableColumn label="发起 / 审批" width="120">
          <template #default="{ row }">{{ row.created_by ?? '—' }} / {{ row.approved_by ?? '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="90">
          <template #default="{ row }">
            <ElButton link type="warning" @click="rollback(Number(row.version))">回滚到此</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
      <div class="rule-editor__inline mt-2">
        <span>对比</span>
        <ElSelect v-model="diffPick.from" placeholder="旧版本" style="width: 110px">
          <ElOption v-for="v in versions" :key="`f${v.version}`" :value="Number(v.version)" :label="`v${v.version}`" />
        </ElSelect>
        <span>→</span>
        <ElSelect v-model="diffPick.to" placeholder="新版本" style="width: 110px">
          <ElOption v-for="v in versions" :key="`t${v.version}`" :value="Number(v.version)" :label="`v${v.version}`" />
        </ElSelect>
        <ElButton @click="runDiff">对比</ElButton>
        <ElInput v-model="rollbackReason" placeholder="回滚原因（回滚 = 以旧版本内容发新版本，仍需另一位平台人员批准）" style="flex: 1" />
      </div>
      <ElTable v-if="diffRows.length" :data="diffRows" size="small" border class="mt-2">
        <ElTableColumn label="字段" min-width="160">
          <template #default="{ row }">{{ fieldLabel(row.field) }} <code class="ms-sub">{{ row.field }}</code></template>
        </ElTableColumn>
        <ElTableColumn label="旧值" min-width="180">
          <template #default="{ row }"><span class="ms-mono">{{ show(row.from) }}</span></template>
        </ElTableColumn>
        <ElTableColumn label="新值" min-width="180">
          <template #default="{ row }"><span class="ms-mono">{{ show(row.to) }}</span></template>
        </ElTableColumn>
      </ElTable>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.rule-editor {
  display: flex;
  flex-direction: column;
  gap: 10px;

  &__head h3 {
    margin: 0;
    font-size: 16px;
  }

  &__head p {
    margin: 4px 0 0;
    display: flex;
    align-items: center;
    gap: 6px;
  }

  &__row {
    display: flex;
    flex-wrap: wrap;
    gap: 0 12px;

    .el-form-item {
      min-width: 240px;
    }
  }

  &__inline {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }

  &__group {
    margin-right: 8px;
    font-weight: 600;
  }

  &__errs {
    margin: 4px 0 0;
    padding-left: 18px;
  }

  &__actions {
    position: sticky;
    bottom: 0;
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    padding: 10px 0 2px;
    background: var(--el-bg-color);
    border-top: 1px solid var(--el-border-color-lighter);

    .el-button + .el-button {
      margin-left: 0;
    }
  }
}

.rule-field {
  display: grid;
  grid-template-columns: 260px minmax(0, 1fr);
  gap: 8px 16px;
  padding: 8px 6px;
  border-bottom: 1px dashed var(--el-border-color-lighter);

  &.is-on {
    background: var(--el-color-primary-light-9);
    border-radius: 6px;
  }

  &.is-off {
    opacity: 0.55;
  }

  &__value {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }

  &__json {
    display: flex;
    flex-direction: column;
    min-width: 260px;
    flex: 1;
  }

  &__err {
    font-size: 12px;
    color: var(--el-color-danger);
  }

  &__note {
    width: 160px;
  }
}

.mt-2 {
  margin-top: 8px;
}
</style>

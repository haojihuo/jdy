<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { Delete, Plus } from '@element-plus/icons-vue';
import {
  type DocgenActorMode,
  type DocgenAutomationMeta,
  type DocgenColumn,
  type DocgenConditionOp,
  DocgenError,
  type DocgenField,
  type DocgenFieldCatalog,
  type DocgenMapping,
  type DocgenNotifyConfig,
  type DocgenRule,
  type DocgenRuleInput,
  type DocgenSplitMode,
  createDocgenRule,
  docgenCompatible,
  docgenConstAllowed,
  docgenIsDeptField,
  docgenIsMemberField,
  docgenTypeLabel,
  enableDocgenRule,
  fetchDocgenColumns,
  fetchDocgenFields,
  updateDocgenRule,
} from '@/service/api/docgen';
import { type AutomationWhen, OP_TEXT, defaultRuleName, isNumericField, matchField, opNeedsValue, opsForType, recapText } from './automation-text';
import { withChainConfirm } from './chain-confirm';
import { type FixedPick, fixedLimit, pickFixed } from './fixed-target';
import { type NotifyForm, defaultTitle, emptyNotify, notifyFromConfig, notifyToConfig, recipientNames } from './notify-form';
import DocgenNotifyEditor from './notify-editor.vue';
import './docgen.scss';

defineOptions({ name: 'DocgenRuleEditor' });

/**
 * 一条自动化规则的设置：什么时候 → 什么条件 → 做什么 → 确认。
 * 新建时一步一步走，编辑已有规则时四步随便跳。保存、启用都由后端对着表单当前发布的版本再查一遍。
 */
const props = defineProps<{
  systemId: number;
  columnId: number;
  columnName: string;
  rule: DocgenRule | null;
  meta: DocgenAutomationMeta;
}>();

const emit = defineEmits<{
  /** 打不开编辑框（表单没发布、没有权限、网络不通），外面回到列表 */
  failed: [message: string];
  saved: [rule: DocgenRule];
  /** 保存好了，要接着试运行 */
  trial: [rule: DocgenRule];
  /** 别人先改过这条规则，外面的列表要重新取 */
  stale: [];
}>();

/** now = 生成时的时间，now_add = 再加几天；member / dept = 固定的人 / 部门 */
type SourceChoice = '' | 'const' | 'now' | 'now_add' | 'member' | 'dept' | `root:${string}` | `row:${string}`;

interface MappingRow {
  field: DocgenField;
  choice: SourceChoice;
  constValue: string;
  /** 固定的人、部门 */
  picked: FixedPick[];
  days: number;
  /** 通过接口配的「加几个月」：页面上不能改，原样带回 */
  months: number;
}

const MAX_DAYS = 3650;

interface ConditionRow {
  field: string;
  op: DocgenConditionOp | '';
  value: string;
}

const STEPS = ['什么时候', '什么条件', '做什么', '确认'];
const MAX_CONDITIONS = 10;

const step = ref(0);
/** 走到过第几步：新建时没走到的不能直接点过去 */
const reached = ref(0);
/** 保存过以后变成那条规则（先保存再试运行、再回来改，就是编辑了） */
const editing = ref<DocgenRule | null>(props.rule);
const ready = ref(false);
const saving = ref(false);
const errors = ref<string[]>([]);
const errorTitle = ref('');
/** 规则里记着、表单里已经没有的东西：打开时提醒，保存以后就真的去掉了 */
const lost = ref<string[]>([]);
const matched = ref('');
const columns = ref<DocgenColumn[]>([]);
const sourceFields = ref<DocgenFieldCatalog | null>(null);
const targetFields = ref<DocgenFieldCatalog | null>(null);
const targetLoading = ref(false);
const more = ref<string[]>([]);
const form = reactive({
  name: '',
  /** 名称是人起的就不再自动改 */
  named: false,
  when: 'manual' as AutomationWhen,
  alsoManual: false,
  generate: true,
  notify: false,
  targetColumnId: 0,
  splitMode: 'record' as DocgenSplitMode,
  subformId: '',
  actorMode: 'trigger' as DocgenActorMode,
  actorUserId: 0,
  actorField: '',
  submitMode: 'submit' as 'submit' | 'draft',
  maxItems: 50,
  requireFields: [] as string[],
  lockTarget: false,
});
const notifyForm = ref<NotifyForm>(emptyNotify());
const mappingRows = ref<MappingRow[]>([]);
const conditionRows = ref<ConditionRow[]>([]);

const targetOptions = computed(() => columns.value.filter((c) => c.id !== props.columnId));
const sourceIsFlow = computed(() => columns.value.find((c) => c.id === props.columnId)?.node_type === 'flow_form');
const sourceRoot = computed(() => sourceFields.value?.root ?? []);
const memberFields = computed(() => sourceRoot.value.filter((f) => docgenIsMemberField(f.type)));
const subforms = computed(() => sourceFields.value?.subforms ?? []);
const rowColumns = computed(() => subforms.value.find((s) => s.id === form.subformId)?.columns ?? []);
const targetColumnName = computed(() => columns.value.find((c) => c.id === form.targetColumnId)?.name ?? '');
const mappedCount = computed(() => mappingRows.value.filter((r) => r.choice !== '').length);
/** 这条规则里通过接口配的几样（编辑页不能改，保存时原样带回）：按规则表匹配、子表整表带过去、回写、并单 */
const savedLookups = computed(() => editing.value?.config.lookups ?? []);
const savedSubforms = computed(() => editing.value?.config.subforms ?? []);
const savedWritebacks = computed(() => editing.value?.config.writebacks ?? []);
const savedMerge = computed(() => editing.value?.config.merge ?? null);
const isMerge = computed(() => editing.value?.split_mode === 'group' && savedMerge.value !== null);
/** 对照表条数的限制：后端取消以后，删掉这一句和用到它的那一行 */
const LOOKUP_LIMIT_NOTE = '按规则表匹配时，对照的表目前最多 500 条，超过会生成失败。';
/** 由「按规则表匹配」填的目标字段：字段对应里不能再配，也不算漏配 */
const lookupTargets = computed(() => new Set(savedLookups.value.flatMap((l) => l.takes.map((t) => t.target))));
/** 并单时由汇总数填的目标字段（个数、合计、百分比这些）：同样不能再配，也不算漏配 */
const totalTargets = computed(() => new Set((savedMerge.value?.aggregates ?? []).map((a) => a.target)));
const filledElsewhere = (fieldId: string) => lookupTargets.value.has(fieldId) || totalTargets.value.has(fieldId);
const missingRequired = computed(() =>
  mappingRows.value.filter((r) => r.field.required && r.choice === '' && !filledElsewhere(r.field.id)).map((r) => r.field.label),
);
const isAuto = computed(() => form.when !== 'manual' && !isMerge.value);
/** 发通知只跟「提交时」走；总开关没开时不出现（已经配了的规则照样显示） */
const canNotify = computed(() => form.when === 'submitted' && (props.meta.enabled || form.notify));
const notifyOn = computed(() => form.notify && form.when === 'submitted');
/** 只发通知的规则没有目标表单，和「生成单据」的规则保存以后不能互相变 */
const generateFixed = computed(() => editing.value !== null);
const limits = computed(() => props.meta.notify);

const mergeText = computed(() => {
  const merge = savedMerge.value;
  if (!merge) return '';
  const subform = targetFields.value?.subforms.find((s) => s.id === merge.subform)?.label ?? '';
  const parts = [
    `选中的每条「${props.columnName}」记录占「${targetColumnName.value || '目标表单'}」${subform ? `子表「${subform}」` : '子表'}的一行，带过去 ${merge.columns.length} 列`,
  ];
  if (merge.aggregates.length) parts.push(`主表有 ${merge.aggregates.length} 个汇总数自动算`);
  parts.push(merge.repeat ? '同一条记录可以进不止一张单据' : '同一条记录只能进一张单据');
  if (merge.follow.enabled) {
    parts.push(`来源单据被回写以后，它占的那一行和汇总数跟着更新${merge.follow.stop.length ? '，停止条件成立（比如已封账）以后不再更新' : ''}`);
  } else {
    parts.push('来源单据变了不会自动更新，可以在单据的「关联单据」里点「按来源更新」');
  }
  return `${parts.join('；')}。`;
});


interface WhenOption {
  value: AutomationWhen;
  title: string;
  note: string;
  disabled?: boolean;
}

const whenOptions = computed<WhenOption[]>(() => {
  const manual: WhenOption = {
    value: 'manual',
    title: '有人点「生成单据」时',
    note: `不自动执行。成员在「${props.columnName}」列表里勾选记录，点「生成单据」才生成。`,
  };
  if (sourceIsFlow.value) {
    return [
      { value: 'approved', title: '流程通过时', note: `「${props.columnName}」的流程走完并通过，几秒钟内自动执行。撤回的不算。` },
      { value: 'rejected', title: '流程被拒绝时', note: `「${props.columnName}」的流程被拒绝，几秒钟内自动执行。` },
      manual,
    ];
  }
  if (!props.meta.enabled && form.when !== 'submitted') return [manual];
  return [
    {
      value: 'submitted',
      title: '有人提交时',
      note: `「${props.columnName}」第一次提交，几秒钟内自动执行。存草稿、以后再修改、Excel 导入都不算。`,
      disabled: !props.meta.enabled,
    },
    manual,
  ];
});

const conditionsReady = computed(() =>
  conditionRows.value.flatMap((r) => {
    const field = fieldOf(r.field);
    return field && r.op !== '' && (!opNeedsValue(r.op) || r.value.trim()) ? [{ label: field.label, op: r.op, value: r.value.trim() }] : [];
  }),
);
const recapInput = computed(() => ({
  source: props.columnName,
  when: isMerge.value ? ('manual' as const) : form.when,
  conditions: conditionsReady.value,
  generate: form.generate
    ? {
        target: targetColumnName.value,
        byRow: form.splitMode === 'row',
        subform: subforms.value.find((s) => s.id === form.subformId)?.label ?? '',
        draft: form.submitMode === 'draft',
      }
    : null,
  notify: notifyOn.value ? { to: recipientNames(notifyForm.value, limits.value.roles, sourceRoot.value) } : null,
}));
const recap = computed(() => recapText(recapInput.value));
/** 后端给这条规则的提醒优先；还没保存过时用通用的 */
const notices = computed(() => {
  const own = editing.value?.notices ?? [];
  const common = isAuto.value && form.when === 'submitted' ? props.meta.notices : [];
  const list = own.length ? own : common;
  // 「系统读整张单」页面上自己写了一句，后端同一个意思的不重复念
  return list.filter((n) => !n.includes('数据范围') && !n.includes('读整张单'));
});

const actorText = computed(() => {
  if (form.actorMode === 'source_creator') return '来源单据的提交人';
  if (form.actorMode === 'field') return `来源单据「${memberFields.value.find((f) => f.id === form.actorField)?.label ?? '成员字段'}」里选的人`;
  if (form.actorMode === 'member') return `指定成员（#${form.actorUserId}）`;
  return '点「生成单据」的人';
});

function messageOf(e: unknown): string {
  return e instanceof Error && e.message ? e.message : '操作没有成功，请稍后再试';
}

// ---------- 打开 ----------

async function open() {
  try {
    const [cols, src] = await Promise.all([fetchDocgenColumns(props.systemId), fetchDocgenFields(props.systemId, props.columnId)]);
    columns.value = cols.items;
    sourceFields.value = src;
    await fillForm(editing.value);
    ready.value = true;
    if (editing.value) reached.value = STEPS.length - 1;
    if (form.targetColumnId > 0) await loadTargetFields(editing.value?.config.mappings ?? []);
  } catch (e) {
    emit('failed', messageOf(e));
  }
}
open();

function initialWhen(rule: DocgenRule | null): AutomationWhen {
  if (!rule) {
    if (sourceIsFlow.value) return 'approved';
    return props.meta.enabled ? 'submitted' : 'manual';
  }
  if (rule.split_mode === 'group' || !rule.config.auto?.enabled) return 'manual';
  const { on } = rule.config.auto;
  if (sourceIsFlow.value !== (on !== 'submitted')) {
    // 表单在规则保存以后从普通表单改成了流程表单（或者反过来）：原来的时机用不了了
    lost.value.push(`「${props.columnName}」现在是${sourceIsFlow.value ? '流程' : '普通'}表单，规则原来的触发时机用不了了，请重新选「什么时候」`);
    return sourceIsFlow.value ? 'approved' : 'manual';
  }
  return on;
}

/** 表单重新发布以后，规则里记的字段可能已经不在了：不在的带不进编辑框，明说，不悄悄去掉 */
function noteGoneFields(config: DocgenRule['config'], known: Set<string>) {
  const source = `「${props.columnName}」`;
  const countGone = (ids: string[]) => ids.filter((id) => !known.has(id)).length;
  const inConditions = countGone((config.conditions ?? []).map((c) => c.field));
  if (inConditions) lost.value.push(`有 ${inConditions} 个条件用到的字段已经从${source}里删掉了。现在保存就等于去掉这些条件，请到「什么条件」里核对`);
  const inRequire = countGone(config.require ?? []);
  if (inRequire) lost.value.push(`「必须有值的字段」里有 ${inRequire} 个已经从${source}里删掉了`);
  if (config.actor?.mode === 'field' && !known.has(config.actor.field ?? '')) lost.value.push('「以谁的名义生成」用到的成员字段已经删掉了，请重新选');
  const inNotify = config.notify?.enabled ? countGone(config.notify.to?.fields ?? []) : 0;
  if (inNotify) lost.value.push(`通知里有 ${inNotify} 个成员字段已经从${source}里删掉了，请核对「通知谁」`);
}

function fillActor(actor: DocgenRule['config']['actor'], known: Set<string>) {
  form.actorMode = actor?.mode ?? 'trigger';
  form.actorUserId = actor?.user_id ?? 0;
  form.actorField = actor?.field && known.has(actor.field) ? actor.field : '';
}

async function fillForm(rule: DocgenRule | null) {
  const firstSubform = subforms.value[0]?.id ?? '';
  lost.value = [];
  form.when = initialWhen(rule);
  notifyForm.value = emptyNotify(props.columnName, sourceRoot.value);
  if (!rule) {
    form.subformId = firstSubform;
    form.actorMode = form.when === 'manual' ? 'trigger' : 'source_creator';
    return;
  }
  const { config } = rule;
  const known = new Set(sourceRoot.value.map((f) => f.id));
  noteGoneFields(config, known);
  fillActor(config.actor, known);
  Object.assign(form, {
    name: rule.name,
    named: true,
    alsoManual: config.manual?.enabled !== false,
    generate: config.generate?.enabled !== false,
    notify: config.notify?.enabled === true,
    targetColumnId: rule.target_column_id,
    splitMode: rule.split_mode,
    subformId: rule.source_subform_id || firstSubform,
    submitMode: config.submit_mode === 'draft' ? 'draft' : 'submit',
    maxItems: config.max_items ?? 50,
    requireFields: (config.require ?? []).filter((id) => known.has(id)),
    lockTarget: config.lock_target === true,
  });
  conditionRows.value = (config.conditions ?? []).filter((c) => known.has(c.field)).map((c) => ({ field: c.field, op: c.op, value: c.value ?? '' }));
  if (form.requireFields.length || form.lockTarget || form.submitMode === 'draft' || ['field', 'member'].includes(form.actorMode)) more.value = ['more'];
  if (config.notify?.enabled) notifyForm.value = await notifyFromConfig(config.notify, sourceRoot.value);
}

// ---------- 什么时候 ----------

/** 自动执行时没有「点生成的人」，原来选的是它就换成来源单据的提交人 */
watch(
  () => form.when,
  (when) => {
    if (when !== 'manual' && form.actorMode === 'trigger') form.actorMode = 'source_creator';
    // 只发通知的规则没有手工生成
    if (when !== 'submitted' && !generateFixed.value) form.generate = true;
  },
);

/** 新建时通知的标题、点开看哪张跟着「生成单据」走；人改过的就不再动 */
let autoTitle = '';
let autoLink: NotifyForm['link'] = 'source';
watch(
  () => [form.generate, targetColumnName.value, ready.value] as const,
  ([generate, target, isReady]) => {
    if (!isReady || editing.value) return;
    const title = defaultTitle(props.columnName, generate ? target : '');
    const link = generate && target ? 'target' : 'source';
    if (notifyForm.value.title === (autoTitle || defaultTitle(props.columnName))) notifyForm.value.title = title;
    if (notifyForm.value.link === autoLink) notifyForm.value.link = link;
    autoTitle = title;
    autoLink = link;
  },
);

// ---------- 什么条件 ----------

function fieldOf(id: string): DocgenField | undefined {
  return sourceRoot.value.find((f) => f.id === id);
}

function opsOf(row: ConditionRow): DocgenConditionOp[] {
  return opsForType(fieldOf(row.field)?.type ?? '');
}

function addCondition() {
  if (conditionRows.value.length < MAX_CONDITIONS) conditionRows.value.push({ field: '', op: '', value: '' });
}

function onConditionFieldChange(row: ConditionRow) {
  // 换了字段：原来选的比法、填的值不一定还成立
  if (row.op === '' || !opsOf(row).includes(row.op)) row.op = opsOf(row)[0] ?? '';
  row.value = '';
}

// ---------- 做什么：字段对应 ----------

function emptyRow(field: DocgenField): MappingRow {
  return { field, choice: '', constValue: '', picked: [], days: 3, months: 0 };
}

/** 存着的「不从单据里取」的那几种：固定值、生成时的时间、固定的人和部门 */
function fixedRow(field: DocgenField, source: DocgenMapping['source']): MappingRow {
  const row = emptyRow(field);
  if (source.kind === 'const') return { ...row, choice: 'const', constValue: String(source.value ?? '') };
  if (source.kind === 'member' || source.kind === 'dept') {
    const ids = (source.kind === 'member' ? source.members : source.depts) ?? [];
    return { ...row, choice: source.kind, picked: ids.map((id, i) => ({ id, name: source.names?.[i] ?? '' })) };
  }
  const days = source.add_days ?? 0;
  const months = source.add_months ?? 0;
  return days || months ? { ...row, choice: 'now_add', days, months } : { ...row, choice: 'now' };
}

/** 目标字段换了以后，重排字段对应：目标表单里每个能填的字段一行 */
function rebuildMappingRows(saved: DocgenMapping[]) {
  const fromSaved = new Map(saved.map((m) => [m.target, m]));
  const fields = (targetFields.value?.root ?? []).filter((f) => f.writable);
  const sourceIds = new Set([...sourceRoot.value, ...rowColumns.value].map((f) => f.id));
  const goneSource: string[] = [];
  mappingRows.value = fields.map((field) => {
    const m = fromSaved.get(field.id);
    if (!m) return emptyRow(field);
    const { kind } = m.source;
    if (kind !== 'root' && kind !== 'row') return fixedRow(field, m.source);
    if (!sourceIds.has(m.source.field ?? '')) {
      goneSource.push(field.label);
      return emptyRow(field);
    }
    return { ...emptyRow(field), choice: `${kind}:${m.source.field ?? ''}` as SourceChoice };
  });
  if (goneSource.length) lost.value.push(`「${goneSource.join('」「')}」原来的取值字段已经从「${props.columnName}」里删掉了，请在「做什么」里重新选`);
  const kept = new Set(fields.map((f) => f.id));
  const goneTarget = saved.filter((m) => !kept.has(m.target)).length;
  if (goneTarget) lost.value.push(`「${targetColumnName.value || '目标表单'}」里有 ${goneTarget} 个字段已经删掉了，保存后不再填它们`);
}

async function loadTargetFields(saved: DocgenMapping[] = []) {
  const columnId = form.targetColumnId;
  targetFields.value = null;
  mappingRows.value = [];
  matched.value = '';
  if (columnId <= 0) return;
  targetLoading.value = true;
  try {
    const found = await fetchDocgenFields(props.systemId, columnId);
    if (columnId !== form.targetColumnId) return;
    targetFields.value = found;
    rebuildMappingRows(saved);
    if (!saved.length && !isMerge.value) autoMatch();
  } catch (e) {
    if (columnId === form.targetColumnId) showErrors([messageOf(e)], '取不到目标表单的字段');
  } finally {
    if (columnId === form.targetColumnId) targetLoading.value = false;
  }
}

function onTargetChange(id: number) {
  form.targetColumnId = Number(id) || 0;
  errors.value = [];
  loadTargetFields();
}

/** 换了生成方式或子表：指到「这一行的列」的对应不再成立，清掉；按行生成时再按名称补一遍 */
function onSplitChange() {
  const valid = new Set(form.splitMode === 'row' ? rowColumns.value.map((c) => c.id) : []);
  for (const r of mappingRows.value) {
    if (r.choice.startsWith('row:') && !valid.has(r.choice.slice(4))) r.choice = '';
  }
  if (mappingRows.value.length) autoMatch();
}

const has = (feature: NonNullable<DocgenAutomationMeta['features']>[number]) => props.meta.features?.includes(feature) === true;

/** 选「固定的人」「固定的部门」：几条合成一张的规则后端还不支持 */
function fixedChoice(target: DocgenField): 'member' | 'dept' | null {
  if (!has('fixed_target') || isMerge.value) return null;
  if (docgenIsMemberField(target.type)) return 'member';
  return docgenIsDeptField(target.type) ? 'dept' : null;
}

function sourceGroups(target: DocgenField) {
  const pick = (list: DocgenField[], prefix: 'root' | 'row') =>
    list.filter((f) => docgenCompatible(f.type, target.type)).map((f) => ({ value: `${prefix}:${f.id}`, label: f.label, type: docgenTypeLabel(f.type) }));
  const groups: Array<{ label: string; options: Array<{ value: string; label: string; type: string }> }> = [];
  if (form.splitMode === 'row') {
    const rows = pick(rowColumns.value, 'row');
    if (rows.length) groups.push({ label: '这一行的列', options: rows });
  }
  // 提交触发的按提交那一刻算，晚几分钟执行也不变；别的按执行的时间算
  const now = form.when === 'submitted' && has('retry_all') ? '提交时的时间' : '生成时的时间';
  // 并单：一张目标单据对应好几条来源记录，主表没法取「来源单据的字段」，只能填固定值、生成时的时间
  const roots = isMerge.value ? [] : pick(sourceFields.value?.root ?? [], 'root');
  if (roots.length) groups.push({ label: '来源单据的字段', options: roots });
  const fixed: Array<{ value: string; label: string; type: string }> = [];
  if (docgenConstAllowed(target.type)) fixed.push({ value: 'const', label: '固定值', type: '' });
  if (target.type === 'date_time') fixed.push({ value: 'now', label: now, type: '' });
  if (target.type === 'date_time' && has('now_add_days')) fixed.push({ value: 'now_add', label: `${now}，加几天`, type: '' });
  const fixedKind = fixedChoice(target);
  if (fixedKind) fixed.push({ value: fixedKind, label: fixedKind === 'member' ? '固定的人' : '固定的部门', type: '' });
  if (fixed.length) groups.push({ label: '其它', options: fixed });
  return groups;
}

/** 一个可选的都没有时，下拉框里和下一步的提示里都说清楚怎么办 */
function noChoiceText(target: DocgenField): string {
  const type = docgenTypeLabel(target.type).replace(/（.*）$/, '');
  return `「${props.columnName}」里没有${type}字段。可以在「${props.columnName}」里加一个${type}字段、重新发布后再来选；或者在下面「更多设置」里把「生成后」改成「存为草稿」，由提交人补上。`;
}

async function choosePicked(row: MappingRow) {
  const kind = row.choice;
  if (kind !== 'member' && kind !== 'dept') return;
  const picked = await pickFixed({ kind, label: row.field.label, max: fixedLimit(row.field.type), current: row.picked });
  // 选人框开着的时候可能已经改成别的取值了
  if (picked && row.choice === kind) row.picked = picked;
}

function onChoiceChange(row: MappingRow) {
  row.picked = [];
  if (row.choice === 'member' || row.choice === 'dept') choosePicked(row);
}

/** 这一行要存成什么；没填完的写进 out，返回 null */
function rowSource(r: MappingRow, out: string[]): DocgenMapping['source'] | null {
  if (r.choice === 'const') {
    if (r.constValue.trim()) return { kind: 'const', value: r.constValue.trim() };
    out.push(`「${r.field.label}」选了固定值，但没有填内容`);
    return null;
  }
  if (r.choice === 'member' || r.choice === 'dept') {
    const ids = r.picked.map((p) => p.id);
    if (ids.length) return r.choice === 'member' ? { kind: 'member', members: ids } : { kind: 'dept', depts: ids };
    out.push(`「${r.field.label}」选了${r.choice === 'member' ? '固定的人，但还没有选是谁' : '固定的部门，但还没有选是哪个'}`);
    return null;
  }
  if (r.choice === 'now') return { kind: 'now' };
  if (r.choice === 'now_add') {
    if (Number.isInteger(r.days)) return { kind: 'now', add_days: r.days, ...(r.months ? { add_months: r.months } : {}) };
    out.push(`「${r.field.label}」要填加几天`);
    return null;
  }
  const [kind, ...rest] = r.choice.split(':');
  return { kind: kind as 'root' | 'row', field: rest.join(':') };
}

/** 按名称和类型自动对应：只填还空着的；按行生成时优先取这一行里的同名列 */
function autoMatch() {
  let filled = 0;
  for (const r of mappingRows.value.filter((x) => x.choice === '' && !filledElsewhere(x.field.id))) {
    const row = form.splitMode === 'row' ? matchField(r.field, rowColumns.value, docgenCompatible) : undefined;
    const root = row ? undefined : matchField(r.field, sourceRoot.value, docgenCompatible);
    if (row) r.choice = `row:${row.id}`;
    else if (root) r.choice = `root:${root.id}`;
    if (r.choice !== '') filled += 1;
  }
  matched.value = filled ? `已按名称自动对应 ${filled} 个字段，请核对，不对的可以改。` : '没有找到新的同名、同类型字段，剩下的请自己选。';
}

function collectMappings(out: string[]): DocgenMapping[] {
  const mappings: DocgenMapping[] = [];
  for (const r of mappingRows.value.filter((x) => x.choice !== '')) {
    const source = rowSource(r, out);
    if (source) mappings.push({ target: r.field.id, source });
  }
  // 并单的主表可以一个都不配：内容都在子表的行和汇总数里
  if (form.targetColumnId > 0 && !mappings.length && !isMerge.value) out.push('至少要配一个字段对应');
  // 存成草稿的由收到的人补齐，必填项可以先空着（后端同一个口径）
  if (missingRequired.value.length && !(form.submitMode === 'draft' && !isMerge.value)) {
    out.push(`目标表单的必填字段还没有选取值：${missingRequired.value.join('、')}`);
    const stuck = mappingRows.value.filter((r) => r.field.required && r.choice === '' && !filledElsewhere(r.field.id) && !sourceGroups(r.field).length);
    out.push(...stuck.map((r) => `「${r.field.label}」没有可以选的：${noChoiceText(r.field)}`));
  }
  return mappings;
}

function collectConditions(out: string[]): DocgenRuleInput['config']['conditions'] {
  const conditions: DocgenRuleInput['config']['conditions'] = [];
  for (const row of conditionRows.value) {
    const field = fieldOf(row.field);
    const value = row.value.trim();
    if (!field || row.op === '') {
      out.push('有一个条件没有选完整，请选好字段和怎么比，或者删掉它');
    } else if (opNeedsValue(row.op) && !value) {
      out.push(`条件「${field.label}」还没有填要比的值`);
    } else if (isNumericField(field.type) && opNeedsValue(row.op) && !Number.isFinite(Number(value))) {
      out.push(`条件「${field.label}」要填数字`);
    } else {
      conditions.push({ field: row.field, op: row.op, value: opNeedsValue(row.op) ? value : '' });
    }
  }
  return conditions;
}

type RuleConfig = DocgenRuleInput['config'];

/** 「生成单据」这一块的检查 */
function checkGenerate(when: AutomationWhen, out: string[]): DocgenMapping[] {
  if (form.targetColumnId <= 0) out.push('请选择要生成到哪张表单');
  if (form.splitMode === 'row' && !form.subformId) out.push('按行生成时要选一张子表');
  const mappings = collectMappings(out);
  if (when !== 'manual' && form.actorMode === 'trigger') out.push('自动执行时没有「点生成的人」，请在「更多设置」里换一个「以谁的名义生成」');
  if (form.actorMode === 'field' && !form.actorField) out.push('「以谁的名义生成」选了来源单据里的成员字段，请选是哪一个字段');
  return mappings;
}

/** 生成、发通知这两项：老后端不认识，没用到就不带 */
function newActions(notify: DocgenNotifyConfig | null): Partial<RuleConfig> {
  const saved = editing.value?.config;
  const out: Partial<RuleConfig> = {};
  if (form.when === 'submitted' || saved?.generate) out.generate = { enabled: form.generate };
  if (notify) out.notify = notify;
  else if (saved?.notify) out.notify = { ...saved.notify, enabled: false };
  return out;
}

function actorConfig(): RuleConfig['actor'] {
  return {
    mode: form.generate ? form.actorMode : 'source_creator',
    user_id: form.actorMode === 'member' ? form.actorUserId : 0,
    field: form.actorMode === 'field' ? form.actorField : null,
  };
}

function autoConfig(when: AutomationWhen): RuleConfig['auto'] {
  return when === 'manual' ? { enabled: false, on: editing.value?.config.auto?.on ?? 'approved' } : { enabled: true, on: when };
}

/** 每一步自己的检查；input 是凑出来要提交的内容 */
function collect(): { byStep: string[][]; input: DocgenRuleInput } {
  const byStep: string[][] = [[], [], [], []];
  const when = isMerge.value ? 'manual' : form.when;
  if (when === 'manual' && !form.generate) byStep[0].push('这条规则只发通知，不能改成有人点「生成单据」时；要那样请新建一条规则');
  const conditions = collectConditions(byStep[1]);
  if (!form.generate && !notifyOn.value) byStep[2].push('「生成单据」和「发站内通知」至少选一个');
  const mappings = form.generate ? checkGenerate(when, byStep[2]) : [];
  const notify = notifyOn.value ? notifyToConfig({ form: notifyForm.value, fields: sourceRoot.value, canLinkTarget: form.generate }, byStep[2]) : null;
  if (!form.name.trim()) byStep[3].push('请填写规则名称');
  const byRow = form.generate && form.splitMode === 'row';
  const input: DocgenRuleInput = {
    name: form.name.trim(),
    source_system_id: props.systemId,
    source_column_id: props.columnId,
    target_system_id: form.generate ? props.systemId : 0,
    target_column_id: form.generate ? form.targetColumnId : 0,
    split_mode: form.generate ? form.splitMode : 'record',
    source_subform_id: byRow ? form.subformId : null,
    config: {
      // 页面上不能改的设置（按规则表匹配、子表整表、回写、并单……）原样带回
      ...editing.value?.config,
      mappings,
      lookups: savedLookups.value,
      subforms: savedSubforms.value,
      writebacks: savedWritebacks.value,
      manual: { enabled: form.generate && (when === 'manual' || form.alsoManual) },
      auto: autoConfig(when),
      conditions,
      require: isMerge.value ? [] : [...form.requireFields],
      actor: actorConfig(),
      submit_mode: form.submitMode,
      max_items: form.maxItems,
      lock_target: form.generate && form.lockTarget,
      ...newActions(notify),
    },
    ...(editing.value ? { version: editing.value.version } : {}),
  };
  return { byStep, input };
}

function showErrors(list: string[], title = '还差一点') {
  errors.value = [...new Set(list)];
  errorTitle.value = title;
}

function go(to: number) {
  if (to > reached.value && !editing.value) return;
  errors.value = [];
  step.value = to;
}

function next() {
  const problems = collect().byStep[step.value];
  if (problems.length) {
    showErrors(problems);
    return;
  }
  errors.value = [];
  step.value += 1;
  reached.value = Math.max(reached.value, step.value);
  if (step.value === 3 && !form.named) form.name = defaultRuleName(recapInput.value);
}

type SaveThen = '' | 'enable' | 'trial';

/** 启用着的规则改成会互相触发、又按行拆分的样子，也要先确认 */
const saveExisting = (id: number, input: DocgenRuleInput) => withChainConfirm((ok) => updateDocgenRule(id, input, ok));

async function persist(input: DocgenRuleInput): Promise<string[]> {
  const saved = editing.value ? await saveExisting(editing.value.id, input) : await createDocgenRule(input);
  editing.value = saved.rule;
  form.named = true;
  lost.value = [];
  reached.value = STEPS.length - 1;
  return [...saved.warnings];
}

function savedText(justEnabled: boolean): string {
  if (justEnabled) return isAuto.value ? '规则已启用，从现在起自动执行，之前的单据不补' : '规则已保存并启用';
  return editing.value?.status === 'enabled' ? '规则已保存' : '规则已保存，启用后才会执行';
}

/** 有一步没填好就跳过去说清楚；都好了返回要提交的内容 */
function readyInput(): DocgenRuleInput | null {
  const { byStep, input } = collect();
  const bad = byStep.findIndex((x) => x.length > 0);
  if (bad < 0) return input;
  step.value = bad;
  showErrors(byStep[bad]);
  return null;
}

/** 保存；then：enable 保存并启用、trial 保存后去试运行 */
async function save(then: SaveThen = '') {
  const input = saving.value ? null : readyInput();
  if (!input) return;
  saving.value = true;
  errors.value = [];
  let failTitle = '没有保存成功';
  try {
    const warnings = await persist(input);
    failTitle = '规则已保存，但没有启用';
    const enableNow = then === 'enable' && editing.value?.status !== 'enabled';
    if (enableNow && editing.value) {
      const { id } = editing.value;
      const enabled = await withChainConfirm((ok) => enableDocgenRule(id, ok));
      editing.value = enabled.rule;
      warnings.push(...(enabled.warnings ?? []));
    }
    if (then !== 'trial') ElMessage.success(savedText(enableNow));
    if (warnings.length) {
      await ElMessageBox.alert([...new Set(warnings)].join('\n'), '保存成功，有几处请留意', { confirmButtonText: '知道了' }).catch(() => undefined);
    }
    if (editing.value && then === 'trial') emit('trial', editing.value);
    else if (editing.value) emit('saved', editing.value);
  } catch (e) {
    showErrors(e instanceof DocgenError && e.errors.length ? e.errors : [messageOf(e)], failTitle);
    if (e instanceof DocgenError && e.code === 'DOCGEN_RULE_CHANGED') emit('stale');
  } finally {
    saving.value = false;
  }
}

defineExpose({ step, ready, saving, targetLoading, editing, isAuto, canTrial: computed(() => form.when === 'submitted' && props.meta.enabled), next, prev: () => go(step.value - 1), save, last: STEPS.length - 1 });
</script>

<template>
  <div v-loading="!ready" class="dg-editor">
    <div v-if="!ready" class="dg-editor__waiting" />
    <template v-else>
      <ol class="dg-steps" aria-label="设置步骤">
        <li v-for="(name, i) in STEPS" :key="name">
          <button
            type="button"
            class="dg-steps__item"
            :class="{ 'is-now': i === step, 'is-done': i < step }"
            :disabled="i > reached && !editing"
            :aria-current="i === step ? 'step' : undefined"
            @click="go(i)"
          >
            <span class="dg-steps__no">{{ i + 1 }}</span>
            {{ name }}
          </button>
        </li>
      </ol>

      <ElAlert v-if="lost.length" type="warning" show-icon :closable="false" class="dg-block" title="表单改过，这条规则有几处要核对">
        <ul class="dg-list">
          <li v-for="(msg, i) in lost" :key="i">{{ msg }}</li>
        </ul>
      </ElAlert>
      <ElAlert v-if="errors.length" type="error" show-icon :closable="false" class="dg-block" :title="errorTitle">
        <ul class="dg-list">
          <li v-for="(msg, i) in errors" :key="i">{{ msg }}</li>
        </ul>
      </ElAlert>

      <!-- 1 什么时候 -->
      <section v-show="step === 0" class="dg-step">
        <h3 class="dg-step__title">「{{ columnName }}」发生什么事，就执行这条规则？</h3>
        <div v-if="isMerge" class="dg-choice is-on">
          <span class="dg-choice__title">有人点「生成单据」时</span>
          <span class="dg-choice__note">
            成员在「{{ columnName }}」的数据列表里勾选几条记录，点「生成单据」，选中的记录合成一张。合并要有人挑哪几条放在一起，所以不能自动执行。
          </span>
        </div>
        <template v-else>
          <ElRadioGroup v-model="form.when" class="dg-choices">
            <ElRadio v-for="o in whenOptions" :key="o.value" :value="o.value" :disabled="o.disabled" border class="dg-choice" :class="{ 'is-on': form.when === o.value }">
              <span class="dg-choice__title">{{ o.title }}</span>
              <span class="dg-choice__note">{{ o.note }}</span>
            </ElRadio>
          </ElRadioGroup>
          <p v-if="form.when === 'submitted' && !meta.enabled" class="dg-warn-text">「提交时自动执行」现在没有开放，这条规则暂时不会执行，也不能保存。已经配好的内容都还在。</p>
          <ElCheckbox v-if="form.when !== 'manual' && form.generate" v-model="form.alsoManual" class="dg-also">
            也允许成员在列表里勾选记录、自己点「生成单据」（补以前的单据时有用）
          </ElCheckbox>
          <p v-if="!sourceIsFlow && !meta.enabled && form.when === 'manual'" class="dg-field-note">
            「{{ columnName }}」是普通表单，没有流转，只能手工生成。想自动生成，请把它改成流程表单。
          </p>
          <p v-else-if="form.when !== 'manual'" class="dg-field-note">从规则启用的那一刻起算，之前的单据不补。同一张单据只自动执行一次。</p>
        </template>
      </section>

      <!-- 2 什么条件 -->
      <section v-show="step === 1" class="dg-step">
        <h3 class="dg-step__title">每一张都执行，还是满足条件才执行？</h3>
        <p class="dg-step__hint">不加条件，就是每一张都执行。加了几个条件，要全部满足才执行；不满足的不执行，也不算出错。</p>
        <div v-if="conditionRows.length" class="dg-conditions">
          <div v-for="(row, i) in conditionRows" :key="i" class="dg-conditions__row">
            <ElSelect v-model="row.field" filterable placeholder="选一个字段" class="dg-conditions__field" @change="onConditionFieldChange(row)">
              <ElOption v-for="f in sourceRoot" :key="f.id" :value="f.id" :label="f.label">
                <span>{{ f.label }}</span>
                <span class="dg-option-note">{{ docgenTypeLabel(f.type) }}</span>
              </ElOption>
            </ElSelect>
            <ElSelect v-model="row.op" placeholder="怎么比" class="dg-conditions__op" :disabled="!row.field">
              <ElOption v-for="op in opsOf(row)" :key="op" :value="op" :label="OP_TEXT[op]" />
            </ElSelect>
            <template v-if="opNeedsValue(row.op)">
              <ElSelect v-if="fieldOf(row.field)?.options?.length" v-model="row.value" filterable placeholder="选一个选项" class="dg-conditions__value">
                <ElOption v-for="o in fieldOf(row.field)!.options" :key="o" :value="o" :label="o" />
              </ElSelect>
              <ElInput
                v-else
                v-model="row.value"
                maxlength="200"
                :inputmode="isNumericField(fieldOf(row.field)?.type ?? '') ? 'decimal' : undefined"
                :placeholder="isNumericField(fieldOf(row.field)?.type ?? '') ? '填一个数字' : '要比的内容'"
                class="dg-conditions__value"
              />
            </template>
            <span v-else class="dg-conditions__value" />
            <ElButton link :icon="Delete" aria-label="删除这个条件" title="删除这个条件" @click="conditionRows.splice(i, 1)" />
          </div>
        </div>
        <p v-else class="dg-empty-line">现在没有条件：每一张「{{ columnName }}」都执行。</p>
        <ElButton :icon="Plus" :disabled="conditionRows.length >= MAX_CONDITIONS" class="dg-add" @click="addCondition">加一个条件</ElButton>
        <p class="dg-field-note">只能按主表里的字段判断。最多 {{ MAX_CONDITIONS }} 个条件；想要「满足其中一个就行」，可以建两条规则。</p>
        <p v-if="conditionRows.some((r) => r.op === 'ne')" class="dg-field-note">「不等于」：字段空着也算满足，会执行。只想在填了的时候才执行，请再加一个条件，选同一个字段、「填了内容」。</p>
      </section>

      <!-- 3 做什么 -->
      <section v-show="step === 2" class="dg-step">
        <h3 class="dg-step__title">{{ canNotify ? '要做什么？可以选一样，也可以两样都做' : '生成到哪张表单，内容怎么带过去？' }}</h3>

        <div class="dg-action" :class="{ 'is-on': form.generate }">
          <div class="dg-action__head">
            <ElCheckbox v-if="canNotify" v-model="form.generate" :disabled="generateFixed">生成单据</ElCheckbox>
            <span v-else class="dg-action__name">生成单据</span>
            <span class="dg-action__note">
              <template v-if="canNotify && generateFixed">{{ form.generate ? '规则保存后不能改成只发通知，要的话请新建一条' : '这条规则只发通知；要生成单据请新建一条' }}</template>
              <template v-else>在另一张表单里自动建一张，内容从这张单据带过去</template>
            </span>
          </div>
          <div v-if="form.generate" class="dg-action__body">
            <ElForm label-width="96px" label-position="left" class="dg-form" @submit.prevent>
              <ElFormItem label="生成到" required>
                <ElSelect
                  :model-value="form.targetColumnId || undefined"
                  :disabled="!!editing"
                  filterable
                  placeholder="选同一个系统里的另一张表单"
                  class="dg-select-wide"
                  @update:model-value="onTargetChange"
                >
                  <ElOption v-for="c in targetOptions" :key="c.id" :value="c.id" :label="c.name">
                    <span>{{ c.name }}</span>
                    <span class="dg-option-note">{{ c.node_type === 'flow_form' ? '流程表单' : '表单' }}</span>
                  </ElOption>
                </ElSelect>
                <p v-if="!targetOptions.length" class="dg-field-note">这个系统里没有别的表单，请先建好并发布要生成的那张表单。</p>
                <p v-else-if="editing" class="dg-field-note">规则保存后不能更换目标表单；要换请新建一条规则。</p>
              </ElFormItem>
              <ElFormItem v-if="isMerge" label="生成几张">
                <span class="dg-static">几条记录合成一张</span>
                <p class="dg-field-note">
                  {{ mergeText }}合并的这些设置现在还不能在这个页面上配，这里只显示、不能改，保存时原样保留；这条规则也不能改成别的生成方式。
                </p>
              </ElFormItem>
              <ElFormItem v-else-if="subforms.length" label="生成几张">
                <ElRadioGroup v-model="form.splitMode" @change="onSplitChange">
                  <ElRadio value="record">一张单据生成一张</ElRadio>
                  <ElRadio value="row">明细里每一行生成一张</ElRadio>
                </ElRadioGroup>
                <ElSelect v-if="form.splitMode === 'row'" v-model="form.subformId" placeholder="选择明细子表" class="dg-select-narrow" @change="onSplitChange">
                  <ElOption v-for="s in subforms" :key="s.id" :value="s.id" :label="s.label" />
                </ElSelect>
              </ElFormItem>
            </ElForm>

            <div v-if="form.targetColumnId > 0" class="dg-section">
              <div class="dg-section__head">
                <div>
                  <span class="dg-section__title">内容怎么带过去</span>
                  <span v-if="mappingRows.length" class="dg-section__meta">已配 {{ mappedCount }} / {{ mappingRows.length }} 个字段</span>
                </div>
                <ElButton v-if="mappingRows.length && !isMerge" link type="primary" @click="autoMatch">按名称自动对应</ElButton>
              </div>
              <p v-if="matched" class="dg-matched">{{ matched }}</p>
              <p v-if="missingRequired.length && form.submitMode !== 'draft'" class="dg-warn-text">还有必填字段没选取值：{{ missingRequired.join('、') }}</p>
              <div v-loading="targetLoading" class="dg-mapping">
                <template v-if="mappingRows.length">
                  <div class="dg-map dg-map--head" aria-hidden="true">
                    <span>「{{ targetColumnName || '目标表单' }}」的字段</span>
                    <span>填什么</span>
                  </div>
                  <div class="dg-map__rows">
                    <div v-for="row in mappingRows" :key="row.field.id" class="dg-map" :class="{ 'is-missing': row.field.required && row.choice === '' && !filledElsewhere(row.field.id) }">
                      <span class="dg-map__name">
                        <span class="dg-field-name">{{ row.field.label }}</span>
                        <span v-if="row.field.required" class="dg-required">必填</span>
                        <span class="dg-field-type">{{ docgenTypeLabel(row.field.type) }}</span>
                      </span>
                      <span class="dg-map__value">
                        <span v-if="lookupTargets.has(row.field.id)" class="dg-muted">按规则表匹配填写</span>
                        <span v-else-if="totalTargets.has(row.field.id)" class="dg-muted">合并时自动计算（汇总数）</span>
                        <template v-else>
                          <ElSelect v-model="row.choice" clearable filterable placeholder="不填" class="dg-select-full" value-on-clear="" :aria-label="`「${row.field.label}」填什么`" @change="onChoiceChange(row)">
                            <template #empty>
                              <p class="dg-select-empty">{{ sourceGroups(row.field).length ? '没有找到' : noChoiceText(row.field) }}</p>
                            </template>
                            <ElOptionGroup v-for="g in sourceGroups(row.field)" :key="g.label" :label="g.label">
                              <ElOption v-for="o in g.options" :key="o.value" :value="o.value" :label="o.label">
                                <span>{{ o.label }}</span>
                                <span v-if="o.type" class="dg-option-note">{{ o.type }}</span>
                              </ElOption>
                            </ElOptionGroup>
                          </ElSelect>
                          <template v-if="row.choice === 'const'">
                            <ElSelect v-if="row.field.options?.length" v-model="row.constValue" filterable placeholder="每张都填这个选项">
                              <ElOption v-for="o in row.field.options" :key="o" :value="o" :label="o" />
                            </ElSelect>
                            <ElInput v-else v-model="row.constValue" maxlength="500" placeholder="每张都填这个内容" />
                          </template>
                          <span v-else-if="row.choice === 'now_add'" class="dg-map__days">
                            <template v-if="row.months">加 {{ row.months }} 个月，</template>再加
                            <ElInputNumber v-model="row.days" :min="row.days < 0 ? -MAX_DAYS : 0" :max="MAX_DAYS" :precision="0" controls-position="right" :aria-label="`「${row.field.label}」加几天`" />
                            天
                          </span>
                          <span v-else-if="row.choice === 'member' || row.choice === 'dept'" class="dg-map__picked">
                            <ElTag v-for="p in row.picked" :key="p.id" closable @close="row.picked = row.picked.filter((x) => x.id !== p.id)">{{ p.name || `#${p.id}` }}</ElTag>
                            <ElButton size="small" @click="choosePicked(row)">{{ row.choice === 'member' ? '选人' : '选部门' }}</ElButton>
                          </span>
                        </template>
                      </span>
                    </div>
                  </div>
                </template>
                <p v-else-if="!targetLoading" class="dg-hint dg-hint--pad">目标表单里没有可以填写的字段。</p>
              </div>
              <p v-if="isMerge" class="dg-field-note">
                这里配的是合并出来的单据主表上的字段：一张单据对应好几条来源记录，所以只能填固定值或生成时的时间；每条来源记录带过去的内容在子表的行里，由合并的设置决定。没配的字段生成后留空。
              </p>
              <p v-else class="dg-field-note">只列出类型对得上的字段。没选的生成后留空；目标表单里设成只读的字段也可以由规则填写。</p>
              <p v-if="savedLookups.length || savedSubforms.length" class="dg-field-note">
                这条规则另外还配了：<template v-if="savedLookups.length">按规则表匹配 {{ lookupTargets.size }} 个字段（比如按人员设置自动定处理人）</template
                ><template v-if="savedLookups.length && savedSubforms.length">；</template
                ><template v-if="savedSubforms.length">{{ savedSubforms.length }} 张子表整表带过去</template
                >。这两样现在还不能在这个页面上配，这里只显示、不能改，保存时原样保留。
              </p>
              <p v-if="savedLookups.length" class="dg-field-note">{{ LOOKUP_LIMIT_NOTE }}</p>
              <p v-if="savedWritebacks.length" class="dg-field-note">
                这条规则配了 {{ savedWritebacks.length }} 条回写：按这条规则生成的单据生成出来、流程通过或被拒绝时，把结果写回上游单据的只读字段。回写现在还不能在这个页面上配，这里只显示、不能改，保存时原样保留；写了什么在列表「执行记录」一列的「回写」里看。
              </p>
            </div>

            <ElCollapse v-model="more" class="dg-more">
              <ElCollapseItem name="more" title="更多设置（一般不用改）">
                <ElForm label-width="112px" label-position="left" class="dg-form" @submit.prevent>
                  <ElFormItem label="生成后">
                    <ElRadioGroup v-model="form.submitMode">
                      <ElRadio value="submit">直接提交（流程表单进入审批）</ElRadio>
                      <ElRadio value="draft">存为草稿，由提交人自己补充后提交</ElRadio>
                    </ElRadioGroup>
                  </ElFormItem>
                  <ElFormItem label="以谁的名义生成">
                    <ElRadioGroup v-model="form.actorMode" class="dg-actor">
                      <ElRadio v-if="form.when === 'manual' || isMerge" value="trigger">点「生成单据」的人</ElRadio>
                      <ElRadio value="source_creator" :disabled="isMerge">来源单据的提交人</ElRadio>
                      <ElRadio value="field" :disabled="isMerge || !memberFields.length">来源单据里的成员字段</ElRadio>
                      <ElRadio v-if="form.actorMode === 'member'" value="member">指定成员（#{{ form.actorUserId }}）</ElRadio>
                    </ElRadioGroup>
                    <ElSelect v-if="form.actorMode === 'field'" v-model="form.actorField" placeholder="选一个成员字段" class="dg-select-narrow">
                      <ElOption v-for="f in memberFields" :key="f.id" :value="f.id" :label="f.label" />
                    </ElSelect>
                    <p class="dg-field-note">
                      生成出来的单据的提交人是谁；流程表单会以他的名义发起审批。
                      <template v-if="isMerge">合并出来的单据对应好几条来源记录，提交人只能是点「生成单据」的人（或规则里指定的成员）。</template>
                      <template v-else-if="form.actorMode === 'field'">取来源单据里这个字段选的人；没选人、选了不止一个人时不生成。</template>
                      <template v-else-if="!memberFields.length">来源表单的主表里没有成员字段。</template>
                    </p>
                  </ElFormItem>
                  <ElFormItem v-if="!isMerge" label="必须有值的字段">
                    <ElSelect
                      v-model="form.requireFields"
                      multiple
                      filterable
                      clearable
                      collapse-tags
                      collapse-tags-tooltip
                      :max-collapse-tags="4"
                      :multiple-limit="20"
                      placeholder="不选：不检查"
                      class="dg-select-wide"
                    >
                      <ElOption v-for="f in sourceRoot" :key="f.id" :value="f.id" :label="f.label">
                        <span>{{ f.label }}</span>
                        <span class="dg-option-note">{{ docgenTypeLabel(f.type) }}</span>
                      </ElOption>
                    </ElSelect>
                    <p class="dg-field-note">来源单据里这些字段有一个空着就不生成，并记成「没成功」。比如下一张单据的处理人：没选人就生成，下一张单据会没人处理。最好同时在表单里把它们设成必填。</p>
                  </ElFormItem>
                  <ElFormItem v-if="!isMerge && (form.splitMode === 'row' || form.when === 'manual' || form.alsoManual)" label="一次最多生成">
                    <ElInputNumber v-model="form.maxItems" :min="1" :max="200" :step="10" controls-position="right" />
                    <span class="dg-unit">张</span>
                  </ElFormItem>
                  <ElFormItem label="手工新建">
                    <ElCheckbox v-model="form.lockTarget">「{{ targetColumnName || '目标表单' }}」只能由规则生成</ElCheckbox>
                    <p class="dg-field-note">
                      规则启用期间，所有人（包括管理员）在「{{ targetColumnName || '目标表单' }}」里都没有「新增」，电脑端和小程序都一样；已有的单据照常查看、修改、审批。规则停用或删除后恢复。
                    </p>
                  </ElFormItem>
                </ElForm>
              </ElCollapseItem>
            </ElCollapse>
          </div>
        </div>

        <div v-if="canNotify" class="dg-action" :class="{ 'is-on': form.notify }">
          <div class="dg-action__head">
            <ElCheckbox v-model="form.notify" :disabled="generateFixed && !form.generate">发站内通知</ElCheckbox>
            <span class="dg-action__note">{{ form.generate ? '单据生成好以后再发；没生成成功就不发' : '收到的人在消息里能看到，点开就是这张单据' }}</span>
          </div>
          <div v-if="form.notify" class="dg-action__body">
            <DocgenNotifyEditor
              v-model="notifyForm"
              :limits="limits"
              :source-fields="sourceRoot"
              :source-name="columnName"
              :target-name="targetColumnName"
              :can-link-target="form.generate"
              :many-targets="form.generate && form.splitMode === 'row'"
            />
          </div>
        </div>
        <p v-else-if="sourceIsFlow && meta.enabled" class="dg-field-note">
          「{{ columnName }}」是流程表单，不能在这里发通知：轮到谁处理，流程自己会提醒他。想让别的人也知道，请到「流转设置」里打开这条流程，点审批节点设「抄送人」，或者加一个「告知确认」节点。
        </p>
      </section>

      <!-- 4 确认 -->
      <section v-show="step === 3" class="dg-step">
        <h3 class="dg-step__title">最后核对一遍，这条规则的意思是：</h3>
        <p class="dg-recap">{{ recap }}</p>
        <ul class="dg-list dg-recap-more">
          <li v-if="form.generate">生成的单据算谁提交的：{{ actorText }}；{{ form.submitMode === 'draft' ? '先存成草稿，由他补充后提交' : '直接提交' }}。</li>
          <li v-if="form.generate && form.lockTarget">规则启用期间，「{{ targetColumnName }}」不能手工新增。</li>
          <li v-if="form.generate && isAuto && form.alsoManual">成员也可以在列表里勾选记录、自己点「生成单据」。</li>
          <li v-if="isAuto">启用后才开始算，之前的单据不补；同一张单据只执行一次。</li>
          <li v-if="isAuto">系统会读整张单，不管提交人能看到多少。</li>
          <li v-for="n in notices" :key="n">{{ n }}</li>
        </ul>
        <ElForm label-width="80px" label-position="left" class="dg-form" @submit.prevent>
          <ElFormItem label="规则名称" required>
            <ElInput v-model="form.name" maxlength="60" show-word-limit placeholder="给这条规则起个名字" @input="form.named = true" />
          </ElFormItem>
        </ElForm>
        <p v-if="form.when === 'submitted' && meta.enabled" class="dg-field-note">不放心可以先点「保存并试运行」，挑一张真实单据看结果，不会真的生成，也不会真的发通知。</p>
      </section>
    </template>
  </div>
</template>

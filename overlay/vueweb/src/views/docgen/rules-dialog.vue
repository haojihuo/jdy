<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { ArrowLeft, Delete, Plus, Refresh } from '@element-plus/icons-vue';
import {
  type DocgenActorMode,
  type DocgenAutoOn,
  type DocgenColumn,
  type DocgenConditionOp,
  DocgenError,
  type DocgenField,
  type DocgenFieldCatalog,
  type DocgenMapping,
  type DocgenRule,
  type DocgenRuleInput,
  type DocgenSplitMode,
  type DocgenTrigger,
  type DocgenTriggerList,
  createDocgenRule,
  deleteDocgenRule,
  disableDocgenRule,
  docgenComparable,
  docgenCompatible,
  docgenConstAllowed,
  docgenIsMemberField,
  docgenTypeLabel,
  enableDocgenRule,
  fetchDocgenColumns,
  fetchDocgenFields,
  fetchDocgenRules,
  fetchDocgenTriggers,
  retryDocgenTrigger,
  updateDocgenRule,
} from '@/service/api/docgen';
import StandardDialog from '@/components/common/standard-dialog.vue';
import DocgenFollowsPanel from './follows-panel.vue';
import DocgenRecordViewDialog from './record-view-dialog.vue';
import DocgenWritebacksPanel from './writebacks-panel.vue';
import './docgen.scss';

defineOptions({ name: 'DocgenRulesDialog' });

/**
 * 栏目配置里的「生成规则」：这张表单能生成哪些单据、字段怎么对应、什么时候生成。
 * 列表、编辑、「自动生成记录」「回写记录」「跟随更新记录」在同一个对话框里切换；保存、启用都由后端对着两张表单当前发布的版本再查一遍。
 */
const props = defineProps<{
  systemId: number;
  columnId: number;
  columnName: string;
}>();

const visible = defineModel<boolean>('visible', { required: true });

type SourceChoice = '' | 'const' | 'now' | `root:${string}` | `row:${string}`;

interface MappingRow {
  field: DocgenField;
  choice: SourceChoice;
  constValue: string;
}

interface ConditionRow {
  field: string;
  op: DocgenConditionOp | '';
  value: string;
}

const view = ref<'list' | 'edit' | 'triggers' | 'writebacks' | 'follows'>('list');
const loading = ref(false);
const loadError = ref('');
const rules = ref<DocgenRule[]>([]);
const busyRuleId = ref(0);

const editing = ref<DocgenRule | null>(null);
/** 编辑页自己的「正在取数」：不和列表共用，列表晚回来的请求不会把编辑页的遮罩提前撤掉 */
const editorLoading = ref(false);
const editorReady = ref(false);
const saving = ref(false);
const formErrors = ref<string[]>([]);
const formWarnings = ref<string[]>([]);
const columns = ref<DocgenColumn[]>([]);
const sourceFields = ref<DocgenFieldCatalog | null>(null);
const targetFields = ref<DocgenFieldCatalog | null>(null);
const targetLoading = ref(false);
const form = reactive({
  name: '',
  targetColumnId: 0,
  splitMode: 'record' as DocgenSplitMode,
  subformId: '',
  actorMode: 'trigger' as DocgenActorMode,
  actorUserId: 0,
  actorField: '',
  submitMode: 'submit' as 'submit' | 'draft',
  maxItems: 50,
  manualEnabled: true,
  autoEnabled: false,
  autoOn: 'approved' as DocgenAutoOn,
  requireFields: [] as string[],
  lockTarget: false,
});
const mappingRows = ref<MappingRow[]>([]);
const conditionRows = ref<ConditionRow[]>([]);

const STATUS_TEXT: Record<DocgenRule['status'], string> = { draft: '未启用', enabled: '已启用', disabled: '已停用' };
const OP_TEXT: Record<DocgenConditionOp, string> = { eq: '等于', ne: '不等于', empty: '为空', not_empty: '不为空' };
const MAX_CONDITIONS = 10;

const targetOptions = computed(() => columns.value.filter((c) => c.id !== props.columnId));
/** 来源表单是不是流程表单：自动生成靠审批流程结束来触发，普通表单开不了 */
const sourceIsFlow = computed(() => columns.value.find((c) => c.id === props.columnId)?.node_type === 'flow_form');
const sourceRoot = computed(() => sourceFields.value?.root ?? []);
const memberFields = computed(() => sourceRoot.value.filter((f) => docgenIsMemberField(f.type)));
const subforms = computed(() => sourceFields.value?.subforms ?? []);
const rowColumns = computed(() => subforms.value.find((s) => s.id === form.subformId)?.columns ?? []);
const targetColumnName = computed(() => columns.value.find((c) => c.id === form.targetColumnId)?.name ?? '');
const mappedCount = computed(() => mappingRows.value.filter((r) => r.choice !== '').length);
/** 这条规则里通过接口配的两样（编辑页不能改，保存时原样带回）：按规则表匹配、子表整表带过去 */
const savedLookups = computed(() => editing.value?.config.lookups ?? []);
const savedSubforms = computed(() => editing.value?.config.subforms ?? []);
/** 回写也是通过接口配的：编辑页只说有几条，保存时原样带回 */
const savedWritebacks = computed(() => editing.value?.config.writebacks ?? []);
/** 并单（几条记录合成一张）同样是通过接口配的：这个页面上不能新建并单规则，已有的只显示说明、保存时原样带回 */
const savedMerge = computed(() => editing.value?.config.merge ?? null);
const isMerge = computed(() => editing.value?.split_mode === 'group' && savedMerge.value !== null);
/** 由「按规则表匹配」填的目标字段：字段对应里不能再配，也不算漏配 */
const lookupTargets = computed(() => new Set(savedLookups.value.flatMap((l) => l.takes.map((t) => t.target))));
/** 并单时由汇总数填的目标字段（个数、合计、百分比这些）：同样不能再配，也不算漏配 */
const totalTargets = computed(() => new Set((savedMerge.value?.aggregates ?? []).map((a) => a.target)));
const filledElsewhere = (fieldId: string) => lookupTargets.value.has(fieldId) || totalTargets.value.has(fieldId);
const missingRequired = computed(() =>
  mappingRows.value.filter((r) => r.field.required && r.choice === '' && !filledElsewhere(r.field.id)).map((r) => r.field.label),
);
/** 并单规则的说明：一条来源占哪张子表的一行、带几列、算几个汇总数、跟不跟随 */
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

function messageOf(e: unknown): string {
  return e instanceof Error && e.message ? e.message : '操作没有成功，请稍后再试';
}

async function loadRules() {
  loading.value = true;
  loadError.value = '';
  try {
    rules.value = (await fetchDocgenRules(props.systemId, props.columnId)).items;
  } catch (e) {
    rules.value = [];
    loadError.value = messageOf(e);
  } finally {
    loading.value = false;
  }
}

watch(visible, (open) => {
  if (!open) {
    stopTriggerPolling();
    return;
  }
  view.value = 'list';
  loadRules();
});

/** 规则列表里「什么时候生成」那一格 */
function whenText(rule: DocgenRule): string {
  const parts: string[] = [];
  if (rule.config.manual?.enabled !== false) parts.push('手工');
  if (rule.config.auto?.enabled) parts.push(rule.config.auto.on === 'rejected' ? '流程被拒绝时自动' : '流程通过时自动');
  return parts.join('、') || '—';
}

// ---------- 生成条件 ----------

function fieldOf(id: string): DocgenField | undefined {
  return sourceRoot.value.find((f) => f.id === id);
}

function opsOf(row: ConditionRow): DocgenConditionOp[] {
  const field = fieldOf(row.field);
  return field && docgenComparable(field.type) ? ['eq', 'ne', 'empty', 'not_empty'] : ['empty', 'not_empty'];
}

function needsValue(row: ConditionRow): boolean {
  return row.op === 'eq' || row.op === 'ne';
}

function addCondition() {
  if (conditionRows.value.length < MAX_CONDITIONS) conditionRows.value.push({ field: '', op: '', value: '' });
}

function onConditionFieldChange(row: ConditionRow) {
  // 换了字段：原来选的比法、填的值不一定还成立
  if (row.op !== '' && !opsOf(row).includes(row.op)) row.op = '';
  row.value = '';
}

// ---------- 自动生成记录 ----------

const triggerRule = ref<DocgenRule | null>(null);
const triggerData = ref<DocgenTriggerList | null>(null);
const triggerLoading = ref(false);
const triggerError = ref('');
const onlyFailed = ref(false);
const retrying = ref(0);
const viewer = reactive({ visible: false, systemId: 0, columnId: 0, definitionId: 0, recordId: '', title: '' });
/** 回写记录：看的是哪条规则；内容在 writebacks-panel 里 */
const writebackRule = ref<DocgenRule | null>(null);
const writebacksPanel = ref<InstanceType<typeof DocgenWritebacksPanel> | null>(null);
/** 跟随更新记录：看的是哪条并单规则；内容在 follows-panel 里 */
const followRule = ref<DocgenRule | null>(null);
const followsPanel = ref<InstanceType<typeof DocgenFollowsPanel> | null>(null);
let pollTimer: ReturnType<typeof setTimeout> | null = null;
let pollsLeft = 0;

const dialogTitle = computed(() => {
  if (view.value === 'list') return `生成规则 · ${props.columnName}`;
  if (view.value === 'triggers') return `自动生成记录 · ${triggerRule.value?.name ?? ''}`;
  if (view.value === 'writebacks') return `回写记录 · ${writebackRule.value?.name ?? ''}`;
  if (view.value === 'follows') return `跟随更新记录 · ${followRule.value?.name ?? ''}`;
  return editing.value ? '编辑生成规则' : '新建生成规则';
});

const TRIGGER_TEXT: Record<DocgenTrigger['status'], { text: string; tone: string }> = {
  pending: { text: '等处理', tone: 'new' },
  queued: { text: '正在生成', tone: 'running' },
  done: { text: '已生成', tone: 'done' },
  skipped: { text: '不用生成', tone: 'disabled' },
  failed: { text: '没成', tone: 'bad' },
};

function stopTriggerPolling() {
  if (pollTimer) clearTimeout(pollTimer);
  pollTimer = null;
  pollsLeft = 0;
}

onBeforeUnmount(stopTriggerPolling);

async function loadTriggers(quiet = false) {
  const rule = triggerRule.value;
  if (!rule) return;
  if (!quiet) triggerLoading.value = true;
  triggerError.value = '';
  try {
    const res = await fetchDocgenTriggers(rule.id, onlyFailed.value);
    if (triggerRule.value?.id !== rule.id) return;
    triggerData.value = res;
    // 还有在排队、在生成的：隔几秒自己再看一眼，最多看十来次
    const moving = res.items.some((t) => t.status === 'pending' || t.status === 'queued');
    if (pollTimer) clearTimeout(pollTimer);
    pollTimer = null;
    if (moving && pollsLeft > 0 && view.value === 'triggers' && visible.value) {
      pollsLeft -= 1;
      pollTimer = setTimeout(() => loadTriggers(true), 3000);
    }
  } catch (e) {
    if (!quiet) {
      triggerData.value = null;
      triggerError.value = messageOf(e);
    }
  } finally {
    triggerLoading.value = false;
  }
}

function openTriggers(rule: DocgenRule) {
  triggerRule.value = rule;
  triggerData.value = null;
  onlyFailed.value = false;
  view.value = 'triggers';
  pollsLeft = 12;
  loadTriggers();
}

/** 规则列表「运行记录」那一格：有没有自动生成的记录、回写的记录可看 */
function hasAutoRuns(rule: DocgenRule): boolean {
  return rule.config.auto?.enabled === true || rule.auto_failed > 0;
}

function hasWritebackRuns(rule: DocgenRule): boolean {
  return (rule.config.writebacks?.length ?? 0) > 0 || rule.writeback_failed > 0;
}

function openWritebacks(rule: DocgenRule) {
  writebackRule.value = rule;
  view.value = 'writebacks';
}

/** 并单的规则都有「跟随更新」可看：没开自动跟随的，手工点「按来源更新」也记在里面 */
function hasFollowRuns(rule: DocgenRule): boolean {
  return rule.split_mode === 'group' || (rule.follow_failed ?? 0) > 0;
}

function openFollows(rule: DocgenRule) {
  followRule.value = rule;
  view.value = 'follows';
}

/** 规则列表「生成方式」那一格 */
function splitText(rule: DocgenRule): string {
  if (rule.split_mode === 'group') return '几条记录合成一张';
  return rule.split_mode === 'row' ? '子表一行生成一张' : '一条记录生成一张';
}

function backToList() {
  stopTriggerPolling();
  view.value = 'list';
  loadRules();
}

function viewSource(t: DocgenTrigger) {
  const rule = triggerData.value?.rule;
  if (!rule) return;
  Object.assign(viewer, {
    systemId: rule.source_system_id,
    columnId: rule.source_column_id,
    definitionId: rule.source_definition_id,
    recordId: t.record_id,
    title: `${props.columnName} · ${t.record_title || '来源单据'}`,
    visible: true,
  });
}

function viewTarget(recordId: string) {
  const rule = triggerData.value?.rule;
  if (!rule) return;
  Object.assign(viewer, {
    systemId: rule.target_system_id,
    columnId: rule.target_column_id,
    definitionId: rule.target_definition_id,
    recordId,
    title: `${triggerRule.value?.target_name || '生成的单据'}`,
    visible: true,
  });
}

async function retryTrigger(t: DocgenTrigger) {
  if (retrying.value) return;
  let confirmed = false;
  if (t.needs_confirm) {
    try {
      await ElMessageBox.confirm(
        `上一次生成中途中断，单据是否已经建出来不确定。请先到「${triggerRule.value?.target_name || '目标表单'}」里确认没有这张单据，再重新生成；如果其实已经建出来了，重新生成会多出一张。`,
        '确认没有生成，再重试？',
        { type: 'warning', confirmButtonText: '我已确认没有生成，重新生成', cancelButtonText: '取消' },
      );
      confirmed = true;
    } catch {
      return;
    }
  }
  retrying.value = t.id;
  try {
    await retryDocgenTrigger(t.id, confirmed);
    ElMessage.success('已重新排队，几秒钟后出结果');
    pollsLeft = 12;
    await loadTriggers(true);
  } catch (e) {
    ElMessage.error(messageOf(e));
    await loadTriggers(true);
  } finally {
    retrying.value = 0;
  }
}

/** 目标字段换了以后，重排字段对应那张表：目标表单里每个能填的字段一行，原先选过的保留 */
function rebuildMappingRows(saved: DocgenMapping[] = []) {
  const keep = new Map(mappingRows.value.map((r) => [r.field.id, r]));
  const fromSaved = new Map(saved.map((m) => [m.target, m]));
  mappingRows.value = (targetFields.value?.root ?? [])
    .filter((f) => f.writable)
    .map((field) => {
      const m = fromSaved.get(field.id);
      if (m) {
        const kind = m.source.kind;
        const choice: SourceChoice = kind === 'const' || kind === 'now' ? kind : `${kind}:${m.source.field ?? ''}`;
        return { field, choice, constValue: kind === 'const' ? String(m.source.value ?? '') : '' };
      }
      const old = keep.get(field.id);
      return old && saved.length === 0 ? { ...old, field } : { field, choice: '' as SourceChoice, constValue: '' };
    });
}

async function loadTargetFields(saved: DocgenMapping[] = []) {
  targetFields.value = null;
  mappingRows.value = [];
  if (form.targetColumnId <= 0) return;
  targetLoading.value = true;
  try {
    targetFields.value = await fetchDocgenFields(props.systemId, form.targetColumnId);
    rebuildMappingRows(saved);
  } catch (e) {
    formErrors.value = [messageOf(e)];
  } finally {
    targetLoading.value = false;
  }
}

/** 每打开一次编辑页加一：前一次打开时发出去的请求晚回来了，不能把这一次的内容冲掉 */
let editorSeq = 0;

async function openEditor(rule: DocgenRule | null) {
  editorSeq += 1;
  const seq = editorSeq;
  editing.value = rule;
  formErrors.value = [];
  formWarnings.value = [];
  view.value = 'edit';
  // 表单和字段清单取回来之前不显示编辑框：这时候显示的会是上一次的内容，或者「来源表单是普通表单」这类还没核实的话
  editorReady.value = false;
  editorLoading.value = true;
  try {
    const [cols, src] = await Promise.all([fetchDocgenColumns(props.systemId), fetchDocgenFields(props.systemId, props.columnId)]);
    if (seq !== editorSeq || view.value !== 'edit') return;
    columns.value = cols.items;
    sourceFields.value = src;
  } catch (e) {
    if (seq !== editorSeq || view.value !== 'edit') return;
    ElMessage.error(messageOf(e));
    view.value = 'list';
    return;
  } finally {
    if (seq === editorSeq) editorLoading.value = false;
  }
  fillForm(rule);
  editorReady.value = true;
  await loadTargetFields(rule?.config.mappings ?? []);
}

function fillForm(rule: DocgenRule | null) {
  const firstSubform = subforms.value[0]?.id ?? '';
  if (!rule) {
    Object.assign(form, {
      name: '',
      targetColumnId: 0,
      splitMode: firstSubform ? 'row' : 'record',
      subformId: firstSubform,
      actorMode: 'trigger',
      actorUserId: 0,
      actorField: '',
      submitMode: 'submit',
      maxItems: 50,
      manualEnabled: true,
      autoEnabled: false,
      autoOn: 'approved',
      requireFields: [],
      lockTarget: false,
    });
    conditionRows.value = [];
    return;
  }
  const { config } = rule;
  // 表单重新发布以后，规则里记的字段可能已经不在了：不在的不带进编辑框（保存时等于去掉）
  const known = new Set(sourceRoot.value.map((f) => f.id));
  Object.assign(form, {
    name: rule.name,
    targetColumnId: rule.target_column_id,
    splitMode: rule.split_mode,
    subformId: rule.source_subform_id || firstSubform,
    actorMode: config.actor?.mode ?? 'trigger',
    actorUserId: config.actor?.user_id ?? 0,
    actorField: config.actor?.field && known.has(config.actor.field) ? config.actor.field : '',
    submitMode: config.submit_mode,
    maxItems: config.max_items,
    manualEnabled: config.manual?.enabled !== false,
    autoEnabled: config.auto?.enabled === true,
    autoOn: config.auto?.on === 'rejected' ? 'rejected' : 'approved',
    requireFields: (config.require ?? []).filter((id) => known.has(id)),
    lockTarget: config.lock_target,
  });
  conditionRows.value = (config.conditions ?? []).filter((c) => known.has(c.field)).map((c) => ({ field: c.field, op: c.op, value: c.value ?? '' }));
}

/** 打开自动生成：自动生成时没有「点生成的人」，原来选的是它就先换成来源单据的提交人 */
function onAutoToggle() {
  if (form.autoEnabled && form.actorMode === 'trigger') form.actorMode = 'source_creator';
}

function onTargetChange() {
  formErrors.value = [];
  loadTargetFields();
}

/** 换了生成方式或子表：指到「这一行的列」的对应不再成立，清掉 */
function dropRowChoices() {
  const valid = new Set(form.splitMode === 'row' ? rowColumns.value.map((c) => c.id) : []);
  for (const r of mappingRows.value) {
    if (r.choice.startsWith('row:') && !valid.has(r.choice.slice(4))) r.choice = '';
  }
}

function sourceGroups(target: DocgenField) {
  const pick = (list: DocgenField[], prefix: 'root' | 'row') =>
    list.filter((f) => docgenCompatible(f.type, target.type)).map((f) => ({ value: `${prefix}:${f.id}`, label: f.label, type: docgenTypeLabel(f.type) }));
  const groups: Array<{ label: string; options: Array<{ value: string; label: string; type: string }> }> = [];
  if (form.splitMode === 'row') {
    const rows = pick(rowColumns.value, 'row');
    if (rows.length) groups.push({ label: '这一行的列', options: rows });
  }
  // 并单：一张目标单据对应好几条来源记录，主表没法取「来源单据的字段」，只能填固定值、生成时的时间
  const roots = isMerge.value ? [] : pick(sourceFields.value?.root ?? [], 'root');
  if (roots.length) groups.push({ label: '来源单据的字段', options: roots });
  const fixed: Array<{ value: string; label: string; type: string }> = [];
  if (docgenConstAllowed(target.type)) fixed.push({ value: 'const', label: '固定值', type: '' });
  if (target.type === 'date_time') fixed.push({ value: 'now', label: '生成时的时间', type: '' });
  if (fixed.length) groups.push({ label: '其它', options: fixed });
  return groups;
}

/** 按字段名称自动对应：只填还空着的；按行生成时优先取这一行里的同名列 */
function autoMatch() {
  let filled = 0;
  for (const r of mappingRows.value.filter((x) => x.choice === '' && !filledElsewhere(x.field.id))) {
    const same = (list: DocgenField[]) => list.find((f) => f.label === r.field.label && docgenCompatible(f.type, r.field.type));
    const row = form.splitMode === 'row' ? same(rowColumns.value) : undefined;
    const root = same(sourceFields.value?.root ?? []);
    if (row) r.choice = `row:${row.id}`;
    else if (root) r.choice = `root:${root.id}`;
    if (r.choice !== '') filled += 1;
  }
  if (filled) ElMessage.success(`按名称对应上了 ${filled} 个字段，请核对`);
  else ElMessage.info('没有找到名称相同、类型对得上的字段');
}

/** 字段对应那张表 → 要提交的 mappings；有问题的写进 errors */
function collectMappings(errors: string[]): DocgenMapping[] {
  const mappings: DocgenMapping[] = [];
  for (const r of mappingRows.value.filter((x) => x.choice !== '')) {
    if (r.choice === 'const' && !r.constValue.trim()) {
      errors.push(`「${r.field.label}」选了固定值，但没有填内容`);
    } else if (r.choice === 'const') {
      mappings.push({ target: r.field.id, source: { kind: 'const', value: r.constValue.trim() } });
    } else if (r.choice === 'now') {
      mappings.push({ target: r.field.id, source: { kind: 'now' } });
    } else {
      const [kind, ...rest] = r.choice.split(':');
      mappings.push({ target: r.field.id, source: { kind: kind as 'root' | 'row', field: rest.join(':') } });
    }
  }
  // 并单的主表可以一个都不配：内容都在子表的行和汇总数里
  if (form.targetColumnId > 0 && !mappings.length && !isMerge.value) errors.push('至少要配一个字段对应');
  if (missingRequired.value.length) errors.push(`目标表单的必填字段还没有配来源：${missingRequired.value.join('、')}`);
  return mappings;
}

/** 生成条件那几行 → 要提交的 conditions；没选完整的写进 errors */
function collectConditions(errors: string[]): DocgenRuleInput['config']['conditions'] {
  const conditions: DocgenRuleInput['config']['conditions'] = [];
  for (const row of conditionRows.value) {
    const field = fieldOf(row.field);
    if (!field || row.op === '') {
      errors.push('生成条件里有一行没有选完整（字段、怎么比）');
    } else if (needsValue(row) && !row.value.trim()) {
      errors.push(`生成条件「${field.label}」还没有填比较的值`);
    } else {
      conditions.push({ field: row.field, op: row.op, value: needsValue(row) ? row.value.trim() : '' });
    }
  }
  return conditions;
}

/** 「什么时候生成」和「以谁的名义」搭不搭得上 */
function checkWhenAndActor(auto: boolean, errors: string[]) {
  if (!form.manualEnabled && !auto) errors.push('「手工生成」和「自动生成」至少要开一个');
  if (auto && form.actorMode === 'trigger') errors.push('开了自动生成时，「以谁的名义生成」不能选「点生成的人」，自动生成时没有这个人');
  if (form.actorMode === 'field' && !form.actorField) errors.push('「以谁的名义生成」选了来源单据里的成员字段，请选是哪一个字段');
}

function buildInput(): DocgenRuleInput | null {
  const errors: string[] = [];
  if (!form.name.trim()) errors.push('请填写规则名称');
  if (form.targetColumnId <= 0) errors.push('请选择要生成到哪张表单');
  if (form.splitMode === 'row' && !form.subformId) errors.push('按行生成时要选一张子表');
  const mappings = collectMappings(errors);
  // 并单只能手工生成（要有人勾选哪几条合在一起）
  const auto = form.autoEnabled && sourceIsFlow.value && !isMerge.value;
  checkWhenAndActor(auto, errors);
  const conditions = collectConditions(errors);

  formErrors.value = errors;
  if (errors.length) return null;
  return {
    name: form.name.trim(),
    source_system_id: props.systemId,
    source_column_id: props.columnId,
    target_system_id: props.systemId,
    target_column_id: form.targetColumnId,
    split_mode: form.splitMode,
    source_subform_id: form.splitMode === 'row' ? form.subformId : null,
    config: {
      mappings,
      lookups: savedLookups.value,
      subforms: savedSubforms.value,
      writebacks: savedWritebacks.value,
      ...(savedMerge.value ? { merge: savedMerge.value } : {}),
      manual: { enabled: form.manualEnabled },
      auto: { enabled: auto, on: form.autoOn },
      conditions,
      require: isMerge.value ? [] : [...form.requireFields],
      actor: {
        mode: form.actorMode,
        user_id: form.actorMode === 'member' ? form.actorUserId : 0,
        field: form.actorMode === 'field' ? form.actorField : null,
      },
      submit_mode: form.submitMode,
      max_items: form.maxItems,
      lock_target: form.lockTarget,
    },
    ...(editing.value ? { version: editing.value.version } : {}),
  };
}

async function save(thenEnable: boolean) {
  if (saving.value) return;
  const input = buildInput();
  if (!input) return;
  saving.value = true;
  formWarnings.value = [];
  try {
    const saved = editing.value ? await updateDocgenRule(editing.value.id, input) : await createDocgenRule(input);
    editing.value = saved.rule;
    let rule = saved.rule;
    const warnings = [...saved.warnings];
    let justEnabled = false;
    if (thenEnable && rule.status !== 'enabled') {
      const enabled = await enableDocgenRule(rule.id);
      rule = enabled.rule;
      editing.value = rule;
      justEnabled = true;
      for (const w of enabled.warnings ?? []) if (!warnings.includes(w)) warnings.push(w);
    }
    if (justEnabled) ElMessage.success(rule.config.auto?.enabled ? '规则已保存并启用。从现在起结束的审批流程才会自动生成' : '规则已保存并启用');
    else ElMessage.success(rule.status === 'enabled' ? '规则已保存' : '规则已保存，启用后才能用它生成单据');    if (warnings.length) {
      await ElMessageBox.alert(warnings.join('\n'), '保存成功，有几处请留意', { confirmButtonText: '知道了' }).catch(() => undefined);
    }
    view.value = 'list';
    await loadRules();
  } catch (e) {
    if (e instanceof DocgenError && e.errors.length) formErrors.value = e.errors;
    else formErrors.value = [messageOf(e)];
    if (e instanceof DocgenError && e.code === 'DOCGEN_RULE_CHANGED') await loadRules();
  } finally {
    saving.value = false;
  }
}

async function toggle(rule: DocgenRule) {
  if (busyRuleId.value) return;
  busyRuleId.value = rule.id;
  try {
    let warnings: string[] = [];
    if (rule.status === 'enabled') {
      warnings = (await disableDocgenRule(rule.id)).warnings ?? [];
      ElMessage.success('已停用，不能再用这条规则生成单据');
    } else {
      warnings = (await enableDocgenRule(rule.id)).warnings ?? [];
      ElMessage.success(rule.config.auto?.enabled ? '已启用。从现在起结束的审批流程才会自动生成，之前结束的不补' : '已启用');
    }
    await loadRules();
    if (warnings.length) ElMessageBox.alert(warnings.join('\n'), '有几处请留意', { confirmButtonText: '知道了' }).catch(() => undefined);
  } catch (e) {
    const detail = e instanceof DocgenError && e.errors.length > 1 ? e.errors.join('\n') : messageOf(e);
    ElMessageBox.alert(detail, '没有启用', { confirmButtonText: '知道了' }).catch(() => undefined);
  } finally {
    busyRuleId.value = 0;
  }
}

async function remove(rule: DocgenRule) {
  try {
    await ElMessageBox.confirm(
      '删除后不能再用这条规则生成单据；已经生成的单据和它们之间的关联都保留。',
      `删除规则「${rule.name}」？`,
      { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消', confirmButtonClass: 'el-button--danger' },
    );
  } catch {
    return;
  }
  try {
    const { warnings } = await deleteDocgenRule(rule.id);
    ElMessage.success('已删除');
    await loadRules();
    if (warnings?.length) ElMessageBox.alert(warnings.join('\n'), '有几处请留意', { confirmButtonText: '知道了' }).catch(() => undefined);
  } catch (e) {
    ElMessage.error(messageOf(e));
  }
}
</script>

<template>
  <StandardDialog v-model="visible" :title="dialogTitle" width="1040px" top="6vh" class="dg-dialog">
    <!-- 列表 -->
    <div v-if="view === 'list'" v-loading="loading" class="dg-rules">
      <div class="dg-rules__head">
        <p class="dg-hint">
          规则决定「{{ columnName }}」里的单据能生成哪张表单的单据、字段怎么带过去、什么时候生成：可以由成员在数据列表里勾选记录、点「生成单据」，也可以在这张单据的审批流程结束时自动生成。
        </p>
        <ElButton type="primary" :icon="Plus" @click="openEditor(null)">新建规则</ElButton>
      </div>
      <ElAlert v-if="loadError" :title="loadError" type="error" show-icon :closable="false" class="dg-block" />
      <ElTable v-else-if="rules.length" :data="rules" class="dg-table" row-key="id">
        <ElTableColumn label="规则名称" min-width="170" show-overflow-tooltip prop="name" />
        <ElTableColumn label="生成到" min-width="150" show-overflow-tooltip>
          <template #default="{ row }">{{ row.target_name || `栏目 #${row.target_column_id}` }}</template>
        </ElTableColumn>
        <ElTableColumn label="生成方式" width="140">
          <template #default="{ row }">{{ splitText(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="什么时候生成" min-width="150" show-overflow-tooltip>
          <template #default="{ row }">{{ whenText(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="88">
          <template #default="{ row }">
            <span class="dg-tag" :class="`dg-tag--${row.status}`">{{ STATUS_TEXT[row.status as DocgenRule['status']] }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="运行记录" width="164">
          <template #default="{ row }">
            <div v-if="hasAutoRuns(row)" class="dg-runs">
              <ElButton link type="primary" @click="openTriggers(row)">自动生成</ElButton>
              <span v-if="row.auto_failed > 0" class="dg-tag dg-tag--bad dg-tag--count" :title="`有 ${row.auto_failed} 条没有生成成功，等处理`">
                {{ row.auto_failed }} 条没成
              </span>
            </div>
            <div v-if="hasWritebackRuns(row)" class="dg-runs">
              <ElButton link type="primary" @click="openWritebacks(row)">回写</ElButton>
              <span v-if="row.writeback_failed > 0" class="dg-tag dg-tag--bad dg-tag--count" :title="`有 ${row.writeback_failed} 条回写没有成功，等处理`">
                {{ row.writeback_failed }} 条没成
              </span>
            </div>
            <div v-if="hasFollowRuns(row)" class="dg-runs">
              <ElButton link type="primary" @click="openFollows(row)">跟随更新</ElButton>
              <span
                v-if="(row.follow_failed ?? 0) > 0"
                class="dg-tag dg-tag--bad dg-tag--count"
                :title="`有 ${row.follow_failed} 条跟随更新没有成功，等处理`"
              >
                {{ row.follow_failed }} 条没成
              </span>
            </div>
            <span v-if="!hasAutoRuns(row) && !hasWritebackRuns(row) && !hasFollowRuns(row)" class="dg-muted">—</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="176" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="openEditor(row)">编辑</ElButton>
            <ElButton link type="primary" :loading="busyRuleId === row.id" @click="toggle(row)">
              {{ row.status === 'enabled' ? '停用' : '启用' }}
            </ElButton>
            <ElButton link type="danger" @click="remove(row)">删除</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
      <ElEmpty v-else-if="!loading" :image-size="88" description="还没有生成规则">
        <p class="dg-hint dg-hint--center">比如：巡检记录里的每一条问题生成一张整改单；一张订单生成一张发货单；整改单审批通过后自动生成一张检查单。</p>
      </ElEmpty>
    </div>

    <!-- 自动生成记录 -->
    <div v-else-if="view === 'triggers'" v-loading="triggerLoading" class="dg-triggers">
      <div class="dg-rules__head">
        <p class="dg-hint">
          「{{ columnName }}」里的单据每结束一次审批流程，这里记一行：生成了没有、没生成是为什么。没成的先按「说明」把原因处理掉（比如改规则、给成员补权限），再点「重试」；重试按规则现在的设置重新判断。
          <template v-if="triggerRule?.auto_since">自动生成从 {{ triggerRule.auto_since }} 起算，这之前结束的流程不补。</template>
        </p>
        <ElCheckbox v-model="onlyFailed" @change="loadTriggers()">只看没成的</ElCheckbox>
      </div>
      <ElAlert v-if="triggerError" :title="triggerError" type="error" show-icon :closable="false" class="dg-block" />
      <ElTable v-else-if="triggerData?.items.length" :data="triggerData.items" class="dg-table" row-key="id" max-height="460">
        <ElTableColumn label="来源单据" min-width="150" show-overflow-tooltip>
          <template #default="{ row }">
            <ElButton link type="primary" @click="viewSource(row)">{{ row.record_title || '查看单据' }}</ElButton>
          </template>
        </ElTableColumn>
        <ElTableColumn label="审批结果" width="96">
          <template #default="{ row }">{{ row.flow_status === 'rejected' ? '被拒绝' : '通过' }}</template>
        </ElTableColumn>
        <ElTableColumn label="流程结束时间" width="164" prop="ended_at" />
        <ElTableColumn label="结果" width="96">
          <template #default="{ row }">
            <span class="dg-tag" :class="`dg-tag--${TRIGGER_TEXT[row.status as DocgenTrigger['status']].tone}`">
              {{ TRIGGER_TEXT[row.status as DocgenTrigger['status']].text }}
            </span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="说明" min-width="260">
          <template #default="{ row }">
            <span v-if="row.reason" :class="row.status === 'failed' ? 'dg-reason dg-reason--bad' : 'dg-reason'">{{ row.reason }}</span>
            <template v-else-if="row.targets.length">
              <ElButton v-for="(id, i) in row.targets" :key="id" link type="primary" @click="viewTarget(id)">
                {{ row.targets.length > 1 ? `生成的单据 ${i + 1}` : '查看生成的单据' }}
              </ElButton>
            </template>
            <span v-else class="dg-muted">—</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="88" fixed="right">
          <template #default="{ row }">
            <ElButton v-if="row.can_retry" link type="primary" :loading="retrying === row.id" @click="retryTrigger(row)">重试</ElButton>
            <span v-else class="dg-muted">—</span>
          </template>
        </ElTableColumn>
      </ElTable>
      <ElEmpty
        v-else-if="!triggerLoading"
        :image-size="88"
        :description="onlyFailed ? '没有等处理的' : '还没有自动生成的记录'"
      >
        <p v-if="!onlyFailed" class="dg-hint dg-hint--center">
          规则启用以后，「{{ columnName }}」里的单据审批流程{{ triggerRule?.config.auto?.on === 'rejected' ? '被拒绝' : '通过' }}时会在这里记一行，一般几秒钟内出现。
        </p>
      </ElEmpty>
    </div>

    <!-- 回写记录 -->
    <DocgenWritebacksPanel v-else-if="view === 'writebacks' && writebackRule" ref="writebacksPanel" :rule="writebackRule" />

    <!-- 跟随更新记录 -->
    <DocgenFollowsPanel v-else-if="view === 'follows' && followRule" ref="followsPanel" :rule="followRule" />

    <!-- 编辑 -->
    <div v-else v-loading="editorLoading" class="dg-editor">
      <ElAlert v-if="formErrors.length" type="error" show-icon :closable="false" class="dg-block" title="还不能保存">
        <ul class="dg-list">
          <li v-for="(msg, i) in formErrors" :key="i">{{ msg }}</li>
        </ul>
      </ElAlert>

      <div v-if="!editorReady" class="dg-editor__waiting" />
      <ElForm v-else label-width="112px" label-position="right" class="dg-form" @submit.prevent>
        <ElFormItem label="规则名称" required>
          <ElInput v-model="form.name" maxlength="60" show-word-limit placeholder="如：巡检问题生成整改单" />
        </ElFormItem>
        <ElFormItem label="来源表单">
          <span class="dg-static">{{ columnName }}</span>
        </ElFormItem>
        <ElFormItem label="生成到" required>
          <ElSelect
            :model-value="form.targetColumnId || undefined"
            @update:model-value="form.targetColumnId = Number($event) || 0"
            :disabled="!!editing"
            filterable
            placeholder="选择同一个系统里的另一张表单"
            class="dg-select-wide"
            @change="onTargetChange"
          >
            <ElOption v-for="c in targetOptions" :key="c.id" :value="c.id" :label="c.name">
              <span>{{ c.name }}</span>
              <span class="dg-option-note">{{ c.node_type === 'flow_form' ? '流程表单' : '表单' }}</span>
            </ElOption>
          </ElSelect>
          <p v-if="editing" class="dg-field-note">规则保存后不能更换目标表单；要换请新建一条规则。</p>
        </ElFormItem>
        <ElFormItem v-if="isMerge" label="生成方式">
          <span class="dg-static">几条记录合成一张</span>
          <p class="dg-field-note">
            {{ mergeText }}合并的这些设置现在还不能在这个页面上配，这里只显示、不能改，保存时原样保留；这条规则也不能改成别的生成方式。
          </p>
        </ElFormItem>
        <ElFormItem v-else label="生成方式" required>
          <ElRadioGroup v-model="form.splitMode" @change="dropRowChoices">
            <ElRadio value="record">一条记录生成一张</ElRadio>
            <ElRadio value="row" :disabled="!subforms.length">子表的一行生成一张</ElRadio>
          </ElRadioGroup>
          <ElSelect v-if="form.splitMode === 'row'" v-model="form.subformId" placeholder="选择子表" class="dg-select-narrow" @change="dropRowChoices">
            <ElOption v-for="s in subforms" :key="s.id" :value="s.id" :label="s.label" />
          </ElSelect>
          <p v-if="!subforms.length" class="dg-field-note">来源表单里没有子表，只能一条记录生成一张。</p>
        </ElFormItem>
        <ElFormItem v-if="isMerge" label="什么时候生成">
          <span class="dg-static">手工生成</span>
          <p class="dg-field-note">成员在「{{ columnName }}」的数据列表里勾选几条记录，点「生成单据」，选中的记录合成一张。合并要有人挑哪几条放在一起，所以不能自动生成。</p>
        </ElFormItem>
        <ElFormItem v-else label="什么时候生成" required>
          <div class="dg-when">
            <ElCheckbox v-model="form.manualEnabled">手工生成：成员在数据列表里勾选记录，点「生成单据」</ElCheckbox>
            <ElCheckbox v-model="form.autoEnabled" :disabled="!sourceIsFlow" @change="onAutoToggle">
              自动生成：「{{ columnName }}」里的单据审批流程结束时，自动生成
            </ElCheckbox>
            <div v-if="form.autoEnabled && sourceIsFlow" class="dg-when__sub">
              <ElRadioGroup v-model="form.autoOn">
                <ElRadio value="approved">流程通过时</ElRadio>
                <ElRadio value="rejected">流程被拒绝时</ElRadio>
              </ElRadioGroup>
            </div>
          </div>
          <p v-if="!sourceIsFlow" class="dg-field-note">「{{ columnName }}」是普通表单，没有审批流程，只能手工生成。想提交后自动生成，请把它改成流程表单。</p>
          <p v-else-if="form.autoEnabled" class="dg-field-note">
            流程结束后一般几秒钟内生成。只对规则启用以后结束的流程生效，之前已经结束的不补；撤回的流程不生成。同一张单据只自动生成一次。
          </p>
        </ElFormItem>

        <div class="dg-section">
          <div class="dg-section__head">
            <div>
              <span class="dg-section__title">字段对应</span>
              <span v-if="mappingRows.length" class="dg-section__meta">已配 {{ mappedCount }} / {{ mappingRows.length }} 个字段</span>
            </div>
            <ElButton v-if="mappingRows.length && !isMerge" link type="primary" @click="autoMatch">按名称自动对应</ElButton>
          </div>
          <div v-loading="targetLoading" class="dg-mapping">
            <p v-if="form.targetColumnId <= 0" class="dg-hint dg-hint--pad">先选「生成到」哪张表单，这里会列出它的字段。</p>
            <ElTable v-else-if="mappingRows.length" :data="mappingRows" class="dg-table" max-height="340" row-key="field.id">
              <ElTableColumn :label="`${targetColumnName || '目标表单'}的字段`" min-width="220">
                <template #default="{ row }">
                  <span class="dg-field-name">{{ row.field.label }}</span>
                  <span v-if="row.field.required" class="dg-required">必填</span>
                  <span class="dg-field-type">{{ docgenTypeLabel(row.field.type) }}</span>
                </template>
              </ElTableColumn>
              <ElTableColumn label="取值" min-width="260">
                <template #default="{ row }">
                  <span v-if="lookupTargets.has(row.field.id)" class="dg-muted">按规则表匹配填写</span>
                  <span v-else-if="totalTargets.has(row.field.id)" class="dg-muted">合并时自动计算（汇总数）</span>
                  <ElSelect v-else v-model="row.choice" clearable filterable placeholder="不填" class="dg-select-full" value-on-clear="">
                    <ElOptionGroup v-for="g in sourceGroups(row.field)" :key="g.label" :label="g.label">
                      <ElOption v-for="o in g.options" :key="o.value" :value="o.value" :label="o.label">
                        <span>{{ o.label }}</span>
                        <span v-if="o.type" class="dg-option-note">{{ o.type }}</span>
                      </ElOption>
                    </ElOptionGroup>
                  </ElSelect>
                </template>
              </ElTableColumn>
              <ElTableColumn label="固定值" min-width="200">
                <template #default="{ row }">
                  <ElInput v-if="row.choice === 'const'" v-model="row.constValue" maxlength="500" placeholder="每张单据都填这个值" />
                  <span v-else class="dg-muted">—</span>
                </template>
              </ElTableColumn>
            </ElTable>
            <p v-else-if="!targetLoading" class="dg-hint dg-hint--pad">目标表单里没有可以填写的字段。</p>
          </div>
          <p v-if="isMerge" class="dg-field-note">
            这里配的是合并出来的单据主表上的字段：一张单据对应好几条来源记录，所以只能填固定值或生成时的时间；每条来源记录带过去的内容在子表的行里，由合并的设置决定。没配的字段生成后留空。
          </p>
          <p v-else class="dg-field-note">
            只列出类型对得上的来源字段。没配来源的字段生成后留空；目标表单里设成只读的字段也可以由规则填写。
          </p>
          <p v-if="savedLookups.length || savedSubforms.length" class="dg-field-note">
            这条规则另外还配了：<template v-if="savedLookups.length">按规则表匹配 {{ lookupTargets.size }} 个字段（比如按人员设置自动定处理人）</template
            ><template v-if="savedLookups.length && savedSubforms.length">；</template
            ><template v-if="savedSubforms.length">{{ savedSubforms.length }} 张子表整表带过去</template
            >。这两样现在还不能在这个页面上配，这里只显示、不能改，保存时原样保留。
          </p>
          <p v-if="savedWritebacks.length" class="dg-field-note">
            这条规则配了 {{ savedWritebacks.length }} 条回写：按这条规则生成的单据生成出来、流程通过或被拒绝时，把结果写回上游单据的只读字段（比如把整改单的「治理状态」写成「待检查」）。回写现在还不能在这个页面上配，这里只显示、不能改，保存时原样保留；写了什么在规则列表「运行记录」一列的「回写」里看。
          </p>
        </div>

        <div class="dg-section">
          <div class="dg-section__head">
            <div>
              <span class="dg-section__title">生成条件</span>
              <span class="dg-section__meta">{{ conditionRows.length ? '全部满足才生成' : '没有条件：每一张都生成' }}</span>
            </div>
            <ElButton link type="primary" :icon="Plus" :disabled="conditionRows.length >= MAX_CONDITIONS" @click="addCondition">添加条件</ElButton>
          </div>
          <div v-if="conditionRows.length" class="dg-conditions">
            <div v-for="(row, i) in conditionRows" :key="i" class="dg-conditions__row">
              <ElSelect v-model="row.field" filterable placeholder="来源单据的字段" class="dg-conditions__field" @change="onConditionFieldChange(row)">
                <ElOption v-for="f in sourceRoot" :key="f.id" :value="f.id" :label="f.label">
                  <span>{{ f.label }}</span>
                  <span class="dg-option-note">{{ docgenTypeLabel(f.type) }}</span>
                </ElOption>
              </ElSelect>
              <ElSelect v-model="row.op" placeholder="怎么比" class="dg-conditions__op" :disabled="!row.field">
                <ElOption v-for="op in opsOf(row)" :key="op" :value="op" :label="OP_TEXT[op]" />
              </ElSelect>
              <template v-if="needsValue(row)">
                <ElSelect v-if="fieldOf(row.field)?.options?.length" v-model="row.value" filterable placeholder="选一个选项" class="dg-conditions__value">
                  <ElOption v-for="o in fieldOf(row.field)!.options" :key="o" :value="o" :label="o" />
                </ElSelect>
                <ElInput v-else v-model="row.value" maxlength="200" placeholder="比较的值" class="dg-conditions__value" />
              </template>
              <span v-else class="dg-conditions__value" />
              <ElButton link :icon="Delete" aria-label="删除这个条件" title="删除这个条件" @click="conditionRows.splice(i, 1)" />
            </div>
          </div>
          <p class="dg-field-note">
            按来源单据主表里的字段判断，比如「检查结论 等于 不通过」才生成整改单。不满足条件的单据不生成，也不算出错；手工生成时，预览里会标出来。
          </p>
        </div>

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
          <p class="dg-field-note">
            来源单据里这些字段有一个空着就不生成。比如下一张单据的处理人：没选人就生成，下一张单据会没人处理。单据提交审批以后不能再修改，所以请同时在表单或审批节点里把这些字段设成必填；这里是最后一道检查，自动生成时没成的会记进「自动生成记录」。
          </p>
        </ElFormItem>

        <ElFormItem label="以谁的名义生成">
          <ElRadioGroup v-model="form.actorMode" class="dg-actor">
            <ElRadio value="trigger" :disabled="form.autoEnabled && sourceIsFlow">点「生成」的人</ElRadio>
            <ElRadio value="source_creator" :disabled="isMerge">来源单据的提交人</ElRadio>
            <ElRadio value="field" :disabled="isMerge || !memberFields.length">来源单据里的成员字段</ElRadio>
            <ElRadio v-if="form.actorMode === 'member'" value="member">指定成员（#{{ form.actorUserId }}）</ElRadio>
          </ElRadioGroup>
          <ElSelect v-if="form.actorMode === 'field'" v-model="form.actorField" placeholder="选一个成员字段" class="dg-select-narrow">
            <ElOption v-for="f in memberFields" :key="f.id" :value="f.id" :label="f.label" />
          </ElSelect>
          <p class="dg-field-note">
            生成出来的单据的提交人是谁；流程表单会以他的名义发起审批。
            <template v-if="isMerge">合并出来的单据对应好几条来源记录，提交人只能是点「生成」的人（或规则里指定的成员）。</template>
            <template v-else-if="form.actorMode === 'field'">取来源单据里这个字段选的人，比如分派单里的「整改人」；没选人、选了不止一个人时不生成。</template>
            <template v-else-if="!memberFields.length">来源表单的主表里没有成员字段。</template>
          </p>
        </ElFormItem>
        <ElFormItem label="生成后">
          <ElRadioGroup v-model="form.submitMode">
            <ElRadio value="submit">直接提交（流程表单进入审批）</ElRadio>
            <ElRadio value="draft">存为草稿，由提交人自己补充后提交</ElRadio>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="!isMerge" label="一次最多生成">
          <ElInputNumber v-model="form.maxItems" :min="1" :max="200" :step="10" controls-position="right" />
          <span class="dg-unit">张</span>
        </ElFormItem>
        <ElFormItem label="手工新建">
          <ElCheckbox v-model="form.lockTarget">「{{ targetColumnName || '目标表单' }}」只能由规则生成，关掉手工新建</ElCheckbox>
          <p class="dg-field-note">
            规则启用期间，所有人（包括管理员）在「{{ targetColumnName || '目标表单' }}」里都没有「新增」，电脑端和小程序都一样；已有的单据照常查看、修改、审批。规则停用或删除后恢复。
          </p>
        </ElFormItem>
      </ElForm>
    </div>

    <DocgenRecordViewDialog
      v-if="viewer.recordId"
      v-model:visible="viewer.visible"
      :system-id="viewer.systemId"
      :column-id="viewer.columnId"
      :definition-id="viewer.definitionId"
      :record-id="viewer.recordId"
      :title="viewer.title"
    />

    <template v-if="view === 'triggers'" #footer>
      <ElButton :icon="ArrowLeft" class="dg-footer-left" @click="backToList">返回列表</ElButton>
      <ElButton :icon="Refresh" :loading="triggerLoading" @click="loadTriggers()">刷新</ElButton>
    </template>
    <template v-else-if="view === 'writebacks'" #footer>
      <ElButton :icon="ArrowLeft" class="dg-footer-left" @click="backToList">返回列表</ElButton>
      <ElButton :icon="Refresh" :loading="writebacksPanel?.loading" @click="writebacksPanel?.reload()">刷新</ElButton>
    </template>
    <template v-else-if="view === 'follows'" #footer>
      <ElButton :icon="ArrowLeft" class="dg-footer-left" @click="backToList">返回列表</ElButton>
      <ElButton :icon="Refresh" :loading="followsPanel?.loading" @click="followsPanel?.reload()">刷新</ElButton>
    </template>
    <template v-else-if="view === 'edit'" #footer>
      <ElButton :icon="ArrowLeft" :disabled="saving" class="dg-footer-left" @click="view = 'list'">返回列表</ElButton>
      <ElButton
        :type="editing?.status === 'enabled' ? 'primary' : undefined"
        :loading="saving"
        :disabled="!editorReady || targetLoading"
        @click="save(false)"
      >
        {{ editing?.status === 'enabled' ? '保存' : '只保存' }}
      </ElButton>
      <ElButton
        v-if="editing?.status !== 'enabled'"
        type="primary"
        :loading="saving"
        :disabled="!editorReady || targetLoading"
        @click="save(true)"
      >
        保存并启用
      </ElButton>
    </template>
  </StandardDialog>
</template>

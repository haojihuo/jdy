/**
 * 编辑已有数据（含草稿续填、退回重交、审批中修改）时的公式重算，规则与手机端
 * mobile-h5/utils/form-runtime/formula/edit-formulas.js 一致：
 *
 * - 打开单据不改任何东西时，公式字段保持库里的值：旧值可能和现在的公式对不上（导入的、后来改过公式的），不能悄悄改掉；
 * - 本人改了某个值，直接或间接用到它的公式才重算，并随这次保存一起存；改回原样，公式也回到库里的值；
 * - 不重算：循环引用、写错的公式、审批时用到了对本人隐藏的字段；
 * - 设计器设为只读的主表默认值公式，编辑时服务端不收新值：保持库里的值（审批人按授权提交，没授权的只算给他看）。
 *
 * 本次新增的子表行由 applyDefaultFormulasToSubformRows(includeRow: isNewSubformRow) 计算。
 */
import { toRaw } from 'vue';
import { computeFormulaUpdatesForFlatModel } from '@/features/formula-editor/runtime/apply-formulas-model';
import { orderFieldDependencies } from '@/features/formula-editor/runtime/formula-dependencies';
import { scanFormulaReferences } from '@/features/formula-editor/utils/formula-atoms';
import type { FieldSchema } from '../../../types/schema';
import {
  applyDefaultFormulasToSubformRows,
  resolveDefaultFormulaValue,
} from '../../../utils/default-value-formula-runtime';
import { readDefaultFormulaText, readDefaultMode } from '../../../utils/default-value-utils';
import { formulaSyntaxError } from '../../../utils/formula-syntax';
import {
  getPreviewRelationRuleVisible,
  getSubformCellShellVisible,
} from '../../../utils/relation-attribute-utils';
import { getSubformRowId, isNewSubformRow } from '../../../utils/subform-row-identity';

export type EditFormulaPayloadMode = 'edit' | 'approval';

type Model = Record<string, unknown>;
type Row = Record<string, unknown>;

interface RootEntry {
  field: FieldSchema;
  ancestors: FieldSchema[];
}

interface SubformEntry extends RootEntry {
  columns: FieldSchema[];
}

interface Deps {
  root: Map<string, FieldSchema>;
  row: Map<string, FieldSchema>;
  columns: Map<string, Map<string, FieldSchema>>;
  unresolved: number;
}

interface FormulaPlanItem {
  field: FieldSchema;
  subform: SubformEntry | null;
  ancestors: FieldSchema[];
  kind: 'default' | 'live';
  text: string;
  deps: Deps;
  schema: FieldSchema[];
}

interface CellState {
  saved: unknown;
  value: unknown;
  savedSig: string;
  sig: string;
}

interface PendingCell {
  state: CellState;
  record: Row;
  hidden: boolean;
  backToSaved: boolean;
  row?: Row;
}

const MAX_PASSES = 8;
const hasOwn = (target: object, key: string) => Object.hasOwn(target, key);
const labelOf = (field: FieldSchema) => String(field.label || '').trim();
const rowsOf = (model: Model, subformId: string): Row[] =>
  Array.isArray(model[subformId]) ? (model[subformId] as Row[]) : [];
const isVisible = (field: FieldSchema) => field.visible !== false;

function isEmptyValue(value: unknown): boolean {
  if (value === undefined || value === null) return true;
  if (Array.isArray(value)) return value.length === 0;
  return typeof value === 'string' && value.trim() === '';
}

/** 比较用：5、'5'、'5.00' 算同一个数，各种空值算同一个空；超过 15 位的数按原文比 */
function comparable(field: FieldSchema, value: unknown): string {
  if (isEmptyValue(value)) return '';
  if (field.type === 'number') {
    const text = String(value).trim();
    const num = Number(text);
    if (text.length <= 15 && Number.isFinite(num)) return String(num);
    return text;
  }
  return typeof value === 'object' ? JSON.stringify(value) : String(value);
}

/** 主表字段（含标签页里的）和子表各自展开，ancestors 为外层标签页 */
function collectFields(tree: FieldSchema[]) {
  const roots: RootEntry[] = [];
  const subforms: SubformEntry[] = [];
  const walk = (nodes: FieldSchema[], ancestors: FieldSchema[]) => {
    for (const field of nodes || []) {
      if (field.type === 'tabs') {
        walk(field.children || [], [...ancestors, field]);
      } else if (field.type === 'subform') {
        subforms.push({ field, ancestors, columns: field.children || [] });
      } else if (field.type !== 'divider' && field.type !== 'query') {
        roots.push({ field, ancestors });
      }
    }
  };
  walk(tree, []);
  return { roots, subforms };
}

type Collected = ReturnType<typeof collectFields>;

/** kind：default 为默认值公式（设计器「公式编辑」），live 为只存了 formulaText、又配了别的默认值的旧配置 */
function readFormula(
  field: FieldSchema,
  inSubform: boolean,
): { kind: 'default' | 'live'; text: string } | null {
  const settings = field.specialSettings as Record<string, unknown> | undefined;
  if (readDefaultMode(settings) === 'formula')
    return { kind: 'default', text: readDefaultFormulaText(settings) };
  const text = String(settings?.formulaText ?? '').trim();
  return text && !inSubform ? { kind: 'live', text } : null;
}

function columnRefNames(subform: FieldSchema, column: FieldSchema): string[] {
  const label = labelOf(column);
  const prefix = labelOf(subform);
  return label ? [column.id, label, `${prefix}-${label}`, `${prefix}.${label}`] : [column.id];
}

/** 公式里一个引用指向谁，优先级和公式程序一致：同一行的列 → 主表字段 → 子表整列 */
function resolveReference(
  ref: string,
  target: { field: FieldSchema; subform: SubformEntry | null },
  { roots, subforms }: Collected,
): { row?: FieldSchema[]; root?: FieldSchema[]; column?: FieldSchema; subform?: SubformEntry } {
  if (target.subform) {
    const sub = target.subform;
    const columns = sub.columns.filter(
      (column) => column.id !== target.field.id && columnRefNames(sub.field, column).includes(ref),
    );
    if (columns.length) return { row: columns };
  }
  const matched = roots.filter(
    ({ field }) => field.id !== target.field.id && (field.id === ref || labelOf(field) === ref),
  );
  if (matched.length) return { root: matched.map(({ field }) => field) };
  for (const subform of subforms) {
    const column = subform.columns.find((item) =>
      columnRefNames(subform.field, item).includes(ref),
    );
    if (column) return target.subform ? {} : { column, subform };
  }
  return {};
}

function readDependencies(
  text: string,
  target: { field: FieldSchema; subform: SubformEntry | null },
  fields: Collected,
): Deps {
  const deps: Deps = { root: new Map(), row: new Map(), columns: new Map(), unresolved: 0 };
  for (const { label } of scanFormulaReferences(text)) {
    const found = resolveReference(label, target, fields);
    for (const field of found.root || []) deps.root.set(field.id, field);
    for (const column of found.row || []) deps.row.set(column.id, column);
    if (found.column && found.subform) {
      const subformId = found.subform.field.id;
      if (!deps.columns.has(subformId)) deps.columns.set(subformId, new Map());
      deps.columns.get(subformId)!.set(found.column.id, found.column);
    }
    if (!found.root && !found.row && !found.column && label !== target.field.id)
      deps.unresolved += 1;
  }
  return deps;
}

/** 只留一个字段的公式，其余字段当普通值：算这一个时用别的字段现在的值，不顺带改别人 */
function schemaWithSingleFormula(schema: FieldSchema[], targetId: string): FieldSchema[] {
  return schema.map((field) => ({
    ...field,
    specialSettings:
      field.id === targetId
        ? field.specialSettings
        : ({
            ...(field.specialSettings || {}),
            defaultMode: 'none',
            defaultFormulaText: '',
            formulaText: '',
          } as FieldSchema['specialSettings']),
    children: schemaWithSingleFormula(field.children || [], targetId),
  }));
}

/** 公式要按依赖先后算；循环引用的不算（和新建时一样暂停） */
function buildFormulaPlan(tree: FieldSchema[], payloadMode: EditFormulaPayloadMode) {
  const fields = collectFields(tree);
  const targets = [
    ...fields.subforms.flatMap((subform) =>
      subform.columns.map((field) => ({ field, subform, ancestors: subform.ancestors })),
    ),
    ...fields.roots.map(({ field, ancestors }) => ({
      field,
      subform: null as SubformEntry | null,
      ancestors,
    })),
  ];
  const byId = new Map<string, Omit<FormulaPlanItem, 'schema'>>();
  const graph = new Map<string, string[]>();
  for (const target of targets) {
    const formula = readFormula(target.field, Boolean(target.subform));
    if (formula) {
      const deps = readDependencies(formula.text, target, fields);
      graph.set(target.field.id, [
        ...deps.root.keys(),
        ...deps.row.keys(),
        ...[...deps.columns.values()].flatMap((columns) => [...columns.keys()]),
      ]);
      byId.set(target.field.id, { ...target, ...formula, deps });
    }
  }
  const { ordered } = orderFieldDependencies(graph);
  const formulas: FormulaPlanItem[] = ordered.flatMap((id) => {
    const formula = byId.get(id);
    if (!formula) return [];
    const { subform, ancestors } = formula;
    if (!graph.get(id)?.length) return [];
    // 审批时节点隐藏的字段不在表单里：公式用到了它就算不准，保持库里的值
    if (payloadMode === 'approval' && formula.deps.unresolved > 0) return [];
    if (formula.kind === 'default' && formulaSyntaxError(formula.text)) return [];
    if (subform && ![subform.field, ...ancestors].every(isVisible)) return [];
    // 设计器设为只读的默认值公式：编辑时也重算（服务端 FormReadonlyValueGuard 按公式生效的只读字段放行，G1 2026-12-19）
    return [{ ...formula, schema: schemaWithSingleFormula(tree, id) }];
  });
  return { ...fields, formulas };
}

export interface EditFormulasController {
  /** 数据放进表单后、清掉隐藏字段之前调用，记下库里的值 */
  remember(): void;
  /** 以现在的数据为准：之后依赖和这时不一样的公式才重算 */
  start(): void;
  /** 有改动后调用，返回有没有写入新值 */
  run(): boolean;
  readonly started: boolean;
}

/**
 * 用法：数据放进表单后先 remember()，默认值初始化完成后 start()，之后每次有改动就 run()。
 * payloadMode：edit 本人编辑 / approval 审批人按授权修改（没授权的公式照样算给他看，提交时不带上）。
 */
export function createEditFormulas(
  tree: FieldSchema[],
  getModel: () => Model,
  { payloadMode = 'edit' }: { payloadMode?: EditFormulaPayloadMode } = {},
): EditFormulasController {
  const plan = buildFormulaPlan(tree, payloadMode);
  const loaded: Model = {};
  // 按行编号记，不能按行对象记：改一个格子，表单会换一个新的行对象，编号不变
  const loadedCells = new Map<number, Row>();
  const rootStates = new Map<string, CellState>();
  const rowStates = new Map<number, Map<string, CellState>>();
  let started = false;

  const raw = () => toRaw(getModel());

  function isHidden(formula: FormulaPlanItem, row: Row | null): boolean {
    const { field, subform, ancestors } = formula;
    const model = raw();
    if (!subform && !isVisible(field)) return true;
    if (
      ancestors.some(
        (item) => !isVisible(item) || !getPreviewRelationRuleVisible(item, tree, model),
      )
    )
      return true;
    if (!subform) return !getPreviewRelationRuleVisible(field, tree, model);
    if (!getPreviewRelationRuleVisible(subform.field, tree, model)) return true;
    // 设计器设为不可见的子表列仍随整行保存，照常写
    if (!field.relationConfig?.enabled) return false;
    return !getSubformCellShellVisible({
      field: { ...field, visible: true },
      subformChildren: subform.columns,
      rootFields: tree,
      rootModel: model,
      rowModel: row || {},
    });
  }

  /** 隐藏的公式值已从表单里清掉，但别的公式还要用到它，从 state 里取 */
  function rowWithHiddenValues(subform: SubformEntry, row: Row): Row {
    const rawRow = toRaw(row);
    const states = rowStates.get(getSubformRowId(rawRow));
    if (!states) return rawRow;
    const extra: Row = {};
    for (const formula of plan.formulas) {
      if (formula.subform === subform) {
        const state = states.get(formula.field.id);
        if (state && !hasOwn(rawRow, formula.field.id)) extra[formula.field.id] = state.value;
      }
    }
    return Object.keys(extra).length ? { ...rawRow, ...extra } : rawRow;
  }

  /** 计算用的数据：表单现在的值，加上不在表单里的值（设计器设为不可见的字段、隐藏的公式） */
  function currentModel(): Model {
    const model: Model = { ...raw() };
    const addMissing = ({ field, ancestors }: RootEntry) => {
      const invisible = [field, ...ancestors].some((item) => !isVisible(item));
      if (invisible && !hasOwn(model, field.id) && hasOwn(loaded, field.id))
        model[field.id] = loaded[field.id];
    };
    plan.roots.forEach(addMissing);
    plan.subforms.forEach(addMissing);
    rootStates.forEach((state, id) => {
      if (!hasOwn(raw(), id)) model[id] = state.value;
    });
    for (const subform of plan.subforms) {
      const id = subform.field.id;
      if (Array.isArray(model[id]))
        model[id] = (toRaw(model[id]) as Row[]).map((row) =>
          rowWithHiddenValues(subform, row || {}),
        );
    }
    return model;
  }

  /** 依赖字段现在的值。子表里全空的行不算，加一行空行不影响合计 */
  function signature({ deps }: FormulaPlanItem, model: Model, row: Row | null): string {
    const parts: unknown[] = [];
    deps.root.forEach((field) => parts.push(comparable(field, model[field.id])));
    deps.row.forEach((field) => parts.push(comparable(field, row?.[field.id])));
    deps.columns.forEach((columns, subformId) => {
      const rows = rowsOf(model, subformId).map((item) =>
        [...columns.values()].map((column) => comparable(column, item?.[column.id])),
      );
      parts.push(rows.filter((cells) => cells.some((cell) => cell !== '')));
    });
    return JSON.stringify(parts);
  }

  function computeRoot({ field, kind, text, schema }: FormulaPlanItem, model: Model): unknown {
    if (kind === 'live') {
      const updates = computeFormulaUpdatesForFlatModel(
        model,
        plan.roots.map(({ field: item }) => ({
          key: item.id,
          label: labelOf(item),
          type: item.type,
          specialSettings: item.id === field.id ? { formulaText: text } : undefined,
        })),
      );
      return hasOwn(updates, field.id) ? updates[field.id] : model[field.id];
    }
    const value = resolveDefaultFormulaValue({
      formulaText: text,
      targetFieldType: field.type,
      model,
      dialogFields: [],
      schemaFields: schema,
      excludeFieldId: field.id,
    });
    return value === undefined ? model[field.id] : value;
  }

  function computeRows({ field, subform, schema }: FormulaPlanItem, model: Model, rows: Row[]) {
    const copies = rows.map((row) => ({ ...row }));
    applyDefaultFormulasToSubformRows(
      schema,
      { ...model, [subform!.field.id]: copies },
      { recalculate: true },
    );
    return copies.map((row) => row[field.id]);
  }

  /** record：公式所在的那份数据（主表或某一行）。返回这次要算出新值的单元格，不用算的返回 null */
  // eslint-disable-next-line max-params -- 单元格检查要带子表、行、列、旧值和输出
  function checkCell(
    formula: FormulaPlanItem,
    state: CellState,
    record: Row,
    hidden: boolean,
    sig: string,
  ): PendingCell | null {
    const missing = !hidden && !hasOwn(toRaw(record), formula.field.id);
    if (sig === state.sig && !missing) {
      if (!hidden) state.value = toRaw(record)[formula.field.id];
      return null;
    }
    state.sig = sig;
    const backToSaved = sig === state.savedSig && (!missing || !isEmptyValue(state.saved));
    return { state, record, hidden, backToSaved };
  }

  function writeCell({ field }: FormulaPlanItem, cell: PendingCell, value: unknown): boolean {
    const { state, record, hidden } = cell;
    const changed = comparable(field, state.value) !== comparable(field, value);
    state.value = value;
    if (hidden) return changed;
    const current = toRaw(record);
    if (
      hasOwn(current, field.id) &&
      comparable(field, current[field.id]) === comparable(field, value)
    )
      return changed;
    record[field.id] = value;
    return true;
  }

  const savedRows = (model: Model, subform: SubformEntry) =>
    rowsOf(model, subform.field.id)
      .map((row, index) => ({ row, record: rowsOf(getModel(), subform.field.id)[index] }))
      .filter(({ record }) => record && typeof record === 'object' && !isNewSubformRow(record));

  // eslint-disable-next-line max-params -- 行级检查要带子表、行、旧行和输出
  function startRow(formula: FormulaPlanItem, row: Row, record: Row, model: Model): void {
    const current = toRaw(record);
    const key = getSubformRowId(current);
    if (!rowStates.has(key)) rowStates.set(key, new Map());
    const id = formula.field.id;
    const saved = hasOwn(current, id) ? current[id] : loadedCells.get(key)?.[id];
    const sig = signature(formula, model, row);
    rowStates.get(key)!.set(id, { saved, value: saved, savedSig: sig, sig });
  }

  function runFormula(formula: FormulaPlanItem, model: Model): boolean {
    const { subform } = formula;
    if (!subform) {
      const cell = checkCell(
        formula,
        rootStates.get(formula.field.id)!,
        getModel(),
        isHidden(formula, null),
        signature(formula, model, null),
      );
      if (!cell) return false;
      return writeCell(
        formula,
        cell,
        cell.backToSaved ? cell.state.saved : computeRoot(formula, model),
      );
    }
    const cells: PendingCell[] = [];
    for (const { row, record } of savedRows(model, subform)) {
      const states = rowStates.get(getSubformRowId(record));
      if (!states?.has(formula.field.id)) {
        startRow(formula, row, record, model);
      } else {
        const cell = checkCell(
          formula,
          states.get(formula.field.id)!,
          record,
          isHidden(formula, toRaw(record)),
          signature(formula, model, row),
        );
        if (cell) cells.push({ ...cell, row });
      }
    }
    const recompute = cells.filter((cell) => !cell.backToSaved);
    const values = recompute.length
      ? computeRows(
          formula,
          model,
          recompute.map((cell) => cell.row!),
        )
      : [];
    let changed = false;
    for (const cell of cells) {
      const value = cell.backToSaved ? cell.state.saved : values[recompute.indexOf(cell)];
      if (writeCell(formula, cell, value)) changed = true;
    }
    return changed;
  }

  return {
    get started() {
      return started;
    },
    remember() {
      Object.assign(loaded, raw());
      for (const subform of plan.subforms) {
        for (const row of rowsOf(raw(), subform.field.id)) {
          if (row && typeof row === 'object') loadedCells.set(getSubformRowId(row), { ...toRaw(row) });
        }
      }
    },
    start() {
      for (const formula of plan.formulas) {
        if (!formula.subform) {
          const id = formula.field.id;
          const saved = hasOwn(raw(), id) ? raw()[id] : loaded[id];
          rootStates.set(id, { saved, value: saved, savedSig: '', sig: '' });
        }
      }
      for (const formula of plan.formulas) {
        const model = currentModel();
        if (formula.subform) {
          for (const { row, record } of savedRows(model, formula.subform))
            startRow(formula, row, record, model);
        } else {
          const state = rootStates.get(formula.field.id)!;
          state.sig = signature(formula, model, null);
          state.savedSig = state.sig;
          // 隐藏着又没有存值的公式先算好，别的公式会用到；不写进表单
          if (isHidden(formula, null) && isEmptyValue(state.value))
            state.value = computeRoot(formula, model);
        }
      }
      started = true;
    },
    run() {
      if (!started) return false;
      let written = false;
      for (let pass = 0; pass < MAX_PASSES; pass += 1) {
        let changed = false;
        for (const formula of plan.formulas) {
          if (runFormula(formula, currentModel())) changed = true;
        }
        if (!changed) break;
        written = true;
      }
      return written;
    },
  };
}

/** 动作清单（试验版）。AI 只能按名字调用这里登记的动作 */
import { nextTick, toRaw } from 'vue';
import { useDesignerState } from '@/views/form-designer/composables/use-designer-state';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { FIELD_TYPE_LABEL_MAP, type FieldType } from '@/views/form-designer/types/schema';
import { type Point, setNote } from './cursor';
import { checkpoint } from './guard';
import { ActionError, type DragMode, center, click, drag, type, visible, waitFor } from './hand';

const ds = useDesignerState();

const all = <T extends HTMLElement>(sel: string, root: ParentNode = document): T[] =>
  [...root.querySelectorAll<T>(sel)].filter(visible);
const text = (el: Element): string => (el.textContent || '').replace(/\s+/g, ' ').trim();
const byText = (sel: string, t: string, root: ParentNode = document): HTMLElement | undefined =>
  all(sel, root).find((el) => text(el) === t) ?? all(sel, root).find((el) => text(el).startsWith(t));

export function flat(list: FieldSchema[] = ds.state.fields): FieldSchema[] {
  return list.flatMap((f) => [f, ...flat(f.children || [])]);
}
export function fieldByLabel(label: string): FieldSchema {
  const hit = flat().filter((f) => f.label === label);
  if (hit.length !== 1) throw new ActionError(`字段「${label}」找到 ${hit.length} 个`);
  return hit[0]!;
}
const fieldEl = (id: string) => document.querySelector<HTMLElement>(`.designer-canvas [data-field-id="${id}"]`);

const propRow = (label: string): HTMLElement | undefined =>
  all('.component-properties-panel .property-row').find(
    (r) => text(r.querySelector('.property-row__label') || r) === label,
  );

interface ActionDef<P> {
  title: (p: P) => string;
  /** 前置检查：不满足直接拒绝，不动鼠标 */
  check?: (p: P) => string | null;
  run: (p: P) => Promise<void>;
  /** 完成确认：读真实状态，不看「点过了」 */
  done: (p: P) => boolean;
  /** 能否靠设计器快照撤销；false 表示已写到服务端 */
  undo: 'snapshot' | 'server' | 'none';
}

const inDesigner = () => (document.querySelector('.form-designer') ? null : '当前不在表单设计器');
let before = new Set<string>();
let lastAdded = '';
let saveBase = 0;
export const track = { saves: 0 };

function addMenu(item: string): Promise<HTMLElement> {
  return waitFor(() => byText('.column-page-add-dropdown .el-dropdown-menu__item', item), `菜单「${item}」`);
}
async function openAddMenu(): Promise<void> {
  const btn = all('.column-page__sidebar .el-dropdown .el-button.is-circle')[0];
  if (!btn) throw new ActionError('找不到「+」按钮');
  await click(btn);
}

/** 落点：根画布末尾 / 某字段之前 / 某子表内 */
function dropPoint(p: { into?: string; before?: string }): () => Point {
  return () => {
    if (p.into) {
      const row = fieldEl(fieldByLabel(p.into).id)?.querySelector<HTMLElement>('.subform-row');
      if (!row) throw new ActionError(`子表「${p.into}」没有可拖入区域`);
      const cells = [...row.querySelectorAll<HTMLElement>(':scope > .subform-cell')];
      const last = cells[cells.length - 1];
      const box = row.getBoundingClientRect();
      if (!last) return center(row);
      const r = last.getBoundingClientRect();
      return { x: Math.min(r.right + 24, box.right - 6, innerWidth - 330), y: r.y + r.height / 2 };
    }
    if (p.before) {
      const r = fieldEl(fieldByLabel(p.before).id)!.getBoundingClientRect();
      return { x: r.x + 12, y: r.y + r.height / 2 };
    }
    const canvas = document.querySelector<HTMLElement>('.designer-canvas')!;
    const wrap = document.querySelector<HTMLElement>('.designer-canvas-wrap')!.getBoundingClientRect();
    const items = [...canvas.querySelectorAll<HTMLElement>(':scope > .canvas-field')];
    const last = items[items.length - 1]?.getBoundingClientRect();
    if (!last) return { x: wrap.x + 120, y: wrap.y + 90 };
    return { x: last.x + 60, y: Math.min(last.bottom + 40, wrap.bottom - 36) };
  };
}

async function typeInto(row: HTMLElement | undefined, value: string, what: string): Promise<void> {
  const input = row?.querySelector<HTMLInputElement | HTMLTextAreaElement>('input,textarea');
  if (!input) throw new ActionError(`属性面板没有「${what}」`);
  await type(input, value);
}

async function pickOption(select: HTMLElement, label: string): Promise<void> {
  await click(select.querySelector<HTMLElement>('.el-select__wrapper') || select);
  const opt = await waitFor(() => byText('.el-select-dropdown__item', label), `下拉项「${label}」`);
  await click(opt);
}

const sel = () => ds.selectedField.value;

export const catalog = {
  'tree.addGroup': {
    title: (p) => `新建分组「${p.name}」`,
    check: () => (all('.column-page__sidebar').length ? null : '当前不在栏目配置页'),
    run: async (p) => {
      await openAddMenu();
      await click(await addMenu('添加分组'));
      const box = await waitFor(() => all('.el-message-box')[0], '分组名称弹窗');
      await type(box.querySelector('input')!, p.name, { blur: false });
      await click(byText('button', '确定', box)!);
    },
    done: (p) => Boolean(byText('.column-page__tree-node', p.name)) && !all('.el-message-box').length,
    undo: 'server',
  } as ActionDef<{ name: string }>,

  'tree.newForm': {
    title: (p) => (p.flow ? '新建流程表单' : '新建表单'),
    check: () => (all('.column-page__sidebar').length ? null : '当前不在栏目配置页'),
    run: async (p) => {
      await openAddMenu();
      await click(await addMenu(p.flow ? '新建流程表单' : '新建表单'));
    },
    done: () => all('.form-designer .palette-item-base').length > 0,
    undo: 'server',
  } as ActionDef<{ flow?: boolean }>,

  'form.rename': {
    title: (p) => `表单改名「${p.name}」`,
    check: inDesigner,
    run: async (p) => {
      await click(all('.designer-header__title')[0]!);
      const input = await waitFor(
        () => document.querySelector<HTMLInputElement>('.designer-header__name input'),
        '名称输入框',
      );
      await type(input, p.name);
    },
    done: (p) => ds.state.formSchema.title === p.name && text(all('.designer-header__title')[0]!) === p.name,
    undo: 'server',
  } as ActionDef<{ name: string }>,

  'field.add': {
    title: (p) => `拖入${FIELD_TYPE_LABEL_MAP[p.type]}`,
    check: inDesigner,
    run: async (p) => {
      before = new Set(flat().map((f) => f.id));
      const tile = all('.palette-item-base').find((e) => text(e) === FIELD_TYPE_LABEL_MAP[p.type]);
      if (!tile) throw new ActionError(`组件库里没有「${FIELD_TYPE_LABEL_MAP[p.type]}」`);
      const wrap = document.querySelector<HTMLElement>('.designer-canvas-wrap')!;
      if (p.into || p.before) {
        fieldEl(fieldByLabel((p.into || p.before)!).id)?.scrollIntoView({ block: 'center' });
        const track2 = p.into
          ? fieldEl(fieldByLabel(p.into).id)?.querySelector<HTMLElement>('.subform-runtime-track')
          : null;
        if (track2) track2.scrollLeft = track2.scrollWidth;
      } else wrap.scrollTop = wrap.scrollHeight;
      await drag(tile, dropPoint(p), { mode: p.mode });
    },
    done: (p) => {
      const added = flat().filter((f) => !before.has(f.id));
      if (added.length !== 1 || added[0]!.type !== p.type) return false;
      if (p.into && !fieldByLabel(p.into).children.some((c) => c.id === added[0]!.id)) return false;
      lastAdded = added[0]!.id;
      return Boolean(fieldEl(lastAdded)) && ds.selectedWidgetId.value === lastAdded;
    },
    undo: 'snapshot',
  } as ActionDef<{ type: FieldType; into?: string; before?: string; mode?: DragMode }>,

  'field.select': {
    title: (p) => `选中「${p.field}」`,
    check: inDesigner,
    run: async (p) => {
      const el = fieldEl(fieldByLabel(p.field).id)!;
      await click(el.querySelector<HTMLElement>('.canvas-field__label') || el);
    },
    done: (p) => sel()?.label === p.field,
    undo: 'none',
  } as ActionDef<{ field: string }>,

  'field.setLabel': {
    title: (p) => `改名「${p.value}」`,
    check: () => inDesigner() || (sel() ? null : '没有选中字段'),
    run: (p) => typeInto(propRow('字段标题'), p.value, '字段标题'),
    done: (p) => sel()?.label === p.value,
    undo: 'snapshot',
  } as ActionDef<{ value: string }>,

  'field.setPlaceholder': {
    title: () => '改占位提示',
    check: () => (sel() ? null : '没有选中字段'),
    run: (p) => typeInto(propRow('占位提示'), p.value, '占位提示'),
    done: (p) => sel()?.specialSettings.placeholder === p.value,
    undo: 'snapshot',
  } as ActionDef<{ value: string }>,

  'field.setSwitch': {
    title: (p) => `${p.on ? '打开' : '关闭'}${p.name}`,
    check: () => (sel() ? null : '没有选中字段'),
    run: async (p) => {
      const key = ({ 必填: 'required', 可见: 'visible', 只读: 'readonly' } as const)[p.name];
      if (sel()![key] === p.on) return;
      const sw = propRow(p.name)?.querySelector<HTMLElement>('.el-switch');
      if (!sw) throw new ActionError(`该字段没有「${p.name}」开关`);
      await click(sw);
    },
    done: (p) => sel()![({ 必填: 'required', 可见: 'visible', 只读: 'readonly' } as const)[p.name]] === p.on,
    undo: 'snapshot',
  } as ActionDef<{ name: '必填' | '可见' | '只读'; on: boolean }>,

  'field.setSpan': {
    title: (p) => `宽度 ${p.value}`,
    check: () => (sel() ? null : '没有选中字段'),
    run: async (p) => {
      const item = byText('.el-segmented__item', p.value === 'full' ? '整行' : p.value, propRow('布局宽度') || document);
      if (!item) throw new ActionError('该字段不能改宽度');
      await click(item);
    },
    done: (p) => sel()?.span === p.value,
    undo: 'snapshot',
  } as ActionDef<{ value: string }>,

  'field.setOptions': {
    title: () => '批量写选项',
    check: () => (sel()?.specialSettings.options ? null : '该字段没有选项'),
    run: async (p) => {
      await click(byText('.choice-special__actions button', '批量编辑')!);
      const dlg = await waitFor(() => all('.el-dialog').find((d) => text(d).startsWith('批量编辑选项')), '批量编辑弹窗');
      await type(dlg.querySelector('textarea')!, p.options.join('\n'));
      await click(byText('button', '确定', dlg)!);
      await waitFor(() => !all('.el-dialog').length, '弹窗关闭');
    },
    done: (p) =>
      (sel()!.specialSettings.options as { label: string }[]).map((o) => o.label).join('|') === p.options.join('|'),
    undo: 'snapshot',
  } as ActionDef<{ options: string[] }>,

  'field.setDefaultOption': {
    title: (p) => `默认值「${p.value}」`,
    check: () => (sel() ? null : '没有选中字段'),
    run: async (p) => {
      const s = all('.prop-default-value .el-select')[1];
      if (!s) throw new ActionError('没有默认值下拉');
      await pickOption(s, p.value);
    },
    done: (p) => {
      const o = (sel()!.specialSettings.options as { label: string; value?: string }[]).find((x) => x.label === p.value);
      return sel()!.specialSettings.defaultValue === (o?.value || o?.label);
    },
    undo: 'snapshot',
  } as ActionDef<{ value: string }>,

  'field.setFormula': {
    title: () => '设置公式',
    check: () => (sel() ? null : '没有选中字段'),
    run: async (p) => {
      const mode = all('.prop-default-value .el-select')[0]!;
      if (sel()!.specialSettings.defaultMode !== 'formula') await pickOption(mode, '公式编辑');
      await click(await waitFor(() => byText('.prop-default-value__action-btn', '公式编辑'), '公式编辑按钮'));
      const dlg = await waitFor(() => all('.el-dialog.formula-dialog')[0], '公式弹窗');
      await type(dlg.querySelector('textarea.formula-textarea')!, p.formula);
      await click(byText('button', '确定', dlg)!);
      await waitFor(() => !all('.el-dialog').length, '弹窗关闭');
    },
    done: (p) => sel()!.specialSettings.defaultFormulaText === p.formula,
    undo: 'snapshot',
  } as ActionDef<{ formula: string }>,

  'field.setRelation': {
    title: () => '设置关联显示',
    check: () => (sel() ? null : '没有选中字段'),
    run: async (p) => {
      await click(all('.prop-relation .el-cascader')[0]!);
      await click(await waitFor(() => byText('.el-cascader-node', p.radio), `级联「${p.radio}」`));
      await click(await waitFor(() => all('.el-cascader-menu').length > 1 && byText('.el-cascader-node', p.option), `级联「${p.option}」`));
    },
    done: () => sel()?.relationConfig?.enabled === true,
    undo: 'snapshot',
  } as ActionDef<{ radio: string; option: string }>,

  'field.move': {
    title: (p) => `把「${p.field}」排到「${p.before}」前`,
    check: inDesigner,
    run: async (p) => {
      const el = fieldEl(fieldByLabel(p.field).id)!;
      const handle = el.querySelector<HTMLElement>('.drag-handle')!;
      await drag(handle, dropPoint({ before: p.before }));
    },
    done: (p) => {
      const ids = ds.state.fields.map((f) => f.label);
      return ids.indexOf(p.field) === ids.indexOf(p.before) - 1;
    },
    undo: 'snapshot',
  } as ActionDef<{ field: string; before: string }>,

  'field.remove': {
    title: (p) => `删除「${p.field}」`,
    check: inDesigner,
    run: async (p) => {
      before = new Set(flat().map((f) => f.id));
      lastAdded = fieldByLabel(p.field).id;
      await click(fieldEl(lastAdded)!.querySelector<HTMLElement>('.canvas-field__action-btn--danger')!);
    },
    done: () => !flat().some((f) => f.id === lastAdded),
    undo: 'snapshot',
  } as ActionDef<{ field: string }>,

  'form.save': {
    title: () => '保存表单',
    check: inDesigner,
    run: async () => {
      saveBase = track.saves;
      const btn = all('.form-designer header .el-button--primary').find((b) => text(b).startsWith('保存'));
      await click(btn!);
    },
    // 保存成功后设计器会自己关掉并回到栏目页
    done: () => track.saves > saveBase && !all('.form-designer .palette-item-base').length,
    undo: 'server',
  } as ActionDef<Record<string, never>>,

  'form.publish': {
    title: (p) => `发布（${p.scope}）`,
    check: () => (all('.column-page__toolbar').length ? null : '当前不在栏目配置页'),
    run: async (p) => {
      await click(byText('.column-page__toolbar button', '发布表单')!);
      const dlg = await waitFor(() => all('.cube-column-publish-dialog-root')[0], '发布弹窗');
      await waitFor(() => !all('.el-loading-mask', dlg).length, '发布弹窗加载');
      await pickOption(dlg.querySelector<HTMLElement>('.publish-internal__data-scope-select')!, p.scope);
      await click(byText('button', '发布', dlg.querySelector('.standard-dialog__footer')!)!);
    },
    done: () => !all('.cube-column-publish-dialog-root').length,
    undo: 'server',
  } as ActionDef<{ scope: string }>,
};

export type ActionName = keyof typeof catalog;

export interface StepResult {
  name: string;
  title: string;
  ok: boolean;
  ms: number;
  error?: string;
}

const history: { title: string; snap: string }[] = [];
export const log: StepResult[] = [];

const snapshot = () => JSON.stringify({ form: toRaw(ds.state.formSchema), fields: toRaw(ds.state.fields), sel: ds.selectedWidgetId.value });

/** 唯一入口：前置检查 → 记快照 → 动手 → 读状态确认 */
export async function perform(name: ActionName, params: unknown = {}): Promise<StepResult> {
  const def = catalog[name] as ActionDef<unknown> | undefined;
  const t0 = performance.now();
  const r: StepResult = { name, title: String(name), ok: false, ms: 0 };
  try {
    if (!def) throw new ActionError(`清单里没有动作「${name}」`);
    r.title = def.title(params);
    checkpoint();
    const bad = def.check?.(params);
    if (bad) throw new ActionError(`前置检查不通过：${bad}`);
    setNote(r.title);
    const snap = def.undo === 'snapshot' ? snapshot() : '';
    await def.run(params);
    await waitFor(() => def.done(params), `「${r.title}」生效`, 3000);
    if (snap) history.push({ title: r.title, snap });
    if (def.undo === 'server') history.length = 0;
    r.ok = true;
  } catch (e) {
    r.error = (e as Error).message;
  }
  r.ms = Math.round(performance.now() - t0);
  setNote('');
  log.push(r);
  return r;
}

/** mode=naive 直接整体换对象；mode=safe 先清空画布再写回，逼画布重建本地列表 */
export async function undo(mode: 'naive' | 'safe' = 'safe'): Promise<string | null> {
  const last = history.pop();
  if (!last) return null;
  const s = JSON.parse(last.snap) as { form: object; fields: FieldSchema[]; sel: string };
  if (mode === 'safe') {
    ds.state.fields = [];
    await nextTick();
  }
  Object.assign(ds.state.formSchema, s.form);
  ds.state.fields = s.fields;
  ds.selectedWidgetId.value = s.sel;
  await nextTick();
  return last.title;
}
export const undoDepth = () => history.length;
export { ds };

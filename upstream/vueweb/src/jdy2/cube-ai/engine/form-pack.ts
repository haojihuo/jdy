/* eslint-disable no-await-in-loop -- 鼠标动作本来就要一步一步来 */
/**
 * 栏目树和表单设计器的动作库。
 *
 * 每个动作都是「朝目标靠拢」：先看现状，已经是了就跳过，所以打断、重试、刷新后都能原样再来一遍。
 * 改动全部由界面完成；这里只读设计器状态，用来确认「做成了没有」。唯一直接写状态的是撤销。
 * 人改过、删掉的以人为准，回执写 taken_over，不覆盖、不加回来。
 */
import { nextTick, toRaw } from 'vue';
import { router } from '@/router';
import { jdy2ReadDefinitionBase } from '@/service/api/form-designer';
import { useDesignerState } from '@/views/form-designer/composables/use-designer-state';
import { FIELD_TYPE_LABEL_MAP, type FieldSchema, type FieldType } from '@/views/form-designer/types/schema';
import { find, setValue, textOf, visible } from './hand';
import { type ActionPack, type CubeStep, type StepContext, StepError, type StepOutcome, TakenOver, type WriteResult } from './types';

const ds = useDesignerState();
const PAGE = '/basic-settings/cube-system';

const mark = (name: string) => `[data-ai="${name}"]`;
const attr = (name: string, value: string | number) => `[data-ai-${name}="${CSS.escape(String(value))}"]`;

// ---------- 读现状 ----------

export function flat(list: FieldSchema[] = ds.state.fields): FieldSchema[] {
  return list.flatMap((f) => [f, ...flat(f.children || [])]);
}

const designer = () => find('[data-ai-designer]');
const openColumn = (): number => Number(designer()?.dataset.aiDesigner || 0);
/** 读完已有内容才算真的打开了 */
const designerReady = () => designer() && find('[data-ai-palette]') && ds.savedSchemaText.value !== '';
const onColumnPage = () => find(mark('tree.add'));
const nodeEl = (id: string | number) => find(attr('column', id));

/** 画布内容，不含选中了谁、表单叫什么 */
export function fingerprint(): string {
  return designer() ? JSON.stringify({ form: { ...toRaw(ds.state.formSchema), title: '' }, fields: ds.state.fields }) : '';
}

/** 重排用的画布现状，格式见 product/37 第 6.13 节第 4 条 */
function current() {
  return {
    title: ds.state.formSchema.title,
    fields: flat().map((f) => ({
      id: f.id,
      label: f.label,
      type: f.type,
      required: f.required,
      visible: f.visible,
      readonly: f.readonly,
      span: f.span,
      description: f.description,
      placeholder: f.specialSettings.placeholder,
      formula: f.specialSettings.defaultFormulaText,
      ...(Array.isArray(f.specialSettings.options) ? { options: labels(f).map((o) => o.label) } : {}),
      parent: ds.locateField(f.id, ds.state.fields)?.parent?.id ?? null,
    })),
  };
}

function need(): void {
  if (!designer()) throw new StepError('PRECHECK', '表单设计器没有打开', true);
}

const key = (ctx: StepContext, code: string) => `${ctx.batch.target.key}.${code}`;

/** 代号 → 画布上的字段。登记过但找不到 = 被人删了；没登记过就按标题兜底 */
function fieldOf(ctx: StepContext, code: string): FieldSchema {
  const id = ctx.refs[key(ctx, code)];
  const plan = ctx.batch.fields?.[code];
  if (id) {
    const hit = flat().find((f) => f.id === id);
    if (hit) return hit;
    ctx.refs[key(ctx, code)] = null;
  }
  if (id !== undefined) throw new TakenOver(`「${plan?.label ?? '这个字段'}」被拿掉了，我就不加回来了`);
  const same = plan ? flat().filter((f) => f.label === plan.label && f.type === plan.type) : [];
  if (same.length === 1) {
    ctx.refs[key(ctx, code)] = same[0]!.id;
    return same[0]!;
  }
  throw new StepError('TARGET_NOT_FOUND', `画布上没找到「${plan?.label ?? code}」`);
}

// ---------- 以人为准 ----------

const writtenKey = (f: FieldSchema, facet: string) => `${f.id}.${facet}`;

/** 现在的值既不是出厂的，也不是 AI 写的，那就是人改的 */
function guardHuman(ctx: StepContext, f: FieldSchema, facet: string, now: unknown, factory: unknown[], what: string): void {
  const text = JSON.stringify(now ?? null);
  const mine = ctx.written[writtenKey(f, facet)];
  if (mine === undefined ? factory.some((v) => JSON.stringify(v ?? null) === text) : mine === text) return;
  throw new TakenOver(`${what}你改过，按你的来`);
}

function wrote(ctx: StepContext, f: FieldSchema, facet: string, value: unknown): StepOutcome {
  const k = writtenKey(f, facet);
  ctx.written[k] = JSON.stringify(value ?? null);
  return { status: 'done', written: { [k]: ctx.written[k] } };
}

const same = (a: unknown, b: unknown) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);
const SKIP: StepOutcome = { status: 'skipped' };

// ---------- 界面小动作 ----------

/** 上一次被打断时 AI 自己打开的弹窗还开着：像人一样点掉。不是 AI 开的不碰 */
let ownDialog = false;

const dialogs = () => Array.from(document.querySelectorAll<HTMLElement>('.el-dialog, .el-message-box')).filter(visible);

async function closeOwnDialogs(ctx: StepContext): Promise<void> {
  for (let i = 0; ownDialog && dialogs().length && i < 4; i += 1) {
    const top = dialogs().at(-1)!;
    const btn = Array.from(top.querySelectorAll<HTMLElement>('button')).find((b) => ['取消', '关闭', '完成'].includes(textOf(b)));
    if (!btn) break;
    await ctx.hand.click(btn);
    await ctx.hand.waitFor(() => !visible(top), '弹窗关上');
  }
  ownDialog = false;
  // 刚关上的弹窗还有一小段收起动画，等它走完；真开着的等不掉
  for (let i = 0; dialogs().length && i < 12; i += 1) await ctx.hand.sleep(60);
  if (dialogs().length) throw new StepError('BLOCKED', '有个弹窗开着，先处理完它我再接着搭', true);
}

/** 打开一个 AI 自己用的弹窗，用完必须已经关上 */
async function inDialog(ctx: StepContext, open: HTMLElement | null, what: string, work: (box: HTMLElement) => Promise<void>): Promise<void> {
  if (!open) throw new StepError('TARGET_NOT_FOUND', `页面上没找到${what}`, true);
  ownDialog = true;
  await ctx.hand.click(open);
  const box = await ctx.hand.waitFor(() => dialogs().at(-1), what, 12000);
  await work(box);
  await ctx.hand.waitFor(() => !visible(box), `${what}关上`);
  ownDialog = false;
}

const button = (box: ParentNode, label: string): HTMLElement => {
  const b = Array.from(box.querySelectorAll<HTMLElement>('button')).find((x) => visible(x) && textOf(x).includes(label));
  if (!b) throw new StepError('TARGET_NOT_FOUND', `没找到「${label}」按钮`, true);
  return b;
};

/** 下拉选一项。几个下拉会同时留在页面上，只认这个框自己的那一个 */
async function choose(ctx: StepContext, box: HTMLElement | null, match: (text: string) => boolean, what: string): Promise<void> {
  const trigger = box?.matches('.el-select__wrapper') ? box : box?.querySelector<HTMLElement>('.el-select__wrapper');
  const combo = trigger?.querySelector<HTMLElement>('[role="combobox"]');
  if (!trigger || !combo) throw new StepError('TARGET_NOT_FOUND', `页面上没找到${what}`, true);
  const list = () => document.getElementById(combo.getAttribute('aria-controls') ?? '');
  const open = () => combo.getAttribute('aria-expanded') === 'true' && visible(list());
  if (!open()) await ctx.hand.click(trigger);
  await ctx.hand.waitFor(open, `${what}的选项`);
  const option = await ctx.hand.waitFor(
    () => Array.from(list()?.querySelectorAll<HTMLElement>('[role="option"]') ?? []).find((o) => visible(o) && match(textOf(o))),
    `${what}里要选的那一项`,
  );
  await ctx.hand.click(option);
  await ctx.hand.waitFor(() => !visible(list()), `${what}收起`);
}

const propRow = (label: string): HTMLElement | null => find(`.component-properties-panel ${attr('prop', label)}`);

/** 先选中字段，右侧才会出现它的设置 */
async function select(ctx: StepContext, f: FieldSchema): Promise<void> {
  if (ds.selectedWidgetId.value !== f.id) {
    const el = await ctx.hand.waitFor(
      () => document.querySelector<HTMLElement>(`.designer-canvas ${`[data-field-id="${CSS.escape(f.id)}"]`}`),
      `画布上的「${f.label}」`,
    );
    const label = el.querySelector<HTMLElement>('.canvas-field__label');
    await ctx.hand.click(label && visible(label) ? label : el);
    await ctx.hand.waitFor(() => ds.selectedWidgetId.value === f.id, `选中「${f.label}」`);
  }
  if (!find('.component-properties-panel')) {
    const tab = Array.from(document.querySelectorAll<HTMLElement>('.el-tabs__item')).find((t) => visible(t) && textOf(t) === '组件属性');
    if (tab) await ctx.hand.click(tab);
  }
  await ctx.hand.waitFor(() => find('.component-properties-panel'), '右侧设置');
  await nextTick();
}

async function fill(ctx: StepContext, row: HTMLElement | null, value: string, what: string): Promise<void> {
  const input = row?.querySelector<HTMLInputElement | HTMLTextAreaElement>('input,textarea');
  if (!input) throw new StepError('TARGET_NOT_FOUND', `这个字段没有「${what}」设置`);
  await ctx.hand.type(input, value);
}

// ---------- 写服务端的结果 ----------

const toast = () => textOf(Array.from(document.querySelectorAll('.el-message--warning, .el-message--error')).filter(visible).at(-1));

export function explain(r: WriteResult | null, what: string): StepError | null {
  if (!r) return new StepError('INVALID', toast() || `${what}没有通过检查，没有保存`);
  const { status, body } = r;
  if (status >= 200 && status < 300) return null;
  const message = typeof body?.message === 'string' ? body.message : '';
  const code = typeof body?.code === 'string' ? body.code : '';
  if (code === 'CUBE_LEASE_LOST') return new StepError(code, '这个系统换到别处在搭了，我先停手');
  if (status === 0 || status >= 500) return new StepError('NETWORK', status ? '服务器刚才没有回应，这一步不确定成没成' : '网络断了，这一步不确定成没成', true);
  if (status === 409) return new StepError('CONFLICT', message || '这张表单刚被别人改过');
  if (status === 401) return new StepError('FORBIDDEN', '登录过期了，请重新登录');
  if (status === 403 || status === 423) return new StepError('FORBIDDEN', message || '你没有权限做这一步');
  return new StepError('INVALID', message || `${what}没有通过检查`);
}

function expectSaved(r: WriteResult | null, what: string): WriteResult {
  const bad = explain(r, what);
  if (bad) throw bad;
  return r!;
}

// ---------- 换页 ----------

/** 离开设计器回栏目页。discard：画布上没保存的是 AI 自己搭的，可以丢 */
async function leaveDesigner(ctx: StepContext, discard = false): Promise<void> {
  if (!designer()) return;
  await closeOwnDialogs(ctx);
  if (ds.hasUnsavedChanges.value && !discard) {
    throw new StepError('BLOCKED', '打开着的表单还有没保存的修改，先保存或放弃它，我再接着搭', true);
  }
  const back = find(`[data-ai-designer] ${mark('designer.back')}`);
  if (!back) throw new StepError('TARGET_NOT_FOUND', '没找到「返回栏目配置」', true);
  await ctx.hand.click(back);
  await ctx.hand.waitFor(() => !designer() || dialogs().length, '回到栏目页');
  if (dialogs().length) {
    await ctx.hand.click(button(dialogs().at(-1)!, '继续离开'));
    await ctx.hand.waitFor(() => !designer(), '回到栏目页');
  }
}

/** 重新进一次这个系统，让栏目树和服务器一致 */
async function reenter(ctx: StepContext, nodeId = ''): Promise<void> {
  await ctx.push(PAGE);
  await ctx.hand.sleep(120);
  await ctx.push(`${PAGE}?systemAppId=${ctx.systemAppId}${nodeId ? `&nodeId=${nodeId}` : ''}`);
  await ctx.hand.waitFor(onColumnPage, '栏目页', 15000);
  await ctx.hand.waitFor(() => !find('.column-page__tree-wrap .el-loading-mask'), '栏目读取', 15000);
}

async function toColumnPage(ctx: StepContext): Promise<void> {
  if (designer()) await leaveDesigner(ctx);
  const here = find('[data-ai-system]')?.dataset.aiSystem === String(ctx.systemAppId);
  if (!here || !onColumnPage()) await reenter(ctx);
  await closeOwnDialogs(ctx);
}

async function menuItem(ctx: StepContext, opener: HTMLElement, item: string, what: string): Promise<void> {
  const get = () => find(`.el-dropdown-menu ${mark(item)}`);
  if (!get()) await ctx.hand.click(opener);
  await ctx.hand.click(await ctx.hand.waitFor(get, `菜单「${what}」`));
}

const isPost = (method: string, path: string) => method === 'POST' && /\/system-apps\/\d+\/columns$/.test(path);
const isRename = (method: string, path: string) => method === 'PUT' && /\/columns\/\d+\/name$/.test(path);
const isSave = (method: string, path: string) => method === 'POST' && path.endsWith('/forms/designer/definitions');

// ---------- 动作 ----------

type Action = { keys: string[]; canvas?: boolean; run: (ctx: StepContext, p: any, step: CubeStep) => Promise<StepOutcome> };

async function addGroup(ctx: StepContext, p: { name: string }): Promise<StepOutcome> {
  await toColumnPage(ctx);
  const code = ctx.batch.target.key;
  const groups = () => Array.from(document.querySelectorAll<HTMLElement>('[data-ai-column][data-ai-kind="group"]')).filter((n) => textOf(n) === p.name);
  if (groups().length) {
    const id = groups()[0]!.dataset.aiColumn!;
    ctx.refs[code] = id;
    return { status: 'skipped', refs: { [code]: Number(id) }, observed: { column_id: Number(id) } };
  }
  ownDialog = true;
  await menuItem(ctx, onColumnPage()!, 'tree.add-group', '添加分组');
  const box = await ctx.hand.waitFor(() => find('.el-message-box'), '填名称的弹窗');
  await ctx.hand.type(box.querySelector('input')!, p.name, { blur: false });
  const res = expectSaved(await ctx.write(null, isPost, () => ctx.hand.click(button(box, '确定'))), '新建分组');
  ownDialog = false;
  const id = Number(res.body?.id);
  await ctx.hand.waitFor(() => nodeEl(id), `左边出现「${p.name}」`);
  ctx.refs[code] = String(id);
  return { status: 'done', refs: { [code]: id }, observed: { column_id: id } };
}

async function newForm(ctx: StepContext, p: { flow: boolean; group?: string }): Promise<StepOutcome> {
  await toColumnPage(ctx);
  let opener = onColumnPage()!;
  if (p.group) {
    const id = ctx.refs[p.group];
    if (id === null) throw new TakenOver('放它的分组被删掉了');
    if (!id) throw new StepError('TARGET_NOT_FOUND', '没找到要放进去的分组');
    if (!nodeEl(id)) await reenter(ctx);
    const row = nodeEl(id);
    if (!row) throw new StepError('TARGET_NOT_FOUND', '要放进去的分组不见了，可能被删掉了');
    const menu = row.querySelector<HTMLElement>(mark('tree.row-menu'));
    if (!menu) throw new StepError('TARGET_NOT_FOUND', '分组上没找到菜单按钮', true);
    // 这个按钮平时要鼠标悬着才显示，假鼠标触发不了，替它亮出来
    menu.style.opacity = '1';
    opener = menu;
  }
  const item = `${p.group ? 'tree.group' : 'tree'}.${p.flow ? 'new-flow-form' : 'new-form'}`;
  const label = p.flow ? '新建流程表单' : '新建表单';
  // 先把菜单打开、看准要点的那一项，再去领凭证
  const get = () => find(`.el-dropdown-menu ${mark(item)}`);
  try {
    if (!get()) await ctx.hand.click(opener);
    const target = await ctx.hand.waitFor(get, `菜单「${label}」`);
    const res = expectSaved(await ctx.write(null, isPost, () => ctx.hand.click(target)), label);
    const id = Number(res.body?.id);
    const code = ctx.batch.target.key;
    ctx.refs[code] = String(id);
    await ctx.hand.waitFor(() => openColumn() === id && designerReady(), '表单设计器', 15000);
    return { status: 'done', refs: { [code]: id }, observed: { column_id: id } };
  } finally {
    if (p.group) opener.style.opacity = '';
  }
}

async function openForm(ctx: StepContext, p: { column_id: number }): Promise<StepOutcome> {
  ctx.refs[ctx.batch.target.key] = String(p.column_id);
  if (openColumn() === Number(p.column_id)) {
    await ctx.hand.waitFor(designerReady, '表单设计器', 15000);
    return SKIP;
  }
  await toColumnPage(ctx);
  if (!nodeEl(p.column_id)) await reenter(ctx, String(p.column_id));
  const node = nodeEl(p.column_id);
  if (!node) throw new StepError('TARGET_NOT_FOUND', '这张表单在左边找不到了，可能被删掉了');
  await ctx.hand.click(node);
  const edit = await ctx.hand.waitFor(
    () => {
      const b = find(mark('column.edit'));
      return b && !b.classList.contains('is-disabled') && node.closest('.el-tree-node.is-current') ? b : null;
    },
    '「编辑」按钮',
  );
  await ctx.hand.click(edit);
  await ctx.hand.waitFor(() => openColumn() === Number(p.column_id) && designerReady(), '表单设计器', 15000);
  return { status: 'done', observed: { column_id: p.column_id } };
}

async function rename(ctx: StepContext, p: { name: string }): Promise<StepOutcome> {
  const title = () => find(`[data-ai-designer] ${mark('designer.title')}`);
  if (ds.state.formSchema.title === p.name && textOf(title()) === p.name) return SKIP;
  const box = () => document.querySelector<HTMLInputElement>('[data-ai-designer] .designer-header__name input');
  const t = title();
  // 上次点开名称就被打断的话，输入框还开着，接着用
  const opened = box();
  if (!t && !opened) throw new StepError('TARGET_NOT_FOUND', '没找到表单名称', true);
  const old = t ? textOf(t) : opened!.value.trim() || ds.state.formSchema.title;
  const k = `${openColumn()}.name`;
  if (ctx.written[k] !== undefined ? ctx.written[k] !== old : !/^未命名/.test(old) && old !== ctx.batch.target.name) {
    throw new TakenOver(`表单名称你改成了「${old}」，按你的来`);
  }
  if (t) await ctx.hand.click(t);
  const input = await ctx.hand.waitFor(box, '名称输入框');
  // 字打完了、还没拿到凭证时人点了别处，输入框一离开就会按人的名义存下 AI 起的名字：先换回原来的
  const release = ctx.onHalt(() => {
    if (input.isConnected && input.value === p.name) setValue(input, ds.state.formSchema.title);
  });
  try {
    await ctx.hand.type(input, p.name, { blur: false });
    // 离开输入框那一下才会写服务端
    expectSaved(await ctx.write(null, isRename, async () => input.blur()), '改名');
  } finally {
    release();
  }
  await ctx.hand.waitFor(() => textOf(title()) === p.name, '新名称');
  ctx.written[k] = p.name;
  return { status: 'done', written: { [k]: p.name } };
}

/** 子表横向滚动的那一层；没有就是它自己 */
function sideScroller(row: HTMLElement): HTMLElement {
  for (let n: HTMLElement | null = row; n && !n.matches('.designer-canvas-wrap'); n = n.parentElement) {
    if (n.scrollWidth > n.clientWidth + 1 && ['auto', 'scroll'].includes(getComputedStyle(n).overflowX)) return n;
  }
  return row;
}

/** 占位一挤，目标可能被挤到画布看不见的地方；跟着滚过去再量位置 */
function shown(el: Element): DOMRect {
  const wrap = document.querySelector<HTMLElement>('.designer-canvas-wrap')!;
  const w = wrap.getBoundingClientRect();
  const r = el.getBoundingClientRect();
  const mid = r.y + r.height / 2;
  if (mid > w.top + 12 && mid < w.bottom - 12) return r;
  wrap.scrollTop += mid - (w.top + w.height / 2);
  return el.getBoundingClientRect();
}

const GHOST = '[class*="sortable-ghost"]';

/** 某个字段前面那一个（拖拽库藏着的副本不算） */
function previous(before: FieldSchema): Element | null {
  const el = document.querySelector(`.designer-canvas [data-field-id="${CSS.escape(before.id)}"]`);
  let prev = (el?.closest('.subform-cell') ?? el)?.previousElementSibling ?? null;
  while (prev && getComputedStyle(prev).display === 'none') prev = prev.previousElementSibling;
  return prev;
}

/** 紧挨在某个字段前面的占位；没有就是还没排到位 */
function ghostAhead(before: FieldSchema): Element | null {
  const prev = previous(before);
  return prev?.matches(GHOST) ? prev : null;
}

/** 占位进了子表，而且排在最后 */
function ghostLastIn(into: FieldSchema): boolean {
  const row = document.querySelector(`.designer-canvas [data-field-id="${CSS.escape(into.id)}"] .subform-row`);
  let n = row?.querySelector(`:scope > ${GHOST}`)?.nextElementSibling;
  if (n === undefined) return false;
  for (; n; n = n.nextElementSibling) if (n.matches('.subform-cell') && getComputedStyle(n).display !== 'none') return false;
  return true;
}

/** 落点：子表里排最后、某个字段前面、或画布末尾 */
function dropPoint(into: FieldSchema | null, beforeField: FieldSchema | null) {
  const el = (id: string) => document.querySelector<HTMLElement>(`.designer-canvas [data-field-id="${CSS.escape(id)}"]`);
  return () => {
    if (into) {
      const row = el(into.id)?.querySelector<HTMLElement>('.subform-row');
      if (!row) throw new StepError('TARGET_NOT_FOUND', `「${into.label}」里没有可以放的地方`, true);
      const box = shown(row);
      const last = Array.from(row.querySelectorAll<HTMLElement>(':scope > .subform-cell')).filter((c) => !c.classList.contains('subform-sortable-ghost')).at(-1);
      // 子表比画布宽时会横向滚动，落点不能超出看得见的范围
      const edge = Math.min(sideScroller(row).getBoundingClientRect().right, document.querySelector('.designer-canvas-wrap')!.getBoundingClientRect().right) - 10;
      if (!last) return { x: Math.min(box.x + box.width / 2, edge), y: box.y + box.height / 2 };
      const r = last.getBoundingClientRect();
      return { x: Math.min(r.right + 24, box.right - 6, edge), y: r.y + r.height / 2 };
    }
    if (beforeField) {
      const ahead = ghostAhead(beforeField);
      const g = ahead && shown(ahead);
      // 占位已经排在它前面：停在占位上别动。再往它身上靠，拖拽库会把占位换到它后面去
      if (g?.width) return { x: g.x + g.width / 2, y: g.y + g.height / 2 };
      // 拖拽库的规矩：占位排在谁前面，指到谁身上就换到谁后面，反过来也一样。占位排得太靠前，就指前一个
      const prev = previous(beforeField);
      for (let n = prev?.previousElementSibling; prev && n; n = n.previousElementSibling) {
        if (n.matches(GHOST)) {
          const q = shown(prev);
          return { x: q.x + q.width / 2, y: q.y + q.height / 2 };
        }
      }
      const r = shown(el(beforeField.id)!);
      return { x: r.x + 12, y: r.y + r.height / 2 };
    }
    const wrap = document.querySelector<HTMLElement>('.designer-canvas-wrap')!.getBoundingClientRect();
    const last = Array.from(document.querySelectorAll<HTMLElement>('.designer-canvas > .canvas-field')).at(-1)?.getBoundingClientRect();
    // 空画布正中盖着一张引导卡片，会接住鼠标，所以放左上
    if (!last) return { x: wrap.x + 120, y: wrap.y + 60 };
    return { x: last.x + 60, y: Math.min(last.bottom + 40, wrap.bottom - 36) };
  };
}

async function addField(ctx: StepContext, p: { field: string; type: FieldType; into?: string; before?: string }): Promise<StepOutcome> {
  const k = key(ctx, p.field);
  const had = ctx.refs[k];
  if (had && flat().some((f) => f.id === had)) return { status: 'skipped', refs: { [p.field]: had } };
  if (had !== undefined) {
    ctx.refs[k] = null;
    throw new TakenOver(`「${ctx.batch.fields?.[p.field]?.label ?? '这个字段'}」被拿掉了，我就不加回来了`);
  }
  const label = FIELD_TYPE_LABEL_MAP[p.type];
  if (!label) throw new StepError('UNSUPPORTED', '没有这种控件');
  const into = p.into ? fieldOf(ctx, p.into) : null;
  const beforeField = p.before ? fieldOf(ctx, p.before) : null;

  let tile = find(attr('palette', p.type));
  if (!tile) {
    const tab = Array.from(document.querySelectorAll<HTMLElement>('.left-tabs .el-tabs__item')).find((t) => textOf(t) === '组件库');
    if (tab && !tab.classList.contains('is-active')) await ctx.hand.click(tab);
    const search = document.querySelector<HTMLInputElement>('.palette-search-input input');
    if (search?.value) await ctx.hand.type(search, '');
    tile = await ctx.hand.waitFor(() => find(attr('palette', p.type)), `组件库里的「${label}」`);
  }
  const old = new Set(flat().map((f) => f.id));
  const fresh = () => flat().filter((f) => !old.has(f.id));
  const count = flat().length;

  const end = !into && !beforeField;
  /** 恰好多了一个、类型对、位置对 */
  const placed = (): FieldSchema | null => {
    const f = fresh()[0];
    if (!f || flat().length !== count + 1 || f.type !== p.type) return null;
    const parent = ds.locateField(f.id, ds.state.fields)?.parent ?? null;
    if ((parent?.id ?? null) !== (into?.id ?? (beforeField && ds.locateField(beforeField.id, ds.state.fields)?.parent?.id) ?? null)) return null;
    const list = parent?.children ?? ds.state.fields;
    const at = list.findIndex((x) => x.id === f.id);
    return (beforeField ? list[at + 1]?.id === beforeField.id : at === list.length - 1) ? f : null;
  };
  const landed = (ms: number) =>
    ctx.hand.waitFor(placed, '新字段', ms).catch((e) => {
      if (!(e instanceof StepError)) throw e;
      return null;
    });

  let f: FieldSchema | null = null;
  // 连放、不放动画、放在末尾：用设计器自带的「点一下就添加」。其余走拖拽，没放准就退回再拖一次
  for (let i = 0; !f && i < 2 && !(end && ctx.brisk()); i += 1) {
    const clean = fingerprint();
    const picked = ds.selectedWidgetId.value;
    const target = (into ?? beforeField)?.id;
    if (target) {
      const el = document.querySelector<HTMLElement>(`.designer-canvas [data-field-id="${CSS.escape(target)}"]`);
      el?.scrollIntoView({ block: 'center', behavior: 'instant' as ScrollBehavior });
      const row = into ? el?.querySelector<HTMLElement>('.subform-row') : null;
      if (row) sideScroller(row).scrollLeft = 1e6;
    } else {
      const wrap = document.querySelector<HTMLElement>('.designer-canvas-wrap');
      if (wrap) wrap.scrollTop = wrap.scrollHeight;
    }
    await ctx.hand.drag(tile, dropPoint(into, beforeField), beforeField ? () => Boolean(ghostAhead(beforeField)) : into ? () => ghostLastIn(into) : undefined);
    f = await landed(i ? 1500 : 700);
    if (!f) {
      // 设计器自己说了不收，就别再试
      const why = toast();
      if (why) throw new StepError('INVALID', why);
      if (fingerprint() !== clean) await restore(clean, picked);
      if (end) break;
    }
  }
  if (!f && end) {
    await ctx.hand.click(tile);
    f = await landed(2000);
  }
  if (!f) throw fresh().length ? new StepError('INVALID', toast() || '字段没有放到该放的位置，已退回', true) : new StepError('TIMEOUT', toast() || '字段没有放进去，已退回', true);
  await ctx.hand.waitFor(() => document.querySelector(`.designer-canvas [data-field-id="${CSS.escape(f.id)}"]`), '字段出现在画布上');
  ctx.refs[k] = f.id;
  created.add(f.id);
  return { status: 'done', refs: { [p.field]: f.id } };
}

/** AI 自己加的字段，只有它们能由 AI 删 */
const created = new Set<string>();

function textAction(prop: string, read: (f: FieldSchema) => unknown, factory: (f: FieldSchema) => unknown[]) {
  return async (ctx: StepContext, p: { field: string; value: string }): Promise<StepOutcome> => {
    const f = fieldOf(ctx, p.field);
    const now = read(f) ?? '';
    if (now === p.value) return SKIP;
    guardHuman(ctx, f, prop, now, factory(f), `「${f.label}」的${prop}`);
    await select(ctx, f);
    const row = propRow(prop) ?? (prop === '占位提示' ? find('.choice-special__placeholder') : null);
    await fill(ctx, row, p.value, prop);
    await ctx.hand.waitFor(() => read(f) === p.value, `${prop}生效`, 2000);
    return wrote(ctx, f, prop, p.value);
  };
}

const SWITCHES = { 必填: 'required', 可见: 'visible', 只读: 'readonly' } as const;

async function setSwitch(ctx: StepContext, p: { field: string; name: keyof typeof SWITCHES; on: boolean }): Promise<StepOutcome> {
  const f = fieldOf(ctx, p.field);
  const prop = SWITCHES[p.name];
  if (!prop) throw new StepError('UNSUPPORTED', '没有这个开关');
  if (f[prop] === p.on) return SKIP;
  guardHuman(ctx, f, prop, f[prop], [prop === 'visible'], `「${f.label}」的${p.name}`);
  await select(ctx, f);
  const sw = propRow(p.name)?.querySelector<HTMLElement>('.el-switch');
  if (!sw) throw new StepError('TARGET_NOT_FOUND', `「${f.label}」没有「${p.name}」开关`);
  await ctx.hand.click(sw);
  await ctx.hand.waitFor(() => f[prop] === p.on, `${p.name}生效`, 2000);
  return wrote(ctx, f, prop, p.on);
}

async function setSpan(ctx: StepContext, p: { field: string; value: string }): Promise<StepOutcome> {
  const f = fieldOf(ctx, p.field);
  if (f.span === p.value) return SKIP;
  if (f.spanCustomized && ctx.written[writtenKey(f, 'span')] !== JSON.stringify(f.span)) throw new TakenOver(`「${f.label}」的宽度你改过，按你的来`);
  await select(ctx, f);
  const want = p.value === 'full' ? '整行' : p.value;
  const item = Array.from(propRow('布局宽度')?.querySelectorAll<HTMLElement>('.el-segmented__item') ?? []).find((i) => textOf(i) === want);
  if (!item) throw new StepError('TARGET_NOT_FOUND', `「${f.label}」不能改宽度`);
  await ctx.hand.click(item);
  await ctx.hand.waitFor(() => f.span === p.value, '宽度生效', 2000);
  return wrote(ctx, f, 'span', p.value);
}

const labels = (f: FieldSchema) => (Array.isArray(f.specialSettings.options) ? (f.specialSettings.options as { label: string; value?: string }[]) : []);

async function setOptions(ctx: StepContext, p: { field: string; options: string[] }): Promise<StepOutcome> {
  const f = fieldOf(ctx, p.field);
  if (!Array.isArray(f.specialSettings.options)) throw new StepError('PRECHECK', `「${f.label}」没有选项可填`);
  const now = () => labels(f).map((o) => o.label);
  if (same(now(), p.options)) return SKIP;
  if (ctx.written[writtenKey(f, 'options')] !== undefined || !now().every((o) => /^选项\d+$/.test(o))) {
    guardHuman(ctx, f, 'options', now(), [], `「${f.label}」的选项`);
  }
  await select(ctx, f);
  await inDialog(ctx, find(mark('choice.batch')), '「批量编辑选项」', async (box) => {
    await ctx.hand.type(box.querySelector('textarea')!, p.options.join('\n'));
    await ctx.hand.click(button(box, '确定'));
  });
  await ctx.hand.waitFor(() => same(now(), p.options), '选项生效', 2000);
  return wrote(ctx, f, 'options', p.options);
}

async function setDefaultOption(ctx: StepContext, p: { field: string; value: string }): Promise<StepOutcome> {
  const f = fieldOf(ctx, p.field);
  const o = labels(f).find((x) => x.label === p.value);
  if (!o) throw new StepError('PRECHECK', `「${f.label}」里没有「${p.value}」这个选项`);
  const want = o.value || o.label;
  const now = () => f.specialSettings.defaultValue as unknown;
  const ok = () => now() === want || same(now(), [want]);
  if (ok()) return SKIP;
  guardHuman(ctx, f, 'default', now(), ['', null, []], `「${f.label}」的默认值`);
  await select(ctx, f);
  await choose(ctx, find(mark('default.choice')), (t) => t === p.value, '默认值');
  await ctx.hand.waitFor(ok, '默认值生效', 2000);
  return wrote(ctx, f, 'default', now());
}

async function setFormula(ctx: StepContext, p: { field: string; formula: string }): Promise<StepOutcome> {
  const f = fieldOf(ctx, p.field);
  const now = () => String(f.specialSettings.defaultFormulaText ?? '');
  if (now() === p.formula) return SKIP;
  guardHuman(ctx, f, 'formula', now(), [''], `「${f.label}」的公式`);
  await select(ctx, f);
  if (f.specialSettings.defaultMode !== 'formula') {
    await choose(ctx, find('.prop-default-value__mode'), (t) => t === '公式编辑', '默认值的填法');
  }
  const open = await ctx.hand.waitFor(() => find('.prop-default-value__action-btn'), '「公式编辑」');
  await inDialog(ctx, open, '「公式编辑」', async (box) => {
    const area = await ctx.hand.waitFor(() => box.querySelector<HTMLTextAreaElement>('textarea.formula-textarea'), '公式输入框');
    await ctx.hand.type(area, p.formula);
    await ctx.hand.click(button(box, '确定'));
  });
  await ctx.hand.waitFor(() => now() === p.formula, '公式生效', 2000);
  return wrote(ctx, f, 'formula', p.formula);
}

async function setRelation(ctx: StepContext, p: { field: string; radio: string; option: string }): Promise<StepOutcome> {
  const f = fieldOf(ctx, p.field);
  const radio = fieldOf(ctx, p.radio);
  const o = labels(radio).find((x) => x.label === p.option);
  if (!o) throw new StepError('PRECHECK', `「${radio.label}」里没有「${p.option}」这个选项`);
  const now = () => (f.relationConfig?.enabled ? [f.relationConfig.sourceFieldId, f.relationConfig.value] : null);
  const want = [radio.id, o.value || o.label];
  if (same(now(), want)) return SKIP;
  guardHuman(ctx, f, 'relation', now(), [null], `「${f.label}」的显示条件`);
  await select(ctx, f);
  const box = find('.prop-relation .el-cascader');
  if (!box) throw new StepError('TARGET_NOT_FOUND', '没找到「字段关联」设置', true);
  await ctx.hand.click(box);
  const item = (level: number, text: string) => () => {
    const menus = Array.from(document.querySelectorAll<HTMLElement>('.el-cascader-panel')).filter(visible).at(-1)?.querySelectorAll<HTMLElement>('.el-cascader-menu');
    return Array.from(menus?.[level]?.querySelectorAll<HTMLElement>('.el-cascader-node') ?? []).find((n) => visible(n) && textOf(n) === text);
  };
  await ctx.hand.click(await ctx.hand.waitFor(item(0, radio.label), `「${radio.label}」`));
  await ctx.hand.click(await ctx.hand.waitFor(item(1, p.option), `「${p.option}」`));
  await ctx.hand.waitFor(() => same(now(), want), '显示条件生效', 2000);
  return wrote(ctx, f, 'relation', want);
}

/** 弹窗里按标题勾选要显示的字段 */
async function tickFields(ctx: StepContext, box: HTMLElement, kind: 'process-field' | 'display-field', titles: string[]): Promise<void> {
  for (const title of titles) {
    const row = await ctx.hand.waitFor(() => find(attr(kind, title), box), `「${title}」`, 8000);
    const tick = row.querySelector<HTMLElement>('.el-checkbox')!;
    if (!tick.classList.contains('is-checked')) {
      await ctx.hand.click(tick.querySelector<HTMLElement>('.el-checkbox__inner') ?? tick);
      await ctx.hand.waitFor(() => tick.classList.contains('is-checked'), `勾上「${title}」`, 2000);
    }
  }
}

async function setSource(ctx: StepContext, p: { field: string; form: string; form_name: string; column_id?: number; display: string[] }): Promise<StepOutcome> {
  const f = fieldOf(ctx, p.field);
  const s = f.specialSettings;
  const now = () => [Number(s.sourceColumnId ?? 0), [...((s.selectedDisplayFields as string[]) ?? [])].sort(), [...((s.formDisplayFields as string[]) ?? [])].sort()];
  const display = [...p.display].sort();
  // 来源表可能是上一批搭的：编号由服务器随步骤一起给
  const known = Number(p.column_id ?? ctx.refs[p.form] ?? 0);
  const ok = () => now()[0] !== 0 && (!known || now()[0] === known) && same(now()[1], display) && same(now()[2], display);
  if (ok()) return SKIP;
  const half = ctx.written[writtenKey(f, 'source')] !== undefined || !s.sourceColumnId;
  if (!half || (s.sourceColumnId && known && Number(s.sourceColumnId) !== known)) throw new TakenOver(`「${f.label}」的数据来源你选过了，按你的来`);
  await select(ctx, f);
  if (!s.sourceColumnId) {
    const trigger = find(mark('source.trigger'));
    if (!trigger) throw new StepError('TARGET_NOT_FOUND', '没找到「数据源」', true);
    await ctx.hand.click(trigger);
    const option = await ctx.hand.waitFor(
      () => (known ? find(attr('source', known)) : Array.from(document.querySelectorAll<HTMLElement>('[data-ai-source]')).find((o) => visible(o) && o.dataset.aiSourceName === p.form_name)),
      `数据来源里的「${p.form_name}」`,
      10000,
    );
    await ctx.hand.click(option);
    await ctx.hand.waitFor(() => Number(s.sourceColumnId ?? 0) > 0, '数据来源生效');
    ctx.written[writtenKey(f, 'source')] = 'half';
    await ctx.hand.waitFor(() => !find('.selectdata-special__source-panel'), '来源列表收起');
  }
  if (!same(now()[1], display)) {
    await inDialog(ctx, find(mark('source.process')), '「数据选择过程」', async (box) => {
      if (!box.querySelector('.selectdata-process__display-panel')) await ctx.hand.click(box.querySelector<HTMLElement>(mark('source.columns'))!);
      await tickFields(ctx, box, 'process-field', p.display);
      await ctx.hand.click(button(box, '关闭'));
    });
  }
  if (!same(now()[2], display)) {
    await inDialog(ctx, find(mark('source.form-display')), '「设置显示字段」', async (box) => {
      await tickFields(ctx, box, 'display-field', p.display);
      await ctx.hand.click(button(box, '完成'));
    });
  }
  await ctx.hand.waitFor(ok, '数据来源和显示字段生效', 2000);
  return wrote(ctx, f, 'source', now());
}

async function setFillRules(ctx: StepContext, p: { field: string; rules: { from: string; to: string }[] }): Promise<StepOutcome> {
  const f = fieldOf(ctx, p.field);
  if (!f.specialSettings.sourceColumnId) throw new StepError('PRECHECK', `「${f.label}」还没有选数据来源`);
  const want = p.rules.map((r) => [r.from, fieldOf(ctx, r.to).id]);
  const now = () => ((f.specialSettings.mappingRules as { sourceDisplayPath: string; targetFieldId: string }[]) ?? []).map((r) => [r.sourceDisplayPath, r.targetFieldId]);
  if (same(now(), want)) return SKIP;
  guardHuman(ctx, f, 'fill', now(), [[]], `「${f.label}」的带出规则`);
  await select(ctx, f);
  await inDialog(ctx, find(mark('source.fill')), '「填充规则设置」', async (box) => {
    const rows = () => Array.from(box.querySelectorAll<HTMLElement>('.fill-modal__row'));
    for (let i = 0; i < p.rules.length; i += 1) {
      if (!rows()[i]) {
        await ctx.hand.click(box.querySelector<HTMLElement>('.fill-modal__add')!);
        await ctx.hand.waitFor(() => rows()[i], '新的一条规则');
      }
      const row = rows()[i]!;
      const part = (name: string) => row.querySelector<HTMLElement>(`.fill-modal__${name}`);
      const rule = p.rules[i]!;
      if (textOf(part('source')) !== rule.from) await choose(ctx, part('source'), (t) => t === rule.from, '来源字段');
      if (!part('target')) {
        await choose(ctx, part('mode'), (t) => t === '填充到已有字段', '填到哪里');
        await ctx.hand.waitFor(() => part('target'), '目标字段');
      }
      const to = fieldOf(ctx, rule.to);
      const parent = ds.locateField(to.id, ds.state.fields)?.parent;
      const path = parent?.type === 'subform' ? `${parent.label}.${to.label}` : to.label;
      await choose(ctx, part('target'), (t) => t === path || t === to.label, '目标字段').catch((e) => {
        if (!(e instanceof StepError) || e.code !== 'TIMEOUT') throw e;
        throw new StepError('INVALID', `「${rule.from}」的内容填不进「${to.label}」，两边类型对不上`);
      });
    }
    await ctx.hand.click(button(box, '完成'));
  });
  await ctx.hand.waitFor(() => same(now(), want), '带出规则生效', 2000);
  return wrote(ctx, f, 'fill', want);
}

async function moveField(ctx: StepContext, p: { field: string; before: string }): Promise<StepOutcome> {
  const f = fieldOf(ctx, p.field);
  const target = fieldOf(ctx, p.before);
  const list = () => ds.locateField(f.id, ds.state.fields)?.parent?.children ?? ds.state.fields;
  const ok = () => list().findIndex((x) => x.id === f.id) === list().findIndex((x) => x.id === target.id) - 1;
  if (!list().some((x) => x.id === target.id)) throw new StepError('PRECHECK', '两个字段不在同一个地方，不能这样排');
  if (ok()) return SKIP;
  const el = document.querySelector<HTMLElement>(`.designer-canvas [data-field-id="${CSS.escape(f.id)}"]`);
  const handle = el?.querySelector<HTMLElement>('.drag-handle');
  if (!handle) throw new StepError('TARGET_NOT_FOUND', `画布上没找到「${f.label}」`, true);
  for (let i = 0; i < 2 && !ok(); i += 1) {
    await ctx.hand.drag(handle, dropPoint(null, target), () => Boolean(ghostAhead(target)));
    for (let n = 0; n < 10 && !ok(); n += 1) await ctx.hand.sleep(60);
  }
  await ctx.hand.waitFor(ok, '新的顺序', 1500);
  return { status: 'done' };
}

async function removeField(ctx: StepContext, p: { field: string }): Promise<StepOutcome> {
  const f = fieldOf(ctx, p.field);
  if (!created.has(f.id)) throw new StepError('FORBIDDEN', `「${f.label}」不是我加的，要删的话请你来点`);
  const del = find(`.designer-canvas [data-field-id="${CSS.escape(f.id)}"] ${mark('field.remove')}`);
  if (!del) throw new StepError('TARGET_NOT_FOUND', '没找到删除按钮', true);
  ownDialog = true;
  await ctx.hand.click(del);
  await ctx.hand.waitFor(() => !flat().some((x) => x.id === f.id) || dialogs().length, '字段删除');
  if (dialogs().length) {
    await closeOwnDialogs(ctx);
    throw new StepError('INVALID', `「${f.label}」还有别的字段在用，没有删`);
  }
  ownDialog = false;
  ctx.refs[key(ctx, p.field)] = null;
  return { status: 'done' };
}

async function save(ctx: StepContext): Promise<StepOutcome> {
  const columnId = openColumn();
  const btn = find(mark('designer.save'));
  if (!btn) throw new StepError('TARGET_NOT_FOUND', '没找到「保存」按钮', true);
  if (!flat().length) throw new StepError('PRECHECK', '画布上一个字段也没有，没什么可保存的');
  const base = jdy2ReadDefinitionBase(ctx.systemAppId, columnId);
  const res = expectSaved(await ctx.write(base, isSave, () => ctx.hand.click(btn)), '保存');
  const id = Number(res.body?.id) || null;
  // 保存成功后设计器会自己关掉，回到栏目页
  await ctx.hand.waitFor(() => !designer(), '回到栏目页', 8000).catch((e) => {
    if (!(e instanceof StepError)) throw e;
  });
  return { status: 'done', observed: { column_id: columnId, definition_id: id } };
}

const ACTIONS: Record<string, Action> = {
  'tree.addGroup': { keys: ['name'], run: addGroup },
  'tree.newForm': { keys: ['flow', 'group'], run: newForm },
  'tree.openForm': { keys: ['column_id'], run: openForm },
  'form.rename': { keys: ['name'], run: rename },
  'form.save': { keys: [], run: save },
  'field.add': { keys: ['field', 'type', 'into', 'before'], canvas: true, run: addField },
  'field.select': {
    keys: ['field'],
    run: async (ctx, p) => {
      await select(ctx, fieldOf(ctx, p.field));
      return { status: 'done' };
    },
  },
  'field.setLabel': { keys: ['field', 'value'], canvas: true, run: textAction('字段标题', (f) => f.label, (f) => [FIELD_TYPE_LABEL_MAP[f.type], '未命名字段']) },
  'field.setPlaceholder': { keys: ['field', 'value'], canvas: true, run: textAction('占位提示', (f) => f.specialSettings.placeholder, () => ['', '请输入', '请选择', null]) },
  'field.setDescription': { keys: ['field', 'value'], canvas: true, run: textAction('描述信息', (f) => f.description, () => ['']) },
  'field.setSwitch': { keys: ['field', 'name', 'on'], canvas: true, run: setSwitch },
  'field.setSpan': { keys: ['field', 'value'], canvas: true, run: setSpan },
  'field.setOptions': { keys: ['field', 'options'], canvas: true, run: setOptions },
  'field.setDefaultOption': { keys: ['field', 'value'], canvas: true, run: setDefaultOption },
  'field.setFormula': { keys: ['field', 'formula'], canvas: true, run: setFormula },
  'field.setRelation': { keys: ['field', 'radio', 'option'], canvas: true, run: setRelation },
  'field.setSource': { keys: ['field', 'form', 'form_name', 'column_id', 'display'], canvas: true, run: setSource },
  'field.setFillRules': { keys: ['field', 'rules'], canvas: true, run: setFillRules },
  'field.move': { keys: ['field', 'before'], canvas: true, run: moveField },
  'field.remove': { keys: ['field'], canvas: true, run: removeField },
};

// ---------- 撤销 ----------

interface UndoToken {
  column: number;
  before: string;
  after: string;
  selected: string;
  refs: Record<string, string | null>;
  written: Record<string, string>;
}

/**
 * 整体换回去之前先清空一次画布。画布自己留着一份列表，只在标题、类型、必填、宽度变了时才更新；
 * 只改过选项的话它不会更新，下次拖拽会把撤销掉的内容又写回来（已实测）。
 */
async function restore(text: string, selected: string): Promise<void> {
  const s = JSON.parse(text) as { form: Record<string, unknown>; fields: FieldSchema[] };
  const { title } = ds.state.formSchema;
  ds.state.fields = [];
  await nextTick();
  Object.assign(ds.state.formSchema, s.form, { title });
  ds.state.fields = s.fields;
  ds.selectedWidgetId.value = flat().some((f) => f.id === selected) ? selected : '';
  await nextTick();
}

export const formPack: ActionPack = {
  prefixes: ['tree.', 'form.', 'field.'],

  async run(ctx, step) {
    const action = ACTIONS[step.action];
    if (!action || Object.keys(step.params ?? {}).some((k) => !action.keys.includes(k))) {
      throw new StepError('UNSUPPORTED', '这一步我还不会做，没有动');
    }
    if (!step.action.startsWith('tree.')) {
      need();
      const mine = ctx.refs[ctx.batch.target.key] ?? ctx.batch.target.column_id;
      if (mine && openColumn() !== Number(mine)) throw new StepError('PRECHECK', '打开的不是正在搭的这张表单', true);
      await closeOwnDialogs(ctx);
    }
    const token: UndoToken = {
      column: openColumn(),
      before: action.canvas ? fingerprint() : '',
      after: '',
      selected: ds.selectedWidgetId.value,
      refs: { ...ctx.refs },
      written: { ...ctx.written },
    };
    // 人插手那一刻的画布。后来又变了，就是他动手改的，不能拿旧的盖回去
    let frozen: string | null = null;
    const release = ctx.onHalt(() => queueMicrotask(() => (frozen = fingerprint())));
    const dragged = ['field.add', 'field.move'].includes(step.action);
    try {
      const out = await action.run(ctx, step.params ?? {}, step);
      if (!action.canvas || out.status !== 'done') return out;
      token.after = fingerprint();
      return { ...out, undo: token };
    } catch (e) {
      if (e instanceof TakenOver) return { status: 'taken_over', note: e.message };
      // 没做成、没做完：画布退回这一步之前，不留半截。拖到一半插手也靠它保证原样送回
      const now = fingerprint();
      const touched = !dragged && frozen !== null && now !== frozen;
      if (action.canvas && designer() && now !== token.before && !touched) {
        const half = step.action === 'field.setSource' && ctx.written !== token.written;
        if (half) Object.keys(ctx.written).forEach((k) => k in token.written || delete ctx.written[k]);
        ctx.refs = Object.assign(ctx.refs, token.refs);
        await restore(token.before, token.selected);
      }
      throw e;
    } finally {
      release();
    }
  },

  async undo(ctx, first, last) {
    const a = first as UndoToken;
    const b = last as UndoToken;
    if (!designer() || openColumn() !== a.column) return { ok: false, reason: '这张表单已经不在画布上了' };
    if (fingerprint() !== b.after) return { ok: false, reason: '你后来又改过，直接撤销会丢掉你的改动，请在画布上自己改' };
    await restore(a.before, a.selected);
    // 撤掉的字段记成「拿掉了」，后面的步骤就不会再去找它
    for (const k of Object.keys(ctx.refs)) if (!(k in a.refs)) ctx.refs[k] = null;
    for (const k of Object.keys(ctx.written)) {
      if (k in a.written) ctx.written[k] = a.written[k]!;
      else delete ctx.written[k];
    }
    return { ok: true, reason: '' };
  },

  fingerprint,
  current,
  column: () => (designer() ? openColumn() : null),
  seal: (text) => ({ after: text }),

  async putBack(text) {
    const ids = flat((JSON.parse(text) as { fields: FieldSchema[] }).fields).map((f) => f.id);
    const here = new Set(flat().map((f) => f.id));
    // 打开的内容里都有：说明已经存过（多半是人自己点了保存），以服务器的为准
    if (ids.every((id) => here.has(id))) return;
    await restore(text, '');
  },

  async leave(ctx) {
    await leaveDesigner(ctx, true);
  },

  selfCheck() {
    if (find('[data-ai-designer], .form-designer')) {
      return ['[data-ai-designer]', '[data-ai-palette]', mark('designer.save'), mark('designer.title')].every((m) => document.querySelector(m));
    }
    if (find('.column-page__sidebar')) return Boolean(document.querySelector(mark('tree.add')));
    return null;
  },
};

export const pushRoute = (path: string): Promise<unknown> => router.push(path);

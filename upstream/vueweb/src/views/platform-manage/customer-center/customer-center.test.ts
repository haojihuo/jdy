/**
 * 客户中心（W5）前端单测。跑法（vueweb 目录下）：
 *   npx tsx --test src/views/platform-manage/customer-center/customer-center.test.ts
 *
 * 覆盖：脱敏；筛选 → 查询参数（C0 §4.3）；列配置；区块降级（C0 §4.5）；栏目树；定义整理（表单 / 流程 / 打印 / 结构树打码）；
 * mock 契约形状；**只读守护**：客户中心代码里除 X3 白名单写操作（标签、刷新快照、评分规则试算 / 提交，只经 service 的 send()）外没有写请求，
 * 没有保存 / 发布 / 编辑入口，查看器用只读模式，mock 只在 DEV 开关下动态加载；X3 的标签色、子分、评分规则表单纯函数。
 * Y2「运维」页签的写请求只经 ops/ops-api.ts 的 opsSend()，由 ops/ops.test.ts 另行守护。
 */
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
  DETAIL_TABS,
  LIST_COLUMNS,
  buildColumnTree,
  buildListQuery,
  changedRules,
  countAdvancedFilters,
  flattenRules,
  groupRuleSchema,
  partsList,
  ruleValue,
  tagType,
  definitionsForNodeType,
  emptyFilters,
  failedSections,
  formatMb,
  healthLevel,
  isValidDefId,
  loadColumnPrefs,
  maskMobile,
  parseCompanyId,
  sectionData,
  sectionView,
  sortColumnOf,
} from './customer-center-utils';
import {
  countFlowNodes,
  formFieldRows,
  hasPrintLayout,
  isDesignerFlow,
  jsonToTree,
  normalizeFlow,
  normalizeFormSchema,
  normalizePrintTemplate,
} from './definition-normalize';
import {
  MOCK_ROWS,
  mockAccounts,
  mockDefinition,
  mockList,
  mockOverview,
  mockStats,
  mockTab,
} from './mock/customer-center-mock';
import { createFlowDesigner } from '../../basic-settings/approval-flow-designer/use-flow-designer';

const HERE = dirname(fileURLToPath(import.meta.url));
const SRC = join(HERE, '..', '..', '..');

function walk(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const p = join(dir, name);
    return statSync(p).isDirectory() ? walk(p) : [p];
  });
}

// ---------------- 脱敏 ----------------

test('手机号一律脱敏为 138****1234', () => {
  assert.equal(maskMobile('13812345678'), '138****5678');
  assert.equal(maskMobile('+86 138-1234-5678'), '138****5678');
  assert.equal(maskMobile('8613812345678'), '138****5678');
  assert.equal(maskMobile('138****5678'), '138****5678');
  assert.equal(maskMobile('02088886666'), '020****6666');
  assert.equal(maskMobile('12345'), '****');
  assert.equal(maskMobile(null), '-');
  // 上游 accounts 给的是原值：每一个都必须被打码
  for (const a of mockAccounts(1001).items) {
    const shown = maskMobile(a.mobile);
    assert.match(shown, /^1\d{2}\*{4}\d{4}$/);
    assert.notEqual(shown, a.mobile);
  }
});

// ---------------- 筛选 / 列配置 ----------------

test('筛选 → 查询参数：多选逗号拼、page_size、钱包按元、只带有值的条件', () => {
  const f = emptyFilters();
  assert.deepEqual(buildListQuery(f, 1, 20), { page: 1, page_size: 20 });
  f.keyword = '  明远 ';
  f.sub_status = ['trial', 'grace'];
  f.edition = ['PRO'];
  f.tag_id = [1, 3];
  f.wallet_min = 100;
  f.health = [0, 60];
  f.has_apps = '0';
  f.include_hidden = true;
  f.registered = ['2026-12-01', '2026-12-08'];
  const q = buildListQuery(f, 2, 50, { prop: 'health_score', order: 'asc' });
  assert.deepEqual(q, {
    page: 2,
    page_size: 50,
    keyword: '明远',
    edition: 'PRO',
    sub_status: 'trial,grace',
    tag_id: '1,3',
    wallet_min: 100,
    health_max: 60,
    has_apps: 0,
    include_hidden: 1,
    registered_from: '2026-12-01',
    registered_to: '2026-12-08',
    sort: 'health_score',
    order: 'asc',
  });
  assert.equal(countAdvancedFilters(f), 6);
});

test('列配置：坏数据回默认、未知列丢弃、固定列永远显示；排序列名来自 C0 的 S 列', () => {
  const defaults = LIST_COLUMNS.filter((c) => c.visible).map((c) => c.key);
  const mem = (v: string | null) => ({ getItem: () => v, setItem: () => undefined });
  assert.deepEqual(loadColumnPrefs(null), defaults);
  assert.deepEqual(loadColumnPrefs(mem('not json')), defaults);
  assert.deepEqual(loadColumnPrefs(mem('{"a":1}')), defaults);
  assert.deepEqual(loadColumnPrefs(mem('["tags","nope"]')), ['company', 'tags']);
  assert.equal(sortColumnOf('members'), 'members_total');
  assert.equal(sortColumnOf('build'), null);
});

test('详情 11 个页签，与 custops tab 对应；Y2 追加第 12 个「运维」', () => {
  assert.equal(DETAIL_TABS.length, 12);
  assert.deepEqual(
    DETAIL_TABS.map((t) => t.key),
    ['overview', 'members', 'billing', 'apps', 'build', 'ai', 'storage', 'partner', 'tickets', 'logs', 'platform-ops', 'ops'],
  );
  assert.equal(DETAIL_TABS.find((t) => t.key === 'ops')?.remote, null);
  assert.equal(DETAIL_TABS.find((t) => t.key === 'platform-ops')?.remote, 'logs');
  assert.equal(parseCompanyId('12'), 12);
  assert.equal(parseCompanyId(['7']), 7);
  assert.equal(parseCompanyId('x'), 0);
  assert.equal(parseCompanyId('-3'), 0);
});

// ---------------- 区块降级 ----------------

test('区块：ok 照常、not_configured = 未接入、其他 = 暂不可用；健康分颜色', () => {
  assert.deepEqual(sectionView({ status: 'ok', data: {} }), { state: 'ok' });
  assert.equal(sectionView({ status: 'ok', data: null }).state, 'unavailable');
  assert.equal(sectionView({ status: 'not_configured', data: null }).state, 'not_configured');
  for (const s of ['timeout', 'error', 'circuit_open', 'weird']) assert.equal(sectionView({ status: s, data: null }).state, 'unavailable');
  assert.equal(sectionView(undefined).state, 'unavailable');

  const env = mockTab(1003, 'billing');
  assert.equal(sectionData(env, 'billing'), null);
  assert.deepEqual(failedSections(env), ['billing']);
  const storage = mockTab(1001, 'storage');
  assert.deepEqual(failedSections(storage), [], '未接入不算失败');
  assert.equal(storage.sections.weboffice.status, 'not_configured');

  assert.equal(healthLevel(80), 'green');
  assert.equal(healthLevel(50), 'yellow');
  assert.equal(healthLevel(10), 'red');
  assert.equal(healthLevel(null), 'gray');
  assert.equal(healthLevel(90, 'gray'), 'gray');
  assert.equal(formatMb(2048), '2.0 GB');
});

test('栏目平铺 → 树；栏目类型 → 可查看的定义', () => {
  const tree = buildColumnTree([
    { id: 3, parent_id: 1, name: 'B', node_type: 'flow_form', sort: 2 },
    { id: 1, parent_id: 0, name: '组', node_type: 'group', sort: 1 },
    { id: 2, parent_id: 1, name: 'A', node_type: 'form', sort: 1 },
    { id: 9, parent_id: 77, name: '孤儿', node_type: 'form', sort: 9 },
  ]);
  assert.deepEqual(
    tree.map((n) => [n.name, n.children.map((c) => c.name)]),
    [
      ['组', ['A', 'B']],
      ['孤儿', []],
    ],
  );
  assert.deepEqual(definitionsForNodeType('flow_form'), ['form', 'flow']);
  assert.deepEqual(definitionsForNodeType('custom_page'), []);
  assert.ok(isValidDefId('abc_12-3'));
  assert.ok(!isValidDefId('../etc'));
  assert.ok(!isValidDefId(''));
});

// ---------------- 定义整理 ----------------

test('表单定义：C0 精简字段 → FormRuntime 字段（子表子字段挂 parentId），字段表带层级', () => {
  const def = mockDefinition(1001, 'forms', 'form_schema', '100103').definition;
  const schema = normalizeFormSchema(def);
  assert.equal(schema.fieldSchema.length, 8);
  const sub = schema.fieldSchema.find((f) => f.label === '更换配件')!;
  assert.equal(sub.type, 'subform');
  assert.equal(sub.specialSettings.emptyText, '只读预览，不展示记录数据', '子表空行不显示设计器的「拖拽左侧控件」提示');
  assert.deepEqual(
    schema.fieldSchema.filter((f) => f.parentId === sub.id).map((f) => f.label),
    ['配件名', '数量'],
  );
  const radio = schema.fieldSchema.find((f) => f.type === 'radio')!;
  assert.equal((radio.specialSettings.options as unknown[]).length, 2);
  const rows = formFieldRows(schema);
  assert.equal(rows.find((r) => r.label === '配件名')?.depth, 1);
  // 未知类型不崩，按单行文本
  assert.equal(normalizeFormSchema({ fields: [{ key: 'x', label: 'X', type: 'mystery' }] }).fieldSchema[0].type, 'input_text');
  assert.equal(normalizeFormSchema(null).fieldSchema.length, 0);
});

test('流程定义：补默认值；只读 context 下增删节点 / 分支全部无效', () => {
  const def = mockDefinition(1001, 'workflow', 'flow', '100103').definition;
  assert.ok(isDesignerFlow(def));
  assert.ok(!isDesignerFlow({ nodes: [{ id: 'n1', type: 'start' }], edges: [{ from: 'n1', to: 'n2' }] }));
  const flow = normalizeFlow(def, '巡检');
  assert.deepEqual(countFlowNodes(flow.nodes), { approval: 2, condition: 1 });
  assert.equal(flow.settings.revokeRule, 'before_approve');
  const first = flow.nodes[0];
  assert.ok(first.type === 'approval' && Array.isArray(first.cc.members) && first.buttons.length > 0);

  const ctx = createFlowDesigner(flow);
  ctx.readonly.value = true;
  const before = JSON.stringify(ctx.flow.nodes);
  ctx.insertNode(ctx.flow.nodes, 0, 'approval');
  ctx.removeNode(ctx.flow.nodes, ctx.flow.nodes[0]);
  const cond = ctx.flow.nodes.find((n) => n.type === 'condition');
  assert.ok(cond && cond.type === 'condition');
  ctx.addBranch(cond);
  ctx.removeBranch(cond, cond.branches[0]);
  assert.equal(JSON.stringify(ctx.flow.nodes), before, '只读模式下流程不能被改');
});

test('打印定义：版式补齐默认值；没有 cells 的退回结构树', () => {
  const def = mockDefinition(1001, 'print', 'print_template', '100171').definition;
  assert.ok(hasPrintLayout(def));
  assert.ok(hasPrintLayout({ template_data: def }));
  assert.ok(!hasPrintLayout({ foo: 1 }));
  const { data } = normalizePrintTemplate(def);
  assert.equal(data.cells.length, 5);
  assert.equal(data.colWidths.length, 4);
  assert.equal(data.paper.type, 'A4');
  assert.ok(data.paper.margins, '缺的纸张边距用编辑器默认值补齐');
  assert.equal(data.merges.length, 3);
});

test('结构树：口令 / token / 连接串一律打码，巨型定义截断', () => {
  const tree = jsonToTree({ conn: { host: 'db', password: 'p@ss', api_key: 'k', dsn: 'mysql://u:p@h' }, list: Array.from({ length: 5 }, (_, i) => i) }, 6, 3);
  const flat = JSON.stringify(tree);
  assert.ok(!flat.includes('p@ss') && !flat.includes('mysql://'));
  assert.ok(flat.includes('password: ******'));
  assert.ok(flat.includes('另有 2 项未展开'));
});

// ---------------- mock 契约形状 ----------------

test('mock 与 C0 §4 形状一致：列表 / 统计 / 概况 / 页签 / 定义', () => {
  const page = mockList({ page: 1, page_size: 10, sub_status: 'trial,active', sort: 'health_score', order: 'desc' });
  assert.equal(page.items.length, 10);
  assert.ok(page.items.every((r) => ['trial', 'active'].includes(r.sub_status)));
  assert.ok(page.items.every((r, i, a) => i === 0 || (a[i - 1].health_score ?? -1) >= (r.health_score ?? -1) || r.health_score === null));
  assert.ok(!mockList({}).items.some((r) => r.hidden_kind), '默认隐藏平台企业');
  assert.ok(mockList({ include_hidden: 1, page_size: 100 }).items.some((r) => r.hidden_kind === 'platform'));
  assert.equal(mockStats().total, MOCK_ROWS.length);
  const ov = mockOverview(1001)!;
  assert.deepEqual(Object.keys(ov.sections).sort(), ['activity', 'billing', 'company', 'snapshot']);
  assert.equal(mockOverview(999999), null);
  assert.throws(() => mockTab(1004, 'build'), /CUSTOPS_UNAVAILABLE/);
  assert.throws(() => mockDefinition(1001, 'forms', 'form_schema', '404'), /NOT_FOUND/);
  // custops 本身不返回手机号（只有上游 accounts 有）
  for (const tab of ['members', 'billing', 'apps', 'build', 'ai', 'storage', 'partner', 'tickets', 'logs'] as const) {
    assert.ok(!/mobile|phone/i.test(JSON.stringify(mockTab(1001, tab))), `${tab} 不应出现手机号字段`);
  }
});

// ---------------- 只读守护 ----------------

test('只读守护：客户中心只有 X3 白名单写操作（只经 send()），没有保存 / 发布 / 编辑入口，查看器用只读模式', () => {
  const service = readFileSync(join(SRC, 'service/api/customer-center.ts'), 'utf8');
  assert.ok(!/axios\s*\.\s*(post|put|patch|delete)\b|method:\s*['"](post|put|patch|delete)/i.test(service), 'service 不能直接 axios.post / put / patch / delete');
  assert.ok(/axios\.get\(/.test(service));
  // 写请求只有一个出口 send()，axios.request 只出现在 send 里
  assert.equal((service.match(/axios\.request\(/g) ?? []).length, 1);
  assert.match(service, /type WriteMethod = 'post' \| 'put' \| 'delete';/);
  assert.match(service, /async function send<T>\(method: WriteMethod, path: string, body\?: object\): Promise<T> \{\s*if \(!WRITE_PATHS\.some\(\(re\) => re\.test\(path\)\)\) throw/);
  // 每个 send() 调用的路径都在白名单里（模板里的 ${...} 按数字代入）
  const calls = [...service.matchAll(/send(?:<[^>]*>)?\(\s*'(post|put|delete)',\s*[`'"]([^`'"]+)[`'"]/g)].map((m) => [m[1], m[2].replace(/\$\{[^}]+\}/g, '1')] as const);
  assert.deepEqual(calls.map(([m]) => m).sort(), ['delete', 'post', 'post', 'post', 'post', 'put']);
  const allowed = [/^\/tags$/, /^\/tags\/\d+$/, /^\/customers\/\d+\/tags$/, /^\/customers\/\d+\/refresh$/, /^\/score-rules\/preview$/, /^\/score-rules\/changes$/];
  for (const [, path] of calls) assert.ok(allowed.some((re) => re.test(path)), `写操作 ${path} 不在白名单`);
  const serviceCode = service.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
  assert.equal((serviceCode.match(/\bsend(?:<[^>]*>)?\(/g) ?? []).length - 1, calls.length, 'send() 的路径必须是字面量（减去定义本身）');

  // Y2：运维页签的写请求只经 ops/ops-api.ts 的 opsSend()（白名单另由 ops/ops.test.ts 守护），这里不再按「只读」查它
  const files = walk(HERE).filter((p) => /\.(vue|ts)$/.test(p) && !p.endsWith('.test.ts') && !p.endsWith(join('ops', 'ops-api.ts')));
  const all = files.map((p) => [p, readFileSync(p, 'utf8')] as const);
  for (const [p, src] of all) {
    const code = src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '').replace(/<!--[\s\S]*?-->/g, '');
    assert.ok(!/axios\s*\.\s*(post|put|patch|delete|request)\b/i.test(code), `${p} 不能自己发写请求（只能用 service 的白名单函数）`);
    // 不引上游会保存的接口 / 编辑器页面
    assert.ok(!/service\/api\/(approval-flow|form-designer|system-app)|form-print\/service\/print-template|designer-api|editor\/index\.vue|settings-panel\.vue/.test(code), `${p} 不能引用会保存的上游模块`);
    // 不出现保存 / 发布 / 编辑 / 删除 / 导出按钮文案
    assert.ok(!/>\s*(保存|发布|启用|编辑|删除|导出)[^<]{0,6}</.test(code), `${p} 不能有保存 / 发布 / 编辑 / 删除 / 导出按钮`);
  }
  const src = (name: string) => all.find(([p]) => p.endsWith(name))![1];
  assert.match(src('readonly-form-view.vue'), /<FormRuntime[^>]*mode="view"/);
  assert.ok(!/:scope=/.test(src('readonly-form-view.vue')), '表单只读预览不带 scope，不去拉客户的关联数据');
  assert.match(src('readonly-flow-view.vue'), /ctx\.readonly\.value = true/);
  assert.ok(!/SettingsPanel|settings-panel/.test(src('readonly-flow-view.vue')));
  assert.match(src('readonly-print-view.vue'), /class="cc-readonly-print"/);
  assert.match(src('readonly-print-view.vue'), /:instance-data="null"/);
  assert.ok(!/preview-data-source/.test(src('readonly-print-view.vue')), '打印预览不切到「近期单据」');
  const scss = readFileSync(join(HERE, 'customer-center.scss'), 'utf8');
  assert.match(scss, /\.cc-readonly-print \.standard-dialog__actions > \.el-button:not\(\.standard-dialog__icon-btn\)/);
  assert.match(scss, /\.cc-readonly-flow \.editable-text \{\s*pointer-events: none;/);
});

test('mock 隔离：只在 DEV + 开关下动态 import，生产构建摇掉', () => {
  const service = readFileSync(join(SRC, 'service/api/customer-center.ts'), 'utf8');
  assert.match(service, /const MOCK_ENABLED = import\.meta\.env\.DEV && import\.meta\.env\.VITE_CUSTOMER_CENTER_MOCK === 'Y';/);
  assert.ok(!/^import[^\n]*customer-center-mock/m.test(service), '不能静态 import mock');
  // 条件要直接包住 import()，生产构建里成为 if (false) 才会连 chunk 一起摇掉（只靠常量时 dist 会多出一个 mock chunk）
  assert.match(service, /if \(import\.meta\.env\.DEV && import\.meta\.env\.VITE_CUSTOMER_CENTER_MOCK === 'Y'\) \{\s*return import\('@\/views\/platform-manage\/customer-center\/mock\/customer-center-mock'\);/);
  const others = walk(HERE).filter((p) => /\.(vue|ts)$/.test(p) && !p.includes('/mock/') && !p.endsWith('.test.ts'));
  for (const p of others) assert.ok(!readFileSync(p, 'utf8').includes('customer-center-mock'), `${p} 不能引用 mock`);
});

// ---------------- X3：标签色、子分、评分规则表单 ----------------

test('X3 标签色：custops 的 6 种色映射到 ElTag type（error → danger，default / 未知 → 默认）', () => {
  assert.equal(tagType('error'), 'danger');
  assert.equal(tagType('warning'), 'warning');
  assert.equal(tagType('primary'), 'primary');
  assert.equal(tagType('default'), undefined);
  assert.equal(tagType('#ff0000'), undefined);
  assert.equal(tagType(null), undefined);
});

test('X3 子分：固定 A U B P E 顺序，缺的为 null', () => {
  assert.deepEqual(partsList({ E: 100, A: 70, B: 50 }).map((p) => [p.key, p.value]), [['A', 70], ['U', null], ['B', 50], ['P', null], ['E', 100]]);
  assert.deepEqual(partsList(null).map((p) => p.value), [null, null, null, null, null]);
});

test('X3 评分规则表单：分组、扁平化、只提交改动项', () => {
  const schema = [
    { key: 'weights.A', label: '活跃权重', group: '权重', min: 0, max: 1, step: 0.01, type: 'float', hint: '' },
    { key: 'color.green_min', label: '绿色下限', group: '健康分档位', min: 1, max: 100, step: 1, type: 'int', hint: '' },
    { key: 'weights.U', label: '使用权重', group: '权重', min: 0, max: 1, step: 0.01, type: 'float', hint: '' },
  ];
  assert.deepEqual(groupRuleSchema(schema).map((g) => [g.group, g.items.map((i) => i.key)]), [['权重', ['weights.A', 'weights.U']], ['健康分档位', ['color.green_min']]]);
  const cfg = { weights: { A: 0.35, U: 0.15 }, color: { green_min: 70, yellow_min: 40 } };
  const flat = flattenRules(cfg);
  assert.deepEqual(flat, { 'weights.A': 0.35, 'weights.U': 0.15, 'color.green_min': 70, 'color.yellow_min': 40 });
  assert.equal(ruleValue(cfg, 'color.green_min'), 70);
  assert.equal(ruleValue(cfg, 'nope.x'), null);
  assert.deepEqual(changedRules(flat, { ...flat }), {});
  assert.deepEqual(changedRules(flat, { ...flat, 'weights.A': 0.4, 'color.green_min': 75, 'color.yellow_min': null }), { weights: { A: 0.4 }, color: { green_min: 75 } });
});


// 主流程：新建分组 → 新建表单 → 改名 → 拖 5 种字段（含下拉、子表）→ 改属性 → 保存 → 发布
import fs from 'node:fs';
import { OUT, boot, shot } from './lib.mjs';
const pace = process.argv[2] || 'demo';
const { browser, page, act, errors, dump } = await boot({ pace });
const steps = [
  ['tree.addGroup', { name: '报修管理' }, 'group'],
  ['tree.newForm', {}, 'designer'],
  ['form.rename', { name: '设备报修单' }, 'rename'],
  ['field.add', { type: 'input_text' }, 'add-text', true],
  ['field.setLabel', { value: '设备名称' }, 'label'],
  ['field.setSwitch', { name: '必填', on: true }, 'required'],
  ['field.add', { type: 'select' }, 'add-select', true],
  ['field.setLabel', { value: '故障类型' }],
  ['field.setOptions', { options: ['机械故障', '电气故障', '其他'] }, 'options'],
  ['field.setDefaultOption', { value: '电气故障' }, 'default'],
  ['field.add', { type: 'date_time' }],
  ['field.setLabel', { value: '报修时间' }],
  ['field.add', { type: 'radio' }],
  ['field.setLabel', { value: '是否停机' }],
  ['field.add', { type: 'subform' }, 'subform', true],
  ['field.setLabel', { value: '更换配件' }],
  ['field.add', { type: 'input_text', into: '更换配件' }, 'sub-child1', true],
  ['field.setLabel', { value: '配件名称' }],
  ['field.add', { type: 'number', into: '更换配件' }, 'sub-child2', true],
  ['field.setLabel', { value: '数量' }],
  ['field.add', { type: 'number' }],
  ['field.setLabel', { value: '维修费用' }],
  ['field.setFormula', { formula: 'SUM([更换配件-数量])' }, 'formula'],
  ['field.select', { field: '报修时间' }],
  ['field.setRelation', { radio: '是否停机', option: '选项1' }, 'relation'],
  ['field.setSpan', { value: '1/2' }],
  ['field.move', { field: '是否停机', before: '报修时间' }, 'move', true],
  ['form.save', {}, 'saved'],
  ['form.publish', { scope: '添加并管理全部数据' }, 'published'],
];
const rows = [];
for (const [name, params, pic, mid] of steps) {
  const p = act(name, params);
  if (pic && mid && pace === 'demo') {
    await page.waitForTimeout(1000);
    await shot(page, `${pic}-dragging`);
  }
  const r = await p;
  rows.push(r);
  console.log(r.ok ? 'OK  ' : 'FAIL', String(r.ms).padStart(6), r.title, r.error || '');
  if (pic) await shot(page, pic);
}
const db = await dump();
const def = Object.values(db.defs)[0]?.body;
console.log('保存到后端:', def?.schema.formSchema.title, JSON.stringify(def?.schema.fieldSchema.map((f) => [f.label, f.type, f.required, f.parentId ? '子表内' : '根', f.layoutSpan])));
console.log('公式/关联:', JSON.stringify(def?.schema.fieldSchema.map((f) => [f.label, f.specialSettings.defaultFormulaText, f.relationConfig]).filter((x) => x[1] || x[2])));
console.log('栏目:', JSON.stringify(db.columns.map((c) => [c.name, c.node_type])), '发布:', JSON.stringify(db.publish), '页面报错:', errors);
fs.writeFileSync(`${OUT}/main-${pace}.json`, JSON.stringify({ rows, db, errors }, null, 1));
await browser.close();

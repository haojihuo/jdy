import assert from 'node:assert/strict';
import { test } from 'node:test';
import { dedupeThinking } from '../modules/chat/thread';
import { describeOps } from './describe-ops';
import { defaultsOn, plainText } from './plain-words';

test('进度提示说业务话', () => {
  assert.equal(plainText('正在生成表单字段'), '正在设计每张单据要填的内容');
  assert.equal(plainText('正在打通表单关联'), '正在把单据之间连起来');
  assert.equal(plainText('关联已建立，正在配置审批流、打印模板与报表。'), '关联已建立，正在配置审批、打印样式与报表。');
  assert.equal(plainText('已生成 3 张表单'), '已生成 3 张单据');
  assert.equal(plainText('整改单的子表单'), '整改单的明细');
});

test('用户自己说的技术词不换', () => {
  assert.equal(plainText('「状态」字段改成了下拉框', '把状态字段改成下拉'), '「状态」字段改成了下拉框');
});

test('改动说明说业务话，技术细节里照原样', () => {
  const ops = [
    { op: 'add_field', formKey: 'frm_in', field: { label: '送货人' } },
    { op: 'update_field', formKey: 'frm_in', field: { label: '供应商' }, set: { required: true } },
    { op: 'remove_column', key: 'frm_old' },
    { op: 'insert_node', formKey: 'frm_in', name: '老板审批' },
  ];
  const names = { frm_in: '进货单', frm_old: '旧供应商登记' };

  assert.deepEqual(describeOps(ops, names), [
    '「进货单」里加上了「送货人」',
    '「进货单」「供应商」以后必须填',
    '去掉了「旧供应商登记」',
    '「进货单」加了一步审批「老板审批」',
  ]);
  assert.deepEqual(describeOps(ops, names, true), [
    '「进货单」新增字段「送货人」',
    '「进货单」调整字段的必填',
    '删除栏目「旧供应商登记」',
    '「进货单」新增审批节点「老板审批」',
  ]);
  // 认不出来的操作不露操作名，但也不装作没改
  assert.deepEqual(describeOps([{ op: 'mystery' }], {}), ['还改了一处']);
});

test('同一段思考只显示一遍（实测第 2a、2c、10、12a、14a 句）', () => {
  const once = '您是想让督导填店名时只能选、不能乱打字。我先看看巡检记录里的门店名称现在是怎么填的。';
  assert.equal(dedupeThinking(`${once}\n\n${once}\n\n${once}`), once);
  // 标点、空白不一样也算同一段
  assert.equal(dedupeThinking(`${once}\n\n${once.replace(/。/g, '，')}  `), once);
  // 正在往外放的最后一段是前面某段的开头：先不显示
  assert.equal(dedupeThinking(`${once}\n\n${once.slice(0, 12)}`), once);
  // 不一样的段照常保留
  assert.equal(dedupeThinking(`${once}\n\n这次换个做法。`), `${once}\n\n这次换个做法。`);
});

test('看技术细节：企业管理员和服务商默认打开，老板和员工默认关', () => {
  assert.equal(defaultsOn('管理员', false, false), true);
  assert.equal(defaultsOn('admin', false, false), true);
  assert.equal(defaultsOn('企业超级管理员', true, false), false);
  assert.equal(defaultsOn('企业成员', false, false), false);
  assert.equal(defaultsOn('企业成员', false, true), true);
});

test('A 组新加的审批操作都有业务说法', () => {
  const names = { frm_x: '隐患整改单' };
  const plain = describeOps(
    [
      { op: 'insert_node', formKey: 'frm_x', position: 'first', name: '区域经理分派' },
      { op: 'move_node', formKey: 'frm_x', nodeId: 'appr_4', position: 'first' },
      {
        op: 'set_node_fields',
        formKey: 'frm_x',
        nodeId: 'appr_2',
        fields: [
          { fieldId: 'f1', visibility: 'editable' },
          { fieldId: 'f2', visibility: 'editable' },
          { fieldId: 'f3', visibility: 'hidden' },
        ],
      },
      { op: 'set_node_rollback', formKey: 'frm_x', nodeId: 'appr_3', enabled: true, scope: 'prev' },
      { op: 'convert_to_flow', formKey: 'frm_x', patternCode: 'single_approver' },
      { op: 'add_field', formKey: 'frm_x', parentFieldId: 'fld_8', field: { label: '现场照片' } },
    ],
    names,
  );
  assert.deepEqual(plain, [
    '「隐患整改单」最前面加了一步审批「区域经理分派」',
    '「隐患整改单」调整了审批的先后顺序，这一步挪到了最前面',
    '「隐患整改单」设好了这一步审批能填 2 项，看不到 1 项',
    '「隐患整改单」这一步审批没弄好可以退回上一步重做',
    '「隐患整改单」改成了要审批的单据',
    '「隐患整改单」的明细里加了一列「现场照片」',
  ]);
  for (const line of plain) assert.ok(!/还改了一处|节点|字段|op/.test(line), line);
  const tech = describeOps([{ op: 'move_node', formKey: 'frm_x', nodeId: 'appr_4' }], names, true);
  assert.match(tech[0], /调整审批节点/);
});

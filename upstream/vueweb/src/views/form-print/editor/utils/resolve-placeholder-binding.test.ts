import assert from 'node:assert/strict';
import test from 'node:test';
import { type SubformRegionV2, makeCell } from '../types';
import {
  enrichFieldBindingFromSchema,
  parsePlaceholderToken,
  repairCellFieldBindings,
  resolveBindingFromPlaceholderText,
  syncCellLabelsFromSchema,
  syncSubformRegionLabelsFromSchema,
  syncTemplateLabelsFromSchema,
} from './resolve-placeholder-binding';

const fields = [
  { id: 'f_img', code: 'photo', label: '图片', type: 'image_upload', parentId: undefined },
  { id: 'f_name', code: 'name', label: '姓名', type: 'input_text', parentId: undefined },
  { id: 'sf_note', code: 'notes', label: '备注', type: 'subform', parentId: undefined },
  { id: 'f_content', code: 'content', label: '内容', type: 'input_text', parentId: 'sf_note' },
];

test('parsePlaceholderToken 支持主表与子表.字段', () => {
  assert.deepEqual(parsePlaceholderToken('{{图片}}'), { head: '图片' });
  assert.deepEqual(parsePlaceholderToken('{{备注.内容}}'), { head: '备注', tail: '内容' });
  assert.equal(parsePlaceholderToken('普通文字'), null);
});

test('resolveBindingFromPlaceholderText：图片字段带 fieldType 与 imageConfig', () => {
  const b = resolveBindingFromPlaceholderText('{{图片}}', fields);
  assert.ok(b);
  assert.equal(b!.type, 'field');
  if (b!.type !== 'field') return;
  assert.equal(b.fieldCode, 'photo');
  assert.equal(b.fieldType, 'image_upload');
  assert.ok(b.imageConfig);
  assert.equal(b.imageConfig?.objectFit, 'cover');
});

test('resolveBindingFromPlaceholderText：子表字段带 subformFieldId', () => {
  const b = resolveBindingFromPlaceholderText('{{备注.内容}}', fields);
  assert.ok(b);
  assert.equal(b!.type, 'field');
  if (b!.type !== 'field') return;
  assert.equal(b.fieldCode, 'content');
  assert.equal(b.subformFieldId, 'sf_note');
});

test('repairCellFieldBindings：无 binding 的占位可还原', () => {
  const cells = [[makeCell(), makeCell()]];
  cells[0]![0]!.value = '{{图片}}';
  cells[0]![1]!.value = '{{姓名}}';
  const n = repairCellFieldBindings(cells, fields);
  assert.ok(n >= 2);
  assert.equal(cells[0]![0]!.binding?.type, 'field');
  assert.equal(cells[0]![1]!.binding?.type, 'field');
});

test('enrichFieldBindingFromSchema：补全缺失 fieldType', () => {
  const binding = {
    type: 'field' as const,
    fieldCode: 'photo',
    fieldLabel: '图片',
  };
  assert.equal(enrichFieldBindingFromSchema(binding, fields), true);
  assert.equal(binding.fieldType, 'image_upload');
  assert.ok(binding.imageConfig);
});

test('syncCellLabelsFromSchema：字段改名后同步 binding 与 {{占位}}', () => {
  const cells = [[makeCell()]];
  cells[0]![0]!.value = '{{单行文本}}';
  cells[0]![0]!.binding = {
    type: 'field',
    fieldCode: 'name',
    fieldLabel: '单行文本',
    fieldType: 'input_text',
  };
  const renamed = fields.map((f) => (f.code === 'name' ? { ...f, label: '姓名' } : f));
  const n = syncCellLabelsFromSchema(cells, renamed);
  assert.ok(n >= 1);
  assert.equal(cells[0]![0]!.binding?.type, 'field');
  if (cells[0]![0]!.binding?.type === 'field') {
    assert.equal(cells[0]![0]!.binding.fieldLabel, '姓名');
  }
  assert.equal(cells[0]![0]!.value, '{{姓名}}');
});

test('syncSubformRegionLabelsFromSchema：同步子表名、表头与数据行占位', () => {
  const region: SubformRegionV2 = {
    id: 'r1',
    mode: 'single',
    displayDirection: 'row',
    showHeaders: true,
    tables: [
      {
        subformFieldId: 'sf_note',
        subformFieldCode: 'notes',
        subformLabel: '子表单',
        isPrimary: true,
      },
    ],
    cells: [[makeCell()], [makeCell()]],
    rowHeights: [28, 28],
    colWidths: [100],
    merges: [],
    anchorRow: 0,
    anchorCol: 0,
    spanRows: 2,
    spanCols: 1,
  };
  region.cells[0]![0]!.value = '单行文本';
  region.cells[1]![0]!.value = '{{子表单.单行文本}}';
  region.cells[1]![0]!.binding = {
    type: 'field',
    fieldCode: 'content',
    fieldLabel: '单行文本',
    fieldType: 'input_text',
    subformFieldId: 'sf_note',
  };
  const renamed = [
    { id: 'sf_note', code: 'notes', label: '验收明细', type: 'subform', parentId: undefined },
    {
      id: 'f_content',
      code: 'content',
      label: '明细项目',
      type: 'input_text',
      parentId: 'sf_note',
    },
  ];
  const n = syncSubformRegionLabelsFromSchema(region, renamed);
  assert.ok(n >= 1);
  assert.equal(region.tables[0]!.subformLabel, '验收明细');
  assert.equal(region.cells[0]![0]!.value, '明细项目');
  assert.equal(region.cells[1]![0]!.value, '{{验收明细.明细项目}}');
  if (region.cells[1]![0]!.binding?.type === 'field') {
    assert.equal(region.cells[1]![0]!.binding.fieldLabel, '明细项目');
  }
});

test('syncTemplateLabelsFromSchema：主表 + 子表一并同步', () => {
  const cells = [[makeCell()]];
  cells[0]![0]!.value = '{{图片}}';
  cells[0]![0]!.binding = {
    type: 'field',
    fieldCode: 'photo',
    fieldLabel: '图片',
    fieldType: 'image_upload',
  };
  const renamed = fields.map((f) => (f.code === 'photo' ? { ...f, label: '现场照片' } : f));
  const n = syncTemplateLabelsFromSchema(cells, [], renamed);
  assert.ok(n >= 1);
  assert.equal(cells[0]![0]!.value, '{{现场照片}}');
});

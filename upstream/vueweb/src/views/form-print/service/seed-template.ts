/**
 * 预填打印模板数据 —— 真实业务单据排版（黑白灰、表格框线，非演示色块风）
 * 子表区域为一期模型：表头 + 1 行数据样板，打印时按明细条数扩行。
 */

import type {
  Cell,
  CellStyle,
  PaperSettings,
  PrintOptions,
  SubformRegionV2,
  TemplateData,
} from '@/views/form-print/editor/types';
import { makeSubformRegionId } from '@/views/form-print/editor/types';

function cell(value: string, style?: CellStyle, binding?: Cell['binding']): Cell {
  return { value, style: style || {}, merge: null, binding: binding || null };
}

function child(): Cell {
  return { value: '', style: {}, merge: { parent: '' }, binding: null };
}

const bField = (
  code: string,
  label: string,
  fieldType?: string,
  subformFieldId?: string,
): Cell['binding'] => ({
  type: 'field',
  fieldCode: code,
  fieldLabel: label,
  fieldType,
  ...(subformFieldId ? { subformFieldId } : {}),
});

/** 统一单据样式：避免彩虹标题/色块封面感 */
const DOC = {
  title: { bold: true, fontSize: 16, align: 'center', vAlign: 'middle' } as CellStyle,
  meta: { fontSize: 9, align: 'center', vAlign: 'middle', color: '#666666' } as CellStyle,
  label: {
    bold: true,
    fontSize: 10,
    vAlign: 'middle',
    border: { top: true, bottom: true, left: true },
  } as CellStyle,
  value: {
    fontSize: 10,
    vAlign: 'middle',
    border: { top: true, bottom: true, right: true },
  } as CellStyle,
  tableHdr: {
    bold: true,
    fontSize: 10,
    align: 'center',
    vAlign: 'middle',
    fill: '#f5f5f5',
    border: { top: true, right: true, bottom: true, left: true },
  } as CellStyle,
  tableCell: {
    fontSize: 10,
    vAlign: 'middle',
    border: { top: true, right: true, bottom: true, left: true },
  } as CellStyle,
  amount: {
    fontSize: 10,
    align: 'right',
    vAlign: 'middle',
    border: { top: true, right: true, bottom: true, left: true },
  } as CellStyle,
};

function noWatermark(): Pick<
  PrintOptions,
  'watermarkEnabled' | 'watermarkText' | 'watermarkOpacity' | 'watermarkAngle'
> {
  return { watermarkEnabled: false, watermarkText: '', watermarkOpacity: 0, watermarkAngle: -30 };
}

export function buildSeedTemplate(): TemplateData {
  const COLS = 10;
  const ROWS = 20;

  const cells: Cell[][] = [];
  for (let r = 0; r < ROWS; r += 1) {
    const row: Cell[] = [];
    for (let c = 0; c < COLS; c += 1) {
      row.push(cell(''));
    }
    cells.push(row);
  }

  const headerStyle = DOC.tableHdr;
  const labelStyle = DOC.label;
  const valueStyle = DOC.value;
  const titleBg = DOC.title;
  const dataStyle = DOC.tableCell;
  const sfHeaderStyle = DOC.tableHdr;

  // Row 0: 标题
  cells[0][0] = cell('采购订单', titleBg);
  cells[0][0].merge = { rows: 1, cols: 10 };
  for (let c = 1; c < 10; c += 1) cells[0][c] = child();

  // Row 1: 系统信息
  cells[1][0] = cell('打印时间：${printDate}    打印人：${printUser}    单号：${printNo}', {
    fontSize: 9,
    align: 'center',
    vAlign: 'middle',
    color: '#666666',
  });
  cells[1][0].merge = { rows: 1, cols: 10 };
  for (let c = 1; c < 10; c += 1) cells[1][c] = child();

  // Row 2: 采购单号等
  cells[2][0] = cell('采购单号', labelStyle);
  cells[2][1] = cell('{{采购单号}}', valueStyle);
  cells[2][1].binding = bField('po_no', '采购单号', 'serial_number');
  cells[2][2] = cell('订单日期', labelStyle);
  cells[2][3] = cell('{{订单日期}}', valueStyle);
  cells[2][3].binding = bField('order_date', '订单日期', 'date_time');
  cells[2][3].merge = { rows: 1, cols: 2 };
  cells[2][4] = child();
  cells[2][5] = cell('采购员', labelStyle);
  cells[2][6] = cell('{{采购员}}', valueStyle);
  cells[2][6].binding = bField('buyer_name', '采购员', 'member_picker');
  cells[2][6].merge = { rows: 1, cols: 2 };
  cells[2][7] = child();
  cells[2][8] = cell('入库仓库', labelStyle);
  cells[2][9] = cell('{{入库仓库}}', valueStyle);
  cells[2][9].binding = bField('warehouse_name', '入库仓库', 'select');

  // Row 3: 供应商
  cells[3][0] = cell('供应商名称', labelStyle);
  cells[3][1] = cell('{{供应商名称}}', valueStyle);
  cells[3][1].binding = bField('supplier_name', '供应商名称', 'input_text');
  cells[3][1].merge = { rows: 1, cols: 5 };
  for (let c = 2; c <= 5; c += 1) cells[3][c] = child();
  cells[3][6] = cell('订单总金额', labelStyle);
  cells[3][7] = cell('{{订单总金额}}', valueStyle);
  cells[3][7].binding = bField('total_amount', '订单总金额', 'number');
  cells[3][7].merge = { rows: 1, cols: 3 };
  for (let c = 8; c <= 9; c += 1) cells[3][c] = child();

  // Row 4: 子表标题
  cells[4][0] = cell('采购明细', headerStyle);
  cells[4][0].merge = { rows: 1, cols: 10 };
  for (let c = 1; c < 10; c += 1) cells[4][c] = child();

  // Row 5: 采购明细表头（样板）
  const purchaseHeaders = [
    { label: '物料名称', cols: 2 },
    { label: '规格型号', cols: 1 },
    { label: '数量', cols: 1 },
    { label: '单价', cols: 1 },
    { label: '金额', cols: 1 },
    { label: '交货日期', cols: 2 },
  ];
  let col = 0;
  for (const h of purchaseHeaders) {
    cells[5][col] = cell(h.label, sfHeaderStyle);
    if (h.cols > 1) {
      cells[5][col].merge = { rows: 1, cols: h.cols };
      for (let i = 1; i < h.cols; i += 1) cells[5][col + i] = child();
    }
    col += h.cols;
  }

  // Row 6: 采购明细数据样板（1 行）— value 用短占位，编辑器靠 binding 显示 {{字段名}}
  cells[6][0] = cell('{{物料名称}}', dataStyle);
  cells[6][0].binding = bField('item_name', '物料名称', 'input_text', 'purchase_items');
  cells[6][0].merge = { rows: 1, cols: 2 };
  cells[6][1] = child();
  cells[6][2] = cell('{{规格型号}}', dataStyle);
  cells[6][2].binding = bField('spec_model', '规格型号', 'input_text', 'purchase_items');
  cells[6][3] = cell('{{数量}}', { ...dataStyle, align: 'right' });
  cells[6][3].binding = bField('quantity', '数量', 'number', 'purchase_items');
  cells[6][4] = cell('{{单价}}', { ...dataStyle, align: 'right' });
  cells[6][4].binding = bField('unit_price', '单价', 'number', 'purchase_items');
  cells[6][5] = cell('{{金额}}', { ...dataStyle, align: 'right' });
  cells[6][5].binding = bField('line_amount', '金额', 'number', 'purchase_items');
  cells[6][6] = cell('{{交货日期}}', dataStyle);
  cells[6][6].binding = bField('delivery_date', '交货日期', 'date_time', 'purchase_items');
  cells[6][6].merge = { rows: 1, cols: 2 };
  cells[6][7] = child();
  cells[6][8] = cell('');
  cells[6][9] = cell('');

  // Row 8: 收货记录（纵向：采购明细下方，独占行）
  cells[8][0] = cell('收货记录', headerStyle);
  cells[8][0].merge = { rows: 1, cols: 10 };
  for (let c = 1; c < 10; c += 1) cells[8][c] = child();

  // Row 9: 收货表头
  const receiptHeaders = ['收货日期', '收货数量', '入库仓库', '收货人', '收货备注'];
  for (let c = 0; c < 5; c += 1) {
    cells[9][c] = cell(receiptHeaders[c], sfHeaderStyle);
  }

  // Row 10: 收货数据样板
  const receiptFields = [
    { code: 'receipt_date', label: '收货日期', fieldType: 'date_time' },
    { code: 'receipt_qty', label: '收货数量', fieldType: 'number' },
    { code: 'receipt_warehouse', label: '入库仓库', fieldType: 'input_text' },
    { code: 'receipt_operator', label: '收货人', fieldType: 'member_picker' },
    { code: 'receipt_note', label: '收货备注', fieldType: 'textarea' },
  ];
  for (let c = 0; c < 5; c += 1) {
    const f = receiptFields[c];
    cells[10][c] = cell(`{{${f.label}}}`, dataStyle);
    cells[10][c].binding = bField(f.code, f.label, f.fieldType, 'receipt_records');
  }

  // Row 12: 付款记录（继续向下，禁止与收货同行）
  cells[12][0] = cell('付款记录', headerStyle);
  cells[12][0].merge = { rows: 1, cols: 10 };
  for (let c = 1; c < 10; c += 1) cells[12][c] = child();

  // Row 13: 付款表头
  const paymentHeaders = ['付款日期', '付款金额', '付款方式', '凭证号'];
  for (let c = 0; c < 4; c += 1) {
    cells[13][c] = cell(paymentHeaders[c], sfHeaderStyle);
  }

  // Row 14: 付款数据样板
  const paymentFields = [
    { code: 'payment_date', label: '付款日期', fieldType: 'date_time' },
    { code: 'payment_amount', label: '付款金额', fieldType: 'number' },
    { code: 'payment_method', label: '付款方式', fieldType: 'select' },
    { code: 'payment_voucher', label: '凭证号', fieldType: 'input_text' },
  ];
  for (let c = 0; c < 4; c += 1) {
    const f = paymentFields[c];
    cells[14][c] = cell(`{{${f.label}}}`, dataStyle);
    cells[14][c].binding = bField(f.code, f.label, f.fieldType, 'payment_records');
  }

  // Row 16: 备注
  cells[16][0] = cell('备注', labelStyle);
  cells[16][1] = cell('{{备注}}', valueStyle);
  cells[16][1].binding = bField('remark', '备注', 'textarea');
  cells[16][1].merge = { rows: 1, cols: 9 };
  for (let c = 2; c < 10; c += 1) cells[16][c] = child();

  const cloneRow = (r: number, c1: number, c2: number) =>
    cells[r].slice(c1, c2 + 1).map((c) => ({
      value: c.value,
      style: { ...c.style },
      merge: c.merge
        ? 'parent' in c.merge
          ? { parent: c.merge.parent }
          : { rows: c.merge.rows, cols: c.merge.cols }
        : null,
      binding: c.binding ? { ...c.binding } : null,
    }));

  // 采购明细只用到列 0–7（物料跨2列…交货跨2列），不要带尾部空列 8–9
  const purchaseMerges = [
    { r1: 0, c1: 0, r2: 0, c2: 1 }, // 表头「物料名称」
    { r1: 0, c1: 6, r2: 0, c2: 7 }, // 表头「交货日期」
    { r1: 1, c1: 0, r2: 1, c2: 1 }, // 数据物料名称
    { r1: 1, c1: 6, r2: 1, c2: 7 }, // 数据交货日期
  ];

  const subformRegions: SubformRegionV2[] = [
    {
      id: 'sf_purchase_items_demo',
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: 'purchase_items',
          subformFieldCode: 'purchase_items',
          subformLabel: '采购明细',
          isPrimary: true,
        },
      ],
      cells: [cloneRow(5, 0, 7), cloneRow(6, 0, 7)],
      rowHeights: [28, 28],
      colWidths: [120, 88, 72, 72, 72, 88, 88, 80],
      merges: purchaseMerges,
      anchorRow: 5,
      anchorCol: 0,
      spanRows: 2,
      spanCols: 8,
      dataRangeMode: 'all',
      pageBreakMode: 'auto',
      repeatHeaderOnNewPage: true,
      preventRowSplit: true,
    },
    {
      id: makeSubformRegionId(),
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: 'receipt_records',
          subformFieldCode: 'receipt_records',
          subformLabel: '收货记录',
          isPrimary: true,
        },
      ],
      cells: [cloneRow(9, 0, 4), cloneRow(10, 0, 4)],
      rowHeights: [28, 28],
      colWidths: Array(5).fill(108),
      merges: [],
      anchorRow: 9,
      anchorCol: 0,
      spanRows: 2,
      spanCols: 5,
      dataRangeMode: 'all',
      pageBreakMode: 'auto',
      repeatHeaderOnNewPage: true,
      preventRowSplit: true,
    },
    {
      id: makeSubformRegionId(),
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: 'payment_records',
          subformFieldCode: 'payment_records',
          subformLabel: '付款记录',
          isPrimary: true,
        },
      ],
      cells: [cloneRow(13, 0, 3), cloneRow(14, 0, 3)],
      rowHeights: [28, 28],
      colWidths: Array(4).fill(120),
      merges: [],
      anchorRow: 13,
      anchorCol: 0,
      spanRows: 2,
      spanCols: 4,
      dataRangeMode: 'all',
      pageBreakMode: 'auto',
      repeatHeaderOnNewPage: true,
      preventRowSplit: true,
    },
  ];

  const printOptions: PrintOptions = {
    backgroundEnabled: false,
    watermarkEnabled: false,
    watermarkText: '',
    watermarkOpacity: 15,
    watermarkAngle: -30,
    heightMode: 'fixed',
    repeatHeader: true,
    printPurpose: 'document',
  };

  const paper: PaperSettings = {
    type: 'A4',
    orientation: 'portrait',
    margins: { top: 15, bottom: 15, left: 15, right: 15 },
    zoom: 1,
  };

  const allRowHeights: number[] = Array(ROWS).fill(28);
  allRowHeights[0] = 36;
  allRowHeights[1] = 28;

  // A4 可打印宽约 680px：10 列默认略宽，铺满页内
  const allColWidths = [96, 120, 88, 72, 72, 72, 100, 88, 88, 80];
  // 子表 colWidths 与整表对齐（同一套列，不再各算各的）
  if (subformRegions[0]) {
    subformRegions[0].colWidths = allColWidths.slice(0, subformRegions[0].spanCols);
  }
  if (subformRegions[1]) {
    subformRegions[1].colWidths = allColWidths.slice(0, subformRegions[1].spanCols);
  }
  if (subformRegions[2]) {
    subformRegions[2].colWidths = allColWidths.slice(0, subformRegions[2].spanCols);
  }

  return {
    cells,
    rowHeights: allRowHeights,
    colWidths: allColWidths,
    merges: [
      { r1: 0, c1: 0, r2: 0, c2: 9 },
      { r1: 1, c1: 0, r2: 1, c2: 9 },
      { r1: 2, c1: 3, r2: 2, c2: 4 },
      { r1: 2, c1: 6, r2: 2, c2: 7 },
      { r1: 3, c1: 1, r2: 3, c2: 5 },
      { r1: 3, c1: 7, r2: 3, c2: 9 },
      { r1: 4, c1: 0, r2: 4, c2: 9 },
      { r1: 5, c1: 0, r2: 5, c2: 1 },
      { r1: 5, c1: 6, r2: 5, c2: 7 },
      { r1: 6, c1: 0, r2: 6, c2: 1 },
      { r1: 6, c1: 6, r2: 6, c2: 7 },
      { r1: 8, c1: 0, r2: 8, c2: 9 },
      { r1: 12, c1: 0, r2: 12, c2: 9 },
      { r1: 16, c1: 1, r2: 16, c2: 9 },
    ],
    printOptions,
    paper,
    repeatRows: [],
    subformRegions,
  };
}

/** Studio 布局练习样板规格（进「我的打印模板」，不进平台库） */
export interface SeedTemplateSpec {
  name: string;
  isDefault?: boolean;
  build: () => TemplateData;
}

function cloneBlankGrid(rows: number, cols: number): Cell[][] {
  return Array.from({ length: rows }, () => Array.from({ length: cols }, () => cell('')));
}

/** 场景：仅主表字段，无子表（测全选居中、合并标题调列宽） */
export function buildSeedTemplateMainOnly(): TemplateData {
  const COLS = 8;
  const ROWS = 12;
  const cells = cloneBlankGrid(ROWS, COLS);
  const title: CellStyle = { bold: true, fontSize: 16, align: 'center', vAlign: 'middle' };
  const label: CellStyle = {
    bold: true,
    fontSize: 11,
    vAlign: 'middle',
    border: { top: true, bottom: true, left: true },
  };
  const value: CellStyle = {
    fontSize: 11,
    vAlign: 'middle',
    border: { top: true, bottom: true, right: true },
  };

  cells[0][0] = cell('简易采购单（无明细表）', title);
  cells[0][0].merge = { rows: 1, cols: 8 };
  for (let c = 1; c < 8; c += 1) cells[0][c] = child();

  cells[1][0] = cell('单号', label);
  cells[1][1] = cell('{{采购单号}}', value);
  cells[1][1].binding = bField('po_no', '采购单号', 'serial_number');
  cells[1][2] = cell('日期', label);
  cells[1][3] = cell('{{订单日期}}', value);
  cells[1][3].binding = bField('order_date', '订单日期', 'date_time');
  cells[1][4] = cell('采购员', label);
  cells[1][5] = cell('{{采购员}}', value);
  cells[1][5].binding = bField('buyer_name', '采购员', 'member_picker');
  cells[1][5].merge = { rows: 1, cols: 2 };
  cells[1][6] = child();

  cells[2][0] = cell('供应商', label);
  cells[2][1] = cell('{{供应商名称}}', value);
  cells[2][1].binding = bField('supplier_name', '供应商名称', 'input_text');
  cells[2][1].merge = { rows: 1, cols: 3 };
  cells[2][2] = child();
  cells[2][3] = child();
  cells[2][4] = cell('仓库', label);
  cells[2][5] = cell('{{入库仓库}}', value);
  cells[2][5].binding = bField('warehouse_name', '入库仓库', 'select');
  cells[2][5].merge = { rows: 1, cols: 2 };
  cells[2][6] = child();

  cells[3][0] = cell('金额', label);
  cells[3][1] = cell('{{订单总金额}}', { ...value, align: 'right' });
  cells[3][1].binding = bField('total_amount', '订单总金额', 'number');
  cells[3][2] = cell('备注', label);
  cells[3][3] = cell('{{备注}}', value);
  cells[3][3].binding = bField('remark', '备注', 'textarea');
  cells[3][3].merge = { rows: 1, cols: 4 };
  for (let c = 4; c < 8; c += 1) cells[3][c] = child();

  cells[5][0] = cell('（本单无明细子表）', {
    fontSize: 10,
    color: '#666',
    align: 'left',
    vAlign: 'middle',
  });
  cells[5][0].merge = { rows: 1, cols: 8 };
  for (let c = 1; c < 8; c += 1) cells[5][c] = child();

  return {
    cells,
    rowHeights: Array(ROWS)
      .fill(28)
      .map((h, i) => (i === 0 ? 40 : h)),
    colWidths: [88, 120, 72, 100, 72, 100, 72, 88],
    merges: [
      { r1: 0, c1: 0, r2: 0, c2: 7 },
      { r1: 1, c1: 5, r2: 1, c2: 6 },
      { r1: 2, c1: 1, r2: 2, c2: 3 },
      { r1: 2, c1: 5, r2: 2, c2: 6 },
      { r1: 3, c1: 3, r2: 3, c2: 6 },
      { r1: 5, c1: 0, r2: 5, c2: 7 },
    ],
    printOptions: {
      backgroundEnabled: false,
      watermarkEnabled: false,
      watermarkText: '',
      watermarkOpacity: 20,
      watermarkAngle: -30,
      heightMode: 'fixed',
      repeatHeader: false,
      printPurpose: 'document',
    },
    paper: {
      type: 'A4',
      orientation: 'portrait',
      margins: { top: 15, bottom: 15, left: 15, right: 15 },
      zoom: 1,
    },
    repeatRows: [],
    subformRegions: [],
  };
}

/** 场景：单子表采购明细（测子表居中 + 拖列宽同步预览） */
export function buildSeedTemplateSingleSubform(): TemplateData {
  const COLS = 8;
  const ROWS = 16;
  const cells = cloneBlankGrid(ROWS, COLS);
  const title: CellStyle = { bold: true, fontSize: 18, align: 'center', vAlign: 'middle' };
  const hdr: CellStyle = {
    bold: true,
    fontSize: 11,
    align: 'center',
    vAlign: 'middle',
    fill: '#f5f5f5',
    border: { top: true, right: true, bottom: true, left: true },
  };
  const data: CellStyle = {
    fontSize: 11,
    align: 'center',
    vAlign: 'middle',
    border: { top: true, right: true, bottom: true, left: true },
  };
  const label: CellStyle = { bold: true, fontSize: 11, vAlign: 'middle' };

  cells[0][0] = cell('采购明细打印（单子表）', title);
  cells[0][0].merge = { rows: 1, cols: 8 };
  for (let c = 1; c < 8; c += 1) cells[0][c] = child();

  cells[1][0] = cell('单号', label);
  cells[1][1] = cell('{{采购单号}}', {});
  cells[1][1].binding = bField('po_no', '采购单号', 'serial_number');
  cells[1][2] = cell('供应商', label);
  cells[1][3] = cell('{{供应商名称}}', {});
  cells[1][3].binding = bField('supplier_name', '供应商名称', 'input_text');
  cells[1][3].merge = { rows: 1, cols: 4 };
  for (let c = 4; c < 8; c += 1) cells[1][c] = child();

  const headers = ['物料名称', '规格', '数量', '单价', '金额', '交货日'];
  const fields = [
    { code: 'item_name', label: '物料名称', fieldType: 'input_text' },
    { code: 'spec_model', label: '规格型号', fieldType: 'input_text' },
    { code: 'quantity', label: '数量', fieldType: 'number' },
    { code: 'unit_price', label: '单价', fieldType: 'number' },
    { code: 'line_amount', label: '金额', fieldType: 'number' },
    { code: 'delivery_date', label: '交货日期', fieldType: 'date_time' },
  ];
  for (let c = 0; c < 6; c += 1) {
    cells[3][c] = cell(headers[c], hdr);
    cells[4][c] = cell(`{{${fields[c].label}}}`, data);
    cells[4][c].binding = bField(
      fields[c].code,
      fields[c].label,
      fields[c].fieldType,
      'purchase_items',
    );
  }

  const regionCols = [130, 90, 70, 70, 80, 100];
  const cloneRow = (r: number, c0: number, c1: number) =>
    cells[r].slice(c0, c1 + 1).map((c) => ({
      value: c.value,
      style: { ...c.style },
      merge: c.merge ? { ...c.merge } : null,
      binding: c.binding ? { ...c.binding } : null,
    }));

  const subformRegions: SubformRegionV2[] = [
    {
      id: 'sf_seed_single_purchase',
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: 'purchase_items',
          subformFieldCode: 'purchase_items',
          subformLabel: '采购明细',
          isPrimary: true,
        },
      ],
      cells: [cloneRow(3, 0, 5), cloneRow(4, 0, 5)],
      rowHeights: [28, 28],
      colWidths: regionCols,
      merges: [],
      anchorRow: 3,
      anchorCol: 0,
      spanRows: 2,
      spanCols: 6,
      dataRangeMode: 'all',
      pageBreakMode: 'auto',
      repeatHeaderOnNewPage: true,
      preventRowSplit: true,
    },
  ];

  return {
    cells,
    rowHeights: Array(ROWS)
      .fill(28)
      .map((h, i) => (i === 0 ? 36 : h)),
    colWidths: [...regionCols, 80, 80],
    merges: [
      { r1: 0, c1: 0, r2: 0, c2: 7 },
      { r1: 1, c1: 3, r2: 1, c2: 6 },
    ],
    printOptions: {
      backgroundEnabled: false,
      watermarkEnabled: false,
      watermarkText: '',
      watermarkOpacity: 12,
      watermarkAngle: -25,
      heightMode: 'fixed',
      repeatHeader: true,
      printPurpose: 'document',
    },
    paper: {
      type: 'A4',
      orientation: 'portrait',
      margins: { top: 12, bottom: 12, left: 12, right: 12 },
      zoom: 1,
    },
    repeatRows: [],
    subformRegions,
  };
}

/** 场景：横向纸张 + 固定行高（测不换行裁切） */
export function buildSeedTemplateLandscapeFixed(): TemplateData {
  const base = buildSeedTemplateSingleSubform();
  base.paper = {
    type: 'A4',
    orientation: 'landscape',
    margins: { top: 10, bottom: 10, left: 12, right: 12 },
    zoom: 1,
  };
  base.printOptions = {
    ...base.printOptions!,
    heightMode: 'fixed',
    watermarkEnabled: false,
  };
  base.cells[0][0] = cell('横版固定行高预览', {
    bold: true,
    fontSize: 16,
    align: 'center',
    vAlign: 'middle',
  });
  return base;
}

/** 场景：仅收货记录子表（与采购明细区分，测另一套列布局） */
export function buildSeedTemplateReceiptOnly(): TemplateData {
  const COLS = 8;
  const ROWS = 14;
  const cells = cloneBlankGrid(ROWS, COLS);
  const title: CellStyle = {
    bold: true,
    fontSize: 16,
    align: 'center',
    vAlign: 'middle',
  };
  const label: CellStyle = { bold: true, fontSize: 11, vAlign: 'middle' };
  const hdr: CellStyle = {
    bold: true,
    fontSize: 11,
    align: 'center',
    vAlign: 'middle',
    fill: '#f5f5f5',
    border: { top: true, right: true, bottom: true, left: true },
  };
  const data: CellStyle = {
    fontSize: 11,
    align: 'center',
    vAlign: 'middle',
    border: { top: true, right: true, bottom: true, left: true },
  };

  cells[0][0] = cell('收货入库单', title);
  cells[0][0].merge = { rows: 1, cols: 8 };
  for (let c = 1; c < 8; c += 1) cells[0][c] = child();

  cells[1][0] = cell('单号', label);
  cells[1][1] = cell('{{采购单号}}', {});
  cells[1][1].binding = bField('po_no', '采购单号', 'serial_number');
  cells[1][2] = cell('仓库', label);
  cells[1][3] = cell('{{入库仓库}}', {});
  cells[1][3].binding = bField('warehouse_name', '入库仓库', 'select');
  cells[1][4] = cell('采购员', label);
  cells[1][5] = cell('{{采购员}}', {});
  cells[1][5].binding = bField('buyer_name', '采购员', 'member_picker');
  cells[1][5].merge = { rows: 1, cols: 2 };
  cells[1][6] = child();

  const headers = ['收货日期', '收货数量', '入库仓库', '收货人', '收货备注'];
  const fields = [
    { code: 'receipt_date', label: '收货日期', fieldType: 'date_time' },
    { code: 'receipt_qty', label: '收货数量', fieldType: 'number' },
    { code: 'receipt_warehouse', label: '入库仓库', fieldType: 'input_text' },
    { code: 'receipt_operator', label: '收货人', fieldType: 'member_picker' },
    { code: 'receipt_note', label: '收货备注', fieldType: 'textarea' },
  ];
  for (let c = 0; c < 5; c += 1) {
    cells[3][c] = cell(headers[c], hdr);
    cells[4][c] = cell(`{{${fields[c].label}}}`, data);
    cells[4][c].binding = bField(
      fields[c].code,
      fields[c].label,
      fields[c].fieldType,
      'receipt_records',
    );
  }

  const regionCols = [110, 90, 120, 90, 160];
  const cloneRow = (r: number, c0: number, c1: number) =>
    cells[r].slice(c0, c1 + 1).map((c) => ({
      value: c.value,
      style: { ...c.style },
      merge: c.merge ? { ...c.merge } : null,
      binding: c.binding ? { ...c.binding } : null,
    }));

  const subformRegions: SubformRegionV2[] = [
    {
      id: 'sf_seed_receipt_only',
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: 'receipt_records',
          subformFieldCode: 'receipt_records',
          subformLabel: '收货记录',
          isPrimary: true,
        },
      ],
      cells: [cloneRow(3, 0, 4), cloneRow(4, 0, 4)],
      rowHeights: [28, 28],
      colWidths: regionCols,
      merges: [],
      anchorRow: 3,
      anchorCol: 0,
      spanRows: 2,
      spanCols: 5,
      dataRangeMode: 'all',
      pageBreakMode: 'auto',
      repeatHeaderOnNewPage: true,
      preventRowSplit: true,
    },
  ];

  return {
    cells,
    rowHeights: Array(ROWS)
      .fill(28)
      .map((h, i) => (i === 0 ? 36 : h)),
    colWidths: [...regionCols, 80, 80, 80],
    merges: [
      { r1: 0, c1: 0, r2: 0, c2: 7 },
      { r1: 1, c1: 5, r2: 1, c2: 6 },
    ],
    printOptions: {
      backgroundEnabled: false,
      watermarkEnabled: false,
      watermarkText: '',
      watermarkOpacity: 15,
      watermarkAngle: -30,
      heightMode: 'fixed',
      repeatHeader: true,
      printPurpose: 'document',
    },
    paper: {
      type: 'A4',
      orientation: 'portrait',
      margins: { top: 14, bottom: 14, left: 14, right: 14 },
      zoom: 1,
    },
    repeatRows: [],
    subformRegions,
  };
}

/** 场景：仅付款记录子表（对账风格） */
export function buildSeedTemplatePaymentOnly(): TemplateData {
  const COLS = 8;
  const ROWS = 14;
  const cells = cloneBlankGrid(ROWS, COLS);
  const title: CellStyle = {
    bold: true,
    fontSize: 16,
    align: 'center',
    vAlign: 'middle',
  };
  const label: CellStyle = { bold: true, fontSize: 11, vAlign: 'middle' };
  const hdr: CellStyle = {
    bold: true,
    fontSize: 11,
    align: 'center',
    vAlign: 'middle',
    fill: '#f5f5f5',
    border: { top: true, right: true, bottom: true, left: true },
  };
  const data: CellStyle = {
    fontSize: 11,
    align: 'center',
    vAlign: 'middle',
    border: { top: true, right: true, bottom: true, left: true },
  };

  cells[0][0] = cell('付款对账单', title);
  cells[0][0].merge = { rows: 1, cols: 8 };
  for (let c = 1; c < 8; c += 1) cells[0][c] = child();

  cells[1][0] = cell('单号', label);
  cells[1][1] = cell('{{采购单号}}', {});
  cells[1][1].binding = bField('po_no', '采购单号', 'serial_number');
  cells[1][2] = cell('供应商', label);
  cells[1][3] = cell('{{供应商名称}}', {});
  cells[1][3].binding = bField('supplier_name', '供应商名称', 'input_text');
  cells[1][3].merge = { rows: 1, cols: 2 };
  cells[1][4] = child();
  cells[1][5] = cell('总金额', label);
  cells[1][6] = cell('{{订单总金额}}', { align: 'right' });
  cells[1][6].binding = bField('total_amount', '订单总金额', 'number');
  cells[1][6].merge = { rows: 1, cols: 2 };
  cells[1][7] = child();

  const headers = ['付款日期', '付款金额', '付款方式', '凭证号'];
  const fields = [
    { code: 'payment_date', label: '付款日期', fieldType: 'date_time' },
    { code: 'payment_amount', label: '付款金额', fieldType: 'number' },
    { code: 'payment_method', label: '付款方式', fieldType: 'select' },
    { code: 'payment_voucher', label: '凭证号', fieldType: 'input_text' },
  ];
  for (let c = 0; c < 4; c += 1) {
    cells[3][c] = cell(headers[c], hdr);
    cells[4][c] = cell(`{{${fields[c].label}}}`, data);
    cells[4][c].binding = bField(
      fields[c].code,
      fields[c].label,
      fields[c].fieldType,
      'payment_records',
    );
  }

  const regionCols = [120, 110, 100, 140];
  const cloneRow = (r: number, c0: number, c1: number) =>
    cells[r].slice(c0, c1 + 1).map((c) => ({
      value: c.value,
      style: { ...c.style },
      merge: c.merge ? { ...c.merge } : null,
      binding: c.binding ? { ...c.binding } : null,
    }));

  const subformRegions: SubformRegionV2[] = [
    {
      id: 'sf_seed_payment_only',
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: 'payment_records',
          subformFieldCode: 'payment_records',
          subformLabel: '付款记录',
          isPrimary: true,
        },
      ],
      cells: [cloneRow(3, 0, 3), cloneRow(4, 0, 3)],
      rowHeights: [28, 28],
      colWidths: regionCols,
      merges: [],
      anchorRow: 3,
      anchorCol: 0,
      spanRows: 2,
      spanCols: 4,
      dataRangeMode: 'all',
      pageBreakMode: 'auto',
      repeatHeaderOnNewPage: true,
      preventRowSplit: true,
    },
  ];

  return {
    cells,
    rowHeights: Array(ROWS)
      .fill(28)
      .map((h, i) => (i === 0 ? 36 : h)),
    colWidths: [...regionCols, 90, 90, 90, 90],
    merges: [
      { r1: 0, c1: 0, r2: 0, c2: 7 },
      { r1: 1, c1: 3, r2: 1, c2: 4 },
      { r1: 1, c1: 6, r2: 1, c2: 7 },
    ],
    printOptions: {
      backgroundEnabled: false,
      watermarkEnabled: false,
      watermarkText: '',
      watermarkOpacity: 10,
      watermarkAngle: -20,
      heightMode: 'fixed',
      repeatHeader: true,
      printPurpose: 'document',
    },
    paper: {
      type: 'A4',
      orientation: 'portrait',
      margins: { top: 14, bottom: 14, left: 14, right: 14 },
      zoom: 1,
    },
    repeatRows: [],
    subformRegions,
  };
}

/** 场景：窄列紧凑表（测红线内对齐纸张 / 长文换行） */
export function buildSeedTemplateCompactNarrow(): TemplateData {
  const COLS = 10;
  const ROWS = 12;
  const cells = cloneBlankGrid(ROWS, COLS);
  const title: CellStyle = {
    bold: true,
    fontSize: 16,
    align: 'center',
    vAlign: 'middle',
  };
  const hdr: CellStyle = {
    bold: true,
    fontSize: 10,
    align: 'center',
    vAlign: 'middle',
    fill: '#f5f5f5',
    border: { top: true, right: true, bottom: true, left: true },
  };
  const data: CellStyle = {
    fontSize: 10,
    align: 'left',
    vAlign: 'middle',
    border: { top: true, right: true, bottom: true, left: true },
  };
  const label: CellStyle = { bold: true, fontSize: 10, vAlign: 'middle' };

  cells[0][0] = cell('明细清单', title);
  cells[0][0].merge = { rows: 1, cols: 10 };
  for (let c = 1; c < 10; c += 1) cells[0][c] = child();

  cells[1][0] = cell('单号', label);
  cells[1][1] = cell('{{采购单号}}', {});
  cells[1][1].binding = bField('po_no', '采购单号', 'serial_number');
  cells[1][2] = cell('供应商', label);
  cells[1][3] = cell('{{供应商名称}}', {});
  cells[1][3].binding = bField('supplier_name', '供应商名称', 'input_text');
  cells[1][3].merge = { rows: 1, cols: 3 };
  for (let c = 4; c <= 5; c += 1) cells[1][c] = child();
  cells[1][6] = cell('金额', label);
  cells[1][7] = cell('{{订单总金额}}', { align: 'right' });
  cells[1][7].binding = bField('total_amount', '订单总金额', 'number');
  cells[1][7].merge = { rows: 1, cols: 3 };
  for (let c = 8; c <= 9; c += 1) cells[1][c] = child();

  const headers = ['物料', '规格', '数量', '单价', '金额', '交货'];
  const fields = [
    { code: 'item_name', label: '物料名称', fieldType: 'input_text' },
    { code: 'spec_model', label: '规格型号', fieldType: 'input_text' },
    { code: 'quantity', label: '数量', fieldType: 'number' },
    { code: 'unit_price', label: '单价', fieldType: 'number' },
    { code: 'line_amount', label: '金额', fieldType: 'number' },
    { code: 'delivery_date', label: '交货日期', fieldType: 'date_time' },
  ];
  for (let c = 0; c < 6; c += 1) {
    cells[3][c] = cell(headers[c], hdr);
    cells[4][c] = cell(`{{${fields[c].label}}}`, data);
    cells[4][c].binding = bField(
      fields[c].code,
      fields[c].label,
      fields[c].fieldType,
      'purchase_items',
    );
  }

  // 故意偏窄，便于验收「对齐纸张」与长文换行
  const regionCols = [72, 56, 48, 48, 56, 64];
  const cloneRow = (r: number, c0: number, c1: number) =>
    cells[r].slice(c0, c1 + 1).map((c) => ({
      value: c.value,
      style: { ...c.style },
      merge: c.merge ? { ...c.merge } : null,
      binding: c.binding ? { ...c.binding } : null,
    }));

  const subformRegions: SubformRegionV2[] = [
    {
      id: 'sf_seed_compact_narrow',
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: 'purchase_items',
          subformFieldCode: 'purchase_items',
          subformLabel: '采购明细',
          isPrimary: true,
        },
      ],
      cells: [cloneRow(3, 0, 5), cloneRow(4, 0, 5)],
      rowHeights: [26, 26],
      colWidths: regionCols,
      merges: [],
      anchorRow: 3,
      anchorCol: 0,
      spanRows: 2,
      spanCols: 6,
      dataRangeMode: 'all',
      pageBreakMode: 'auto',
      repeatHeaderOnNewPage: true,
      preventRowSplit: true,
    },
  ];

  const colWidths = [...regionCols, 48, 48, 48, 48];
  return {
    cells,
    rowHeights: Array(ROWS)
      .fill(26)
      .map((h, i) => (i === 0 ? 32 : h)),
    colWidths,
    merges: [
      { r1: 0, c1: 0, r2: 0, c2: 9 },
      { r1: 1, c1: 3, r2: 1, c2: 5 },
      { r1: 1, c1: 7, r2: 1, c2: 9 },
    ],
    printOptions: {
      backgroundEnabled: false,
      watermarkEnabled: false,
      watermarkText: '',
      watermarkOpacity: 12,
      watermarkAngle: -30,
      heightMode: 'fixed',
      repeatHeader: true,
      printPurpose: 'document',
    },
    paper: {
      type: 'A4',
      orientation: 'portrait',
      margins: { top: 12, bottom: 12, left: 12, right: 12 },
      zoom: 1,
    },
    repeatRows: [],
    subformRegions,
  };
}

function hfCell(
  value: string,
  align: 'left' | 'center' | 'right',
  systemKey?: string,
  label?: string,
): Cell {
  const c = cell(value, { align, fontSize: 9, color: '#666' });
  if (systemKey && label) {
    c.binding = { type: 'system', systemKey, label };
  }
  return c;
}

/** 场景：页眉左单号 / 中页码 / 右日期；页脚总页数 — 演示页眉页脚对齐 */
export function buildSeedTemplateHeaderFooterPages(): TemplateData {
  const COLS = 8;
  const ROWS = 12;
  const cells = cloneBlankGrid(ROWS, COLS);
  const title: CellStyle = {
    bold: true,
    fontSize: 16,
    align: 'center',
    vAlign: 'middle',
  };
  const label: CellStyle = {
    bold: true,
    fontSize: 11,
    vAlign: 'middle',
    border: { top: true, bottom: true, left: true },
  };
  const value: CellStyle = {
    fontSize: 11,
    vAlign: 'middle',
    border: { top: true, bottom: true, right: true },
  };

  cells[0][0] = cell('采购单据', title);
  cells[0][0].merge = { rows: 1, cols: 8 };
  for (let c = 1; c < 8; c += 1) cells[0][c] = child();

  cells[1][0] = cell('采购单号', label);
  cells[1][1] = cell('{{采购单号}}', value);
  cells[1][1].binding = bField('po_no', '采购单号', 'serial_number');
  cells[1][2] = cell('供应商', label);
  cells[1][3] = cell('{{供应商名称}}', value);
  cells[1][3].binding = bField('supplier_name', '供应商名称', 'input_text');
  cells[1][3].merge = { rows: 1, cols: 3 };
  cells[1][4] = child();
  cells[1][5] = child();
  cells[1][6] = cell('金额', label);
  cells[1][7] = cell('{{订单总金额}}', { ...value, align: 'right' });
  cells[1][7].binding = bField('total_amount', '订单总金额', 'number');

  cells[3][0] = cell('备注', { bold: true, fontSize: 10, vAlign: 'middle' });
  cells[3][1] = cell('{{备注}}', { fontSize: 10, vAlign: 'middle' });
  cells[3][1].binding = bField('remark', '备注', 'textarea');
  cells[3][1].merge = { rows: 1, cols: 7 };
  for (let c = 2; c < 8; c += 1) cells[3][c] = child();

  const pageHeader = {
    enabled: true,
    height: 12,
    cells: [
      [
        hfCell('{{流水号}}', 'left', 'serial_number', '流水号'),
        hfCell('{{页码}}', 'center', 'page_number', '页码'),
        hfCell('{{打印日期}}', 'right', 'print_date', '打印日期'),
      ],
    ],
    rowHeights: [28],
    colWidths: [1, 1, 1],
    merges: [],
    excludeFirstPage: false,
  };

  const pageFooter = {
    enabled: true,
    height: 10,
    cells: [
      [
        hfCell('', 'left'),
        hfCell('{{总页数}}', 'center', 'total_pages', '总页数'),
        hfCell('', 'right'),
      ],
    ],
    rowHeights: [24],
    colWidths: [1, 1, 1],
    merges: [],
    excludeFirstPage: false,
  };

  return {
    cells,
    rowHeights: Array(ROWS)
      .fill(28)
      .map((h, i) => (i === 0 ? 40 : h)),
    colWidths: [100, 120, 80, 100, 80, 80, 72, 100],
    merges: [
      { r1: 0, c1: 0, r2: 0, c2: 7 },
      { r1: 1, c1: 3, r2: 1, c2: 5 },
      { r1: 3, c1: 0, r2: 3, c2: 7 },
    ],
    printOptions: {
      backgroundEnabled: false,
      watermarkEnabled: false,
      watermarkText: '',
      watermarkOpacity: 15,
      watermarkAngle: -30,
      heightMode: 'fixed',
      repeatHeader: false,
      printPurpose: 'document',
    },
    paper: {
      type: 'A4',
      orientation: 'portrait',
      margins: { top: 18, bottom: 16, left: 16, right: 16 },
      zoom: 1,
    },
    repeatRows: [],
    pageHeader,
    pageFooter,
    subformRegions: [],
  };
}

/** 场景：A5 纵向小票（测小纸张 + 窄边距） */
export function buildSeedTemplateA5Ticket(): TemplateData {
  const COLS = 4;
  const ROWS = 10;
  const cells = cloneBlankGrid(ROWS, COLS);
  const title: CellStyle = {
    bold: true,
    fontSize: 14,
    align: 'center',
    vAlign: 'middle',
  };
  const line: CellStyle = { fontSize: 10, vAlign: 'middle', border: { bottom: true } };

  cells[0][0] = cell('A5 收款小票', title);
  cells[0][0].merge = { rows: 1, cols: 4 };
  for (let c = 1; c < 4; c += 1) cells[0][c] = child();

  cells[1][0] = cell('单号', { bold: true, fontSize: 10 });
  cells[1][1] = cell('{{采购单号}}', { fontSize: 10 });
  cells[1][1].binding = bField('po_no', '采购单号', 'serial_number');
  cells[1][1].merge = { rows: 1, cols: 3 };
  cells[1][2] = child();
  cells[1][3] = child();

  cells[2][0] = cell('供应商', { bold: true, fontSize: 10 });
  cells[2][1] = cell('{{供应商名称}}', { fontSize: 10 });
  cells[2][1].binding = bField('supplier_name', '供应商名称', 'input_text');
  cells[2][1].merge = { rows: 1, cols: 3 };
  cells[2][2] = child();
  cells[2][3] = child();

  cells[4][0] = cell('应收金额', { bold: true, fontSize: 11 });
  cells[4][1] = cell('{{订单总金额}}', { bold: true, fontSize: 14, align: 'right' });
  cells[4][1].binding = bField('total_amount', '订单总金额', 'number');
  cells[4][1].merge = { rows: 1, cols: 3 };
  cells[4][2] = child();
  cells[4][3] = child();

  cells[6][0] = cell('谢谢惠顾', { ...line, align: 'center', color: '#64748b' });
  cells[6][0].merge = { rows: 1, cols: 4 };
  for (let c = 1; c < 4; c += 1) cells[6][c] = child();

  return {
    cells,
    rowHeights: Array(ROWS)
      .fill(26)
      .map((h, i) => (i === 0 ? 34 : i === 4 ? 36 : h)),
    colWidths: [88, 100, 72, 72],
    merges: [
      { r1: 0, c1: 0, r2: 0, c2: 3 },
      { r1: 1, c1: 1, r2: 1, c2: 3 },
      { r1: 2, c1: 1, r2: 2, c2: 3 },
      { r1: 4, c1: 1, r2: 4, c2: 3 },
      { r1: 6, c1: 0, r2: 6, c2: 3 },
    ],
    printOptions: {
      backgroundEnabled: false,
      watermarkEnabled: false,
      watermarkText: '',
      watermarkOpacity: 10,
      watermarkAngle: -30,
      heightMode: 'fixed',
      repeatHeader: false,
      printPurpose: 'document',
    },
    paper: {
      type: 'A5',
      orientation: 'portrait',
      margins: { top: 8, bottom: 8, left: 8, right: 8 },
      zoom: 1,
    },
    repeatRows: [],
    subformRegions: [],
  };
}

/** 场景：首页不显示页眉页脚（第二页起才有页码） */
export function buildSeedTemplateExcludeFirstHf(): TemplateData {
  const base = buildSeedTemplateHeaderFooterPages();
  // 加长内容便于看出分页；复制说明行
  const cells = base.cells.map((row) =>
    row.map((c) => ({
      ...c,
      style: { ...c.style },
      merge: c.merge ? { ...c.merge } : null,
      binding: c.binding ? { ...c.binding } : null,
    })),
  );
  cells[0][0].value = '采购单据';
  cells[3][0].value = '备注：首页不显示页眉页脚，自第 2 页起显示页码。';
  for (let r = 5; r < 11; r += 1) {
    cells[r][0] = cell('', { fontSize: 11 });
    cells[r][0].merge = { rows: 1, cols: 8 };
    for (let c = 1; c < 8; c += 1) cells[r][c] = child();
  }
  const merges = [
    ...(base.merges ?? []),
    ...Array.from({ length: 6 }, (_, i) => ({ r1: 5 + i, c1: 0, r2: 5 + i, c2: 7 })),
  ];
  return {
    ...base,
    cells,
    rowHeights: Array(12)
      .fill(36)
      .map((h, i) => (i === 0 ? 40 : h)),
    merges,
    pageHeader: base.pageHeader ? { ...base.pageHeader, excludeFirstPage: true } : undefined,
    pageFooter: base.pageFooter ? { ...base.pageFooter, excludeFirstPage: true } : undefined,
  };
}

/** 场景：多层大合并（测合并区只去内部分隔线、外框保留） */
export function buildSeedTemplateBigMerges(): TemplateData {
  const COLS = 8;
  const ROWS = 10;
  const cells = cloneBlankGrid(ROWS, COLS);
  const title: CellStyle = {
    bold: true,
    fontSize: 16,
    align: 'center',
    vAlign: 'middle',
  };
  const block: CellStyle = {
    bold: true,
    fontSize: 12,
    align: 'center',
    vAlign: 'middle',
    fill: '#f5f5f5',
    border: { top: true, right: true, bottom: true, left: true },
  };
  const box: CellStyle = {
    fontSize: 11,
    align: 'center',
    vAlign: 'middle',
    border: { top: true, right: true, bottom: true, left: true },
  };

  cells[0][0] = cell('业务单据', title);
  cells[0][0].merge = { rows: 2, cols: 8 };
  for (let r = 0; r <= 1; r += 1) {
    for (let c = 0; c < 8; c += 1) {
      if (r === 0 && c === 0) continue;
      cells[r][c] = child();
    }
  }

  cells[2][0] = cell('左块（跨 4 列）', block);
  cells[2][0].merge = { rows: 1, cols: 4 };
  for (let c = 1; c < 4; c += 1) cells[2][c] = child();
  cells[2][4] = cell('右块（跨 4 列）', block);
  cells[2][4].merge = { rows: 1, cols: 4 };
  for (let c = 5; c < 8; c += 1) cells[2][c] = child();

  cells[3][0] = cell('采购单号', { ...box, bold: true });
  cells[3][1] = cell('{{采购单号}}', box);
  cells[3][1].binding = bField('po_no', '采购单号', 'serial_number');
  cells[3][1].merge = { rows: 1, cols: 3 };
  cells[3][2] = child();
  cells[3][3] = child();
  cells[3][4] = cell('订单日期', { ...box, bold: true });
  cells[3][5] = cell('{{订单日期}}', box);
  cells[3][5].binding = bField('order_date', '订单日期', 'date_time');
  cells[3][5].merge = { rows: 1, cols: 3 };
  cells[3][6] = child();
  cells[3][7] = child();

  cells[5][0] = cell('整行备注合并区：合并后中间不应再有竖线', {
    ...box,
    align: 'left',
    fill: '#fafafa',
  });
  cells[5][0].merge = { rows: 2, cols: 8 };
  for (let r = 5; r <= 6; r += 1) {
    for (let c = 0; c < 8; c += 1) {
      if (r === 5 && c === 0) continue;
      cells[r][c] = child();
    }
  }

  return {
    cells,
    rowHeights: Array(ROWS)
      .fill(28)
      .map((h, i) => (i === 0 || i === 1 ? 28 : i === 5 || i === 6 ? 32 : h)),
    colWidths: Array(COLS).fill(96),
    merges: [
      { r1: 0, c1: 0, r2: 1, c2: 7 },
      { r1: 2, c1: 0, r2: 2, c2: 3 },
      { r1: 2, c1: 4, r2: 2, c2: 7 },
      { r1: 3, c1: 1, r2: 3, c2: 3 },
      { r1: 3, c1: 5, r2: 3, c2: 7 },
      { r1: 5, c1: 0, r2: 6, c2: 7 },
    ],
    printOptions: {
      backgroundEnabled: false,
      watermarkEnabled: false,
      watermarkText: '',
      watermarkOpacity: 8,
      watermarkAngle: -25,
      heightMode: 'fixed',
      repeatHeader: false,
      printPurpose: 'document',
    },
    paper: {
      type: 'A4',
      orientation: 'portrait',
      margins: { top: 15, bottom: 15, left: 15, right: 15 },
      zoom: 1,
    },
    repeatRows: [],
    subformRegions: [],
  };
}

/**
 * Studio 布局演示样板 —— 只写入「我的打印模板」（开发/验收用），不进「平台打印模板」。
 * 平台完善单据见 seed-platform-presets.ts。
 */
export const STUDIO_DEMO_LAYOUT_CATALOG: SeedTemplateSpec[] = [
  { name: '布局练习·采购订单（含子表）', isDefault: true, build: buildSeedTemplate },
  { name: '布局练习·仅主表（无子表）', build: buildSeedTemplateMainOnly },
  { name: '布局练习·单子表居中明细', build: buildSeedTemplateSingleSubform },
  { name: '布局练习·横版固定行高', build: buildSeedTemplateLandscapeFixed },
  { name: '布局练习·收货入库排版', build: buildSeedTemplateReceiptOnly },
  { name: '布局练习·付款对账排版', build: buildSeedTemplatePaymentOnly },
  { name: '布局练习·紧凑明细列表', build: buildSeedTemplateCompactNarrow },
  { name: '布局练习·页眉页脚页码', build: buildSeedTemplateHeaderFooterPages },
  { name: '布局练习·A5小票', build: buildSeedTemplateA5Ticket },
  { name: '布局练习·首页无页眉', build: buildSeedTemplateExcludeFirstHf },
  { name: '布局练习·大合并标题区', build: buildSeedTemplateBigMerges },
];

/** @deprecated 使用 STUDIO_DEMO_LAYOUT_CATALOG；保留别名避免旧脚本引用报错 */
export const SEED_TEMPLATE_CATALOG = STUDIO_DEMO_LAYOUT_CATALOG;

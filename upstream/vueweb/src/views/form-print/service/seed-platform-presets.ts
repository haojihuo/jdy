/**
 * 平台打印模板：ERP 常用业务单据版式（完善排版）。
 * 仅供「平台打印模板」选用；不会自动写入「我的打印模板」。
 * 字段按各单据典型码绑定；当前表单缺字段时由编辑器橙色格提示替换。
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
  sign: { fontSize: 10, vAlign: 'middle' } as CellStyle,
};

type MetaField = {
  label: string;
  code: string;
  fieldLabel: string;
  fieldType?: string;
  /** 值格合并列数，默认 1 */
  valueCols?: number;
};

type LineCol = {
  header: string;
  code: string;
  fieldLabel: string;
  fieldType?: string;
};

export type PlatformPresetSpec = {
  name: string;
  category: string;
  description: string;
  build: () => TemplateData;
};

function emptyGrid(rows: number, cols: number): Cell[][] {
  return Array.from({ length: rows }, () => Array.from({ length: cols }, () => cell('')));
}

function putMetaRow(cells: Cell[][], r: number, cols: number, fields: MetaField[]): void {
  let c = 0;
  for (const f of fields) {
    if (c >= cols) break;
    const vc = Math.min(f.valueCols ?? 1, cols - c - 1);
    cells[r]![c] = cell(f.label, DOC.label);
    cells[r]![c + 1] = cell(`{{${f.fieldLabel}}}`, DOC.value);
    cells[r]![c + 1]!.binding = bField(f.code, f.fieldLabel, f.fieldType);
    if (vc > 1) {
      cells[r]![c + 1]!.merge = { rows: 1, cols: vc };
      for (let i = 2; i <= vc; i += 1) cells[r]![c + i] = child();
    }
    c += 1 + vc;
  }
}

function putLineHeader(cells: Cell[][], r: number, lineCols: LineCol[]): void {
  lineCols.forEach((col, i) => {
    cells[r]![i] = cell(col.header, DOC.tableHdr);
  });
}

function putLineSample(cells: Cell[][], r: number, lineCols: LineCol[], subformId: string): void {
  lineCols.forEach((col, i) => {
    cells[r]![i] = cell(`{{${col.fieldLabel}}}`, DOC.tableCell);
    cells[r]![i]!.binding = bField(col.code, col.fieldLabel, col.fieldType, subformId);
  });
}

function buildDoc(opts: {
  title: string;
  metaRows: MetaField[][];
  lineSectionTitle?: string;
  lineCols?: LineCol[];
  subformId?: string;
  subformLabel?: string;
  remarkCode?: string;
  remarkLabel?: string;
  signLabels?: string[];
  cols?: number;
  rows?: number;
}): TemplateData {
  const COLS = opts.cols ?? 8;
  const ROWS = opts.rows ?? 18;
  const cells = emptyGrid(ROWS, COLS);
  const merges: { r1: number; c1: number; r2: number; c2: number }[] = [];
  let r = 0;

  cells[r]![0] = cell(opts.title, DOC.title);
  cells[r]![0]!.merge = { rows: 1, cols: COLS };
  for (let c = 1; c < COLS; c += 1) cells[r]![c] = child();
  merges.push({ r1: r, c1: 0, r2: r, c2: COLS - 1 });
  r += 1;

  cells[r]![0] = cell('打印时间：${printDate}    打印人：${printUser}', DOC.meta);
  cells[r]![0]!.merge = { rows: 1, cols: COLS };
  for (let c = 1; c < COLS; c += 1) cells[r]![c] = child();
  merges.push({ r1: r, c1: 0, r2: r, c2: COLS - 1 });
  r += 1;

  for (const row of opts.metaRows) {
    putMetaRow(cells, r, COLS, row);
    // 记录合并
    let c = 0;
    for (const f of row) {
      const vc = Math.min(f.valueCols ?? 1, COLS - c - 1);
      if (vc > 1) merges.push({ r1: r, c1: c + 1, r2: r, c2: c + vc });
      c += 1 + vc;
    }
    r += 1;
  }

  const subformRegions: SubformRegionV2[] = [];
  if (opts.lineCols?.length && opts.subformId) {
    r += 1; // 空一行
    if (opts.lineSectionTitle) {
      cells[r]![0] = cell(opts.lineSectionTitle, { bold: true, fontSize: 11, vAlign: 'middle' });
      cells[r]![0]!.merge = { rows: 1, cols: COLS };
      for (let c = 1; c < COLS; c += 1) cells[r]![c] = child();
      merges.push({ r1: r, c1: 0, r2: r, c2: COLS - 1 });
      r += 1;
    }
    const headerRow = r;
    const span = Math.min(opts.lineCols.length, COLS);
    const lineCols = opts.lineCols.slice(0, span);
    putLineHeader(cells, headerRow, lineCols);
    r += 1;
    const dataRow = r;
    putLineSample(cells, dataRow, lineCols, opts.subformId);
    r += 1;

    const cloneRow = (rowIdx: number, c0: number, n: number) =>
      Array.from({ length: n }, (_, i) => {
        const src = cells[rowIdx]![c0 + i]!;
        return {
          value: src.value,
          style: { ...src.style },
          merge: src.merge ? { ...src.merge } : null,
          binding: src.binding ? { ...src.binding } : null,
        };
      });

    subformRegions.push({
      id: makeSubformRegionId(),
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId: opts.subformId,
          subformFieldCode: opts.subformId,
          subformLabel: opts.subformLabel || '明细',
          isPrimary: true,
        },
      ],
      cells: [cloneRow(headerRow, 0, span), cloneRow(dataRow, 0, span)],
      rowHeights: [28, 28],
      colWidths: Array(span).fill(90),
      merges: [],
      anchorRow: headerRow,
      anchorCol: 0,
      spanRows: 2,
      spanCols: span,
      dataRangeMode: 'all',
      pageBreakMode: 'auto',
      repeatHeaderOnNewPage: true,
      preventRowSplit: true,
    });
  }

  if (opts.remarkCode) {
    r += 1;
    cells[r]![0] = cell(opts.remarkLabel || '备注', DOC.label);
    cells[r]![1] = cell(`{{${opts.remarkLabel || '备注'}}}`, DOC.value);
    cells[r]![1]!.binding = bField(opts.remarkCode, opts.remarkLabel || '备注', 'textarea');
    cells[r]![1]!.merge = { rows: 1, cols: COLS - 1 };
    for (let c = 2; c < COLS; c += 1) cells[r]![c] = child();
    merges.push({ r1: r, c1: 1, r2: r, c2: COLS - 1 });
    r += 1;
  }

  if (opts.signLabels?.length) {
    r += 2;
    const n = opts.signLabels.length;
    const each = Math.max(1, Math.floor(COLS / n));
    opts.signLabels.forEach((lab, i) => {
      const c = i * each;
      if (c >= COLS) return;
      cells[r]![c] = cell(`${lab}：____________`, DOC.sign);
      if (each > 1) {
        cells[r]![c]!.merge = { rows: 1, cols: each };
        for (let j = 1; j < each && c + j < COLS; j += 1) cells[r]![c + j] = child();
        merges.push({ r1: r, c1: c, r2: r, c2: Math.min(COLS - 1, c + each - 1) });
      }
    });
  }

  const colWidths = Array.from({ length: COLS }, () => Math.floor(680 / COLS));
  const rowHeights = Array.from({ length: ROWS }, (_, i) => (i === 0 ? 36 : 28));

  const printOptions: PrintOptions = {
    backgroundEnabled: false,
    watermarkEnabled: false,
    watermarkText: '',
    watermarkOpacity: 0,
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

  return {
    cells,
    rowHeights,
    colWidths,
    merges,
    printOptions,
    paper,
    repeatRows: [],
    subformRegions,
  };
}

/** —— 采购 —— */
function buildPurchaseOrder(): TemplateData {
  return buildDoc({
    title: '采购订单',
    metaRows: [
      [
        {
          label: '采购单号',
          code: 'po_no',
          fieldLabel: '采购单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
        {
          label: '订单日期',
          code: 'order_date',
          fieldLabel: '订单日期',
          fieldType: 'date_time',
          valueCols: 2,
        },
        { label: '采购员', code: 'buyer_name', fieldLabel: '采购员', fieldType: 'member_picker' },
      ],
      [
        {
          label: '供应商',
          code: 'supplier_name',
          fieldLabel: '供应商名称',
          fieldType: 'input_text',
          valueCols: 4,
        },
        { label: '入库仓库', code: 'warehouse_name', fieldLabel: '入库仓库', fieldType: 'select' },
      ],
      [
        {
          label: '订单金额',
          code: 'total_amount',
          fieldLabel: '订单总金额',
          fieldType: 'number',
          valueCols: 2,
        },
      ],
    ],
    lineSectionTitle: '采购明细',
    lineCols: [
      { header: '物料名称', code: 'item_name', fieldLabel: '物料名称', fieldType: 'input_text' },
      { header: '规格型号', code: 'spec_model', fieldLabel: '规格型号', fieldType: 'input_text' },
      { header: '数量', code: 'quantity', fieldLabel: '数量', fieldType: 'number' },
      { header: '单价', code: 'unit_price', fieldLabel: '单价', fieldType: 'number' },
      { header: '金额', code: 'line_amount', fieldLabel: '金额', fieldType: 'number' },
      { header: '交货日期', code: 'delivery_date', fieldLabel: '交货日期', fieldType: 'date_time' },
    ],
    subformId: 'purchase_items',
    subformLabel: '采购明细',
    remarkCode: 'remark',
    remarkLabel: '备注',
    signLabels: ['制单', '审核', '批准'],
  });
}

function buildPurchaseInbound(): TemplateData {
  return buildDoc({
    title: '采购入库单',
    metaRows: [
      [
        {
          label: '入库单号',
          code: 'inbound_no',
          fieldLabel: '入库单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
        {
          label: '入库日期',
          code: 'inbound_date',
          fieldLabel: '入库日期',
          fieldType: 'date_time',
          valueCols: 2,
        },
        { label: '仓库', code: 'warehouse_name', fieldLabel: '入库仓库', fieldType: 'select' },
      ],
      [
        {
          label: '供应商',
          code: 'supplier_name',
          fieldLabel: '供应商名称',
          fieldType: 'input_text',
          valueCols: 3,
        },
        {
          label: '采购单号',
          code: 'po_no',
          fieldLabel: '采购单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
      ],
    ],
    lineSectionTitle: '入库明细',
    lineCols: [
      { header: '物料名称', code: 'item_name', fieldLabel: '物料名称', fieldType: 'input_text' },
      { header: '规格型号', code: 'spec_model', fieldLabel: '规格型号', fieldType: 'input_text' },
      { header: '应收数量', code: 'quantity', fieldLabel: '数量', fieldType: 'number' },
      { header: '实收数量', code: 'receipt_qty', fieldLabel: '收货数量', fieldType: 'number' },
      {
        header: '收货人',
        code: 'receipt_operator',
        fieldLabel: '收货人',
        fieldType: 'member_picker',
      },
    ],
    subformId: 'receipt_records',
    subformLabel: '收货记录',
    remarkCode: 'remark',
    remarkLabel: '备注',
    signLabels: ['仓管', '采购', '财务'],
  });
}

function buildPurchaseReturn(): TemplateData {
  return buildDoc({
    title: '采购退货单',
    metaRows: [
      [
        {
          label: '退货单号',
          code: 'return_no',
          fieldLabel: '退货单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
        {
          label: '退货日期',
          code: 'return_date',
          fieldLabel: '退货日期',
          fieldType: 'date_time',
          valueCols: 2,
        },
        { label: '仓库', code: 'warehouse_name', fieldLabel: '入库仓库', fieldType: 'select' },
      ],
      [
        {
          label: '供应商',
          code: 'supplier_name',
          fieldLabel: '供应商名称',
          fieldType: 'input_text',
          valueCols: 4,
        },
        { label: '原采购单', code: 'po_no', fieldLabel: '采购单号', fieldType: 'serial_number' },
      ],
    ],
    lineSectionTitle: '退货明细',
    lineCols: [
      { header: '物料名称', code: 'item_name', fieldLabel: '物料名称', fieldType: 'input_text' },
      { header: '规格型号', code: 'spec_model', fieldLabel: '规格型号', fieldType: 'input_text' },
      { header: '退货数量', code: 'quantity', fieldLabel: '数量', fieldType: 'number' },
      { header: '单价', code: 'unit_price', fieldLabel: '单价', fieldType: 'number' },
      { header: '金额', code: 'line_amount', fieldLabel: '金额', fieldType: 'number' },
    ],
    subformId: 'purchase_items',
    subformLabel: '采购明细',
    remarkCode: 'remark',
    remarkLabel: '退货原因',
    signLabels: ['申请人', '仓管', '审核'],
  });
}

/** —— 销售 —— */
function buildSalesOrder(): TemplateData {
  return buildDoc({
    title: '销售订单',
    metaRows: [
      [
        {
          label: '销售单号',
          code: 'so_no',
          fieldLabel: '销售单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
        {
          label: '订单日期',
          code: 'so_date',
          fieldLabel: '订单日期',
          fieldType: 'date_time',
          valueCols: 2,
        },
        { label: '业务员', code: 'sales_name', fieldLabel: '业务员', fieldType: 'member_picker' },
      ],
      [
        {
          label: '客户名称',
          code: 'customer_name',
          fieldLabel: '客户名称',
          fieldType: 'input_text',
          valueCols: 4,
        },
        {
          label: '交货日期',
          code: 'delivery_date',
          fieldLabel: '交货日期',
          fieldType: 'date_time',
        },
      ],
      [
        {
          label: '订单金额',
          code: 'so_amount',
          fieldLabel: '订单金额',
          fieldType: 'number',
          valueCols: 2,
        },
      ],
    ],
    lineSectionTitle: '销售明细',
    lineCols: [
      { header: '产品名称', code: 'product_name', fieldLabel: '产品名称', fieldType: 'input_text' },
      { header: '规格型号', code: 'spec_model', fieldLabel: '规格型号', fieldType: 'input_text' },
      { header: '数量', code: 'quantity', fieldLabel: '数量', fieldType: 'number' },
      { header: '单价', code: 'unit_price', fieldLabel: '单价', fieldType: 'number' },
      { header: '金额', code: 'line_amount', fieldLabel: '金额', fieldType: 'number' },
    ],
    subformId: 'sales_items',
    subformLabel: '销售明细',
    remarkCode: 'remark',
    remarkLabel: '备注',
    signLabels: ['制单', '审核', '客户确认'],
  });
}

function buildSalesOutbound(): TemplateData {
  return buildDoc({
    title: '销售出库单',
    metaRows: [
      [
        {
          label: '出库单号',
          code: 'outbound_no',
          fieldLabel: '出库单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
        {
          label: '出库日期',
          code: 'outbound_date',
          fieldLabel: '出库日期',
          fieldType: 'date_time',
          valueCols: 2,
        },
        { label: '仓库', code: 'warehouse_name', fieldLabel: '出库仓库', fieldType: 'select' },
      ],
      [
        {
          label: '客户名称',
          code: 'customer_name',
          fieldLabel: '客户名称',
          fieldType: 'input_text',
          valueCols: 3,
        },
        {
          label: '销售单号',
          code: 'so_no',
          fieldLabel: '销售单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
      ],
    ],
    lineSectionTitle: '出库明细',
    lineCols: [
      { header: '产品名称', code: 'product_name', fieldLabel: '产品名称', fieldType: 'input_text' },
      { header: '规格型号', code: 'spec_model', fieldLabel: '规格型号', fieldType: 'input_text' },
      { header: '出库数量', code: 'quantity', fieldLabel: '数量', fieldType: 'number' },
      { header: '单位', code: 'unit', fieldLabel: '单位', fieldType: 'input_text' },
    ],
    subformId: 'outbound_items',
    subformLabel: '出库明细',
    remarkCode: 'remark',
    remarkLabel: '备注',
    signLabels: ['仓管', '发货', '客户签收'],
  });
}

/** —— 库存 —— */
function buildStockTransfer(): TemplateData {
  return buildDoc({
    title: '库存调拨单',
    metaRows: [
      [
        {
          label: '调拨单号',
          code: 'transfer_no',
          fieldLabel: '调拨单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
        {
          label: '调拨日期',
          code: 'transfer_date',
          fieldLabel: '调拨日期',
          fieldType: 'date_time',
          valueCols: 2,
        },
      ],
      [
        {
          label: '调出仓库',
          code: 'from_warehouse',
          fieldLabel: '调出仓库',
          fieldType: 'select',
          valueCols: 2,
        },
        {
          label: '调入仓库',
          code: 'to_warehouse',
          fieldLabel: '调入仓库',
          fieldType: 'select',
          valueCols: 2,
        },
      ],
    ],
    lineSectionTitle: '调拨明细',
    lineCols: [
      { header: '物料名称', code: 'item_name', fieldLabel: '物料名称', fieldType: 'input_text' },
      { header: '规格型号', code: 'spec_model', fieldLabel: '规格型号', fieldType: 'input_text' },
      { header: '调拨数量', code: 'quantity', fieldLabel: '数量', fieldType: 'number' },
      { header: '单位', code: 'unit', fieldLabel: '单位', fieldType: 'input_text' },
    ],
    subformId: 'transfer_items',
    subformLabel: '调拨明细',
    remarkCode: 'remark',
    remarkLabel: '备注',
    signLabels: ['调出仓', '调入仓', '审核'],
  });
}

function buildStockCount(): TemplateData {
  return buildDoc({
    title: '库存盘点单',
    metaRows: [
      [
        {
          label: '盘点单号',
          code: 'count_no',
          fieldLabel: '盘点单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
        {
          label: '盘点日期',
          code: 'count_date',
          fieldLabel: '盘点日期',
          fieldType: 'date_time',
          valueCols: 2,
        },
        { label: '仓库', code: 'warehouse_name', fieldLabel: '仓库', fieldType: 'select' },
      ],
      [
        {
          label: '盘点人',
          code: 'counter_name',
          fieldLabel: '盘点人',
          fieldType: 'member_picker',
          valueCols: 2,
        },
      ],
    ],
    lineSectionTitle: '盘点明细',
    lineCols: [
      { header: '物料名称', code: 'item_name', fieldLabel: '物料名称', fieldType: 'input_text' },
      { header: '账面数量', code: 'book_qty', fieldLabel: '账面数量', fieldType: 'number' },
      { header: '实盘数量', code: 'actual_qty', fieldLabel: '实盘数量', fieldType: 'number' },
      { header: '差异', code: 'diff_qty', fieldLabel: '差异数量', fieldType: 'number' },
    ],
    subformId: 'count_items',
    subformLabel: '盘点明细',
    remarkCode: 'remark',
    remarkLabel: '备注',
    signLabels: ['盘点人', '仓管', '财务'],
  });
}

/** —— 生产 —— */
function buildProductionOrder(): TemplateData {
  return buildDoc({
    title: '生产工单',
    metaRows: [
      [
        {
          label: '工单号',
          code: 'mo_no',
          fieldLabel: '工单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
        {
          label: '计划开工',
          code: 'plan_start',
          fieldLabel: '计划开工',
          fieldType: 'date_time',
          valueCols: 2,
        },
        { label: '计划完工', code: 'plan_end', fieldLabel: '计划完工', fieldType: 'date_time' },
      ],
      [
        {
          label: '产品名称',
          code: 'product_name',
          fieldLabel: '产品名称',
          fieldType: 'input_text',
          valueCols: 3,
        },
        {
          label: '计划产量',
          code: 'plan_qty',
          fieldLabel: '计划产量',
          fieldType: 'number',
          valueCols: 2,
        },
      ],
      [
        { label: '车间', code: 'workshop', fieldLabel: '车间', fieldType: 'select', valueCols: 2 },
        {
          label: '负责人',
          code: 'owner_name',
          fieldLabel: '负责人',
          fieldType: 'member_picker',
          valueCols: 2,
        },
      ],
    ],
    lineSectionTitle: '用料清单',
    lineCols: [
      { header: '物料名称', code: 'item_name', fieldLabel: '物料名称', fieldType: 'input_text' },
      { header: '规格型号', code: 'spec_model', fieldLabel: '规格型号', fieldType: 'input_text' },
      { header: '需求数量', code: 'quantity', fieldLabel: '数量', fieldType: 'number' },
      { header: '单位', code: 'unit', fieldLabel: '单位', fieldType: 'input_text' },
    ],
    subformId: 'bom_items',
    subformLabel: '用料清单',
    remarkCode: 'remark',
    remarkLabel: '备注',
    signLabels: ['计划', '车间', '品质'],
  });
}

function buildMaterialIssue(): TemplateData {
  return buildDoc({
    title: '生产领料单',
    metaRows: [
      [
        {
          label: '领料单号',
          code: 'issue_no',
          fieldLabel: '领料单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
        {
          label: '领料日期',
          code: 'issue_date',
          fieldLabel: '领料日期',
          fieldType: 'date_time',
          valueCols: 2,
        },
        { label: '工单号', code: 'mo_no', fieldLabel: '工单号', fieldType: 'serial_number' },
      ],
      [
        {
          label: '领料仓库',
          code: 'warehouse_name',
          fieldLabel: '领料仓库',
          fieldType: 'select',
          valueCols: 2,
        },
        {
          label: '领料人',
          code: 'issuer_name',
          fieldLabel: '领料人',
          fieldType: 'member_picker',
          valueCols: 2,
        },
      ],
    ],
    lineSectionTitle: '领料明细',
    lineCols: [
      { header: '物料名称', code: 'item_name', fieldLabel: '物料名称', fieldType: 'input_text' },
      { header: '规格型号', code: 'spec_model', fieldLabel: '规格型号', fieldType: 'input_text' },
      { header: '领料数量', code: 'quantity', fieldLabel: '数量', fieldType: 'number' },
      { header: '单位', code: 'unit', fieldLabel: '单位', fieldType: 'input_text' },
    ],
    subformId: 'issue_items',
    subformLabel: '领料明细',
    remarkCode: 'remark',
    remarkLabel: '备注',
    signLabels: ['领料人', '仓管', '车间'],
  });
}

/** —— 财务 —— */
function buildPaymentVoucher(): TemplateData {
  return buildDoc({
    title: '付款单',
    metaRows: [
      [
        {
          label: '付款单号',
          code: 'pay_no',
          fieldLabel: '付款单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
        {
          label: '付款日期',
          code: 'payment_date',
          fieldLabel: '付款日期',
          fieldType: 'date_time',
          valueCols: 2,
        },
        { label: '付款方式', code: 'payment_method', fieldLabel: '付款方式', fieldType: 'select' },
      ],
      [
        {
          label: '收款方',
          code: 'supplier_name',
          fieldLabel: '供应商名称',
          fieldType: 'input_text',
          valueCols: 3,
        },
        {
          label: '付款金额',
          code: 'payment_amount',
          fieldLabel: '付款金额',
          fieldType: 'number',
          valueCols: 2,
        },
      ],
      [
        {
          label: '凭证号',
          code: 'payment_voucher',
          fieldLabel: '凭证号',
          fieldType: 'input_text',
          valueCols: 2,
        },
      ],
    ],
    lineSectionTitle: '付款明细',
    lineCols: [
      { header: '摘要', code: 'summary', fieldLabel: '摘要', fieldType: 'input_text' },
      { header: '金额', code: 'payment_amount', fieldLabel: '付款金额', fieldType: 'number' },
      { header: '备注', code: 'receipt_note', fieldLabel: '收货备注', fieldType: 'textarea' },
    ],
    subformId: 'payment_records',
    subformLabel: '付款记录',
    remarkCode: 'remark',
    remarkLabel: '备注',
    signLabels: ['经办', '财务', '批准'],
  });
}

function buildReceiptVoucher(): TemplateData {
  return buildDoc({
    title: '收款单',
    metaRows: [
      [
        {
          label: '收款单号',
          code: 'recv_no',
          fieldLabel: '收款单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
        {
          label: '收款日期',
          code: 'recv_date',
          fieldLabel: '收款日期',
          fieldType: 'date_time',
          valueCols: 2,
        },
        { label: '收款方式', code: 'recv_method', fieldLabel: '收款方式', fieldType: 'select' },
      ],
      [
        {
          label: '付款方',
          code: 'customer_name',
          fieldLabel: '客户名称',
          fieldType: 'input_text',
          valueCols: 3,
        },
        {
          label: '收款金额',
          code: 'recv_amount',
          fieldLabel: '收款金额',
          fieldType: 'number',
          valueCols: 2,
        },
      ],
    ],
    lineSectionTitle: '收款明细',
    lineCols: [
      { header: '摘要', code: 'summary', fieldLabel: '摘要', fieldType: 'input_text' },
      { header: '金额', code: 'recv_amount', fieldLabel: '收款金额', fieldType: 'number' },
      { header: '关联单号', code: 'so_no', fieldLabel: '销售单号', fieldType: 'serial_number' },
    ],
    subformId: 'recv_items',
    subformLabel: '收款明细',
    remarkCode: 'remark',
    remarkLabel: '备注',
    signLabels: ['经办', '财务', '出纳'],
  });
}

function buildExpenseClaim(): TemplateData {
  return buildDoc({
    title: '费用报销单',
    metaRows: [
      [
        {
          label: '报销单号',
          code: 'expense_no',
          fieldLabel: '报销单号',
          fieldType: 'serial_number',
          valueCols: 2,
        },
        {
          label: '报销日期',
          code: 'expense_date',
          fieldLabel: '报销日期',
          fieldType: 'date_time',
          valueCols: 2,
        },
        {
          label: '报销人',
          code: 'applicant_name',
          fieldLabel: '报销人',
          fieldType: 'member_picker',
        },
      ],
      [
        {
          label: '部门',
          code: 'department',
          fieldLabel: '部门',
          fieldType: 'department_picker',
          valueCols: 2,
        },
        {
          label: '合计金额',
          code: 'expense_total',
          fieldLabel: '合计金额',
          fieldType: 'number',
          valueCols: 2,
        },
      ],
    ],
    lineSectionTitle: '费用明细',
    lineCols: [
      { header: '费用类型', code: 'expense_type', fieldLabel: '费用类型', fieldType: 'select' },
      { header: '发生日期', code: 'occur_date', fieldLabel: '发生日期', fieldType: 'date_time' },
      { header: '金额', code: 'amount', fieldLabel: '金额', fieldType: 'number' },
      { header: '说明', code: 'note', fieldLabel: '说明', fieldType: 'textarea' },
    ],
    subformId: 'expense_items',
    subformLabel: '费用明细',
    remarkCode: 'remark',
    remarkLabel: '备注',
    signLabels: ['报销人', '部门主管', '财务'],
  });
}

export const PLATFORM_PRESET_CATALOG: PlatformPresetSpec[] = [
  {
    name: '采购订单',
    category: 'purchase',
    description: '向供应商采购的标准订单，含明细与签核栏',
    build: buildPurchaseOrder,
  },
  {
    name: '采购入库单',
    category: 'purchase',
    description: '采购到货入库凭证，关联采购单与收货明细',
    build: buildPurchaseInbound,
  },
  {
    name: '采购退货单',
    category: 'purchase',
    description: '采购退货出库凭证',
    build: buildPurchaseReturn,
  },
  {
    name: '销售订单',
    category: 'sales',
    description: '客户订货单据，含销售明细',
    build: buildSalesOrder,
  },
  {
    name: '销售出库单',
    category: 'sales',
    description: '销售发货出库凭证',
    build: buildSalesOutbound,
  },
  {
    name: '库存调拨单',
    category: 'inventory',
    description: '仓库间物料调拨',
    build: buildStockTransfer,
  },
  {
    name: '库存盘点单',
    category: 'inventory',
    description: '账面与实盘对照',
    build: buildStockCount,
  },
  {
    name: '生产工单',
    category: 'manufacturing',
    description: '生产任务与用料清单',
    build: buildProductionOrder,
  },
  {
    name: '生产领料单',
    category: 'manufacturing',
    description: '生产领料出库凭证',
    build: buildMaterialIssue,
  },
  { name: '付款单', category: 'finance', description: '对外付款凭证', build: buildPaymentVoucher },
  { name: '收款单', category: 'finance', description: '对外收款凭证', build: buildReceiptVoucher },
  {
    name: '费用报销单',
    category: 'finance',
    description: '员工费用报销',
    build: buildExpenseClaim,
  },
];

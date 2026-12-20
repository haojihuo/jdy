import type { WorkBook } from 'xlsx';
import type { CellValue, FormsIoField } from '@/service/api/jdy2-forms-io';

/**
 * 导入导出用到的 xlsx 小工具（低代码第四波 Z1）。xlsx 按需加载，不进首屏包。
 * 安全：写出去的文字单元格如果以 = + - @（以及制表符、回车）开头，前面加一个单引号，表格软件就不会当公式执行；
 * 文件名去掉路径分隔符和表格软件不认的字符。
 */

export type XlsxModule = typeof import('xlsx');

export async function loadXlsx(): Promise<XlsxModule> {
  return import('xlsx');
}

export interface ParsedSheet {
  headers: string[];
  /** 原值（数字、日期序列号、布尔、文字） */
  raw: CellValue[][];
  /** 单元格显示文字（和表格软件里看到的一样） */
  text: string[][];
  /** 每一行对应 Excel 的行号（从 1 起，表头是第 1 行） */
  rowNos: number[];
}

const DANGEROUS_PREFIX = /^[=+\-@\t\r]/;

/** 防公式注入：文字以 = + - @ 制表符 回车 开头的，前面加单引号 */
export function safeCellText(value: string): string {
  return DANGEROUS_PREFIX.test(value) ? `'${value}` : value;
}

export function safeFileBase(name: string): string {
  // eslint-disable-next-line no-control-regex
  const s = name.replace(/[\\/:*?"<>|\u0000-\u001F\u007F]+/g, '').trim().replace(/^[.=+\-@]+/, '');
  return s.slice(0, 60) || '表单数据';
}

function pad(n: number): string {
  return String(n).padStart(2, '0');
}

export function timestampForFile(d = new Date()): string {
  return `${d.getFullYear()}${pad(d.getMonth() + 1)}${pad(d.getDate())}_${pad(d.getHours())}${pad(d.getMinutes())}`;
}

function isBlank(v: unknown): boolean {
  return v === null || v === undefined || (typeof v === 'string' && v.trim() === '');
}

/** 读第一个工作表：第一行是表头，后面是数据；整行都空的跳过 */
export async function parseSheetFile(file: File): Promise<ParsedSheet> {
  const XLSX = await loadXlsx();
  const buf = await file.arrayBuffer();
  const isCsv = /\.csv$/i.test(file.name);
  let wb: WorkBook;
  if (isCsv) {
    // CSV：先按 UTF-8 解，有乱码（常见于 Excel 另存的 GBK）再按 GB18030 解
    let str = new TextDecoder('utf-8').decode(buf);
    if (str.includes('�')) {
      try {
        str = new TextDecoder('gb18030').decode(buf);
      } catch {
        // 浏览器不支持 gb18030 就用 UTF-8 的结果
      }
    }
    wb = XLSX.read(str.replace(/^﻿/, ''), { type: 'string', raw: true });
  } else {
    wb = XLSX.read(buf, { type: 'array', cellDates: false });
  }
  const sheetName = wb.SheetNames[0];
  if (!sheetName) throw new Error('文件里没有工作表');
  const sheet = wb.Sheets[sheetName];
  const raw = XLSX.utils.sheet_to_json<CellValue[]>(sheet, { header: 1, raw: true, defval: null, blankrows: true });
  const text = XLSX.utils.sheet_to_json<string[]>(sheet, { header: 1, raw: false, defval: '', blankrows: true });
  const headerRow = (raw[0] ?? []).map((v) => (v === null || v === undefined ? '' : String(v).trim()));
  let width = headerRow.length;
  while (width > 0 && headerRow[width - 1] === '') width -= 1;
  const headers = headerRow.slice(0, width);
  const out: ParsedSheet = { headers, raw: [], text: [], rowNos: [] };
  for (let i = 1; i < raw.length; i += 1) {
    const r = (raw[i] ?? []).slice(0, width);
    if (r.every(isBlank)) continue;
    const t = (text[i] ?? []).slice(0, width).map((v) => (v === null || v === undefined ? '' : String(v)));
    while (r.length < width) r.push(null);
    while (t.length < width) t.push('');
    out.raw.push(r);
    out.text.push(t);
    out.rowNos.push(i + 1);
  }
  return out;
}

/** 数字、日期这类按原值送（日期序列号服务端认得）；其它按显示文字送 */
export function cellForField(field: FormsIoField, raw: CellValue, text: string): CellValue {
  if (raw === null || raw === undefined) return null;
  if (['number', 'date_time', 'date_range'].includes(field.type)) {
    return raw;
  }
  if (typeof raw === 'boolean') return raw ? 'TRUE' : 'FALSE';
  if (typeof raw === 'number') {
    // 文字字段里的数字：用显示文字（保留前导零的「文本格式」单元格本来就是字符串）
    return text !== '' ? text : String(raw);
  }
  return raw;
}

export interface SheetSpec {
  name: string;
  rows: Array<Array<string | number | null>>;
  widths?: number[];
}

/** 生成并下载 xlsx。所有文字单元格都过 safeCellText */
export async function downloadWorkbook(fileName: string, sheets: SheetSpec[]): Promise<void> {
  const XLSX = await loadXlsx();
  const wb = XLSX.utils.book_new();
  for (const s of sheets) {
    const rows = s.rows.map((r) => r.map((v) => (typeof v === 'string' ? safeCellText(v) : v)));
    const ws = XLSX.utils.aoa_to_sheet(rows);
    if (s.widths) ws['!cols'] = s.widths.map((w) => ({ wch: w }));
    XLSX.utils.book_append_sheet(wb, ws, s.name.slice(0, 31));
  }
  XLSX.writeFile(wb, fileName, { compression: true });
}

const TYPE_HINT: Record<string, string> = {
  input_text: '文字',
  textarea: '多行文字',
  number: '数字',
  date_time: '日期',
  date_range: '日期区间，用 ~ 分隔',
  radio: '单选',
  select: '单选',
  checkbox: '多选，多个用、分隔',
  multi_select: '多选，多个用、分隔',
  member_picker: '成员姓名或工号',
  member_multi: '成员，多个用、分隔',
  department_picker: '部门名称，重名时写「上级/部门」',
  department_multi: '部门，多个用、分隔',
  select_data: '关联表单记录的显示字段',
};

/** 导入模板：第一张表只有表头，第二张表是填写说明（选项字段列出可选值） */
export async function downloadTemplate(fileBase: string, fields: FormsIoField[]): Promise<void> {
  const importable = fields.filter((f) => f.importable);
  const notes: Array<Array<string | number | null>> = [['字段', '必填', '填写方式', '格式 / 可选值']];
  for (const f of importable) {
    let fmt = '';
    if (f.options.length) fmt = f.options.join('、');
    else if (f.format) fmt = f.format;
    else if (f.max_length) fmt = `最多 ${f.max_length} 个字`;
    if (f.percent) fmt = `${fmt ? `${fmt}；` : ''}可写 50% 或 0.5`;
    notes.push([f.header, f.required ? '是' : '', TYPE_HINT[f.type] ?? f.type, fmt]);
  }
  const skipped = fields.filter((f) => !f.importable);
  if (skipped.length) {
    notes.push([]);
    notes.push(['以下字段不能导入', '', '原因', '']);
    for (const f of skipped) notes.push([f.header, '', f.reason ?? '', '']);
  }
  await downloadWorkbook(`${safeFileBase(fileBase)}_导入模板.xlsx`, [
    { name: '数据', rows: [importable.map((f) => f.header)], widths: importable.map(() => 18) },
    { name: '填写说明', rows: notes, widths: [24, 8, 28, 60] },
  ]);
}

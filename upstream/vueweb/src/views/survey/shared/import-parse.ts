import * as XLSX from 'xlsx';
import type { SurveyImportSheet } from '@/service/api/survey';

/**
 * 题目模板 xlsx → 格子文字。只取显示出来的文字，不判断对错（对错由服务器查）。
 * 在 Web Worker 里跑：表格解析库 0.18.5 有两个已公开的漏洞（特制文件能污染对象原型、能让正则卡死），
 * 放在 Worker 里，前者影响不到页面，后者到时间直接停掉。
 * 页面只许引用这里的类型，别引用函数。
 */

export const MAX_FILE = 2 * 1024 * 1024;
const MAX_UNZIPPED = 50 * 1024 * 1024;
const MAX_ENTRIES = 1000;
const MAX_ROWS = 500;
const MAX_COLS = 30;

export interface ParsedImport {
  questions: SurveyImportSheet;
  info: [string, string][];
  /** 有几个格子是公式：按当前显示的值读 */
  formulas: number;
}

/** 解开之前先看压缩包目录：不是 xlsx、带宏、解开太大的都不读 */
export function checkZip(buf: ArrayBuffer) {
  const v = new DataView(buf);
  if (buf.byteLength < 22) throw new Error('文件是空的，或者不是 Excel 文件');
  const magic = v.getUint32(0, false);
  if (magic === 0xd0cf11e0) throw new Error('这是旧版 .xls 或加了密码的文件，请另存为不带密码的 .xlsx 再传');
  if (magic !== 0x504b0304) throw new Error('这不是 .xlsx 文件');
  let end = -1;
  for (let i = buf.byteLength - 22; i >= Math.max(0, buf.byteLength - 65557); i -= 1) {
    if (v.getUint32(i, true) === 0x06054b50) {
      end = i;
      break;
    }
  }
  if (end < 0) throw new Error('文件不完整，请重新保存后再传');
  const count = v.getUint16(end + 10, true);
  let at = v.getUint32(end + 16, true);
  if (count > MAX_ENTRIES) throw new Error('文件内容太多，请用下载的模板填写');
  let total = 0;
  const names: string[] = [];
  for (let i = 0; i < count; i += 1) {
    if (at + 46 > buf.byteLength || v.getUint32(at, true) !== 0x02014b50) throw new Error('文件不完整，请重新保存后再传');
    total += v.getUint32(at + 24, true);
    const n = v.getUint16(at + 28, true);
    names.push(new TextDecoder().decode(new Uint8Array(buf, at + 46, Math.min(n, buf.byteLength - at - 46))));
    at += 46 + n + v.getUint16(at + 30, true) + v.getUint16(at + 32, true);
  }
  if (total > MAX_UNZIPPED) throw new Error('文件解开后太大，请删掉图片和多余的内容再传');
  if (names.some((x) => /vbaProject\.bin$/i.test(x))) throw new Error('不收带宏的文件，请另存为普通 .xlsx');
  if (!names.some((x) => /^\/?xl\/workbook\.(xml|bin)$/i.test(x))) throw new Error('这不是 Excel 文件');
}

export function parseImport(buf: ArrayBuffer): ParsedImport {
  if (buf.byteLength > MAX_FILE) throw new Error('文件不能超过 2MB');
  checkZip(buf);
  let wb: XLSX.WorkBook;
  try {
    // 多读几行，好判断是不是超过上限
    wb = XLSX.read(buf, { type: 'array', cellHTML: false, cellStyles: false, sheetRows: MAX_ROWS + 20 });
  } catch {
    throw new Error('文件打不开，可能已损坏或加了密码');
  }
  let formulas = 0;
  const grid = (name: string, cols: number): { width: number; rows: { no: number; cells: string[] }[] } => {
    const sheet = wb.Sheets[name];
    const ref = sheet?.['!ref'];
    if (!sheet || !ref) return { width: 0, rows: [] };
    const box = XLSX.utils.decode_range(ref);
    const rows: { no: number; cells: string[] }[] = [];
    let width = 0;
    for (let r = 0; r <= Math.min(box.e.r, MAX_ROWS + 20); r += 1) {
      const cells: string[] = [];
      for (let c = 0; c <= Math.min(box.e.c, cols); c += 1) {
        const cell = sheet[XLSX.utils.encode_cell({ r, c })];
        let text = '';
        if (cell && cell.v !== undefined && cell.v !== null) {
          text = cell.t === 's' ? String(cell.v) : String(cell.w ?? cell.v);
          if (cell.f) formulas += 1;
        }
        cells.push(text);
        if (text.trim() !== '') width = Math.max(width, c + 1);
      }
      if (cells.some((x) => x.trim() !== '')) rows.push({ no: r + 1, cells });
    }
    return { width, rows };
  };

  const name = wb.SheetNames.includes('题目') ? '题目' : wb.SheetNames[0];
  const main = grid(name, MAX_COLS);
  if (!main.rows.length || main.rows[0].no !== 1) throw new Error('没有读到「题目」表，表头要在第 1 行，请用下载的模板填写');
  if (main.width > MAX_COLS) throw new Error(`「题目」表最多 ${MAX_COLS} 列`);
  if (main.rows.length - 1 > MAX_ROWS) throw new Error(`「题目」表最多 ${MAX_ROWS} 行`);
  const [head, ...body] = main.rows;
  const headers = head.cells.slice(0, main.width).map((x) => x.trim());
  const typeAt = headers.findIndex((h) => h.replace(/[*＊\s]/g, '') === '题型');
  const answerAt = headers.findIndex((h) => h.replace(/[*＊\s]/g, '') === '正确答案');
  const rows = body.map((r) => {
    const cells = r.cells.slice(0, main.width);
    // 多项填空一空一行：空着的行换成「—」，否则开头的空行在路上会被去掉，答案就错位了
    if (answerAt >= 0 && cells[answerAt].includes('\n') && /^多项填空/.test((cells[typeAt] ?? '').trim())) {
      cells[answerAt] = cells[answerAt]
        .split(/\r?\n/)
        .map((l) => (l.trim() === '' ? '—' : l))
        .join('\n');
    }
    return { row_no: r.no, cells };
  });
  const info = wb.SheetNames.includes('问卷信息')
    ? grid('问卷信息', 1).rows.map((r) => [r.cells[0].trim(), r.cells[1] ?? ''] as [string, string])
    : [];
  return { questions: { headers, rows }, info, formulas };
}

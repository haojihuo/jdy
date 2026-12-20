import DOMPurify from 'dompurify';

/**
 * 问数回答用的轻量 Markdown → HTML，以及把回答切成「Markdown 段」与「结构化块」。
 *
 * 结构化块是 ```jdy:kpi / ```jdy:table / ```jdy:chart 围栏，内容是 JSON（服务端已用工具真实数据回填过），
 * 由 Vue 组件渲染；块以外的文字走这里的 Markdown。只覆盖模型回答里会出现的那几样：标题、段落、
 * 加粗 / 斜体 / 行内代码、无序 / 有序列表（一层嵌套）、引用、分割线、管道表格、围栏代码块。
 * 不引第三方解析器是因为回答是逐字流出来的，每来一块就要重渲染一次，越轻越好；输出一律过 DOMPurify。
 *
 * 对模型手写表格的容错：分隔行允许单个 `-`、单元格里的 `\|`、`<br>` 换行、列数不齐补 `—`、
 * 「合计」行单独标记、超过 10 行默认折叠；流式期间还没闭合的表格先显示占位骨架，不逐字抖。
 */

export interface MarkdownTable {
  columns: string[];
  rows: string[][];
}

export type BlockKind = 'kpi' | 'table' | 'chart';

export interface BlockSegment {
  kind: 'block';
  type: BlockKind;
  /** 解析成功的 JSON；失败为 null（前端退化成代码块显示） */
  data: Record<string, unknown> | null;
  raw: string;
  /** 围栏是否已闭合（流式期间可能还在写） */
  complete: boolean;
}

export interface MdSegment {
  kind: 'md';
  markdown: string;
}

export type AnswerSegment = MdSegment | BlockSegment;

const BLOCK_OPEN = /^```jdy:(kpi|table|chart)\s*$/;
const FENCE_CLOSE = /^```\s*$/;
const TOTAL_ROW = /^(合计|总计|小计|汇总|总和|总数)/;
/** 表格超过这么多行默认折叠 */
export const TABLE_COLLAPSE_ROWS = 10;

// ---------- 分段 ----------

/** 把回答切成 Markdown 段和结构化块，顺序保持 */
export function splitSegments(markdown: string): AnswerSegment[] {
  const lines = markdown.replace(/\r\n?/g, '\n').split('\n');
  const out: AnswerSegment[] = [];
  let buffer: string[] = [];

  const flushMd = () => {
    const text = buffer.join('\n');
    if (text.trim()) out.push({ kind: 'md', markdown: text });
    buffer = [];
  };

  let i = 0;
  while (i < lines.length) {
    const open = BLOCK_OPEN.exec(lines[i].trim());
    if (!open) {
      buffer.push(lines[i]);
      i += 1;
    } else {
      flushMd();
      const type = open[1] as BlockKind;
      const body: string[] = [];
      let j = i + 1;
      let complete = false;
      while (j < lines.length) {
        if (FENCE_CLOSE.test(lines[j].trim())) {
          complete = true;
          break;
        }
        body.push(lines[j]);
        j += 1;
      }
      const raw = body.join('\n').trim();
      let data: Record<string, unknown> | null = null;
      if (complete && raw) {
        try {
          const parsed = JSON.parse(raw);
          data = parsed && typeof parsed === 'object' ? (parsed as Record<string, unknown>) : null;
        } catch {
          data = null;
        }
      }
      out.push({ kind: 'block', type, data, raw, complete });
      i = complete ? j + 1 : j;
    }
  }
  flushMd();
  return out;
}

export function hasBlocks(markdown: string): boolean {
  return /^```jdy:(kpi|table|chart)\s*$/m.test(markdown);
}

// ---------- 行内 ----------

function escapeHtml(s: string): string {
  return s
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function inline(text: string): string {
  let out = escapeHtml(text);
  out = out.replace(/&lt;br\s*\/?&gt;/gi, '<br />');
  out = out.replace(/`([^`]+)`/g, '<code>$1</code>');
  out = out.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
  out = out.replace(/(^|[^*])\*([^*\n]+)\*(?!\*)/g, '$1<em>$2</em>');
  out = out.replace(
    /\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/g,
    '<a href="$2" target="_blank" rel="noopener">$1</a>',
  );
  return out;
}

// ---------- 表格 ----------

const ESCAPED_PIPE = '\u0000';

function splitPipes(line: string): string[] {
  return line
    .trim()
    .replace(/\\\|/g, ESCAPED_PIPE)
    .replace(/^\|/, '')
    .replace(/\|$/, '')
    .split('|')
    .map((c) => c.replace(new RegExp(ESCAPED_PIPE, 'g'), '|').trim());
}

function isSeparator(line: string): boolean {
  return /^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/.test(line) && line.includes('|');
}

type Align = 'left' | 'right' | 'center';

function separatorAligns(line: string, width: number): Align[] {
  const cells = splitPipes(line);
  return Array.from({ length: width }, (_, i) => {
    const c = cells[i] ?? '';
    if (c.startsWith(':') && c.endsWith(':')) return 'center';
    if (c.endsWith(':')) return 'right';
    return 'left';
  });
}

/** 去掉加粗 / 箭头 / 正号 / 千分位 / 单位，看剩下的是不是数字 */
export function toNumber(s: string): number | null {
  const cleaned = s
    .replace(/\*\*/g, '')
    .replace(/[,，\s]/g, '')
    .replace(/^[↑↓+]/, '')
    .replace(/(%|元|件|台|条|次|项|单|人|个|天|小时|分钟|kg|吨|m|km|万元?|亿元?)$/i, '')
    .trim();
  if (cleaned === '' || cleaned === '-' || cleaned === '—' || cleaned === '–') return null;
  if (!/^-?\d+(\.\d+)?$/.test(cleaned)) return null;
  const n = Number(cleaned);
  return Number.isFinite(n) ? n : null;
}

function isNumericCell(cell: string): boolean {
  return toNumber(cell) !== null;
}

function renderTable(columns: string[], rows: string[][], aligns: Align[]): string {
  const width = columns.length;
  const thead = `<thead><tr>${columns
    .map((c, i) => `<th${aligns[i] !== 'left' ? ` class="is-${aligns[i]}"` : ''}>${inline(c)}</th>`)
    .join('')}</tr></thead>`;
  const collapsible = rows.length > TABLE_COLLAPSE_ROWS;
  const body = rows
    .map((r, rowIdx) => {
      const cells = Array.from({ length: width }, (_, idx) => {
        const cell = r[idx] ?? '—';
        const cls: string[] = [];
        if (isNumericCell(cell)) cls.push('is-num');
        else if (aligns[idx] === 'right') cls.push('is-right');
        else if (aligns[idx] === 'center') cls.push('is-center');
        return `<td${cls.length ? ` class="${cls.join(' ')}"` : ''}>${inline(cell)}</td>`;
      });
      const rowCls: string[] = [];
      if (TOTAL_ROW.test((r[0] ?? '').replace(/\*\*/g, '').trim())) rowCls.push('is-total');
      if (collapsible && rowIdx >= TABLE_COLLAPSE_ROWS) rowCls.push('is-extra');
      return `<tr${rowCls.length ? ` class="${rowCls.join(' ')}"` : ''}>${cells.join('')}</tr>`;
    })
    .join('');
  const more = collapsible
    ? `<button type="button" class="md-table-more" data-more="${rows.length}">展开全部 ${rows.length} 行</button>`
    : '';
  return `<div class="md-table-wrap${collapsible ? ' is-collapsible' : ''}"><table>${thead}<tbody>${body}</tbody></table>${more}</div>`;
}

/** 从第 i 行起读一张表（第 i 行表头、i+1 分隔行），返回 [表, 对齐, 消耗行数]；不是表返回 null */
function readTable(lines: string[], i: number): [MarkdownTable, Align[], number] | null {
  if (!lines[i].includes('|') || i + 1 >= lines.length || !isSeparator(lines[i + 1])) return null;
  const columns = splitPipes(lines[i]);
  const aligns = separatorAligns(lines[i + 1], columns.length);
  const rows: string[][] = [];
  let j = i + 2;
  while (j < lines.length && lines[j].trim() !== '' && lines[j].includes('|')) {
    const cells = splitPipes(lines[j]);
    rows.push(Array.from({ length: columns.length }, (_, k) => cells[k] ?? '—'));
    j += 1;
  }
  return [{ columns, rows }, aligns, j - i];
}

// ---------- 块级 ----------

type ListKind = 'ul' | 'ol';

interface ListItem {
  text: string;
  children: string[];
}

interface ListState {
  type: ListKind;
  items: ListItem[];
}

export interface RenderOptions {
  /** 还在流式输出：没闭合的表格显示占位，不渲染成乱掉的段落 */
  streaming?: boolean;
}

const TABLE_PENDING =
  '<div class="md-table-pending" aria-label="表格生成中"><span></span><span></span><span></span></div>';

/** 逐行把块级结构拼成 HTML。每个 try* 返回消耗的行数，0 表示不归它管 */
class BlockRenderer {
  private readonly lines: string[];

  private readonly streaming: boolean;

  private i = 0;

  private readonly html: string[] = [];

  private paragraph: string[] = [];

  private list: ListState | null = null;

  constructor(markdown: string, options: RenderOptions) {
    this.lines = markdown.replace(/\r\n?/g, '\n').split('\n');
    this.streaming = Boolean(options.streaming);
  }

  run(): string {
    while (this.i < this.lines.length) {
      this.i += this.step();
    }
    this.flush();
    return this.html.join('\n');
  }

  private step(): number {
    const line = this.lines[this.i];
    const trimmed = line.trim();
    return (
      this.tryFence(trimmed) ||
      this.tryBlank(trimmed) ||
      this.tryTable() ||
      this.tryHeading(trimmed) ||
      this.tryRule(trimmed) ||
      this.tryQuote(trimmed) ||
      this.tryList(line) ||
      this.tryPendingTable(trimmed) ||
      this.text(trimmed)
    );
  }

  private flushParagraph() {
    if (this.paragraph.length) {
      this.html.push(`<p>${inline(this.paragraph.join(' '))}</p>`);
      this.paragraph = [];
    }
  }

  private flushList() {
    if (this.list) {
      const items = this.list.items
        .map((it) => {
          const sub = it.children.length
            ? `<ul>${it.children.map((c) => `<li>${inline(c)}</li>`).join('')}</ul>`
            : '';
          return `<li>${inline(it.text)}${sub}</li>`;
        })
        .join('');
      this.html.push(`<${this.list.type}>${items}</${this.list.type}>`);
      this.list = null;
    }
  }

  private flush() {
    this.flushParagraph();
    this.flushList();
  }

  private tryFence(trimmed: string): number {
    if (!trimmed.startsWith('```')) return 0;
    this.flush();
    const lang = trimmed.slice(3).trim();
    const body: string[] = [];
    let j = this.i + 1;
    while (j < this.lines.length && !this.lines[j].trim().startsWith('```')) {
      body.push(this.lines[j]);
      j += 1;
    }
    this.html.push(
      `<pre><code class="lang-${escapeHtml(lang)}">${escapeHtml(body.join('\n'))}</code></pre>`,
    );
    return Math.min(j + 1, this.lines.length) - this.i;
  }

  private tryBlank(trimmed: string): number {
    if (trimmed !== '') return 0;
    this.flush();
    return 1;
  }

  private tryTable(): number {
    const found = readTable(this.lines, this.i);
    if (!found) return 0;
    this.flush();
    const [table, aligns, consumed] = found;
    // 还在流：表格一直写到了末尾，最后一行多半没写完，先不画它
    const reachesEnd = this.i + consumed >= this.lines.length;
    const rows = this.streaming && reachesEnd && table.rows.length ? table.rows.slice(0, -1) : table.rows;
    this.html.push(renderTable(table.columns, rows, aligns));
    return consumed;
  }

  /** 流式期间：带竖线的行还没等到分隔行，就先放一个骨架占位，别把 `| 设备 | 异常数 |` 当段落画出来 */
  private tryPendingTable(trimmed: string): number {
    if (!this.streaming || !trimmed.includes('|')) return 0;
    if (this.i < this.lines.length - 2) return 0;
    this.flush();
    this.html.push(TABLE_PENDING);
    return this.lines.length - this.i;
  }

  private tryHeading(trimmed: string): number {
    const m = /^(#{1,6})\s+(.*)$/.exec(trimmed);
    if (!m) return 0;
    this.flush();
    const level = Math.min(m[1].length + 1, 5); // 回答里的 # 降一级，别比页面标题还大
    this.html.push(`<h${level}>${inline(m[2])}</h${level}>`);
    return 1;
  }

  private tryRule(trimmed: string): number {
    if (!/^(-{3,}|\*{3,})$/.test(trimmed)) return 0;
    this.flush();
    this.html.push('<hr />');
    return 1;
  }

  private tryQuote(trimmed: string): number {
    if (!trimmed.startsWith('>')) return 0;
    this.flush();
    this.html.push(`<blockquote>${inline(trimmed.replace(/^>\s?/, ''))}</blockquote>`);
    return 1;
  }

  private tryList(line: string): number {
    const indent = /^(\s*)/.exec(line)?.[1].length ?? 0;
    const trimmed = line.trim();
    const ul = /^[-*•]\s+(.*)$/.exec(trimmed);
    const ol = ul ? null : /^\d+[.、)]\s+(.*)$/.exec(trimmed);
    const match = ul ?? ol;
    if (!match) return 0;
    const type: ListKind = ul ? 'ul' : 'ol';
    this.flushParagraph();
    // 缩进的项挂到上一项下面（一层）
    if (indent >= 2 && this.list && this.list.items.length) {
      this.list.items[this.list.items.length - 1].children.push(match[1]);
      return 1;
    }
    if (!this.list || this.list.type !== type) {
      this.flushList();
      this.list = { type, items: [] };
    }
    this.list.items.push({ text: match[1], children: [] });
    return 1;
  }

  private text(trimmed: string): number {
    this.flushList();
    this.paragraph.push(trimmed);
    return 1;
  }
}

export function renderMarkdown(markdown: string, options: RenderOptions = {}): string {
  return sanitizeHtml(new BlockRenderer(markdown, options).run());
}

/** 渲染完又往里拼了东西（比如数字溯源）的，交给 v-html 之前要再过一遍 */
export function sanitizeHtml(html: string): string {
  return DOMPurify.sanitize(html, { ADD_ATTR: ['target', 'data-more'] });
}

// ---------- 老式回答（没有结构化块）的自动画图 ----------

function chartable(table: MarkdownTable): boolean {
  if (table.columns.length < 2 || table.rows.length < 2 || table.rows.length > 40) return false;
  return table.columns.some(
    (_, idx) => idx > 0 && table.rows.every((r) => toNumber(r[idx] ?? '') !== null),
  );
}

/** 从回答里把第一张「有数字列」的表格抠出来画图；合计行不算 */
export function extractChartTable(markdown: string): MarkdownTable | null {
  const lines = markdown.replace(/\r\n?/g, '\n').split('\n');
  let i = 0;
  while (i < lines.length - 1) {
    const found = readTable(lines, i);
    if (found) {
      const table: MarkdownTable = {
        columns: found[0].columns,
        rows: found[0].rows.filter((r) => !TOTAL_ROW.test((r[0] ?? '').replace(/\*\*/g, '').trim())),
      };
      if (chartable(table)) return table;
    }
    i += found ? found[2] : 1;
  }
  return null;
}

// ---------- 口径卡：把结尾的 `>` 引用抠出来 ----------

/**
 * 回答末尾模型按约定写的口径小字（`>` 引用块）。本轮完成后不再当普通引用渲染，
 * 而是和服务端给的每步口径合成一张可展开的「口径」卡。
 */
export function splitTrailingCaliber(markdown: string): { body: string; caliber: string | null } {
  const lines = markdown.replace(/\r\n?/g, '\n').split('\n');
  let end = lines.length;
  while (end > 0 && lines[end - 1].trim() === '') end -= 1;
  let start = end;
  while (start > 0 && /^\s*>/.test(lines[start - 1])) start -= 1;
  if (start === end) return { body: markdown, caliber: null };
  // 引用块前面要有正文（整段都是引用就不算口径）
  const bodyLines = lines.slice(0, start);
  if (bodyLines.every((l) => l.trim() === '')) return { body: markdown, caliber: null };
  const caliber = lines
    .slice(start, end)
    .map((l) => l.replace(/^\s*>\s?/, '').trim())
    .filter(Boolean)
    .join(' ')
    .replace(/^\**(口径|说明|数据口径|口径说明)\**\s*[:：]\s*/, '');
  return { body: bodyLines.join('\n'), caliber: caliber || null };
}

// ---------- 数字溯源：给叙述里能对上工具结果的数字包一层，悬停看来源 ----------

export interface TracedNumber {
  text: string;
  step: number;
}

function escapeRegExp(s: string): string {
  return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

/**
 * 在已渲染（已过 DOMPurify）的 HTML 里，只在标签之外的文本上匹配 traced 数字，
 * 包成 `<span class="ai-num" data-step data-tip>`。tip 由调用方按步骤号给出。
 */
export function traceNumbers(html: string, traced: TracedNumber[], tip: (step: number) => string): string {
  if (!traced.length) return html;
  const items = [...traced].sort((a, b) => b.text.length - a.text.length);
  const stepOf = new Map(items.map((t) => [t.text, t.step]));
  const pattern = new RegExp(items.map((t) => escapeRegExp(t.text)).join('|'), 'g');

  return html
    .split(/(<[^>]+>)/)
    .map((chunk, i) => {
      if (i % 2 === 1 || !chunk) return chunk;
      return chunk.replace(pattern, (m: string, offset: number, whole: string) => {
        const prev = whole[offset - 1] ?? '';
        const next = whole[offset + m.length] ?? '';
        // 别把 1234 里的 234、12.5 里的 12 包起来
        if (/[\d.,]/.test(prev) || /\d/.test(next) || (next === '.' && /\d/.test(whole[offset + m.length + 1] ?? ''))) {
          return m;
        }
        const step = stepOf.get(m);
        if (step === undefined) return m;
        return `<span class="ai-num" data-step="${step}" data-tip="${escapeHtml(tip(step))}">${m}</span>`;
      });
    })
    .join('');
}

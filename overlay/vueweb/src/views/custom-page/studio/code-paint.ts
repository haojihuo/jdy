/**
 * 代码编辑器的上色：一行一行切成「字 + 类别」。不是完整的语法分析，够看清结构就行——
 * 注释、字符串、关键字、数字，模板里的标签和属性名。切不准的地方只是颜色不对，字一个不会多、一个不会少
 * （上色的那一层和输入框是叠在一起的，字对不上光标就会错位，所以每个字都原样留着）。
 *
 * 做法：每种语言一张「认法」表，从当前位置起挨个试，谁认出来就切到它说的位置；都不认就切一个字。
 */

export type PaintKind = '' | 'comment' | 'string' | 'keyword' | 'number' | 'tag' | 'attr';
export interface PaintToken {
  text: string;
  kind: PaintKind;
}
export type PaintLanguage = 'vue' | 'json';

type Zone = 'top' | 'html' | 'js' | 'css';
/** 上一行留给下一行的状态：在单文件的哪一段；是不是还在块注释 / 反引号字符串 / 没写完的标签里 */
interface Carry {
  zone: Zone;
  block: '' | 'html-comment' | 'block-comment' | 'backtick' | 'tag';
}

/** 从 at 起认出一段：到哪里为止、算哪一类。认不出来回 null */
interface Hit {
  end: number;
  kind: PaintKind;
}
interface Cursor {
  line: string;
  at: number;
  carry: Carry;
}
type Scanner = (c: Cursor) => Hit | null;

const JS_KEYWORDS = new Set(
  (
    'import from export default const let var function return if else for while do switch case break continue new ' +
    'async await try catch finally throw typeof instanceof in of class extends this null undefined true false void delete'
  ).split(' '),
);
const JSON_WORDS = new Set(['true', 'false', 'null']);
const ZONES: Record<string, Zone> = { template: 'html', script: 'js', style: 'css' };

function push(out: PaintToken[], text: string, kind: PaintKind) {
  if (!text) return;
  const last = out[out.length - 1];
  if (last && last.kind === kind) last.text += text;
  else out.push({ text, kind });
}

/** 从 from 起一直到不再匹配 pattern 的位置 */
function runOf(line: string, from: number, pattern: RegExp): number {
  let j = from;
  while (j < line.length && pattern.test(line[j])) j += 1;
  return j;
}

/** 引号里的一段：到配对的引号（认反斜杠转义），这一行没配上就到行尾 */
function quoted(line: string, from: number, escapes: boolean): number {
  const quote = line[from];
  let j = from + 1;
  while (j < line.length && line[j] !== quote) j += escapes && line[j] === '\\' ? 2 : 1;
  return Math.min(line.length, j + 1);
}

/** 还在跨行的东西里（块注释、HTML 注释、反引号字符串）：找它的结尾 */
function untilClose(c: Cursor, close: string, kind: PaintKind): Hit {
  const end = c.line.indexOf(close, c.at);
  if (end < 0) return { end: c.line.length, kind };
  c.carry.block = '';
  return { end: end + close.length, kind };
}

const inBlockComment: Scanner = (c) => (c.carry.block === 'block-comment' ? untilClose(c, '*/', 'comment') : null);
const inHtmlComment: Scanner = (c) => (c.carry.block === 'html-comment' ? untilClose(c, '-->', 'comment') : null);
const inBacktick: Scanner = (c) => (c.carry.block === 'backtick' ? untilClose(c, '`', 'string') : null);

const openBlockComment: Scanner = (c) => {
  if (!c.line.startsWith('/*', c.at)) return null;
  c.carry.block = 'block-comment';
  return untilClose({ ...c, at: c.at + 2 }, '*/', 'comment');
};

const openHtmlComment: Scanner = (c) => {
  if (!c.line.startsWith('<!--', c.at)) return null;
  c.carry.block = 'html-comment';
  return untilClose({ ...c, at: c.at + 4 }, '-->', 'comment');
};

const openBacktick: Scanner = (c) => {
  if (c.line[c.at] !== '`') return null;
  c.carry.block = 'backtick';
  return untilClose({ ...c, at: c.at + 1 }, '`', 'string');
};

const lineComment: Scanner = (c) => (c.line.startsWith('//', c.at) ? { end: c.line.length, kind: 'comment' } : null);

const quoteString: Scanner = (c) => {
  const ch = c.line[c.at];
  return ch === '"' || ch === "'" ? { end: quoted(c.line, c.at, true), kind: 'string' } : null;
};

const plainQuote: Scanner = (c) => {
  const ch = c.line[c.at];
  return ch === '"' || ch === "'" ? { end: quoted(c.line, c.at, false), kind: 'string' } : null;
};

const numberLike: Scanner = (c) => {
  if (!/[0-9]/.test(c.line[c.at])) return null;
  if (c.at > 0 && /[\w$#-]/.test(c.line[c.at - 1])) return null;
  return { end: runOf(c.line, c.at + 1, /[\w.%]/), kind: 'number' };
};

const jsWord: Scanner = (c) => {
  if (!/[A-Za-z_$]/.test(c.line[c.at])) return null;
  const end = runOf(c.line, c.at + 1, /[\w$]/);
  return { end, kind: JS_KEYWORDS.has(c.line.slice(c.at, end)) ? 'keyword' : '' };
};

const cssWord: Scanner = (c) =>
  /[A-Za-z_-]/.test(c.line[c.at]) ? { end: runOf(c.line, c.at + 1, /[\w-]/), kind: '' } : null;

/** `<div`、`</div`：标签名，后面进「标签里面」 */
const tagOpen: Scanner = (c) => {
  if (c.line[c.at] !== '<' || !/[A-Za-z/]/.test(c.line[c.at + 1] ?? '')) return null;
  c.carry.block = 'tag';
  return { end: runOf(c.line, c.at + 2, /[\w.-]/), kind: 'tag' };
};

const tagClose: Scanner = (c) => {
  if (c.line[c.at] !== '>') return null;
  c.carry.block = '';
  return { end: c.at + 1, kind: 'tag' };
};

const tagSlash: Scanner = (c) => (c.line[c.at] === '/' ? { end: c.at + 1, kind: 'tag' } : null);

const attrName: Scanner = (c) =>
  /[A-Za-z_:@#]/.test(c.line[c.at]) ? { end: runOf(c.line, c.at + 1, /[\w:.@#-]/), kind: 'attr' } : null;

const jsonString: Scanner = (c) => {
  if (c.line[c.at] !== '"') return null;
  const end = quoted(c.line, c.at, true);
  // 后面跟着冒号的是键
  return { end, kind: /^\s*:/.test(c.line.slice(end)) ? 'attr' : 'string' };
};

const jsonNumber: Scanner = (c) =>
  /[-0-9]/.test(c.line[c.at]) ? { end: runOf(c.line, c.at + 1, /[0-9.eE+-]/), kind: 'number' } : null;

const jsonWord: Scanner = (c) => {
  if (!/[a-z]/.test(c.line[c.at])) return null;
  const end = runOf(c.line, c.at + 1, /[a-z]/);
  return { end, kind: JSON_WORDS.has(c.line.slice(c.at, end)) ? 'keyword' : '' };
};

const JS: Scanner[] = [inBlockComment, inBacktick, openBlockComment, lineComment, quoteString, openBacktick, numberLike, jsWord];
const CSS: Scanner[] = [inBlockComment, openBlockComment, quoteString, numberLike, cssWord];
const MARKUP: Scanner[] = [inHtmlComment, openHtmlComment, tagOpen];
const TAG_INNER: Scanner[] = [tagClose, plainQuote, attrName, tagSlash];
const JSON_RULES: Scanner[] = [jsonString, jsonNumber, jsonWord];

function firstHit(rules: Scanner[], cursor: Cursor): Hit {
  for (const rule of rules) {
    const hit = rule(cursor);
    if (hit && hit.end > cursor.at) return hit;
  }
  return { end: cursor.at + 1, kind: '' };
}

/** 把一行切完。pick 每一步都重新挑规则表（标签里外用的不是一张表） */
function paintLine(line: string, carry: Carry, pick: (carry: Carry) => Scanner[]): PaintToken[] {
  const out: PaintToken[] = [];
  const cursor: Cursor = { line, at: 0, carry };
  while (cursor.at < line.length) {
    const hit = firstHit(pick(carry), cursor);
    push(out, line.slice(cursor.at, hit.end), hit.kind);
    cursor.at = hit.end;
  }
  return out;
}

const pickMarkup = (carry: Carry) => (carry.block === 'tag' ? TAG_INNER : MARKUP);
const pickJs = () => JS;
const pickCss = () => CSS;
const pickJson = () => JSON_RULES;

/** 一行顶格的 <template> / <script> / <style> 开头或结尾：换段 */
function switchZone(line: string, carry: Carry): boolean {
  const open = /^<(template|script|style)\b/.exec(line);
  if (open && carry.zone === 'top') {
    carry.zone = ZONES[open[1]];
    carry.block = '';
    return true;
  }
  const close = /^<\/(template|script|style)>/.exec(line);
  if (close && carry.zone === ZONES[close[1]]) {
    carry.zone = 'top';
    carry.block = '';
    return true;
  }
  return false;
}

function paintVueLine(line: string, carry: Carry): PaintToken[] {
  // 分段的那一行自己按标签上色，不带着上一行的状态，也不把状态留给下一行
  if (switchZone(line, carry)) return paintLine(line, { zone: 'html', block: '' }, pickMarkup);
  if (carry.zone === 'js') return paintLine(line, carry, pickJs);
  if (carry.zone === 'css') return paintLine(line, carry, pickCss);
  return paintLine(line, carry, pickMarkup);
}

/** 整份源码 → 每一行的上色结果。key 是「进来时的状态 + 这一行的字」，没变的行界面上不用重画。 */
export function paintLines(source: string, language: PaintLanguage): Array<{ key: string; tokens: PaintToken[] }> {
  const carry: Carry = { zone: 'top', block: '' };
  return source.split('\n').map((line) => {
    const key = `${carry.zone}|${carry.block}|${line}`;
    const tokens = language === 'json' ? paintLine(line, carry, pickJson) : paintVueLine(line, carry);
    return { key, tokens };
  });
}

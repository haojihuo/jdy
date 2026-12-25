/**
 * 输入框里「/」和「@」的文字规矩，全是纯函数。电脑端和手机端各有一份同样的（手机端是 utils/ai/mention-text.js），改这里要一起改。
 *
 * 位置一律按 JS 字符串下标算；发给服务端前用 toWire 换成按字数算（表情算一个字）。
 */

export interface Person {
  user_id: number;
  iam_user_id: number;
  name: string;
  department?: string;
  /** 话里写的是 @label，同名的带部门 */
  label: string;
}

/** 文字里的一个人：从 @ 开始，at 到 at+len */
export interface MentionTag extends Person {
  at: number;
  len: number;
}

export interface Trigger {
  sign: '/' | '@';
  /** 符号在哪 */
  at: number;
  query: string;
}

const QUERY_MAX = 16;

/** 光标前面是不是正在打 / 或 @。网址、路径、分数里的 / 和邮箱里的 @ 不算；代码里的都不算 */
export function findTrigger(text: string, caret: number): Trigger | null {
  const before = text.slice(0, caret);
  const m = /([/@])([^\s/@，。；：、！？,;!?（）()"'“”`]*)$/.exec(before);
  if (!m || m[2].length > QUERY_MAX) return null;
  const sign = m[1] as '/' | '@';
  const prev = before.slice(0, m.index).slice(-1);
  // / 只在开头、空白、中文标点后面算；@ 前面是字母数字就是邮箱 / 账号
  if (sign === '/' ? prev !== '' && !/[\s，。；：、！？（“「]/.test(prev) : /[\w.%+\-/]/.test(prev))
    return null;
  if (inCode(before.slice(0, m.index))) return null;
  return { sign, at: m.index, query: m[2] };
}

/** 前面有没收尾的 ``` 或 `，就是在写代码 */
function inCode(before: string): boolean {
  if ((before.match(/```/g)?.length ?? 0) % 2 === 1) return true;
  const line =
    before
      .replace(/```[\s\S]*?```/g, '')
      .split('\n')
      .pop() ?? '';
  return (line.match(/`/g)?.length ?? 0) % 2 === 1;
}

export interface Edit {
  text: string;
  tags: MentionTag[];
  caret: number;
}

/**
 * 文字从 before 变成 after 以后，人还在哪。
 * 删到了人名里（哪怕一个字）就把整个人删掉；在人名中间插了字，就当普通文字，不再算艾特。
 */
export function rebase(before: string, after: string, tags: MentionTag[], caret: number): Edit {
  if (!tags.length || before === after) return { text: after, tags, caret };
  // 光标停在改动的末尾，用它对齐后半截；前半截取相同的部分
  let tail = Math.min(after.length - caret, before.length);
  if (tail < 0 || before.slice(before.length - tail) !== after.slice(after.length - tail)) {
    tail = 0;
    while (
      tail < Math.min(before.length, after.length) &&
      before[before.length - 1 - tail] === after[after.length - 1 - tail]
    )
      tail += 1;
  }
  let head = 0;
  const room = Math.min(before.length, after.length) - tail;
  while (head < room && before[head] === after[head]) head += 1;
  const cutEnd = before.length - tail;
  const added = after.length - tail - head;
  const shift = after.length - before.length;

  const kept: MentionTag[] = [];
  let text = after;
  let pos = caret;
  let removed = 0;
  tags.forEach((tag) => {
    const end = tag.at + tag.len;
    if (end <= head) {
      kept.push({ ...tag, at: tag.at - removed });
    } else if (tag.at >= cutEnd) {
      kept.push({ ...tag, at: tag.at + shift - removed });
    } else if (cutEnd > head) {
      // 删 / 替换碰到了这个人：把他剩下的字也去掉，新打进来的字留着
      const left = Math.max(0, head - tag.at);
      const right = Math.max(0, end - cutEnd);
      const leftAt = Math.min(tag.at, head) - removed;
      const rightAt = head + added - removed;
      if (right) text = text.slice(0, rightAt) + text.slice(rightAt + right);
      if (left) {
        text = text.slice(0, leftAt) + text.slice(leftAt + left);
        pos -= left;
      }
      removed += left + right;
    }
  });
  return {
    text,
    tags: kept.filter((t) => valid(text, t)),
    caret: Math.max(0, Math.min(pos, text.length)),
  };
}

function valid(text: string, tag: MentionTag): boolean {
  return text.slice(tag.at, tag.at + tag.len) === `@${tag.label}`;
}

/** 选中一个人：把正在打的「@张」换成「@张三 」 */
export function insertPerson(
  text: string,
  tags: MentionTag[],
  from: number,
  to: number,
  person: Person,
): Edit {
  const word = `@${person.label}`;
  const gap = /^\s/.test(text.slice(to)) ? '' : ' ';
  const shift = word.length + gap.length - (to - from);
  const rest = tags
    .filter((t) => t.at + t.len <= from || t.at >= to)
    .map((t) => (t.at >= to ? { ...t, at: t.at + shift } : t));
  return {
    text: text.slice(0, from) + word + gap + text.slice(to),
    tags: [...rest, { ...person, at: from, len: word.length }].sort((a, b) => a.at - b.at),
    caret: from + word.length + (gap ? gap.length : 1),
  };
}

/** 光标不能停在人名中间：往左走落到前面，往右走落到后面 */
export function snapCaret(tags: MentionTag[], caret: number, last: number): number {
  const tag = tags.find((t) => caret > t.at && caret < t.at + t.len);
  if (!tag) return caret;
  return caret < last ? tag.at : tag.at + tag.len;
}

export type Segment = { text: string; person: boolean };

export function segments(text: string, tags: Array<Pick<MentionTag, 'at' | 'len'>>): Segment[] {
  const out: Segment[] = [];
  let i = 0;
  [...tags]
    .sort((a, b) => a.at - b.at)
    .forEach((t) => {
      if (t.at < i || t.at + t.len > text.length) return;
      if (t.at > i) out.push({ text: text.slice(i, t.at), person: false });
      out.push({ text: text.slice(t.at, t.at + t.len), person: true });
      i = t.at + t.len;
    });
  if (i < text.length) out.push({ text: text.slice(i), person: false });
  return out;
}

export interface WireMention {
  user_id: number;
  iam_user_id: number;
  label: string;
  at: number;
}

/** 去掉首尾空白，人的位置跟着挪 */
export function trimmed(text: string, tags: MentionTag[]): { text: string; tags: MentionTag[] } {
  const lead = text.length - text.trimStart().length;
  const out = text.trim();
  return {
    text: out,
    tags: tags.map((t) => ({ ...t, at: t.at - lead })).filter((t) => valid(out, t)),
  };
}

export function toWire(text: string, tags: MentionTag[]): WireMention[] {
  return tags.map((t) => ({
    user_id: t.user_id,
    iam_user_id: t.iam_user_id,
    label: t.label,
    at: [...text.slice(0, t.at)].length,
  }));
}

/** 服务端按字数给的位置换回下标 */
export function fromWire(
  text: string,
  marks: Array<{ at: number; len: number }>,
): Array<{ at: number; len: number }> {
  const chars = [...text];
  return marks.map((m) => ({
    at: chars.slice(0, m.at).join('').length,
    len: chars.slice(m.at, m.at + m.len).join('').length,
  }));
}

/** 没有审批人的一步，和能怎么办（选人 / 企业管理员 / 去掉，顺序固定） */
export interface ApproverGap {
  form: string;
  node: string;
  where: string;
  options: Array<{ key: string; title: string; enabled: boolean; reason: string | null }>;
}

export interface UnsureName {
  name: string;
  candidates: Person[];
}

/** 用户在候选里选定以后，把话里没带 @ 的名字换成 @ 的人（只换第一处还没 @ 的） */
export function settleName(
  text: string,
  tags: MentionTag[],
  name: string,
  person: Person,
): { text: string; tags: MentionTag[] } {
  let from = text.indexOf(name);
  while (
    from >= 0 &&
    (text[from - 1] === '@' || tags.some((t) => from >= t.at && from < t.at + t.len))
  )
    from = text.indexOf(name, from + 1);
  if (from < 0) return { text, tags };
  return insertPerson(text, tags, from, from + name.length, person);
}

export interface MenuItem {
  id: string;
  title: string;
  desc: string;
  action: { type: string; [key: string]: unknown };
  enabled: boolean;
  reason: string | null;
  cost: string | null;
  keywords: string;
  pinyin: string;
  initials: string;
}

export interface MenuGroup {
  key: string;
  title: string;
  hint: string | null;
  items: MenuItem[];
}

/** 按名字、关键词、全拼开头、首字母找；名字对上的排前面 */
export function filterMenu(groups: MenuGroup[], query: string): MenuGroup[] {
  const q = query.trim().toLowerCase();
  if (!q) return groups;
  const score = (i: MenuItem): number => {
    if (i.title.toLowerCase().includes(q)) return 3;
    if (i.initials.startsWith(q) || i.pinyin.startsWith(q)) return 2;
    if (i.keywords.toLowerCase().includes(q) || (q.length > 1 && i.initials.includes(q))) return 1;
    return 0;
  };
  return groups
    .map((g) => ({
      ...g,
      items: g.items.filter((i) => score(i) > 0).sort((a, b) => score(b) - score(a)),
    }))
    .filter((g) => g.items.length > 0);
}

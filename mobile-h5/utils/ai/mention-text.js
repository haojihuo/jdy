/** 由电脑端 vueweb 的 ai-studio/modules/chat/capability/mention-text.ts 转来，规矩以那份为准（那边有测试），改要两边一起改 */
"use strict";
const QUERY_MAX = 16;
export function findTrigger(text, caret) {
  const before = text.slice(0, caret);
  const m = /([/@])([^\s/@，。；：、！？,;!?（）()"'“”`]*)$/.exec(before);
  if (!m || m[2].length > QUERY_MAX) return null;
  const sign = m[1];
  const prev = before.slice(0, m.index).slice(-1);
  if (sign === "/" ? prev !== "" && !/[\s，。；：、！？（“「]/.test(prev) : /[\w.%+\-/]/.test(prev))
    return null;
  if (inCode(before.slice(0, m.index))) return null;
  return { sign, at: m.index, query: m[2] };
}
function inCode(before) {
  var _a, _b, _c, _d, _e;
  if (((_b = (_a = before.match(/```/g)) == null ? void 0 : _a.length) != null ? _b : 0) % 2 === 1) return true;
  const line = (_c = before.replace(/```[\s\S]*?```/g, "").split("\n").pop()) != null ? _c : "";
  return ((_e = (_d = line.match(/`/g)) == null ? void 0 : _d.length) != null ? _e : 0) % 2 === 1;
}
export function rebase(before, after, tags, caret) {
  if (!tags.length || before === after) return { text: after, tags, caret };
  let tail = Math.min(after.length - caret, before.length);
  if (tail < 0 || before.slice(before.length - tail) !== after.slice(after.length - tail)) {
    tail = 0;
    while (tail < Math.min(before.length, after.length) && before[before.length - 1 - tail] === after[after.length - 1 - tail])
      tail += 1;
  }
  let head = 0;
  const room = Math.min(before.length, after.length) - tail;
  while (head < room && before[head] === after[head]) head += 1;
  const cutEnd = before.length - tail;
  const added = after.length - tail - head;
  const shift = after.length - before.length;
  const kept = [];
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
    caret: Math.max(0, Math.min(pos, text.length))
  };
}
function valid(text, tag) {
  return text.slice(tag.at, tag.at + tag.len) === `@${tag.label}`;
}
export function insertPerson(text, tags, from, to, person) {
  const word = `@${person.label}`;
  const gap = /^\s/.test(text.slice(to)) ? "" : " ";
  const shift = word.length + gap.length - (to - from);
  const rest = tags.filter((t) => t.at + t.len <= from || t.at >= to).map((t) => t.at >= to ? { ...t, at: t.at + shift } : t);
  return {
    text: text.slice(0, from) + word + gap + text.slice(to),
    tags: [...rest, { ...person, at: from, len: word.length }].sort((a, b) => a.at - b.at),
    caret: from + word.length + (gap ? gap.length : 1)
  };
}
export function snapCaret(tags, caret, last) {
  const tag = tags.find((t) => caret > t.at && caret < t.at + t.len);
  if (!tag) return caret;
  return caret < last ? tag.at : tag.at + tag.len;
}
export function segments(text, tags) {
  const out = [];
  let i = 0;
  [...tags].sort((a, b) => a.at - b.at).forEach((t) => {
    if (t.at < i || t.at + t.len > text.length) return;
    if (t.at > i) out.push({ text: text.slice(i, t.at), person: false });
    out.push({ text: text.slice(t.at, t.at + t.len), person: true });
    i = t.at + t.len;
  });
  if (i < text.length) out.push({ text: text.slice(i), person: false });
  return out;
}
export function trimmed(text, tags) {
  const lead = text.length - text.trimStart().length;
  const out = text.trim();
  return {
    text: out,
    tags: tags.map((t) => ({ ...t, at: t.at - lead })).filter((t) => valid(out, t))
  };
}
export function toWire(text, tags) {
  return tags.map((t) => ({
    user_id: t.user_id,
    iam_user_id: t.iam_user_id,
    label: t.label,
    at: [...text.slice(0, t.at)].length
  }));
}
export function fromWire(text, marks) {
  const chars = [...text];
  return marks.map((m) => ({
    at: chars.slice(0, m.at).join("").length,
    len: chars.slice(m.at, m.at + m.len).join("").length
  }));
}
export function settleName(text, tags, name, person) {
  let from = text.indexOf(name);
  while (from >= 0 && (text[from - 1] === "@" || tags.some((t) => from >= t.at && from < t.at + t.len)))
    from = text.indexOf(name, from + 1);
  if (from < 0) return { text, tags };
  return insertPerson(text, tags, from, from + name.length, person);
}
export function filterMenu(groups, query) {
  const q = query.trim().toLowerCase();
  if (!q) return groups;
  const score = (i) => {
    if (i.title.toLowerCase().includes(q)) return 3;
    if (i.initials.startsWith(q) || i.pinyin.startsWith(q)) return 2;
    if (i.keywords.toLowerCase().includes(q) || q.length > 1 && i.initials.includes(q)) return 1;
    return 0;
  };
  return groups.map((g) => ({
    ...g,
    items: g.items.filter((i) => score(i) > 0).sort((a, b) => score(b) - score(a))
  })).filter((g) => g.items.length > 0);
}

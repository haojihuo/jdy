import { reactive } from 'vue';
import {
  type ApproverGap,
  type MentionTag,
  type Person,
  type UnsureName,
  type WireMention,
  fromWire,
  toWire,
} from './mention-text';

/**
 * 一句话里 @ 了谁，跟着这句话走：发送、没发出去重发、拿回来改，都按原文找回人。
 * 存在 sessionStorage 里，刷新页面后重发也不会丢。只存编号、名字、部门。
 */
const KEY = 'jdy2-studio-mentions';
const KEEP = 40;

function load(): Record<string, MentionTag[]> {
  try {
    return JSON.parse(sessionStorage.getItem(KEY) ?? '{}') as Record<string, MentionTag[]>;
  } catch {
    return {};
  }
}

const said = reactive<Record<string, MentionTag[]>>(load());
const plain = reactive<Record<string, boolean>>({});
const unsure = reactive<Record<string, UnsureName[]>>({});
/** 历史消息：消息编号 → 位置（按字数） */
const history = reactive<Record<string, Array<{ at: number; len: number }>>>({});

export function remember(text: string, tags: MentionTag[]) {
  delete said[text];
  if (tags.length) said[text] = tags;
  Object.keys(said)
    .slice(0, -KEEP)
    .forEach((k) => delete said[k]);
  try {
    sessionStorage.setItem(KEY, JSON.stringify(said));
  } catch {
    // 存不下就只在这一页里有效
  }
}

/** 挂小工具时前面会接上一句（composeBindInstruction），原话在末尾：按末尾找，位置往后挪 */
export function tagsOf(text: string): MentionTag[] {
  if (said[text]) return said[text];
  const tail = Object.keys(said).find((k) => k !== '' && text.endsWith(`。${k}`));
  return tail ? said[tail].map((t) => ({ ...t, at: t.at + text.length - tail.length })) : [];
}

export function wireFor(text: string): { mentions: WireMention[]; mention_plain?: boolean } {
  const tags = tagsOf(text);
  // 没有 @ 也带空数组：服务端据此知道这个界面能选人
  return { mentions: toWire(text, tags), ...(plain[text] ? { mention_plain: true } : {}) };
}

export function markPlain(text: string, on: boolean) {
  if (on) plain[text] = true;
  else delete plain[text];
  if (on) delete unsure[text];
}

export function noteUnsure(text: string, names: Array<{ name: string; candidates: Person[] }>) {
  unsure[text] = names;
}

export const unsureOf = (text: string): UnsureName[] => unsure[text] ?? [];

export function forgetUnsure(text: string) {
  delete unsure[text];
}

const gaps = reactive<Record<number, ApproverGap[]>>({});
export const gapOf = (sessionId: number): ApproverGap[] => gaps[sessionId] ?? [];
export function openGap(sessionId: number, steps: ApproverGap[]) {
  gaps[sessionId] = steps;
}
/** 不传 n 就全收起来 */
export function closeGap(sessionId: number, n = Number.POSITIVE_INFINITY) {
  gaps[sessionId] = gapOf(sessionId).slice(n);
}

export function setHistory(messages: Record<string, Array<{ at: number; len: number }>>) {
  Object.assign(history, messages);
}

/** 这条消息里哪几段是人 */
export function marksOf(id: number | null, text: string): Array<{ at: number; len: number }> {
  if (id !== null && history[id]) return fromWire(text, history[id]);
  return tagsOf(text);
}

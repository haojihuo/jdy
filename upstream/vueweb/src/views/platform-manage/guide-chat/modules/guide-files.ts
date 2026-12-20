import type { GuideCardUnread, GuideFile } from '@/service/api/ai-guide-config';

/** 附件读到什么程度、该怎么跟用户说。纯函数，node 可测：guide-files.test.ts */

/** 和后端一致：读了这么久还没结束，多半是中断了 */
const STUCK_MS = 10 * 60_000;

export const isUnread = (f: Pick<GuideFile, 'status'>) =>
  f.status === 'pending' || f.status === 'processing';

/** 还值得接着查 */
export function isReading(f: Pick<GuideFile, 'status' | 'created_at'>, now = Date.now()) {
  const from = f.created_at ? Date.parse(f.created_at) : now;
  return isUnread(f) && !(now - from > STUCK_MS);
}

/** 先看有没有识别完，再看 AI 读过多少行 */
const isOlder = (a: GuideFile, b: GuideFile) =>
  isUnread(a) === isUnread(b)
    ? (a.rows?.read_rows ?? 0) < (b.rows?.read_rows ?? 0)
    : isUnread(a);

interface Gap {
  unread_rows: number | null;
  exact: boolean;
  skipped_sheets: number;
  hidden_sheets: number;
}

/** 「还有 200 行没读，另有 3 张表没读」；不是准数时写「至少」。detail 跟在行数后面 */
function gapText(g: Gap, detail = ''): string {
  const n = g.unread_rows ?? 0;
  return [
    n > 0 ? `还有${g.exact ? ' ' : '至少 '}${n} 行没读${detail}` : '',
    n <= 0 && !g.exact ? '文件没有读全，后面可能还有内容' : '',
    g.skipped_sheets > 0 ? `另有 ${g.skipped_sheets} 张表没读` : '',
    g.hidden_sheets > 0 ? `有 ${g.hidden_sheets} 张隐藏的表没读` : '',
  ]
    .filter(Boolean)
    .join('，');
}

/** 确认卡上的一句：哪个附件、哪张表、没读多少 */
export const cardUnreadText = (u: GuideCardUnread) =>
  `「${u.file}」${u.sheet ? `的「${u.sheet}」` : ''}${gapText(u)}`;

/** 答完以后这个附件还没读到的部分；都读了返回空 */
function partText(f: GuideFile): string {
  const r = f.rows;
  // 没随消息发出时 unread_rows 是 null，那时还谈不上「没读」
  if (!r || r.unread_rows === null) return '';
  const left = r.sheets.filter((s) => (s.unread_rows ?? 0) > 0);
  const each = left.map((s) => `${s.name || '未命名的表'} ${s.unread_rows} 行`).join('、');
  return gapText(r, r.sheets.length > 1 && each ? `（${each}）` : '');
}

/** 消息里带的是那一刻的样子，后来又读了就换成新的；旧状态不会盖回来 */
export function latestFiles(sent: GuideFile[], known: Map<number, GuideFile>) {
  return sent.map((f) => {
    const fresh = known.get(f.id);
    return !fresh || isOlder(fresh, f) ? f : fresh;
  });
}

export interface FileNote {
  key: string;
  tone: 'info' | 'warning';
  text: string;
  /** 能重新读的附件 */
  retry: number | null;
}

/**
 * where：draft 还在输入框里；asking 发出去了、正在回答；answered 已经答完。
 * 没读到、没读完的一定要说出来，不能让人以为 AI 全看过了。
 */
export function fileNotes(
  files: GuideFile[],
  where: 'draft' | 'asking' | 'answered',
  now = Date.now(),
): FileNote[] {
  return files.flatMap((f): FileNote[] => {
    const name = `「${f.filename}」`;
    const note = (tone: FileNote['tone'], text: string, retry: number | null = null) => [
      { key: `${f.id}-${f.status}`, tone, text, retry },
    ];
    if (f.status === 'failed') {
      return note('warning', `没读到${name}${f.error ? `：${f.error}` : ''}`, f.id);
    }
    if (isUnread(f)) {
      if (!isReading(f, now)) return note('warning', `没读到${name}，读取中断了，请重新上传`);
      if (where === 'draft') return note('info', `还在读${name}，现在也可以发送，会等它读一会儿`);
      if (where === 'asking') return note('info', `还在读${name}，最多等 1 分钟`);
      return note('warning', `还在读${name}，这次回答没有用到它。读完后再问一次就行`);
    }
    const part = where === 'answered' ? partText(f) : '';
    return part ? note('warning', `${name}没有读完：${part}`) : [];
  });
}

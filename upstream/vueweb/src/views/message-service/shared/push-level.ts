/** 推送级别：与任务配置、收件箱展示共用 */
export type PushLevel = 'normal' | 'important' | 'urgent';

const GRADE_TO_LEVEL: Record<string, PushLevel> = {
  // 历史任务 sendgrade=high 表示「紧急」；收件箱若同时带回 important，取更高档
  high: 'urgent',
  medium: 'important',
  normal: 'normal',
  low: 'normal',
  urgent: 'urgent',
  important: 'important',
  critical: 'urgent',
  紧急: 'urgent',
  重要: 'important',
  普通: 'normal',
  '3': 'urgent',
  '2': 'important',
  '1': 'normal',
};

const LEVEL_RANK: Record<PushLevel, number> = {
  normal: 0,
  important: 1,
  urgent: 2,
};

function pickGradeString(raw: unknown): string {
  if (typeof raw === 'string') return raw.trim();
  if (typeof raw === 'number' && Number.isFinite(raw)) return String(raw);
  return '';
}

function mapOneGrade(raw: unknown): PushLevel | null {
  const grade = pickGradeString(raw);
  if (!grade) return null;
  const lower = grade.toLowerCase();
  if (GRADE_TO_LEVEL[lower]) return GRADE_TO_LEVEL[lower];
  if (GRADE_TO_LEVEL[grade]) return GRADE_TO_LEVEL[grade];
  if (lower === 'normal' || lower === 'important' || lower === 'urgent') {
    return lower as PushLevel;
  }
  return null;
}

/**
 * 将 sendgrade / level 等远端字段归一为 normal | important | urgent。
 * 多字段不一致时取更高档（urgent > important > normal），避免历史 high→紧急
 * 与收件箱快照落成 important 时被前者字段盖掉。
 */
export function resolvePushLevel(...candidates: unknown[]): PushLevel {
  let best: PushLevel | null = null;
  for (const raw of candidates) {
    const mapped = mapOneGrade(raw);
    if (mapped && (!best || LEVEL_RANK[mapped] > LEVEL_RANK[best])) {
      best = mapped;
    }
  }
  return best ?? 'normal';
}

/** 从收件箱/MQTT/发送记录行收集级别候选（含嵌套任务快照） */
export function collectPushLevelCandidates(row: Record<string, unknown>): unknown[] {
  const nested = [row.taskmessage, row.taskMessage, row.task, row.message].filter(
    (item): item is Record<string, unknown> =>
      Boolean(item) && typeof item === 'object' && !Array.isArray(item),
  );
  const fromNested = nested.flatMap((item) => [
    item.sendgrade,
    item.sendGrade,
    item.grade,
    item.level,
  ]);
  // 任务档位优先于收件箱 level：旧链路写 high 时 inbox 常被落成 important
  return [row.sendgrade, row.sendGrade, row.grade, ...fromNested, row.level];
}

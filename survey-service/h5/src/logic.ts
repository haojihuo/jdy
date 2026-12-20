import type { Answers, Question } from './types';

/**
 * 显示逻辑 + 跳题重放。与 survey-service app/Survey/Visibility.php 完全一致：
 *   - 顺序扫描；跳题命中后直到目标题之前全部隐藏（__end 则后面全部隐藏）
 *   - 显示逻辑：来源题必须可见且答案包含任一指定选项
 *   - 分页符随同其它题参与跳过
 */
export function visibleIds(questions: Question[], answers: Answers): string[] {
  const visible: string[] = [];
  const visibleSet = new Set<string>();
  let skipTo: string | null = null;

  for (const q of questions) {
    if (skipTo !== null) {
      if (skipTo === '__end') continue;
      if (q.id === skipTo) skipTo = null;
      else continue;
    }
    if (q.type === 'pagebreak') {
      visible.push(q.id);
      visibleSet.add(q.id);
      continue;
    }
    const show = q.logic?.show;
    if (show && show.qid) {
      if (!visibleSet.has(show.qid) || !answerMatches(answers[show.qid], show.values ?? [])) continue;
    }
    visible.push(q.id);
    visibleSet.add(q.id);

    const jumps = q.logic?.jumps ?? [];
    if (jumps.length && q.id in answers) {
      const ans: unknown = answers[q.id];
      if (typeof ans === 'string' && ans !== '') {
        const hit = jumps.find((j) => j.optionId === ans);
        if (hit) skipTo = hit.to as string;
      }
    }
  }
  return visible;
}

export function answerMatches(answer: unknown, values: string[]): boolean {
  if (!values.length) return false;
  if (typeof answer === 'string') return values.includes(answer);
  if (Array.isArray(answer)) return answer.some((a) => typeof a === 'string' && values.includes(a));
  return false;
}

/** 把可见题按分页符切成页（分页符本身不进页；空页丢弃） */
export function paginate(questions: Question[], visible: Set<string>, onePerPage: boolean): Question[][] {
  const pages: Question[][] = [];
  let cur: Question[] = [];
  for (const q of questions) {
    if (!visible.has(q.id)) continue;
    if (q.type === 'pagebreak') {
      if (cur.length) pages.push(cur);
      cur = [];
      continue;
    }
    if (onePerPage) {
      // 段落说明紧跟下一道题同页，避免出现只有说明的页
      if (q.type === 'section') {
        cur.push(q);
        continue;
      }
      cur.push(q);
      pages.push(cur);
      cur = [];
      continue;
    }
    cur.push(q);
  }
  if (cur.length) pages.push(cur);
  return pages.length ? pages : [[]];
}

/** 本地校验（与 AnswerValidator 规则一致），返回错误文案或 null */
export function validate(q: Question, raw: unknown): string | null {
  const has = hasValue(q, raw);
  if (!has) return q.required ? '此题为必答题' : null;
  const p = q.props ?? {};
  switch (q.type) {
    case 'checkbox': {
      const n = (raw as string[]).length;
      if (p.min > 0 && n < p.min) return `至少选择 ${p.min} 项`;
      if (p.max > 0 && n > p.max) return `最多选择 ${p.max} 项`;
      return null;
    }
    case 'text': {
      const s = String(raw).trim();
      if (p.maxLength > 0 && [...s].length > p.maxLength) return `最多 ${p.maxLength} 个字`;
      switch (p.format) {
        case 'number': {
          if (s === '' || Number.isNaN(Number(s))) return '请输入数字';
          const n = Number(s);
          if (p.min !== null && p.min !== undefined && n < Number(p.min)) return `不能小于 ${p.min}`;
          if (p.max !== null && p.max !== undefined && n > Number(p.max)) return `不能大于 ${p.max}`;
          return null;
        }
        case 'phone':
          return /^1\d{10}$/.test(s) ? null : '手机号格式不正确';
        case 'email':
          return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(s) ? null : '邮箱格式不正确';
        case 'idcard':
          return /^\d{17}[\dXx]$/.test(s) ? null : '身份证号格式不正确';
        default:
          return null;
      }
    }
    case 'textarea': {
      const s = String(raw).trim();
      if (p.maxLength > 0 && [...s].length > p.maxLength) return `最多 ${p.maxLength} 个字`;
      return null;
    }
    case 'matrix_radio':
    case 'matrix_checkbox': {
      const filled = Object.values(raw as Record<string, unknown>).filter((v) => (typeof v === 'string' && v) || (Array.isArray(v) && v.length)).length;
      if (q.required && filled < (q.rows?.length ?? 0)) return '每一行都需要选择';
      return null;
    }
    case 'number': {
      const s = String(raw).trim();
      if (s === '' || Number.isNaN(Number(s))) return '请输入数字';
      const n = Number(s);
      if (p.min !== null && p.min !== undefined && n < Number(p.min)) return `不能小于 ${p.min}`;
      if (p.max !== null && p.max !== undefined && n > Number(p.max)) return `不能大于 ${p.max}`;
      return null;
    }
    case 'blank': {
      const v = raw as Record<string, string>;
      const rows = q.rows ?? [];
      if (q.required && rows.some((r) => !(v[r.id] ?? '').trim())) return '请填写全部空格';
      if (rows.some((r) => [...(v[r.id] ?? '').trim()].length > 200)) return '每空最多 200 个字';
      return null;
    }
    case 'sort':
      return (raw as string[]).length === (q.rows?.length ?? 0) ? null : '请对全部项目排序';
    case 'file':
      if (p.maxCount > 0 && (raw as unknown[]).length > p.maxCount) return `最多上传 ${p.maxCount} 个文件`;
      return null;
    case 'contact': {
      const v = raw as Record<string, string>;
      const fields: string[] = p.fields ?? ['name', 'phone'];
      for (const f of fields) {
        const s = (v[f] ?? '').trim();
        if (s === '') {
          if (q.required) return '请填写完整';
          continue;
        }
        if (f === 'phone' && !/^1\d{10}$/.test(s)) return '手机号格式不正确';
        if (f === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(s)) return '邮箱格式不正确';
      }
      return null;
    }
    default:
      return null;
  }
}

export function hasValue(q: Question, raw: unknown): boolean {
  if (raw === null || raw === undefined) return false;
  if (typeof raw === 'string') return raw.trim() !== '';
  if (typeof raw === 'number') return !Number.isNaN(raw);
  if (Array.isArray(raw)) return raw.length > 0;
  if (typeof raw === 'object') {
    const vals = Object.values(raw as Record<string, unknown>);
    if (q.type === 'contact' || q.type === 'blank') return vals.some((v) => typeof v === 'string' && v.trim() !== '');
    return vals.some((v) => (typeof v === 'string' && v !== '') || (Array.isArray(v) && v.length > 0));
  }
  return false;
}

/** 题号（跳过段落 / 分页符；按全部题目而不是可见题，保证题号稳定） */
export function numbering(questions: Question[]): Map<string, number> {
  const m = new Map<string, number>();
  let n = 0;
  for (const q of questions) {
    if (q.type !== 'section' && q.type !== 'pagebreak') {
      n += 1;
      m.set(q.id, n);
    }
  }
  return m;
}

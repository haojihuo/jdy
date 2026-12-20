import type { Component } from 'vue';
import {
  ArrowDown,
  Brush,
  Calendar,
  CircleCheck,
  Coin,
  DataLine,
  Document,
  EditPen,
  Finished,
  Grid,
  Histogram,
  Memo,
  Menu,
  Odometer,
  Operation,
  Select,
  Sort,
  Star,
  Tickets,
  Upload,
  User,
} from '@element-plus/icons-vue';
import type {
  SurveyExamConfig,
  SurveyOption,
  SurveyQuestion,
  SurveyQuestionExam,
  SurveyQuestionType,
  SurveyRow,
  SurveySchema,
  SurveySettings,
} from '@/service/api/survey';

export interface QuestionTypeMeta {
  type: SurveyQuestionType;
  label: string;
  group: 'choice' | 'input' | 'rating' | 'advanced' | 'layout';
  icon: Component;
  hasOptions: boolean;
  hasRows: boolean;
  answerable: boolean;
  /** 可作为显示逻辑来源 */
  logicSource: boolean;
  /** 可配置跳题 */
  jumpSource: boolean;
}

export const QUESTION_TYPES: QuestionTypeMeta[] = [
  { type: 'radio', label: '单选题', group: 'choice', icon: CircleCheck, hasOptions: true, hasRows: false, answerable: true, logicSource: true, jumpSource: true },
  { type: 'checkbox', label: '多选题', group: 'choice', icon: Select, hasOptions: true, hasRows: false, answerable: true, logicSource: true, jumpSource: false },
  { type: 'select', label: '下拉题', group: 'choice', icon: ArrowDown, hasOptions: true, hasRows: false, answerable: true, logicSource: true, jumpSource: true },
  { type: 'judge', label: '判断题', group: 'choice', icon: Finished, hasOptions: true, hasRows: false, answerable: true, logicSource: true, jumpSource: true },
  { type: 'text', label: '单行文本', group: 'input', icon: EditPen, hasOptions: false, hasRows: false, answerable: true, logicSource: false, jumpSource: false },
  { type: 'textarea', label: '多行文本', group: 'input', icon: Document, hasOptions: false, hasRows: false, answerable: true, logicSource: false, jumpSource: false },
  { type: 'blank', label: '多项填空', group: 'input', icon: Memo, hasOptions: false, hasRows: true, answerable: true, logicSource: false, jumpSource: false },
  { type: 'number', label: '数字题', group: 'input', icon: Coin, hasOptions: false, hasRows: false, answerable: true, logicSource: false, jumpSource: false },
  { type: 'date', label: '日期时间', group: 'input', icon: Calendar, hasOptions: false, hasRows: false, answerable: true, logicSource: false, jumpSource: false },
  { type: 'contact', label: '联系方式', group: 'input', icon: User, hasOptions: false, hasRows: false, answerable: true, logicSource: false, jumpSource: false },
  { type: 'rating', label: '评分题', group: 'rating', icon: Star, hasOptions: false, hasRows: false, answerable: true, logicSource: false, jumpSource: false },
  { type: 'scale', label: '量表题', group: 'rating', icon: DataLine, hasOptions: true, hasRows: false, answerable: true, logicSource: true, jumpSource: true },
  { type: 'nps', label: 'NPS 量表', group: 'rating', icon: Histogram, hasOptions: false, hasRows: false, answerable: true, logicSource: false, jumpSource: false },
  { type: 'slider', label: '滑块题', group: 'rating', icon: Odometer, hasOptions: false, hasRows: false, answerable: true, logicSource: false, jumpSource: false },
  { type: 'matrix_radio', label: '矩阵单选', group: 'advanced', icon: Grid, hasOptions: true, hasRows: true, answerable: true, logicSource: false, jumpSource: false },
  { type: 'matrix_checkbox', label: '矩阵多选', group: 'advanced', icon: Menu, hasOptions: true, hasRows: true, answerable: true, logicSource: false, jumpSource: false },
  { type: 'sort', label: '排序题', group: 'advanced', icon: Sort, hasOptions: false, hasRows: true, answerable: true, logicSource: false, jumpSource: false },
  { type: 'file', label: '文件上传', group: 'advanced', icon: Upload, hasOptions: false, hasRows: false, answerable: true, logicSource: false, jumpSource: false },
  { type: 'signature', label: '手写签名', group: 'advanced', icon: Brush, hasOptions: false, hasRows: false, answerable: true, logicSource: false, jumpSource: false },
  { type: 'section', label: '段落说明', group: 'layout', icon: Tickets, hasOptions: false, hasRows: false, answerable: false, logicSource: false, jumpSource: false },
  { type: 'pagebreak', label: '分页符', group: 'layout', icon: Operation, hasOptions: false, hasRows: false, answerable: false, logicSource: false, jumpSource: false },
];

export const QUESTION_GROUPS: { key: QuestionTypeMeta['group']; label: string }[] = [
  { key: 'choice', label: '选择题' },
  { key: 'input', label: '填空题' },
  { key: 'rating', label: '评分题' },
  { key: 'advanced', label: '高级题型' },
  { key: 'layout', label: '排版' },
];

const metaMap = new Map(QUESTION_TYPES.map((m) => [m.type, m]));

export function typeMeta(type: SurveyQuestionType): QuestionTypeMeta {
  return metaMap.get(type) ?? QUESTION_TYPES[0];
}

export function newId(prefix: string): string {
  const chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
  let s = '';
  for (let i = 0; i < 8; i += 1) s += chars[Math.floor(Math.random() * chars.length)];
  return `${prefix}_${s}`;
}

export function newOption(label: string): SurveyOption {
  return { id: newId('o'), label, allowInput: false, image: null };
}

export function newRow(label: string): SurveyRow {
  return { id: newId('r'), label };
}

export function defaultProps(type: SurveyQuestionType): Record<string, any> {
  switch (type) {
    case 'radio':
    case 'select':
      return { randomize: false };
    case 'checkbox':
      return { randomize: false, min: 0, max: 0 };
    case 'text':
      return { format: 'text', placeholder: '', maxLength: 0, min: null, max: null };
    case 'textarea':
      return { placeholder: '', maxLength: 0 };
    case 'date':
      return { withTime: false };
    case 'rating':
      return { max: 5, icon: 'star', lowLabel: '', highLabel: '' };
    case 'nps':
      return { lowLabel: '不可能推荐', highLabel: '非常愿意推荐' };
    case 'slider':
      return { min: 0, max: 100, step: 1, unit: '' };
    case 'file':
      return { maxCount: 1, maxSizeMb: 10, accept: 'any' };
    case 'contact':
      return { fields: ['name', 'phone'] };
    case 'section':
      return { content: '' };
    case 'scale':
      return { lowLabel: '', highLabel: '' };
    case 'number':
      return { min: null, max: null, step: 1, decimals: 0, unit: '', placeholder: '' };
    case 'blank':
      return { placeholder: '' };
    case 'signature':
      return { hint: '' };
    default:
      return {};
  }
}

/** 可判分题型（与 survey-service QuestionType::SCORABLE 一致） */
export const SCORABLE: SurveyQuestionType[] = ['radio', 'select', 'judge', 'checkbox', 'text', 'number', 'blank'];

export function isScorable(type: SurveyQuestionType): boolean {
  return SCORABLE.includes(type);
}

export function defaultQuestionExam(): SurveyQuestionExam {
  return { score: 5, answer: null, partial: false, explanation: '' };
}

export function defaultExamConfig(): SurveyExamConfig {
  return { enabled: false, timeLimit: 0, passScore: 60, reveal: 'score' };
}

/** 标准答案是否已设置 */
export function hasExamAnswer(q: SurveyQuestion): boolean {
  const a = q.exam?.answer;
  if (a === null || a === undefined || a === '') return false;
  if (Array.isArray(a)) return a.length > 0;
  if (typeof a === 'object') return Object.values(a).some((v) => (Array.isArray(v) ? v.length > 0 : Boolean(v)));
  return true;
}

/** 已设答案题目的总分 */
export function examTotalScore(questions: SurveyQuestion[]): number {
  const sum = questions.reduce((n, q) => n + (isScorable(q.type) && hasExamAnswer(q) ? Number(q.exam?.score) || 0 : 0), 0);
  return Math.round(sum * 10) / 10;
}

export function createQuestion(type: SurveyQuestionType): SurveyQuestion {
  const meta = typeMeta(type);
  const q: SurveyQuestion = {
    id: newId('q'),
    type,
    title: type === 'pagebreak' ? '' : type === 'section' ? '说明文字' : `请输入${meta.label.replace(/题$/, '')}题目`,
    description: '',
    required: meta.answerable && type !== 'file',
    props: defaultProps(type),
    logic: { show: null, jumps: [] },
  };
  if (meta.hasOptions) {
    if (type === 'judge') q.options = [newOption('正确'), newOption('错误')];
    else if (type === 'scale') q.options = ['非常不同意', '不同意', '一般', '同意', '非常同意'].map(newOption);
    else
      q.options = meta.hasRows
        ? [newOption('非常不满意'), newOption('不满意'), newOption('一般'), newOption('满意'), newOption('非常满意')]
        : [newOption('选项1'), newOption('选项2'), newOption('选项3')];
  }
  if (meta.hasRows) {
    q.rows = type === 'blank' ? [newRow('填空1'), newRow('填空2')] : [newRow('项目1'), newRow('项目2'), newRow('项目3')];
  }
  if (type === 'judge') q.title = '请判断以下说法是否正确';
  if (type === 'blank') q.title = '请填写以下内容';
  if (type === 'signature') q.title = '请在下方签名';
  if (isScorable(type)) q.exam = defaultQuestionExam();
  return q;
}

export function blankSchema(title = '未命名问卷'): SurveySchema {
  return {
    version: 1,
    title,
    description: '',
    cover: null,
    theme: { color: '#4f6bff', layout: 'card', showNumber: true, showProgress: true, onePerPage: false },
    questions: [],
    ending: { message: '感谢您的参与！', redirectUrl: null, redirectSeconds: 3 },
    exam: defaultExamConfig(),
  };
}

export function defaultSettings(): SurveySettings {
  return {
    access: 'public',
    start_at: null,
    end_at: null,
    max_responses: 0,
    limit_per: 'none',
    collect_meta: true,
    allow_preview_draft: false,
  };
}

export const THEME_PRESETS = ['#4f6bff', '#2f6fed', '#7c3aed', '#0ea5a4', '#16a34a', '#f0642e', '#dc2626', '#d97706', '#0f172a', '#db2777'];

export const STATUS_META: Record<string, { label: string; type: 'info' | 'success' | 'warning' | 'danger' | 'primary' }> = {
  draft: { label: '草稿', type: 'info' },
  published: { label: '收集中', type: 'success' },
  paused: { label: '已暂停', type: 'warning' },
  ended: { label: '已结束', type: 'danger' },
};

export function formatDuration(sec: number): string {
  if (!sec) return '-';
  if (sec < 60) return `${sec} 秒`;
  const m = Math.floor(sec / 60);
  const s = sec % 60;
  if (m < 60) return s ? `${m} 分 ${s} 秒` : `${m} 分`;
  return `${Math.floor(m / 60)} 时 ${m % 60} 分`;
}

export function formatTime(iso: string | null | undefined): string {
  if (!iso) return '-';
  return iso.replace('T', ' ').slice(0, 16);
}

/** 可回答题目的序号（跳过段落 / 分页符） */
export function questionNumbers(questions: SurveyQuestion[]): Map<string, number> {
  const map = new Map<string, number>();
  let n = 0;
  questions.forEach((q) => {
    if (typeMeta(q.type).answerable) {
      n += 1;
      map.set(q.id, n);
    }
  });
  return map;
}

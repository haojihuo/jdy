/** 与 survey-service SchemaNormalizer / vueweb service/api/survey.ts 保持一致 */

export type QuestionType =
  | 'radio'
  | 'checkbox'
  | 'select'
  | 'text'
  | 'textarea'
  | 'date'
  | 'rating'
  | 'nps'
  | 'slider'
  | 'matrix_radio'
  | 'matrix_checkbox'
  | 'sort'
  | 'file'
  | 'contact'
  | 'section'
  | 'pagebreak'
  | 'judge'
  | 'scale'
  | 'number'
  | 'blank'
  | 'signature';

export interface Option {
  id: string;
  label: string;
  allowInput?: boolean;
  image?: string | null;
}

export interface Row {
  id: string;
  label: string;
}

export interface Question {
  id: string;
  type: QuestionType;
  title: string;
  description: string;
  required: boolean;
  options?: Option[];
  rows?: Row[];
  props: Record<string, any>;
  logic: {
    show: { qid: string; values: string[] } | null;
    jumps: { optionId: string; to: string }[];
  };
  /** 考试模式：填写端只拿得到分值（标准答案不下发）；编辑器预览时会带全量 */
  exam?: { score: number; answer?: unknown };
}

export interface ExamConfig {
  enabled: boolean;
  /** 分钟，0 不限时 */
  timeLimit: number;
  passScore: number;
  reveal: 'none' | 'score' | 'answers';
  totalScore: number;
}

export type ExamStatus = 'right' | 'partial' | 'wrong' | 'blank';

export interface ExamResultItem {
  id: string;
  number: number | null;
  title: string;
  status: ExamStatus;
  score: number;
  max: number;
  your: string;
  correct: string;
  explanation: string;
}

export interface ExamResult {
  score: number;
  total: number;
  pass_score: number;
  passed: boolean;
  reveal: 'score' | 'answers';
  /** 匿名 / 不限次的考试不返回（防止靠对错题数逐题试答案） */
  counts?: Record<ExamStatus, number>;
  items?: ExamResultItem[];
}

export interface Theme {
  color: string;
  layout: 'card' | 'flat';
  showNumber: boolean;
  showProgress: boolean;
  onePerPage: boolean;
}

export interface Ending {
  message: string;
  redirectUrl: string | null;
  redirectSeconds: number;
}

/** 填写端拿到的问卷（forFill） */
export interface FillSurvey {
  code: string;
  title: string;
  description: string;
  cover: string | null;
  theme: Theme;
  ending: Ending;
  version: number;
  requires_login: boolean;
  question_count: number;
  questions?: Question[];
  exam?: ExamConfig | null;
}

export interface FillState {
  open: boolean;
  reason: string;
  message: string;
  requires_login: boolean;
  logged_in: boolean;
  need_login: boolean;
}

export interface FillPayload {
  survey: FillSurvey;
  state: FillState;
  me: { user_id: number; user_name: string | null } | null;
  limits: { max_file_mb: number };
}

export interface UploadedFile {
  file_id: string;
  name: string;
  size: number;
  mime: string;
}

export type Answers = Record<string, any>;
export type Others = Record<string, Record<string, string>>;

export const ANSWERABLE: Record<QuestionType, boolean> = {
  radio: true,
  checkbox: true,
  select: true,
  text: true,
  textarea: true,
  date: true,
  rating: true,
  nps: true,
  slider: true,
  matrix_radio: true,
  matrix_checkbox: true,
  sort: true,
  file: true,
  contact: true,
  section: false,
  pagebreak: false,
  judge: true,
  scale: true,
  number: true,
  blank: true,
  signature: true,
};

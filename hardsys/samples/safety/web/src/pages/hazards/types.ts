export type HazardLevel = 'low' | 'medium' | 'high';
export type HazardStatus = 'reported' | 'rectifying' | 'rectified' | 'reviewed' | 'rejected';

export interface HazardLog {
  id: number;
  action: 'report' | 'assign' | 'rectify' | 'review_pass' | 'review_reject';
  user_id: number;
  user_name: string | null;
  comment: string | null;
  created_at: string;
}

export interface Hazard {
  id: number;
  no: string;
  title: string;
  description: string | null;
  location: string | null;
  level: HazardLevel;
  level_text: string;
  status: HazardStatus;
  status_text: string;
  overdue: boolean;
  dept_id: number | null;
  created_by: number;
  reporter_name: string | null;
  rectifier_id: number | null;
  rectifier_name: string | null;
  rectify_deadline: string | null;
  rectify_measure: string | null;
  rectified_at: string | null;
  reviewer_id: number | null;
  reviewer_name: string | null;
  review_result: 'pass' | 'reject' | null;
  review_comment: string | null;
  reviewed_at: string | null;
  version: number;
  created_at: string;
  updated_at: string;
  logs?: HazardLog[];
}

export const LEVELS: Array<{ value: HazardLevel; label: string; type: 'info' | 'warning' | 'danger' }> = [
  { value: 'low', label: '低', type: 'info' },
  { value: 'medium', label: '中', type: 'warning' },
  { value: 'high', label: '高', type: 'danger' },
];

export const STATUSES: Array<{ value: HazardStatus; label: string; type: 'info' | 'primary' | 'warning' | 'success' | 'danger' }> = [
  { value: 'reported', label: '待整改', type: 'warning' },
  { value: 'rectifying', label: '整改中', type: 'primary' },
  { value: 'rectified', label: '待复查', type: 'primary' },
  { value: 'reviewed', label: '已闭环', type: 'success' },
  { value: 'rejected', label: '复查不通过', type: 'danger' },
];

export const LOG_ACTIONS: Record<HazardLog['action'], string> = {
  report: '上报',
  assign: '改派',
  rectify: '提交整改',
  review_pass: '复查通过',
  review_reject: '复查不通过',
};

export const levelType = (l: HazardLevel) => LEVELS.find((x) => x.value === l)?.type ?? 'info';
export const statusType = (s: HazardStatus) => STATUSES.find((x) => x.value === s)?.type ?? 'info';

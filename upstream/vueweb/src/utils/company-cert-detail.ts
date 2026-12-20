import type { CertificationStatus } from '@/service/api/company-cert';

/**
 * 平台企业认证审核是否暂停。
 * - true：OCR 直认提交后直接生效（当前默认）；审核页隐藏通过/驳回，页面文案不引导「等待审核」。
 * - false：恢复人工审核后，将此处与后端 recognized 提交流程一并改回待审核状态。
 */
export const CERT_AUDIT_PAUSED = true;

export type CertSnapshotFieldKey =
  | 'credit_code'
  | 'license_file_id'
  | 'legal_representative'
  | 'enterprise_type'
  | 'employee_count'
  | 'business_scope'
  | 'register_date'
  | 'industry'
  | 'register_address'
  | 'business_address'
  | 'legal_phone';

export interface CertDetailFieldConfig {
  key: CertSnapshotFieldKey;
  label: string;
  wide?: boolean;
}

/** 企业认证资料字段（历史详情展示顺序） */
export const CERT_PROFILE_DETAIL_FIELDS: CertDetailFieldConfig[] = [
  { key: 'legal_representative', label: '法定代表人' },
  { key: 'enterprise_type', label: '类型' },
  { key: 'employee_count', label: '企业人数' },
  { key: 'business_scope', label: '经营范围', wide: true },
  { key: 'register_date', label: '注册时间' },
  { key: 'industry', label: '所属行业' },
  { key: 'register_address', label: '注册地址', wide: true },
  { key: 'business_address', label: '经营地址', wide: true },
  { key: 'legal_phone', label: '法人手机号' },
];

type CertDetailRecord = {
  action: string;
  before_snapshot?: Record<string, unknown> | null;
} & Partial<Record<CertSnapshotFieldKey, unknown>>;

function normalizeCertValue(value: unknown): string {
  if (value === null || value === undefined) return '';
  return String(value);
}

export function formatCertFieldValue(value: unknown): string {
  const normalized = normalizeCertValue(value);
  return normalized === '' ? '-' : normalized;
}

export function formatCertLicenseValue(fileId: unknown): string {
  const id = Number(fileId);
  if (!Number.isFinite(id) || id <= 0) return '-';
  return `已上传营业执照（文件 ID：${id}）`;
}

export function getCertFieldValue(item: CertDetailRecord, key: CertSnapshotFieldKey): unknown {
  return item[key];
}

export function getCertBeforeValue(
  snapshot: Record<string, unknown> | null | undefined,
  key: CertSnapshotFieldKey,
): unknown {
  if (!snapshot) return undefined;
  return snapshot[key];
}

export function getCertBeforeCompanyName(
  snapshot: Record<string, unknown> | null | undefined,
): unknown {
  if (!snapshot) return undefined;
  return snapshot.company_name;
}

export function hasCertCompanyNameChange(
  item: CertDetailRecord & { company_name?: string | null },
): boolean {
  if (item.action !== 'update_info' || !item.before_snapshot) return false;
  if (!Object.hasOwn(item.before_snapshot, 'company_name')) return false;
  const before = getCertBeforeCompanyName(item.before_snapshot);
  return normalizeCertValue(before) !== normalizeCertValue(item.company_name);
}

export function hasCertFieldChange(
  item: CertDetailRecord,
  key: CertSnapshotFieldKey,
  currentValue?: unknown,
): boolean {
  if (item.action !== 'update_info' || !item.before_snapshot) return false;
  const next = currentValue !== undefined ? currentValue : getCertFieldValue(item, key);
  const before = getCertBeforeValue(item.before_snapshot, key);
  return normalizeCertValue(before) !== normalizeCertValue(next);
}

export type CertReviewRecord = {
  application_status: string;
  source?: 'manual' | 'recognized';
  reviewed_at?: string | null;
  reject_reason?: string | null;
  reviewer_account?: string | null;
};

function resolveReviewerDisplay(item: CertReviewRecord): string {
  if (item.reviewer_account?.trim()) {
    return item.reviewer_account.trim();
  }
  if (item.source === 'recognized') {
    return '营业执照识别';
  }
  return '-';
}

function reviewResultLabel(status: string): string | null {
  if (status === 'approved') return '通过';
  if (status === 'rejected') return '驳回';
  return null;
}

export type CertReviewInfoDisplay = {
  result: string;
  resultStatus: 'approved' | 'rejected' | null;
  reviewer: string;
  reviewedAt: string;
  rejectReason?: string;
};

export function buildCertReviewInfoDisplay(
  item: CertReviewRecord,
  formatDateTime: (value: string | null | undefined) => string,
): CertReviewInfoDisplay | null {
  const result = reviewResultLabel(item.application_status);
  if (!result || !item.reviewed_at) return null;

  let resultStatus: CertReviewInfoDisplay['resultStatus'] = null;
  if (item.application_status === 'approved') {
    resultStatus = 'approved';
  } else if (item.application_status === 'rejected') {
    resultStatus = 'rejected';
  }

  const display: CertReviewInfoDisplay = {
    result,
    resultStatus,
    reviewer: resolveReviewerDisplay(item),
    reviewedAt: formatDateTime(item.reviewed_at),
  };
  if (item.reject_reason?.trim()) {
    display.rejectReason = item.reject_reason.trim();
  }
  return display;
}

export function formatCertReviewInfo(
  item: CertReviewRecord,
  formatDateTime: (value: string | null | undefined) => string,
): string {
  const info = buildCertReviewInfoDisplay(item, formatDateTime);
  if (!info) return '-';

  const parts = [info.result, info.reviewer, info.reviewedAt];
  if (info.rejectReason) {
    parts.push(info.rejectReason);
  }
  return parts.join(' / ');
}

export function resolveEnterpriseCertMenuLabel(status: CertificationStatus | null): string {
  if (status === '已认证') return '企业信息';
  if (status === '变更待审核') return '变更审核中';
  if (status === '待审核') return '认证审核中';
  return '企业认证';
}

/** 认证页标题：更新中、已认证、审核中与未认证使用不同文案。 */
export function resolveEnterpriseCertDrawerTitle(
  status: CertificationStatus | null,
  updateMode: boolean,
): string {
  if (updateMode) return '更新企业信息';
  if (status === '已认证') return '企业信息';
  if (status === '待审核' || status === '变更待审核' || status === '已驳回') {
    return '认证资料';
  }
  return '企业认证';
}

export function resolveEnterpriseCertStatusCardTitle(companyName: string): string {
  return companyName.trim() || '企业信息';
}

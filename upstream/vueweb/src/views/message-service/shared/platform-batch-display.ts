import type { PlatformDeliveryBatch } from './platform-delivery-batches';

function companyLabel(id: string, companyNameById?: Map<string, string>): string {
  return companyNameById?.get(id) || `企业 ID ${id}`;
}

/** 成功投递企业与账号查询失败企业都属于本次尝试范围。 */
export function batchCompanyLabel(
  batch: PlatformDeliveryBatch,
  companyNameById?: Map<string, string>,
): string {
  const ids = [
    ...new Set(
      [
        ...batch.company_ids,
        ...batch.failed_companies.map((item) => String(item.company_id ?? '').trim()),
      ].filter(Boolean),
    ),
  ];
  if (!ids.length) return '企业未记录';
  const names = ids.map((id) => companyLabel(id, companyNameById));
  return names.length > 3
    ? `${names.slice(0, 3).join('、')} 等 ${names.length} 家`
    : names.join('、');
}

export function batchResult(batch: PlatformDeliveryBatch): {
  label: string;
  type: 'success' | 'danger' | 'warning' | 'info';
} {
  if (batch.failed > 0 && batch.success_deliveries > 0)
    return { label: '部分失败', type: 'warning' };
  if (batch.failed > 0) return { label: '未发送（失败）', type: 'danger' };
  if (batch.success_deliveries > 0) return { label: '已发送', type: 'success' };
  if (batch.skipped > 0) return { label: '已跳过', type: 'info' };
  return { label: '无投递', type: 'info' };
}

export function batchDeliveryLabel(batch: PlatformDeliveryBatch): string {
  if (!batch.success_users && !batch.success_deliveries) return '未产生成功投递';
  return `${batch.success_deliveries} 条成功投递`;
}

function explainFailure(error: string): string {
  const code = error.trim();
  const accountHttp = code.match(/^accounts_http_(\d+)$/);
  if (accountHttp) return `查询企业账号失败（HTTP ${accountHttp[1]}）`;
  return code || '原因未记录';
}

export function batchFailureLabel(
  batch: PlatformDeliveryBatch,
  companyNameById?: Map<string, string>,
): string {
  if (!batch.failed_companies.length) {
    return batch.failed > 0 ? '失败原因未记录' : '—';
  }
  return batch.failed_companies
    .map((item) => {
      const company = String(item.company_id ?? '').trim();
      return `${company ? companyLabel(company, companyNameById) : '企业未记录'}：${explainFailure(item.error || '')}`;
    })
    .join('；');
}

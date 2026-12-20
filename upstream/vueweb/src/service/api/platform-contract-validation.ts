/** 与 company-service 的 contract_no max:64 和数据库字段长度保持一致。 */
export const CONTRACT_NO_MAX_LENGTH = 64;

export function contractNoLengthError(value: string | null | undefined): string | null {
  return Array.from(value?.trim() ?? '').length > CONTRACT_NO_MAX_LENGTH
    ? `合同编号不能超过 ${CONTRACT_NO_MAX_LENGTH} 个字符`
    : null;
}

/** HTTP 成功还必须返回本次保存的合同，避免把错误对象当作保存成功。 */
export function assertContractSaveResult(data: unknown, companyId: number, contractId?: number) {
  const result = data as { id?: number; company_id?: number; message?: unknown } | null;
  if (
    result &&
    Number.isInteger(result.id) &&
    Number(result.id) > 0 &&
    result.company_id === companyId &&
    (contractId === undefined || result.id === contractId)
  )
    return;

  const message = typeof result?.message === 'string' ? result.message.trim() : '';
  throw new Error(message || '保存失败：接口未返回有效的合同记录，请刷新确认后重试');
}

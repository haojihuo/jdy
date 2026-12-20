export type SendRecordConfirmStatus = 'confirmed' | 'unconfirmed' | 'none';

/** Confirmation is a task requirement, not a word that must appear in each send record's result. */
export function resolveSendRecordConfirmStatus(options: {
  requiresConfirm: boolean;
  confirmend?: unknown;
  result?: string;
  readStatus: string;
}): SendRecordConfirmStatus {
  if (!options.requiresConfirm) return 'none';
  const result = String(options.result || '');
  const confirmedFlag =
    options.confirmend === true ||
    options.confirmend === 1 ||
    options.confirmend === '1' ||
    (typeof options.confirmend === 'string' && options.confirmend.trim().toLowerCase() === 'true');
  if (confirmedFlag || result.includes('已确认') || result.includes('确认成功')) {
    return 'confirmed';
  }
  if (options.readStatus === 'pending' || options.readStatus === 'failed') return 'none';
  return 'unconfirmed';
}

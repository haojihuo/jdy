export interface AttachmentSnapshot {
  fileId: number | null;
  fileUrl: string | null;
}

export type UploadPhase = 'idle' | 'uploading' | 'processing';

export interface AttachmentUploadView {
  phase: UploadPhase;
  /** 浏览器未报告总大小时保持 null，不用 0 冒充进度。 */
  percent: number | null;
}

export type AttachmentWaitingVisual = 'progress' | 'spinner';

const UPLOADING_LABEL = '\u4E0A\u4F20\u4E2D';
const PROCESSING_LABEL = '\u5904\u7406\u4E2D';

export function idleAttachmentUpload(): AttachmentUploadView {
  return { phase: 'idle', percent: null };
}

/** 只用模式和合同 ID 作为同步键，避免父组件替换对象时因新数组引用触发重置。 */
export function contractFormSyncKey(mode: string, id: number | null | undefined): string {
  return `${mode}:${id ?? ''}`;
}

export function blobIdentity(url: string): string {
  const hashAt = url.indexOf('#');
  return hashAt >= 0 ? url.slice(0, hashAt) : url;
}

export function isBlobUrl(url: string | null | undefined): url is string {
  return Boolean(url?.startsWith('blob:'));
}

export interface ContractPreviewSource {
  contract_file_url?: string | null;
  payment_voucher_url?: string | null;
}

/** 合同弹窗统一记录预览地址。释放只发生在调用方确认新的使用集合之后。 */
export class ContractPreviewRegistry {
  private readonly live = new Set<string>();

  remember(url: string | null | undefined) {
    if (isBlobUrl(url)) this.live.add(blobIdentity(url));
  }

  has(url: string | null | undefined) {
    return isBlobUrl(url) && this.live.has(blobIdentity(url));
  }

  retainOnly(keep: Array<string | null | undefined>) {
    const keepKeys = new Set<string>();
    for (const url of keep) {
      if (isBlobUrl(url)) keepKeys.add(blobIdentity(url));
    }
    for (const key of [...this.live]) {
      if (!keepKeys.has(key)) {
        URL.revokeObjectURL(key);
        this.live.delete(key);
      }
    }
  }
}

export function contractPreviewUrls(
  models: Array<ContractPreviewSource | null | undefined>,
): Array<string | null | undefined> {
  const urls: Array<string | null | undefined> = [];
  for (const model of models) {
    if (model) {
      urls.push(model.contract_file_url, model.payment_voucher_url);
    }
  }
  return urls;
}

/** 先记住新地址，再按列表和当前表单的并集释放。父组件赋值之后调用。 */
export function commitContractPreviewUpdate(
  registry: ContractPreviewRegistry,
  rows: ContractPreviewSource[],
  next: ContractPreviewSource,
) {
  registry.remember(next.contract_file_url);
  registry.remember(next.payment_voucher_url);
  registry.retainOnly([...contractPreviewUrls(rows), ...contractPreviewUrls([next])]);
}

/**
 * 表单仍在编辑时接受回写并释放已被替换的地址。
 * 表单已经离开时拒绝回写，只回收这次多出来的地址。
 */
export function acceptContractPreviewWrite(
  registry: ContractPreviewRegistry,
  update: {
    accepting: boolean;
    rows: ContractPreviewSource[];
    next: ContractPreviewSource;
  },
): boolean {
  if (!update.accepting) {
    registry.remember(update.next.contract_file_url);
    registry.remember(update.next.payment_voucher_url);
    registry.retainOnly(contractPreviewUrls(update.rows));
    return false;
  }
  commitContractPreviewUpdate(registry, update.rows, update.next);
  return true;
}

export function noteUploadProgress(
  view: AttachmentUploadView,
  percent: number,
): AttachmentUploadView {
  if (!Number.isFinite(percent)) return view;
  const next = Math.min(100, Math.max(0, Math.round(percent)));
  if (next >= 100) return { phase: 'processing', percent: 100 };
  return { phase: 'uploading', percent: next };
}

export function markAttachmentProcessing(view: AttachmentUploadView): AttachmentUploadView {
  return { phase: 'processing', percent: view.percent };
}

export function attachmentUploadLabel(view: AttachmentUploadView): string {
  if (view.phase === 'processing') return PROCESSING_LABEL;
  if (view.phase === 'uploading' && view.percent !== null) {
    return `${UPLOADING_LABEL} ${view.percent}%`;
  }
  if (view.phase === 'uploading') return UPLOADING_LABEL;
  return '';
}

/** 百分比未知或正在处理时用加载图标。已知且未完成的进度才用进度条。 */
export function attachmentWaitingVisual(view: AttachmentUploadView): AttachmentWaitingVisual {
  if (view.phase === 'uploading' && view.percent !== null && view.percent < 100) return 'progress';
  return 'spinner';
}

export type AttachmentUploadSettlement =
  | { status: 'stale'; revokeUrls: string[] }
  | { status: 'failed'; restored: AttachmentSnapshot; revokeUrls: string[] }
  | { status: 'success'; fileId: number; fileUrl: string; revokeUrls: string[] };

function freshBlobUrls(tempUrl: string | null | undefined, uploadedUrl: string | null | undefined) {
  return [tempUrl, uploadedUrl].filter((url): url is string => isBlobUrl(url));
}

/** 过期请求只回收本次产生的地址，不改当前表单。失败则回到上传前的附件。 */
export function settleAttachmentUpload(input: {
  alive: boolean;
  epoch: number;
  currentEpoch: number;
  preserved: AttachmentSnapshot;
  uploaded?: { id: number; url: string } | null;
  tempUrl?: string | null;
  failed?: boolean;
}): AttachmentUploadSettlement {
  const current = input.alive && input.epoch === input.currentEpoch;
  if (!current) {
    return {
      status: 'stale',
      revokeUrls: freshBlobUrls(input.tempUrl, input.uploaded?.url),
    };
  }

  if (input.failed || !input.uploaded) {
    return {
      status: 'failed',
      restored: { fileId: input.preserved.fileId, fileUrl: input.preserved.fileUrl },
      revokeUrls: freshBlobUrls(input.tempUrl, null),
    };
  }

  const nextUrl = input.uploaded.url;
  return {
    status: 'success',
    fileId: input.uploaded.id,
    fileUrl: nextUrl,
    revokeUrls: freshBlobUrls(input.tempUrl, null).filter(
      (url) => blobIdentity(url) !== blobIdentity(nextUrl),
    ),
  };
}

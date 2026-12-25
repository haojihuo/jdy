import type { UploadFile, UploadFiles } from 'element-plus';
import type { RuntimeFileItem } from '../types';

export function resolveRuntimeUploadMaxCount(
  specialSettings: Record<string, unknown> | undefined,
  defaultMax = 9,
): number {
  const raw = Number(specialSettings?.maxCount);
  return Number.isFinite(raw) && raw > 0 ? Math.floor(raw) : defaultMax;
}

export function resolveRuntimeUploadMaxSizeMB(
  specialSettings: Record<string, unknown> | undefined,
  defaultMaxSizeMB: number,
): number {
  const raw = Number(specialSettings?.maxSizeMB);
  return Number.isFinite(raw) && raw > 0 ? raw : defaultMaxSizeMB;
}

export function resolveRuntimeUploadPlaceholder(
  specialSettings: Record<string, unknown> | undefined,
): string | undefined {
  const raw = specialSettings?.placeholder;
  if (typeof raw === 'string' && raw.trim()) return raw.trim();
  return undefined;
}

export function isRuntimeUploadFileSizeAllowed(file: File, maxSizeMB: number): boolean {
  const maxBytes = maxSizeMB * 1024 * 1024;
  return file.size <= maxBytes;
}

export function runtimeUploadFileSizeExceededMessage(maxSizeMB: number): string {
  return `文件大小不能超过 ${maxSizeMB} MB`;
}

export function runtimeUploadMaxCountExceededMessage(maxCount: number): string {
  return `最多上传 ${maxCount} 个文件`;
}

const DEFAULT_ATTACHMENT_ALLOWED_TYPES = '.pdf,.doc,.docx,.xls,.xlsx,.zip';

/** 与附件控件 accept 一致：未配置时用默认后缀，空字符串表示不限制。 */
export function resolveRuntimeAttachmentAllowedTypes(raw: unknown): string {
  return typeof raw === 'string' ? raw : DEFAULT_ATTACHMENT_ALLOWED_TYPES;
}

/** 逗号分隔的后缀，去空白、忽略大小写，统一成带点的小写后缀。空项丢弃。 */
export function listRuntimeUploadAllowedExtensions(raw: string): string[] {
  const seen = new Set<string>();
  const extensions: string[] = [];
  for (const part of raw.split(',')) {
    const trimmed = part.trim().toLowerCase();
    if (trimmed) {
      const extension = trimmed.startsWith('.') ? trimmed : `.${trimmed}`;
      if (!seen.has(extension)) {
        seen.add(extension);
        extensions.push(extension);
      }
    }
  }
  return extensions;
}

function readUploadFileExtension(fileName: string): string {
  const dot = fileName.lastIndexOf('.');
  if (dot < 0) return '';
  return fileName.slice(dot).toLowerCase();
}

export function runtimeUploadFileTypeRejectedMessage(extensions: string[]): string {
  return `仅支持 ${extensions.join('、')} 格式`;
}

export function formatRuntimeUploadDefaultTip(
  maxCount: number,
  maxSizeMB: number,
  unit: '个' | '张' = '个',
): string {
  const fileWord = unit === '张' ? '张' : '文件';
  return `最多 ${maxCount} ${unit}，单${fileWord}不超过 ${maxSizeMB} MB`;
}

export function resolveRuntimeUploadTipText(input: {
  specialSettings?: Record<string, unknown>;
  maxCount: number;
  maxSizeMB: number;
  unit?: '个' | '张';
}): string {
  const unit = input.unit ?? '个';
  return (
    resolveRuntimeUploadPlaceholder(input.specialSettings) ??
    formatRuntimeUploadDefaultTip(input.maxCount, input.maxSizeMB, unit)
  );
}

export type RuntimeUploadBeforeAddResult = { allowed: true } | { allowed: false; message: string };

/** 与 Cube beforeCubeUpload 语义对齐：锁定 / 超限 / 超大均阻止加入 model */
export function validateRuntimeUploadBeforeAdd(input: {
  file: File;
  currentCount: number;
  maxCount: number;
  maxSizeMB: number;
  locked?: boolean;
  /** 未传入时不校验后缀，避免影响图片等共用上传入口。空字符串表示不限制。 */
  allowedTypes?: string;
}): RuntimeUploadBeforeAddResult {
  if (input.locked) return { allowed: false, message: '' };
  if (!isRuntimeUploadFileSizeAllowed(input.file, input.maxSizeMB)) {
    return { allowed: false, message: runtimeUploadFileSizeExceededMessage(input.maxSizeMB) };
  }
  if (typeof input.allowedTypes === 'string') {
    const extensions = listRuntimeUploadAllowedExtensions(input.allowedTypes);
    const extension = readUploadFileExtension(input.file.name);
    if (extensions.length && !extensions.includes(extension)) {
      return { allowed: false, message: runtimeUploadFileTypeRejectedMessage(extensions) };
    }
  }
  if (input.currentCount >= input.maxCount) {
    return { allowed: false, message: runtimeUploadMaxCountExceededMessage(input.maxCount) };
  }
  return { allowed: true };
}

export function genRuntimeUploadUid(): string {
  return `u_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
}

export function runtimeUidToElUid(uid: string): number {
  let hash = 0;
  for (let i = 0; i < uid.length; i += 1) {
    hash = Math.imul(31, hash) + uid.charCodeAt(i);
  }
  const n = Math.abs(hash);
  return n || 1;
}

function resolveElUploadStatus(item: RuntimeFileItem): UploadFile['status'] {
  if (item.status === 'uploading') return 'uploading';
  if (item.status === 'fail') return 'fail';
  return 'success';
}

/** el-upload 上传中会用 percentage 画进度，缺省时显示 NaN%，必须给数值 */
function resolveElUploadPercentage(
  status: UploadFile['status'],
  progress: number | undefined,
): number {
  if (status !== 'uploading') return 100;
  return typeof progress === 'number' && Number.isFinite(progress)
    ? Math.min(100, Math.max(0, progress))
    : 0;
}

export function runtimeFilesToUploadFiles(
  items: RuntimeFileItem[] | undefined,
  progress?: Record<string, number>,
): UploadFile[] {
  const list = Array.isArray(items) ? items : [];
  return list.map((item) => {
    const status = resolveElUploadStatus(item);
    return {
      name: item.name,
      size: item.size,
      url: item.url,
      uid: runtimeUidToElUid(item.uid),
      status,
      percentage: resolveElUploadPercentage(status, progress?.[item.uid]),
    };
  });
}

export interface RuntimeUploadChanges {
  items: RuntimeFileItem[];
  newRawFiles: Array<{ uid: string; file: File }>;
}

/**
 * 解析 el-upload change 事件：新加入的原始文件标记为「上传中」并收集待上传项，
 * 其余沿用既有 model 项（避免重复上传）。
 */
export function collectRuntimeUploadChanges(
  uploadFiles: UploadFiles,
  prev: RuntimeFileItem[],
  options: {
    previewUrl?: boolean;
    /** 已登记的原始文件返回其 model uid，未登记返回 undefined */
    resolveHandledUid: (file: File) => string | undefined;
  },
): RuntimeUploadChanges {
  const items: RuntimeFileItem[] = [];
  const newRawFiles: Array<{ uid: string; file: File }> = [];

  for (const uploadFile of uploadFiles) {
    const raw = uploadFile.raw;
    const handledUid = raw ? options.resolveHandledUid(raw) : undefined;

    if (raw && !handledUid) {
      const uid = genRuntimeUploadUid();
      items.push({
        name: raw.name,
        size: raw.size,
        type: raw.type,
        uid,
        status: 'uploading',
        ...(options.previewUrl ? { url: URL.createObjectURL(raw) } : {}),
      });
      newRawFiles.push({ uid, file: raw });
    } else {
      /**
       * 一次选多个文件时 el-upload 会连发多次 change，后几次里原始文件已登记；
       * 此时 el uid 与 model uid 不同源，必须按登记 uid 回捞，否则条目会被整批丢掉。
       */
      const matched = handledUid
        ? prev.find((item) => item.uid === handledUid)
        : prev.find((item) => runtimeUidToElUid(item.uid) === uploadFile.uid);
      if (matched) items.push(matched);
    }
  }

  return { items, newRawFiles };
}

export function syncRuntimeFilesFromElUpload(
  uploadFiles: UploadFiles,
  prev: RuntimeFileItem[],
  options?: { previewUrl?: boolean },
): RuntimeFileItem[] {
  const next: RuntimeFileItem[] = [];

  for (const uploadFile of uploadFiles) {
    const raw = uploadFile.raw;
    if (raw) {
      next.push({
        name: raw.name,
        size: raw.size,
        type: raw.type,
        uid: genRuntimeUploadUid(),
        ...(options?.previewUrl ? { url: URL.createObjectURL(raw) } : {}),
      });
    } else {
      const matched = prev.find((item) => runtimeUidToElUid(item.uid) === uploadFile.uid);
      if (matched) next.push(matched);
    }
  }

  return next;
}

export function revokeRuntimeBlobUrls(prev: RuntimeFileItem[], next: RuntimeFileItem[]): void {
  const kept = new Set(next.map((item) => item.uid));
  for (const item of prev) {
    if (!kept.has(item.uid) && typeof item.url === 'string' && item.url.startsWith('blob:')) {
      URL.revokeObjectURL(item.url);
    }
  }
}

export function formatRuntimeFileSize(size: number): string {
  if (!Number.isFinite(size) || size <= 0) return '0 B';
  if (size < 1024) return `${size} B`;
  if (size < 1024 * 1024) return `${(size / 1024).toFixed(1)} KB`;
  return `${(size / (1024 * 1024)).toFixed(1)} MB`;
}

import { type Ref, inject, nextTick, ref } from 'vue';
import { ElMessage } from 'element-plus';
import type { UploadFile, UploadFiles } from 'element-plus';
import { fetchOssFileAccessUrl, uploadOssFile } from '@/service/api/oss';
import type { RuntimeFileItem } from '../types';
import { RUNTIME_SCOPE_KEY } from '../context';
import {
  collectRuntimeUploadChanges,
  revokeRuntimeBlobUrls,
  runtimeUidToElUid,
  validateRuntimeUploadBeforeAdd,
} from '../utils/upload-file';

/**
 * 运行态上传：统一图片 / 附件控件的真实 OSS 上传逻辑。
 *
 * 存储隔离约定：
 * - 公司维度由后端根据登录态注入 enterprise_id（对象键以其为前缀）；
 * - 系统 / 表单维度通过 biz_id 传递（systemId-columnId-场景），后端据此拼接物理路径；
 * - visibility 统一 private，为后续切换对象存储的私有访问留出空间。
 */
export interface RuntimeFileUploadContext {
  onUploadChange: (uploadFiles: UploadFiles) => void;
  /** el-upload 删除只回调 on-remove、不发 change，须单独同步 model */
  onUploadRemove: (uploadFile: UploadFile) => void;
  uploadingCount: Ref<number>;
  /** 上传中文件的进度（按 model uid），不写入 model，避免进入提交数据 */
  uploadProgress: Ref<Record<string, number>>;
}

const RUNTIME_UPLOAD_BIZ_DOMAIN = 'cube-form';

export function useRuntimeFileUpload(options: {
  model: Ref<RuntimeFileItem[] | undefined>;
  locked: Ref<boolean>;
  previewUrl?: boolean;
  /** 上传场景标记，参与 biz_id 拼接，用于区分同表单不同字段类型 */
  bizTag: string;
  /** 单文件大小上限（MB）；auto-upload=false 时 el-upload 不会触发 before-upload，只能在 change 拦截 */
  maxSizeMB?: Ref<number>;
  /** 数量上限，与 el-upload limit 同源，作为兜底 */
  maxCount?: Ref<number>;
  /** 附件控件允许的后缀。不传则不校验，图片等入口保持原行为。 */
  allowedTypes?: Ref<string>;
}): RuntimeFileUploadContext {
  const scope = inject(RUNTIME_SCOPE_KEY, undefined);
  const uploadingCount = ref(0);
  const uploadProgress = ref<Record<string, number>>({});
  const handledFileUids = new WeakMap<File, string>();
  const rejectedFiles = new WeakSet<File>();

  function resolveBizId(): string {
    const parts = [scope?.systemId, scope?.columnId, options.bizTag]
      .map((part) => (part === null || part === undefined ? '' : String(part).trim()))
      .filter((part) => part !== '');
    return parts.join('-') || options.bizTag || 'default';
  }

  /**
   * defineModel 在存在 v-model 监听时只向上 emit，本地值要等父级重新渲染回流才更新。
   * 一次多选会在同一 tick 内连发多次 change，若直接读 model 会拿到旧值，
   * 把前一次刚写入的条目算没了，故本地暂存已提交结果，下一轮任务即释放。
   */
  let committedItems: RuntimeFileItem[] | null = null;

  function currentList(): RuntimeFileItem[] {
    const value = options.model.value;
    if (committedItems && value !== committedItems) return committedItems;
    return Array.isArray(value) ? value : [];
  }

  function commitList(next: RuntimeFileItem[]): void {
    committedItems = next;
    options.model.value = next;
    nextTick(() => {
      if (committedItems === next) committedItems = null;
    });
  }

  function patchItem(uid: string, patch: Partial<RuntimeFileItem>): void {
    const list = currentList();
    const idx = list.findIndex((item) => item.uid === uid);
    if (idx < 0) return;
    const prevItem = list[idx];
    const nextItem = { ...prevItem, ...patch };
    if (
      typeof prevItem.url === 'string' &&
      prevItem.url.startsWith('blob:') &&
      prevItem.url !== nextItem.url
    ) {
      URL.revokeObjectURL(prevItem.url);
    }
    const next = list.slice();
    next[idx] = nextItem;
    commitList(next);
  }

  function removeItem(uid: string): void {
    const list = currentList();
    const target = list.find((item) => item.uid === uid);
    if (typeof target?.url === 'string' && target.url.startsWith('blob:')) {
      URL.revokeObjectURL(target.url);
    }
    commitList(list.filter((item) => item.uid !== uid));
  }

  async function startUpload(uid: string, file: File): Promise<void> {
    uploadingCount.value += 1;
    uploadProgress.value = { ...uploadProgress.value, [uid]: 0 };
    try {
      const record = await uploadOssFile(file, RUNTIME_UPLOAD_BIZ_DOMAIN, {
        visibility: 'private',
        bizId: resolveBizId(),
        // 字节发完后还要等服务端落库与换取访问地址，先停在 99%
        onProgress: (percent) => {
          if (!(uid in uploadProgress.value)) return;
          uploadProgress.value = { ...uploadProgress.value, [uid]: Math.min(percent, 99) };
        },
      });
      const accessUrl = await fetchOssFileAccessUrl(record.id);
      patchItem(uid, { id: record.id, url: accessUrl, status: 'success' });
    } catch (error) {
      removeItem(uid);
      // jdy2-chunk: reason
      const reason = (error as { response?: { data?: { message?: unknown } } })?.response?.data?.message;
      ElMessage.error(`「${file.name}」上传失败：${typeof reason === 'string' && reason ? reason : '请重试'}`);
    } finally {
      uploadingCount.value -= 1;
      const { [uid]: _done, ...rest } = uploadProgress.value;
      uploadProgress.value = rest;
    }
  }

  /**
   * auto-upload=false 时 el-upload 只把文件塞进列表，不会走 before-upload，
   * 因此超大 / 超量的新文件在此拦下，不让其进入 model 与 OSS。
   */
  function acceptUploadFiles(uploadFiles: UploadFiles, prevCount: number): UploadFiles {
    const maxSizeMB = options.maxSizeMB?.value;
    const maxCount = options.maxCount?.value;
    const allowedTypes = options.allowedTypes?.value;
    if (maxSizeMB === undefined && maxCount === undefined && allowedTypes === undefined) {
      return uploadFiles;
    }

    const accepted: UploadFiles = [];
    const rejected: Array<{ name: string; message: string }> = [];
    let keptNewCount = 0;

    for (const uploadFile of uploadFiles) {
      const raw = uploadFile.raw;
      if (!raw || handledFileUids.has(raw)) {
        accepted.push(uploadFile);
      } else {
        const result = validateRuntimeUploadBeforeAdd({
          file: raw,
          currentCount: prevCount + keptNewCount,
          maxCount: maxCount ?? Number.POSITIVE_INFINITY,
          maxSizeMB: maxSizeMB ?? Number.POSITIVE_INFINITY,
          allowedTypes,
        });
        if (result.allowed) {
          accepted.push(uploadFile);
          keptNewCount += 1;
        } else if (!rejectedFiles.has(raw)) {
          // 同一批多选会连发多次 change，同一个文件只提示一次
          rejectedFiles.add(raw);
          if (result.message) rejected.push({ name: raw.name, message: result.message });
        }
      }
    }

    if (rejected.length === 1) {
      ElMessage.warning(`「${rejected[0].name}」${rejected[0].message}`);
    } else if (rejected.length > 1) {
      ElMessage.warning(`${rejected.length} 个文件未加入：${rejected[0].message}`);
    }

    return accepted;
  }

  function onUploadChange(uploadFiles: UploadFiles): void {
    if (options.locked.value) return;
    const prev = currentList();
    const accepted = acceptUploadFiles(uploadFiles, prev.length);
    const { items, newRawFiles } = collectRuntimeUploadChanges(accepted, prev, {
      previewUrl: options.previewUrl,
      resolveHandledUid: (file) => handledFileUids.get(file),
    });
    for (const entry of newRawFiles) handledFileUids.set(entry.file, entry.uid);
    revokeRuntimeBlobUrls(prev, items);
    commitList(items);
    for (const entry of newRawFiles) {
      startUpload(entry.uid, entry.file).catch(() => undefined);
    }
  }

  function onUploadRemove(uploadFile: UploadFile): void {
    if (options.locked.value) return;
    const raw = uploadFile.raw;
    const handledUid = raw ? handledFileUids.get(raw) : undefined;
    const target = handledUid
      ? currentList().find((item) => item.uid === handledUid)
      : currentList().find((item) => runtimeUidToElUid(item.uid) === uploadFile.uid);
    if (target) removeItem(target.uid);
  }

  return { onUploadChange, onUploadRemove, uploadingCount, uploadProgress };
}

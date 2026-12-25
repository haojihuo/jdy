import { inject } from 'vue';
import { ElMessage } from 'element-plus';
import { fetchOssFileAccessUrl, uploadOssFile } from '@/service/api/oss';
import type {
  RichTextImageUploadHandler,
  RichTextVideoUploadHandler,
} from '../../canvas/rich-text-editor-config';
import { RUNTIME_SCOPE_KEY } from '../context';

/**
 * 富文本编辑器图片/视频上传：统一走 OSS。
 *
 * 存储隔离与其它上传控件一致：公司维度由后端按登录态注入 enterprise_id，
 * 系统/表单维度通过 biz_id 传递（systemId-columnId-场景），visibility 统一 private。
 * 富文本正文内联存储访问地址，故插入的是当前配置拼出的可访问 URL。
 */
const RICH_TEXT_UPLOAD_BIZ_DOMAIN = 'cube-form';

const RICH_TEXT_UPLOAD_MAX_MB = 20;

export function useRichTextOssUpload(): {
  imageUploadHandler: RichTextImageUploadHandler;
  videoUploadHandler: RichTextVideoUploadHandler;
} {
  const scope = inject(RUNTIME_SCOPE_KEY, undefined);

  function resolveBizId(tag: string): string {
    const parts = [scope?.systemId, scope?.columnId, tag]
      .map((part) => (part === null || part === undefined ? '' : String(part).trim()))
      .filter((part) => part !== '');
    return parts.join('-') || tag;
  }

  function ensureSizeAllowed(file: File): boolean {
    if (file.size > RICH_TEXT_UPLOAD_MAX_MB * 1024 * 1024) {
      ElMessage.error(`文件大小不能超过 ${RICH_TEXT_UPLOAD_MAX_MB} MB`);
      return false;
    }
    return true;
  }

  async function uploadAndResolveUrl(file: File, tag: string): Promise<string> {
    const record = await uploadOssFile(file, RICH_TEXT_UPLOAD_BIZ_DOMAIN, {
      visibility: 'private',
      bizId: resolveBizId(tag),
    });
    return fetchOssFileAccessUrl(record.id);
  }

  const imageUploadHandler: RichTextImageUploadHandler = async (file, insertFn, hooks) => {
    if (!ensureSizeAllowed(file)) return;
    hooks?.onStart?.();
    try {
      const url = await uploadAndResolveUrl(file, 'richtext-image');
      insertFn(url, file.name, url);
    } catch {
      ElMessage.error(`「${file.name}」上传失败`);
    }
  };

  const videoUploadHandler: RichTextVideoUploadHandler = async (file, insertFn, hooks) => {
    if (!ensureSizeAllowed(file)) return;
    hooks?.onStart?.();
    try {
      const url = await uploadAndResolveUrl(file, 'richtext-video');
      insertFn(url);
    } catch {
      ElMessage.error(`「${file.name}」上传失败`);
    }
  };

  return { imageUploadHandler, videoUploadHandler };
}

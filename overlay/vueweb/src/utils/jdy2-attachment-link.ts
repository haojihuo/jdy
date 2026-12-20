import { ElMessage } from 'element-plus';
import { jdy2IsHttpUrl, jdy2IsSafeUrl, safeOpenUrl } from './jdy2-safe-url';

interface AttachmentLike {
  url?: string;
  status?: string;
}

/**
 * 表单附件能点开的地址；不能点时返回空串。
 * 只认单据接口返回的地址：网关已经按「能不能看这张单」换成带签名、会过期的地址，这里不另外取地址，也就不会多给权限。
 * 地址来自单据内容（可能是别人写进去的），所以只放行 http / https 和站内路径。
 */
export function jdy2AttachmentHref(file: AttachmentLike | null | undefined): string {
  const url = typeof file?.url === 'string' ? file.url.trim() : '';
  if (!url || file?.status === 'uploading' || file?.status === 'fail') return '';
  return jdy2IsHttpUrl(url) || (url.startsWith('/') && jdy2IsSafeUrl(url)) ? url : '';
}

/** 编辑页的文件列表：点已传好的文件名打开 */
export function openJdy2Attachment(file: AttachmentLike): void {
  const url = jdy2AttachmentHref(file);
  if (url && safeOpenUrl(url)) return;
  ElMessage.info(file.status === 'uploading' ? '文件还在上传，传完后再打开' : '这个文件没有可以打开的地址');
}

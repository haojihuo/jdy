import { ref } from 'vue';
import { fetchOssFileAccessUrl, uploadOssFile } from '@/service/api/oss';

/**
 * 试跑 / 生成用的照片：先传文件，接口里只放地址（后台不收整张图的编码，契约 4.5）。
 */

export const SAMPLE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
export const SAMPLE_ACCEPT = SAMPLE_TYPES.join(',');
export const SAMPLE_MAX_MB = 10;
export const SAMPLE_MAX_COUNT = 3;

/** 照片能不能传；能传返回空串 */
export function photoProblem(file: Pick<File, 'type' | 'size' | 'name'>): string {
  if (!SAMPLE_TYPES.includes(file.type))
    return `「${file.name}」不是 JPG、PNG、WEBP 格式的照片，请换一张`;
  if (file.size === 0) return `「${file.name}」是空的，请换一张`;
  if (file.size > SAMPLE_MAX_MB * 1024 * 1024)
    return `「${file.name}」超过 ${SAMPLE_MAX_MB}MB，请换一张小一点的`;
  return '';
}

export interface SamplePhoto {
  uid: string;
  name: string;
  /** 上传好以后的地址；空 = 还没传好 */
  url: string;
  /** 本机预览，上传中也能看到 */
  preview: string;
  state: 'uploading' | 'done' | 'failed';
  file?: File;
}

export async function uploadSampleImage(file: File): Promise<string> {
  const record = await uploadOssFile(file, 'ai-tool-sample', { visibility: 'private' });
  return fetchOssFileAccessUrl(record.id);
}

let seq = 0;

/** 一组照片：选、传、失败重传、移除。limit 每次现取 */
export function useSamplePhotos(limit: () => number) {
  const photos = ref<SamplePhoto[]>([]);

  function find(uid: string) {
    return photos.value.find((p) => p.uid === uid);
  }

  async function upload(uid: string) {
    const item = find(uid);
    if (!item?.file) return;
    item.state = 'uploading';
    try {
      const url = await uploadSampleImage(item.file);
      const now = find(uid);
      if (now) Object.assign(now, { url, state: 'done' });
    } catch {
      const now = find(uid);
      if (now) now.state = 'failed';
    }
  }

  /** 返回要告诉用户的问题；没问题返回空串 */
  function add(files: File[]): string {
    const problems: string[] = [];
    for (const file of files) {
      const problem = photoProblem(file);
      if (problem) problems.push(problem);
      else if (photos.value.length >= limit()) problems.push(`一次最多 ${limit()} 张照片`);
      else {
        seq += 1;
        const uid = `p${seq}`;
        photos.value.push({
          uid,
          name: file.name,
          url: '',
          preview: URL.createObjectURL(file),
          state: 'uploading',
          file,
        });
        upload(uid);
      }
    }
    return [...new Set(problems)].join('；');
  }

  function drop(item: SamplePhoto) {
    if (item.preview.startsWith('blob:')) URL.revokeObjectURL(item.preview);
  }

  function remove(uid: string) {
    const item = find(uid);
    if (item) drop(item);
    photos.value = photos.value.filter((p) => p.uid !== uid);
  }

  function clear() {
    photos.value.forEach(drop);
    photos.value = [];
  }

  /** 直接放进已经传好的地址（比如对话里刚发过的那张） */
  function setUrls(urls: string[]) {
    clear();
    photos.value = urls.map((url) => {
      seq += 1;
      return { uid: `p${seq}`, name: '照片', url, preview: url, state: 'done' as const };
    });
  }

  return { photos, add, upload, remove, clear, setUrls };
}

/** 从照片地址里去掉会过期的签名再比较：同一张照片每次取到的签名不同 */
export function samePhoto(a: string, b: string): boolean {
  return a.split('?')[0] === b.split('?')[0];
}

export interface VideoDimensions {
  width: number;
  height: number;
}

const dimensionsCache = new Map<string, VideoDimensions>();

export function getCachedVideoDimensions(src: string): VideoDimensions | undefined {
  if (!src) return undefined;
  const cached = dimensionsCache.get(src);
  if (cached) return cached;
  try {
    const saved = JSON.parse(sessionStorage.getItem('rich-text-video-dimensions') || '{}')[src];
    if (
      Number.isFinite(saved?.width) &&
      saved.width > 0 &&
      Number.isFinite(saved?.height) &&
      saved.height > 0
    )
      return saved;
  } catch {
    /* 存储不可用时继续读取视频元数据 */
  }
  return undefined;
}

export function cacheVideoDimensions(src: string, size: VideoDimensions): void {
  if (!src || size.width <= 0 || size.height <= 0) return;
  dimensionsCache.delete(src);
  dimensionsCache.set(src, size);
  if (dimensionsCache.size > 100) dimensionsCache.delete(dimensionsCache.keys().next().value!);
  try {
    const saved = JSON.parse(sessionStorage.getItem('rich-text-video-dimensions') || '{}');
    const entries = Object.entries(saved)
      .filter(([key]) => key !== src)
      .slice(-99);
    sessionStorage.setItem(
      'rich-text-video-dimensions',
      JSON.stringify(Object.fromEntries([...entries, [src, size]])),
    );
  } catch {
    /* 缓存失败不影响视频播放 */
  }
}

/** 上传前读取本地文件元数据；不支持解码时限时返回，不阻塞上传。 */
export function readVideoDimensions(file: File): Promise<VideoDimensions | undefined> {
  return new Promise((resolve) => {
    const video = document.createElement('video');
    const url = URL.createObjectURL(file);
    let timer: ReturnType<typeof setTimeout> | undefined;
    const finish = (dimensions?: VideoDimensions) => {
      clearTimeout(timer);
      video.onloadedmetadata = null;
      video.onerror = null;
      video.removeAttribute('src');
      video.load();
      URL.revokeObjectURL(url);
      resolve(dimensions);
    };
    timer = setTimeout(() => finish(), 4000);
    video.preload = 'metadata';
    video.onloadedmetadata = () =>
      finish(
        video.videoWidth > 0 && video.videoHeight > 0
          ? { width: video.videoWidth, height: video.videoHeight }
          : undefined,
      );
    video.onerror = () => finish();
    video.src = url;
    video.load();
  });
}

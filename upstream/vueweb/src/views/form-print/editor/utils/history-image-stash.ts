import type { Cell, TemplateData } from '../types';

/**
 * 撤销栈里不要重复拷贝 data: URL（可达数 MB）。
 * 用短 token 占位，真实字节放在进程内缓存；undo/redo 时再展开。
 */
const heavyImageCache = new Map<string, string>();

function hashDataUrl(dataUrl: string): string {
  let h = 2166136261;
  const step = Math.max(1, Math.floor(dataUrl.length / 96));
  for (let i = 0; i < dataUrl.length; i += step) {
    h ^= dataUrl.charCodeAt(i)!;
    h = Math.imul(h, 16777619);
  }
  return `img:${dataUrl.length.toString(36)}:${(h >>> 0).toString(36)}`;
}

export function stashHeavyDataUrl(dataUrl: string): string {
  if (!dataUrl || !dataUrl.startsWith('data:') || dataUrl.length < 128) return dataUrl;
  const key = hashDataUrl(dataUrl);
  if (!heavyImageCache.has(key)) heavyImageCache.set(key, dataUrl);
  return key;
}

export function expandHeavyDataUrl(token: string): string {
  if (!token.startsWith('img:')) return token;
  return heavyImageCache.get(token) ?? token;
}

/** Vue reactive / Proxy 不能 structuredClone，小对象走 JSON */
function clonePlain<T>(value: T): T {
  if (value === undefined || value === null) return value;
  return JSON.parse(JSON.stringify(value)) as T;
}

function mapCellImages(cell: Cell, mapUrl: (url: string) => string): Cell {
  // 禁止对含大图的 cell 整份 JSON.stringify
  const style = cell.style
    ? {
        ...cell.style,
        ...(cell.style.border ? { border: { ...cell.style.border } } : {}),
      }
    : {};
  const next: Cell = {
    value: cell.value ?? '',
    style,
    merge: cell.merge ? { ...cell.merge } : null,
    binding: null,
  };
  if (cell.binding?.type === 'static_image') {
    next.binding = {
      type: 'static_image',
      dataUrl: mapUrl(cell.binding.dataUrl || ''),
      ...(cell.binding.fileName ? { fileName: cell.binding.fileName } : {}),
      ...(cell.binding.imageConfig ? { imageConfig: { ...cell.binding.imageConfig } } : {}),
    };
  } else if (cell.binding) {
    next.binding = clonePlain(cell.binding);
  }
  if (cell.previewMedia) {
    next.previewMedia = {
      ...cell.previewMedia,
      ...(cell.previewMedia.imageUrl ? { imageUrl: mapUrl(cell.previewMedia.imageUrl) } : {}),
      ...(cell.previewMedia.imageUrls
        ? { imageUrls: cell.previewMedia.imageUrls.map((u) => mapUrl(u)) }
        : {}),
    };
  }
  return next;
}

type HistorySource = Omit<TemplateData, 'pageHeader' | 'pageFooter'> & {
  pageHeader?: TemplateData['pageHeader'] | null;
  pageFooter?: TemplateData['pageFooter'] | null;
};

function cloneTemplateData(data: HistorySource, mapUrl: (url: string) => string): TemplateData {
  const cells = (data.cells ?? []).map((row) => row.map((cell) => mapCellImages(cell, mapUrl)));
  const referenceBackground = data.referenceBackground
    ? {
        fileName: data.referenceBackground.fileName,
        opacity: data.referenceBackground.opacity,
        visible: data.referenceBackground.visible,
        fit: data.referenceBackground.fit,
        offsetX: data.referenceBackground.offsetX,
        offsetY: data.referenceBackground.offsetY,
        scale: data.referenceBackground.scale,
        dataUrl: mapUrl(data.referenceBackground.dataUrl || ''),
      }
    : (data.referenceBackground ?? undefined);

  return {
    cells,
    rowHeights: (data.rowHeights ?? []).slice(),
    colWidths: (data.colWidths ?? []).slice(),
    merges: clonePlain(data.merges ?? []),
    printOptions: clonePlain(data.printOptions),
    paper: clonePlain(data.paper),
    referenceBackground: referenceBackground ?? null,
    repeatRows: data.repeatRows ? [...data.repeatRows] : undefined,
    pageHeader: data.pageHeader ? clonePlain(data.pageHeader) : undefined,
    pageFooter: data.pageFooter ? clonePlain(data.pageFooter) : undefined,
    subformRegions: data.subformRegions ? clonePlain(data.subformRegions) : undefined,
    fillWidthBands: data.fillWidthBands ? clonePlain(data.fillWidthBands) : undefined,
    looseSideLabels: data.looseSideLabels ? clonePlain(data.looseSideLabels) : undefined,
  };
}

/** 保存/预览：结构深拷贝，dataUrl 仍用同一段字符串（不 structuredClone 大图） */
export function cloneTemplateKeepingImageRefs(data: HistorySource): TemplateData {
  return cloneTemplateData(data, (url) => url);
}

/** 为撤销栈做轻量快照：不拷贝插入图/底图的 dataURL 字节 */
export function cloneTemplateForHistory(data: HistorySource): TemplateData {
  return cloneTemplateData(data, stashHeavyDataUrl);
}

/** undo/redo 前把 token 还原成 dataUrl */
export function expandTemplateFromHistory(data: TemplateData): TemplateData {
  const cells = (data.cells ?? []).map((row) =>
    row.map((cell) => mapCellImages(cell, expandHeavyDataUrl)),
  );
  const referenceBackground = data.referenceBackground
    ? {
        ...data.referenceBackground,
        dataUrl: expandHeavyDataUrl(data.referenceBackground.dataUrl || ''),
      }
    : data.referenceBackground;
  return { ...data, cells, referenceBackground };
}

/**
 * 判断撤销栈 token 是否已经失去进程内缓存。
 * token 只适合 undo/redo 的短生命周期快照，不能跨页面刷新作为草稿数据。
 */
export function hasUnresolvedHeavyDataTokens(data: TemplateData): boolean {
  const isUnresolved = (value: unknown): boolean =>
    typeof value === 'string' && value.startsWith('img:') && expandHeavyDataUrl(value) === value;

  for (const row of data.cells ?? []) {
    for (const cell of row ?? []) {
      if (cell.binding?.type === 'static_image' && isUnresolved(cell.binding.dataUrl)) {
        return true;
      }
      if (cell.previewMedia?.imageUrl && isUnresolved(cell.previewMedia.imageUrl)) {
        return true;
      }
      if (cell.previewMedia?.imageUrls?.some(isUnresolved)) return true;
    }
  }
  return Boolean(
    data.referenceBackground?.dataUrl && isUnresolved(data.referenceBackground.dataUrl),
  );
}

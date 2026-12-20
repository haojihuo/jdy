import { type Cell, type FillWidthBand, type ImageConfig, isMergeChild } from '../types';

function isImageFieldType(type: string | undefined): boolean {
  const t = String(type || '').toLowerCase();
  return (
    t === 'image_upload' ||
    t === 'image' ||
    t === 'photo' ||
    t === 'picture' ||
    t === 'signature_pad'
  );
}

function isStaticImageBinding(cell: Cell | null | undefined): boolean {
  return cell?.binding?.type === 'static_image';
}

/** 插入图 / 字段单图：铺满格子（cover），尺寸跟行高列宽 */
export function isFillSlotImageConfig(cfg: ImageConfig | undefined | null): boolean {
  if (!cfg) return true;
  if (cfg.objectFit === 'cover') return true;
  if ((cfg.maxHeightPx ?? 200) >= 9000) return true;
  return false;
}

export function cellUsesFillSlotImage(cell: Cell | null | undefined): boolean {
  if (!cell) return false;
  if (isStaticImageBinding(cell)) return true;
  if (cell.binding?.type !== 'field') return false;
  // 有 imageConfig，或字段类型就是图片 → 按铺满配置判断（缺省视为铺满）
  if (cell.binding.imageConfig || isImageFieldType(cell.binding.fieldType)) {
    return isFillSlotImageConfig(cell.binding.imageConfig);
  }
  return false;
}

/**
 * 纯图片行不参与「铺满纸宽」：铺满是列布局操作，不应把图片所在格拉伸到整页。
 * 这里同时覆盖静态插入图和配置为铺满格的图片字段；合并子格不重复计入。
 */
export function isImageOnlyLayoutRow(
  cells: Cell[][] | undefined,
  rowIndex: number,
  c1 = 0,
  c2?: number,
): boolean {
  const row = cells?.[rowIndex];
  if (!row) return false;
  const end = Math.min(c2 ?? row.length - 1, row.length - 1);
  let sawImage = false;
  for (let c = Math.max(0, c1); c <= end; c += 1) {
    const cell = row[c];
    if (!cell) continue;
    if (cell.merge && isMergeChild(cell.merge)) {
      // 多行合并图片的续行只有 merge child，不带 binding；沿 parent 回看，
      // 否则这些行会重新套用历史铺满带，导致编辑器与预览宽度分叉。
      const match = /^(\d+):(\d+)$/.exec(cell.merge.parent || '');
      const parent = match ? cells?.[Number(match[1])]?.[Number(match[2])] : undefined;
      if (parent && cellUsesFillSlotImage(parent)) sawImage = true;
      continue;
    }
    if (cellUsesFillSlotImage(cell)) {
      sawImage = true;
      continue;
    }
    // 空的合并锚点只是布局结构，不应把“只含图片”的行误判为文本行；
    // 真正有值/绑定的邻格才需要继续使用铺满带。
    if (cell.value || cell.binding) return false;
  }
  return sawImage;
}

/** 将历史铺满带按纯图片行切段，避免预览隐式把图片行扩成整页。 */
export function splitFillWidthBandAroundImageRows(
  cells: Cell[][] | undefined,
  band: FillWidthBand,
): FillWidthBand[] {
  const out: FillWidthBand[] = [];
  let start: number | null = null;
  const flush = (end: number) => {
    if (start == null || end < start) return;
    out.push({
      ...band,
      id: `${band.id}:text:${start}:${end}`,
      r1: start,
      r2: end,
      colWidths: [...band.colWidths],
    });
    start = null;
  };
  for (let r = band.r1; r <= band.r2 + 1; r += 1) {
    const keep = r <= band.r2 && !isImageOnlyLayoutRow(cells, r, band.c1, band.c2);
    if (keep) {
      if (start == null) start = r;
    } else {
      flush(r - 1);
    }
  }
  return out;
}

export function resolveObjectPosition(cfg: ImageConfig | undefined | null): string {
  if (typeof cfg?.objectPosition === 'string' && cfg.objectPosition.trim()) {
    return cfg.objectPosition.trim();
  }
  return '50% 50%';
}

/** 字段图默认：铺满格 + cover，与插入图一致；多图仍走 layout 画廊 */
export function defaultFieldImageConfig(): ImageConfig {
  return {
    maxWidthPercent: 100,
    maxHeightPx: 9999,
    objectFit: 'cover',
    objectPosition: '50% 50%',
  };
}

export function softMigrateFieldImageConfig(cfg: ImageConfig | undefined): ImageConfig {
  const next: ImageConfig = { ...defaultFieldImageConfig(), ...(cfg ?? {}) };
  // 旧 contain+200 留白；旧 fill 拉伸 → 统一 cover 铺满
  if (cfg?.objectFit === 'fill') {
    next.objectFit = 'cover';
  }
  if (
    (cfg?.objectFit === 'contain' || !cfg?.objectFit) &&
    (cfg?.maxHeightPx === undefined || cfg.maxHeightPx === 200)
  ) {
    next.objectFit = 'cover';
    next.maxHeightPx = 9999;
  }
  if (!next.objectPosition) next.objectPosition = '50% 50%';
  return next;
}

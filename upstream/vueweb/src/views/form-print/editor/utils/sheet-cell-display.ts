import { formatQrCanvasLabel } from '@/views/form-print/service/qr-studio-print';
import type { Cell, SubformRegionV2 } from '../types';

export function isPlaceholderCell(cell: Cell | null | undefined): boolean {
  if (!cell) return false;
  if (cell.binding?.type === 'field' || cell.binding?.type === 'system') return true;
  if (/^\{\{.+\}\}$/.test(cell.value || '')) return true;
  if (cell.binding && !(cell.value || '').trim()) return true;
  return false;
}

/** 占位蓝；把常见「默认黑/正文灰」当成未设色 */
export function resolvePlaceholderColor(color: string | undefined): string {
  if (!color) return '#2563eb';
  const raw = String(color).trim().toLowerCase().replace(/\s+/g, '');
  const defaults = new Set([
    '#000',
    '#000000',
    'black',
    'rgb(0,0,0)',
    '#303133',
    '#374151',
    '#334155',
    '#1f2937',
    '#606266',
    '#646c7a',
    'var(--el-text-color-primary)',
    'var(--el-text-color-regular)',
  ]);
  if (defaults.has(raw)) return '#2563eb';
  return color;
}

export function isImageFieldCell(cell: Cell): boolean {
  if (!cell.binding) return false;
  if (cell.binding.type === 'static_image') return true;
  if (cell.binding.type !== 'field') return false;
  const ft = String(cell.binding.fieldType || '').toLowerCase();
  if (
    ft === 'image_upload' ||
    ft === 'signature_pad' ||
    ft === 'image' ||
    ft === 'photo' ||
    ft === 'picture'
  ) {
    return true;
  }
  if (ft === 'attachment' || ft === 'select_data') return false;
  const code = (cell.binding.fieldCode || '').toLowerCase();
  return (
    code.includes('image') ||
    code.includes('photo') ||
    code.includes('picture') ||
    code.includes('signature')
  );
}

export function isStaticImageCell(cell: Cell): boolean {
  return cell.binding?.type === 'static_image';
}

export function staticImageSrc(cell: Cell): string {
  if (cell.binding?.type !== 'static_image') return '';
  return cell.binding.dataUrl || '';
}

export function isQrCodeCell(cell: Cell): boolean {
  return cell.binding?.type === 'qrcode';
}

export function resolveSubformLabelFromRegions(
  regions: SubformRegionV2[] | undefined,
  subformFieldId: string,
): string | null {
  if (!regions?.length) return null;
  for (const region of regions) {
    const t = region.tables.find((x) => x.subformFieldId === subformFieldId);
    if (t?.subformLabel) return t.subformLabel;
  }
  return null;
}

/** 二维码画布占位：优先 binding.label / cell.value，否则按字段拼 {名.二维码} */
export function qrPlaceholderLabel(
  b: {
    qrMode?: string;
    label?: string;
    fieldLabel?: string;
    fieldCode?: string;
    qrConfigName?: string;
    scanAction?: string;
    viewMode?: string;
    subformFieldId?: string;
  },
  cellValue?: string,
  resolveSubformLabel?: (subformFieldId: string) => string | null,
): string {
  const fromValue = String(cellValue || '').trim();
  if (/^\{[^{}]+\}$/.test(fromValue)) return fromValue;
  const fromLabel = String(b.label || '').trim();
  if (/^\{[^{}]+\}$/.test(fromLabel)) return fromLabel;
  if (fromLabel.startsWith('{') && fromLabel.endsWith('}')) return fromLabel;

  if (b.qrMode === 'entry' || b.scanAction === 'entrance') {
    return formatQrCanvasLabel(['系统入口']);
  }
  if (b.scanAction === 'form_edit') return formatQrCanvasLabel(['表单编辑']);
  if (b.scanAction === 'redirect') return formatQrCanvasLabel(['跳转']);
  if (b.scanAction === 'view_data' && !b.fieldCode && !b.fieldLabel) {
    if (b.viewMode === 'list') return formatQrCanvasLabel(['数据列表']);
    if (b.viewMode === 'record') return formatQrCanvasLabel(['单条数据']);
    if (/列表/.test(fromLabel + (b.qrConfigName || ''))) return formatQrCanvasLabel(['数据列表']);
    if (/单条/.test(fromLabel + (b.qrConfigName || ''))) return formatQrCanvasLabel(['单条数据']);
    if (fromLabel)
      return formatQrCanvasLabel([
        fromLabel
          .replace(/·二维码$/, '')
          .replace(/\.二维码$/, '')
          .replace(/^\{|\}$/g, ''),
      ]);
    return formatQrCanvasLabel(['查看数据']);
  }

  let field = String(b.fieldLabel || b.fieldCode || '')
    .trim()
    .replace(/·.+$/, '')
    .trim();
  if (!field && fromLabel) {
    const m = fromLabel.match(/^\{?(.+?)(?:\.二维码|·二维码)?\}?$/);
    if (m?.[1]) field = m[1].includes('.') ? m[1] : m[1];
  }
  if (b.subformFieldId) {
    const sf = resolveSubformLabel?.(b.subformFieldId) ?? null;
    if (sf && field) {
      const leaf = field.includes('.') ? field.split('.').pop()! : field;
      return formatQrCanvasLabel([sf, leaf]);
    }
  }
  if (field) {
    if (field.includes('.')) {
      const parts = field
        .split('.')
        .map((s) => s.trim())
        .filter(Boolean);
      return formatQrCanvasLabel(parts);
    }
    return formatQrCanvasLabel([field]);
  }
  return formatQrCanvasLabel([b.qrConfigName || '二维码']);
}

/**
 * 编辑器展示占位：
 * - 主表/系统：{{字段名}}
 * - 子表字段：{{子表名.字段名}}
 * - 二维码：{字段名.二维码}
 */
export function cellContentText(
  cell: Cell | null,
  resolveSubformLabel?: (subformFieldId: string) => string | null,
): string {
  if (!cell) return '';
  const b = cell.binding;
  if (b?.type === 'field') {
    const field = b.fieldLabel || b.fieldCode || '';
    if (b.subformFieldId) {
      const sf = resolveSubformLabel?.(b.subformFieldId) ?? null;
      if (sf) return `{{${sf}.${field}}}`;
      const raw = (cell.value || '').trim();
      if (/^\{\{[^{}]+\.[^{}]+\}\}$/.test(raw)) return raw;
      return `{{${field}}}`;
    }
    return `{{${field}}}`;
  }
  if (b?.type === 'system') return `{{${b.label || b.systemKey}}}`;
  if (b?.type === 'qrcode') return qrPlaceholderLabel(b, cell.value, resolveSubformLabel);
  if (b?.type === 'formula') return `[=${b.expression}]`;
  return cell.value || '';
}

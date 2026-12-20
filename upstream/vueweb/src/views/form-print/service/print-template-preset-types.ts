/**
 * 打印预置模板类型
 */
export interface PrintTemplatePresetListItem {
  id: number;
  code: string;
  name: string;
  category: string;
  /** 新接口可直接返回；旧接口缺失时由前端按 category 兼容推导。 */
  system_code?: string;
  system_name?: string;
  module_code?: string;
  module_name?: string;
  form_code?: string;
  form_name?: string;
  description?: string | null;
  cover_color: string;
  sort_order: number;
}

export interface PrintTemplatePresetDetail {
  preset: PrintTemplatePresetListItem;
  data: Record<string, unknown>;
}

export const PRESET_CATEGORY_LABELS: Record<string, string> = {
  all: '全部',
  purchase: '采购',
  sales: '销售',
  inventory: '库存',
  manufacturing: '生产',
  finance: '财务',
};

export interface PresetSystemDefinition {
  code: string;
  name: string;
  shortName: string;
  description: string;
  categories: string[];
}

/**
 * 先只展示已有真实预置模板的系统，避免出现点击后没有内容的空系统。
 * 后续新增 CRM / 项目 / 人事模板时，只需扩展这里和后端元数据。
 */
export const PRESET_SYSTEMS: PresetSystemDefinition[] = [
  {
    code: 'erp',
    name: 'ERP 进销存',
    shortName: 'ERP',
    description: '采购、销售与库存业务单据',
    categories: ['purchase', 'sales', 'inventory'],
  },
  {
    code: 'mes',
    name: '生产管理 MES',
    shortName: 'MES',
    description: '生产任务、领料与车间流转单据',
    categories: ['manufacturing'],
  },
  {
    code: 'oa',
    name: 'OA 财务办公',
    shortName: 'OA',
    description: '付款、收款与费用报销单据',
    categories: ['finance'],
  },
];

const CATEGORY_SYSTEM_MAP: Record<string, string> = {
  purchase: 'erp',
  sales: 'erp',
  inventory: 'erp',
  manufacturing: 'mes',
  finance: 'oa',
};

/** 兼容旧接口：把原 category 数据补齐为“系统 → 模块 → 表单”三级元数据。 */
export function normalizePrintTemplatePreset<T extends PrintTemplatePresetListItem>(item: T): T {
  const systemCode = item.system_code || CATEGORY_SYSTEM_MAP[item.category] || 'erp';
  const system = PRESET_SYSTEMS.find((entry) => entry.code === systemCode) || PRESET_SYSTEMS[0]!;
  return {
    ...item,
    system_code: systemCode,
    system_name: item.system_name || system.name,
    module_code: item.module_code || item.category,
    module_name: item.module_name || PRESET_CATEGORY_LABELS[item.category] || item.category,
    form_code: item.form_code || item.code,
    form_name: item.form_name || item.name,
  } as T;
}

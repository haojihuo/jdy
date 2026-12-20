export interface PrintTemplateListItem {
  id: number;
  system_id: number;
  column_id: number;
  name: string;
  is_default: boolean;
  created_by: number | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface PrintTemplateData {
  cells: unknown[][];
  rowHeights: number[];
  colWidths: number[];
  merges: { r1: number; c1: number; r2: number; c2: number }[];
  printOptions: unknown;
  paper: unknown;
  /** 编辑器参考底图；打印服务会忽略此字段。 */
  referenceBackground?: unknown;
  subformRegions?: unknown[];
  repeatRows?: number[];
}

export interface PrintTemplateDetail {
  template: PrintTemplateListItem;
  data: PrintTemplateData;
}

export interface CreatePrintTemplateReq {
  system_id: number;
  column_id: number;
  name: string;
  data: PrintTemplateData;
  is_default?: boolean;
}

export interface UpdatePrintTemplateReq {
  name?: string;
  data?: PrintTemplateData;
  is_default?: boolean;
}

export interface CreatePrintTemplateRes {
  id: number;
  mongo_object_id: string;
}

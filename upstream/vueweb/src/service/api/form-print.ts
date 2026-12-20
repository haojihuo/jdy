/**
 * 打印模板 API 对外导出（业务实现位于 views/form-print/service）。
 */
export {
  listPrintTemplates,
  getPrintTemplate,
  createPrintTemplate,
  updatePrintTemplate,
  deletePrintTemplate,
  setDefaultPrintTemplate,
  exportPdf,
  exportPdfAsHtml,
  exportBatchPdf,
} from '@/views/form-print/service/print-template';

export type {
  CreatePrintTemplateReq,
  CreatePrintTemplateRes,
  PrintTemplateData,
  PrintTemplateDetail,
  PrintTemplateListItem,
  UpdatePrintTemplateReq,
} from '@/views/form-print/service/print-template';

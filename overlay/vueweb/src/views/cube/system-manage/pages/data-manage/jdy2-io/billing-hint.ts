import { handleBillingError } from '@/components/billing/billing-guard';
import { FormsIoError } from '@/service/api/jdy2-forms-io';

/**
 * 导入导出的套餐提示（低代码第四波 Z1 套餐接入）：复用全局「额度不足 / 功能未开通」升级对话框（billing-guard），
 * 对话框里有去套餐中心的按钮。
 */

/** 套餐不含该功能时，点按钮直接弹升级框（不发请求） */
export function showFeatureLocked(feature: 'f_form_import' | 'f_form_export') {
  const isImport = feature === 'f_form_import';
  handleBillingError({
    code: 'FEATURE_NOT_IN_PLAN',
    message: isImport ? '当前套餐不含 Excel 导入，升级到基础版及以上' : '当前套餐不含 Excel 导出',
    data: { feature, name: isImport ? '表单 Excel 导入' : '表单 Excel 导出', upgrade_to: 'BASIC' },
  });
}

/** 接口被 billing 拒绝（已由全局拦截器弹过升级框）就返回 true，调用方不再 toast */
export function billingHandled(e: unknown): boolean {
  return e instanceof FormsIoError && e.raw !== null && handleBillingError(e.raw);
}

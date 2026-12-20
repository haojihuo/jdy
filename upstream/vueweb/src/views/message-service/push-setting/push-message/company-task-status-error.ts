/** crontab 启用校验的业务错误码；仅企业推送任务使用。 */
const ENABLE_ERROR_TEXT: Record<string, string> = {
  form_deleted: '关联表单已删除，任务无法启用；请复用并重新配置',
  field_deleted: '配置引用的字段已删除，任务无法启用；请复用并重新配置',
  form_check_unavailable: '暂时无法核验关联表单，任务未启用；请稍后重试',
};

export function isCompanyTaskEnableValidationError(message: string): boolean {
  return Object.hasOwn(ENABLE_ERROR_TEXT, message.trim());
}

export function formatCompanyTaskEnableError(message: string): string {
  const code = message.trim();
  return ENABLE_ERROR_TEXT[code] || code || '启用失败，请稍后重试';
}

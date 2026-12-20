import { reactive } from 'vue';
import { ElMessage } from 'element-plus';
import { type FormRuleViolation, extractFormRuleViolations } from '@/service/api/jdy2-form-rules';

/**
 * 表单校验规则（第四波 Z2）：运行时提交被规则拦下（422 FORM_RULE_VIOLATION）后，把错误放在这里，
 * FormRuntime 里的 RuleFieldError（每个字段下方）和 RuleFormErrors（表单顶部，field 为空的）按表单范围读取显示。
 * 同一时刻页面上只有一个正在提交的弹窗，所以用一份全局状态即可；范围键 = systemId:columnId，防止串到别的表单。
 */
const state = reactive({
  key: '',
  errors: [] as FormRuleViolation[],
});

export function ruleScopeKey(systemId: unknown, columnId: unknown): string {
  return `${Number(systemId) || 0}:${Number(columnId) || 0}`;
}

export function setFormRuleViolations(systemId: unknown, columnId: unknown, errors: FormRuleViolation[]): void {
  state.key = ruleScopeKey(systemId, columnId);
  state.errors = errors.slice(0, 100);
}

export function clearFormRuleViolations(): void {
  state.key = '';
  state.errors = [];
}

export function clearFieldRuleViolation(code: string): void {
  if (!code || !state.errors.length) return;
  state.errors = state.errors.filter(e => e.field !== code);
}

export function ruleViolationsFor(key: string): FormRuleViolation[] {
  return key && key === state.key ? state.errors : [];
}

/**
 * 数据管理弹窗保存失败时调用：是规则错误就记下并提示，返回 true（调用方不再弹通用错误）；不是返回 false。
 */
export function jdy2ShowRuleViolations(error: unknown, scope: { systemId: unknown; columnId: unknown }): boolean {
  const errors = extractFormRuleViolations(error);
  if (!errors || !errors.length) return false;
  setFormRuleViolations(scope.systemId, scope.columnId, errors);
  ElMessage({
    type: 'warning',
    message: errors.length > 1 ? `提交未通过数据校验（${errors.length} 处），请按表单中的提示修改` : errors[0].message,
    duration: 4000,
  });
  return true;
}

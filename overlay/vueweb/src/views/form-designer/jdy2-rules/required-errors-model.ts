import type { FormRuleViolation } from '@/service/api/jdy2-form-rules';

/**
 * FD8 E02 F-04：前端提交前校验错误（按字段 id）→ Z2 规则错误形状（按字段 code），纯函数，见 required-errors.ts。
 * 换算不到 code 的（比如子表某一行、表单未就绪）field 为 null，显示在表单顶部。
 */
export interface Jdy2ClientValidateError {
  fieldId?: string;
  label?: string;
  message: string;
}

export function jdy2ToRuleViolations(errors: Jdy2ClientValidateError[], fieldSchema: unknown): FormRuleViolation[] {
  const codeById = new Map<string, string>();
  const walk = (list: unknown): void => {
    if (!Array.isArray(list)) return;
    for (const f of list) {
      if (!f || typeof f !== 'object') continue;
      const id = String((f as { id?: unknown }).id ?? '');
      const code = String((f as { code?: unknown }).code ?? '');
      if (id && code) codeById.set(id, code);
      walk((f as { children?: unknown }).children);
    }
  };
  walk(fieldSchema);
  return errors.map(e => ({
    field: (e.fieldId && codeById.get(e.fieldId)) || null,
    rule_id: 'client-required',
    message: e.message,
  }));
}

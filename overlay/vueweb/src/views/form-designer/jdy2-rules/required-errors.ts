import { ElMessage } from 'element-plus';
import { setFormRuleViolations } from './violation-store';
import { type Jdy2ClientValidateError, jdy2ToRuleViolations } from './required-errors-model';

export type { Jdy2ClientValidateError } from './required-errors-model';
export { jdy2ToRuleViolations } from './required-errors-model';

/**
 * FD8 E02 F-04：数据管理弹窗提交前的必填 / 长度 / 上传中校验，以前只弹一条 toast，字段下方没有红字，
 * 和 Z2 规则错误（字段下方提示）不一致。这里把前端校验错误也放进 Z2 的错误状态里，
 * 由已经挂在每个字段下方的 Jdy2RuleFieldError、表单顶部的 Jdy2RuleFormErrors 显示；字段值一改就清掉。
 *
 * 前端错误带的是字段 id，Z2 的错误按字段 code 对齐，这里按表单 fieldSchema 换算；换算不到的（比如子表某一行）放到表单顶部。
 */
export function jdy2ShowRequiredErrors(
  errors: Jdy2ClientValidateError[],
  fieldSchema: unknown,
  scope: { systemId: unknown; columnId: unknown },
): void {
  const list = jdy2ToRuleViolations(errors, fieldSchema);
  setFormRuleViolations(scope.systemId, scope.columnId, list);
  ElMessage.warning(
    list.length > 1 ? `有 ${list.length} 处需要完善，请按表单中的红字提示修改` : (list[0]?.message ?? '请完善必填项'),
  );
}

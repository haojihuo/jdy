import { ElMessageBox } from 'element-plus';

/**
 * 平台后台 Y4：影响全平台的修改（L2）统一用这个弹窗收原因；点「确认」即二次确认（请求里带 confirm=true）。
 * 取消返回 null。
 */
export async function askL2Reason(title: string, text: string): Promise<string | null> {
  try {
    const r = await ElMessageBox.prompt(`${text}\n请写明原因（必填，记入审计日志）：`, title, {
      confirmButtonText: '确认（对全平台生效）',
      cancelButtonText: '取消',
      inputType: 'textarea',
      inputValidator: (v: string) => {
        if (!v || !v.trim()) return '请填写原因';
        if (v.trim().length > 500) return '原因不超过 500 字';
        return true;
      },
    });
    return r.value.trim();
  } catch {
    return null;
  }
}

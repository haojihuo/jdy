import { ElMessageBox } from 'element-plus';
import { DocgenError } from '@/service/api/docgen';

/** 会互相触发、又按明细拆成多张：后端先不放行，把后果念给设置的人听，他确认了再带上确认重发一次 */
export async function withChainConfirm<T>(send: (confirmed: boolean) => Promise<T>): Promise<T> {
  try {
    return await send(false);
  } catch (e) {
    if (!(e instanceof DocgenError) || e.code !== 'DOCGEN_CONFIRM_CHAIN') throw e;
    try {
      await ElMessageBox.confirm(e.message, '会连着生成很多单据，确定要启用吗？', {
        type: 'warning',
        confirmButtonText: '我知道后果，仍要启用',
        cancelButtonText: '先不启用',
      });
    } catch {
      throw new DocgenError('你选了先不启用。改掉互相触发或按行拆分的设置后，可以再启用', { code: 'CANCELLED' });
    }
    return send(true);
  }
}

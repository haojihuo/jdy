import { ElMessageBox } from 'element-plus';
import { delegateEnterUrl, preopenDelegateWindow } from './delegation-dict';
import type { DelegateReentry } from './delegate-session';

/**
 * 「进入沙箱 / 进入客户企业 / 审核人进沙箱试填」共用：先同步开空白标签页，再取一次性进入码（60 秒有效、绑定本人），
 * 最后把空白页导到 /delegate-enter?code=…，由那个新标签页自己用本人登录态换委托 token 并存进它自己的 sessionStorage。
 * 当前标签页（伙伴自己的会话）全程不碰委托 token。
 */
export async function enterInNewTab(
  getCode: () => Promise<Api.PartnerDelegation.EnterCode>,
  /** W4：给了才能在委托标签页刷新后自动恢复 */
  reentry: DelegateReentry | null = null,
): Promise<void> {
  const w = preopenDelegateWindow();
  let code: Api.PartnerDelegation.EnterCode;
  try {
    code = await getCode();
  } catch (e) {
    w?.close();
    throw e;
  }
  const url = delegateEnterUrl(code.code, reentry);
  if (w && !w.closed) {
    w.location.replace(url);
    return;
  }
  // 弹窗被浏览器拦截：给一个链接让用户自己点（仍在新标签页打开）
  await ElMessageBox.alert(
    `<a href="${url}" target="_blank" rel="noopener noreferrer">点此在新标签页进入</a>（链接 60 秒内有效，只能用一次）`,
    '浏览器拦截了新标签页',
    { dangerouslyUseHTMLString: true, confirmButtonText: '关闭' },
  ).catch(() => undefined);
}

import type { ElMessageBoxOptions, MessageBoxState } from 'element-plus';
import { ElMessageBox } from 'element-plus';

export type ConfirmDeleteMessage = NonNullable<ElMessageBoxOptions['message']>;

/** Element Plus 在区分取消和关闭时，分别以这两个字符串拒绝 Promise。 */
const DISMISS_ACTIONS = new Set(['cancel', 'close']);

function isDismissAction(error: unknown): boolean {
  return typeof error === 'string' && DISMISS_ACTIONS.has(error);
}

export interface ConfirmDeleteOptions {
  /** 正文。需要保留分段或清单时传 VNode。 */
  message: ConfirmDeleteMessage;
  /** 默认「删除确认」。 */
  title?: string;
  /**
   * 默认「删除」。
   * 清空、清除、移除等需要点明动作时再改文案。
   */
  confirmButtonText?: string;
  /** 默认「取消」。 */
  cancelButtonText?: string;
  /**
   * 用户确认后、弹窗关闭前执行。
   * 执行期间确认按钮进入 loading，并忽略取消、关闭和 Esc，避免重复提交。
   * 抛错时结束 loading 并保持弹窗，方便重试；失败文案由调用方弹出。
   */
  execute?: () => Promise<void> | void;
}

/**
 * 普通删除确认。
 * 警告图标、红色确认按钮，按钮默认是「删除 / 取消」。
 * 取消、关闭或 Esc 返回 false，不抛出，调用方据此跳过删除。
 * 其他拒绝或异常继续抛出。
 * 启用、发布、发送、离开页面等非删除确认不要走这里。
 */
export async function confirmDelete(options: ConfirmDeleteOptions): Promise<boolean> {
  const {
    message,
    title = '删除确认',
    confirmButtonText = '删除',
    cancelButtonText = '取消',
    execute,
  } = options;

  try {
    await ElMessageBox.confirm(message, title, {
      type: 'warning',
      confirmButtonText,
      cancelButtonText,
      confirmButtonType: 'danger',
      modalClass: 'confirm-delete-overlay',
      closeOnClickModal: false,
      closeOnPressEscape: true,
      distinguishCancelAndClose: true,
      beforeClose(action, instance, done) {
        if (isDeleteSubmitLocked(instance)) return;
        if (action !== 'confirm' || !execute) {
          done();
          return;
        }
        lockDeleteSubmit(instance);
        // 同步抛错也转成拒绝，避免按钮停在 loading。
        Promise.resolve()
          .then(() => execute())
          .then(() => {
            // 提交期间的取消或 Esc 会先改掉 action。成功关闭前改回 confirm，避免被当成取消。
            instance.action = 'confirm';
            done();
          })
          .catch(() => {
            unlockDeleteSubmit(instance);
          });
      },
    });
    return true;
  } catch (error) {
    if (isDismissAction(error)) return false;
    throw error;
  }
}

function isDeleteSubmitLocked(instance: MessageBoxState): boolean {
  return instance.confirmButtonLoading || instance.cancelButtonLoading;
}

function lockDeleteSubmit(instance: MessageBoxState): void {
  instance.confirmButtonLoading = true;
  instance.cancelButtonLoading = true;
}

function unlockDeleteSubmit(instance: MessageBoxState): void {
  instance.confirmButtonLoading = false;
  instance.cancelButtonLoading = false;
}

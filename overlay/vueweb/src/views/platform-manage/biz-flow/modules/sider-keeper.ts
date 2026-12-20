/**
 * 进页面时收起系统左侧栏，离开时恢复成原样。
 * - 页面可能被缓存：mounted / activated、deactivated / unmounted 都会触发，enter / leave 重复调用不会重复保存；
 * - 用户在页面里自己点开过，以后就听用户的，不再收起也不再恢复；
 * - 手机端左侧栏由 appStore 自己管（进手机宽度先备份再收起，回到宽屏再还原），这里不插手，只把备份改对。
 */
export interface SiderPort {
  get: () => boolean;
  set: (collapse: boolean) => void;
  isMobile: () => boolean;
  /** 改手机端备份里的左侧栏状态，回到宽屏时 appStore 会按它还原 */
  patchMobileBackup: (collapse: boolean) => void;
  /** 等 appStore 的手机端还原做完再执行 */
  defer: (fn: () => void) => void;
}

export function createSiderKeeper(port: SiderPort) {
  let active = false;
  /** 是这个页面收起来的，离开时要还原 */
  let collapsedByUs = false;
  let touched = false;
  let settling = false;

  function collapse() {
    if (touched || port.isMobile() || port.get()) return;
    collapsedByUs = true;
    port.set(true);
  }

  return {
    enter() {
      if (active) return;
      active = true;
      collapse();
    },
    leave() {
      if (!active) return;
      active = false;
      if (!collapsedByUs) return;
      collapsedByUs = false;
      if (touched) return;
      if (port.isMobile()) port.patchMobileBackup(false);
      else port.set(false);
    },
    /** 左侧栏状态变了：宽屏下在页面里被打开，只可能是用户点的 */
    siderChanged(collapsed: boolean) {
      if (active && !collapsed && !settling && !port.isMobile()) touched = true;
    },
    /** 手机宽度 ↔ 宽屏 */
    mobileChanged(mobile: boolean) {
      settling = true;
      port.defer(() => {
        settling = false;
        if (active && !mobile) collapse();
      });
    },
  };
}

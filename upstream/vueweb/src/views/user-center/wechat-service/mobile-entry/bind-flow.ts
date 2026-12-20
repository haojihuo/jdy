import { ref } from 'vue';
import {
  type BindProblem,
  type BindStep,
  type WeixinBindDto,
  isBindConflict,
  toBindProblem,
} from '@/service/api/weixin-bind';

/** 绑定向导各步共用：步骤名、进度换算、防重复提交、刷新后接着做的草稿 */

export type WizardView = BindStep;

export const BIND_STEPS: Array<{ no: 1 | 2 | 3 | 4 | 5; label: string; key: keyof WeixinBindDto['steps'] }> = [
  { no: 1, label: '看看能不能绑', key: 'account' },
  { no: 2, label: '填开发者信息', key: 'credentials' },
  { no: 3, label: '加网页授权域名', key: 'domain' },
  { no: 4, label: '发布菜单', key: 'menu' },
  { no: 5, label: '扫码试一下', key: 'login' },
];

export function stepNumber(step: BindStep): number {
  if (step === 'done') return 6;
  const no = Number(step);
  return no >= 1 && no <= 5 ? no : 1;
}

export function toStep(no: number): BindStep {
  return no >= 6 ? 'done' : (Math.max(1, no) as BindStep);
}

/**
 * 一步里的提交动作：进行中再点不会重复提交；失败放进 problem 显示。
 * 别的管理员刚改过内容时先取回最新进度，再把提示留在页面上。
 */
export function useBindAction(onConflict: () => Promise<void> | void) {
  const busy = ref(false);
  const problem = ref<BindProblem | null>(null);

  async function run(task: () => Promise<void>): Promise<boolean> {
    if (busy.value) return false;
    busy.value = true;
    problem.value = null;
    try {
      await task();
      return true;
    } catch (error) {
      const found = toBindProblem(error);
      problem.value = found;
      if (!isBindConflict(found)) return false;
      if (found.code === 'VERSION_CONFLICT') {
        found.action = '页面已经换成最新的内容，请核对一下再继续。';
      }
      await onConflict();
      return false;
    } finally {
      busy.value = false;
    }
  }

  return { busy, problem, run };
}

/** 屏幕矮时内容会被钉在底边的按钮挡住：挡住了才滚，让它整块露出来 */
export function reveal(el: Element | null | undefined): void {
  if (!el) return;
  const footer = el.closest('.wxb-frame')?.querySelector('.wxb-frame__footer');
  const limit = footer?.getBoundingClientRect().top ?? window.innerHeight;
  if (el.getBoundingClientRect().bottom > limit) el.scrollIntoView({ block: 'end' });
}

export interface BindDraft {
  view?: WizardView;
  /** 当前这步里的第几小步 */
  part?: number;
  appid?: string;
}

const draftKey = (companyId: number) => `jdy2_wxbind_${companyId}`;

/** 只记「看到哪里」和 AppID，放本标签页；密码不落任何存储 */
export function readDraft(companyId: number): BindDraft {
  try {
    return JSON.parse(sessionStorage.getItem(draftKey(companyId)) || '{}') as BindDraft;
  } catch {
    return {};
  }
}

export function saveDraft(companyId: number, patch: BindDraft): void {
  try {
    const next = { ...readDraft(companyId), ...patch };
    sessionStorage.setItem(draftKey(companyId), JSON.stringify(next));
  } catch {
    // 浏览器禁用了存储：只是刷新后回到这一步的开头
  }
}

export function clearDraft(companyId: number): void {
  try {
    sessionStorage.removeItem(draftKey(companyId));
  } catch {
    // 同上
  }
}

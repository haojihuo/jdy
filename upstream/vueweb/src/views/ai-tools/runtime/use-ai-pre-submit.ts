import { type InjectionKey, inject, onBeforeUnmount, provide } from 'vue';

/**
 * 「提交前」钩子登记处（第三批：填写体检）。
 *
 * form-runtime.vue 由 patch-upstream 插入两行：provide 一个登记处，并在 confirmUnfinishedRichTextUpload() 开头
 * `if (!(await aiPreSubmit.run())) return false;` —— 四个提交入口都会 await 这个函数，所以不用改每个调用方。
 * 每个挂了 trigger=before_submit 绑定的 AiBindingBar 把自己的检查函数登记进来；返回 false 就拦下这次提交。
 */

export type AiPreSubmitHook = () => Promise<boolean>;

export interface AiPreSubmitRegistry {
  register: (id: string, hook: AiPreSubmitHook) => void;
  unregister: (id: string) => void;
}

export const AI_PRE_SUBMIT_KEY: InjectionKey<AiPreSubmitRegistry> = Symbol('ai-pre-submit');

export function provideAiPreSubmit(): { run: () => Promise<boolean> } {
  const hooks = new Map<string, AiPreSubmitHook>();
  provide(AI_PRE_SUBMIT_KEY, {
    register: (id, hook) => hooks.set(id, hook),
    unregister: (id) => hooks.delete(id),
  });
  return {
    run: () =>
      [...hooks.values()].reduce<Promise<boolean>>(async (prev, hook) => ((await prev) ? hook() : false), Promise.resolve(true)),
  };
}

/** 字段侧：登记一个提交前检查；组件卸载时自动注销。没有登记处（旧上游 / 没打补丁）时静默不生效。 */
export function useAiPreSubmit(id: string, hook: AiPreSubmitHook): { available: boolean } {
  const registry = inject(AI_PRE_SUBMIT_KEY, null);
  if (!registry) return { available: false };
  registry.register(id, hook);
  onBeforeUnmount(() => registry.unregister(id));
  return { available: true };
}

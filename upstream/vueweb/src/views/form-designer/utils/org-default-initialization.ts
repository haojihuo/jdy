import { computed, inject, nextTick, onBeforeUnmount, ref } from 'vue';
import type { InjectionKey } from 'vue';

type BeginDefaultInitialization = () => () => void;

export const ORG_DEFAULT_INITIALIZATION_KEY: InjectionKey<BeginDefaultInitialization> = Symbol(
  'org-default-initialization',
);

/** 只等待默认部门/成员的初始化；回填后的视图更新完成才解除遮罩。 */
export function createOrgDefaultInitialization() {
  const pending = ref(0);
  return {
    initializing: computed(() => pending.value > 0),
    begin(): () => void {
      pending.value += 1;
      let finished = false;
      return () => {
        if (finished) return;
        finished = true;
        nextTick().then(() => {
          pending.value -= 1;
        });
      };
    },
  };
}

/** 重载和卸载均释放旧任务，非新增弹窗的复用场景不受影响。 */
export function useOrgDefaultInitialization() {
  const begin = inject(ORG_DEFAULT_INITIALIZATION_KEY, null);
  let finish = () => {};
  onBeforeUnmount(() => {
    finish();
  });
  return (enabled: boolean) => {
    finish();
    finish = enabled && begin ? begin() : () => {};
    return finish;
  };
}

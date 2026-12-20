import { type ComputedRef, type InjectionKey, computed, inject } from 'vue';

export const wechatEditAccessKey: InjectionKey<ComputedRef<boolean>> = Symbol('wechatEditAccess');

/** 权限由微信服务容器提供。未进入已授权页面时默认不可编辑。 */
export function useWechatEditAccess() {
  return inject(
    wechatEditAccessKey,
    computed(() => false),
  );
}
